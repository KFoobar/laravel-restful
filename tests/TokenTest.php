<?php

namespace KFoobar\Restful\Tests;

use App\Models\Sanctum\PersonalAccessToken;
use App\Models\User;
use DateTimeInterface;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Schema;
use InvalidArgumentException;
use KFoobar\Restful\Actions\Token\CreateTokenAction;
use KFoobar\Restful\Actions\Token\ExtendTokenAction;
use Laravel\Sanctum\NewAccessToken;
use Laravel\Sanctum\Sanctum;

class TokenTest extends TestCase
{
    private User $user;

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow('2025-03-10 12:00:00');
        $this->loadLaravelMigrations();
        $this->artisan('migrate')->assertExitCode(0);
        Sanctum::usePersonalAccessTokenModel(PersonalAccessToken::class);
        $this->user = User::create(['email' => 'user@example.test', 'name' => 'Example', 'password' => 'fixture']);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function token(?int $days = null): PersonalAccessToken
    {
        return app(CreateTokenAction::class)->execute($this->user, 'Example', $days)->accessToken;
    }

    public function testExtensionPreservesAnUnlimitedTokenAndRejectsInvalidDays(): void
    {
        $token = $this->token();
        $this->artisan('token:extend', ['id' => $token->id, 'days' => '2'])
            ->expectsOutput('Access token [ID: '.$token->id.'] has no individual expiration date.')->assertExitCode(0);
        $this->assertNull($token->fresh()->expires_at);
        $this->artisan('token:show', ['id' => $token->id])->expectsOutput('  • Expires: Has no expiration date')->assertExitCode(0);

        foreach (['-1', '0', '1.5', 'none'] as $days) {
            $this->artisan('token:extend', ['id' => $token->id, 'days' => $days])->assertExitCode(1);
        }

        $this->expectException(InvalidArgumentException::class);
        app(ExtendTokenAction::class)->execute($token, -1);
    }

    public function testDatedTokenCreationHonorsTheInstalledSanctumContract(): void
    {
        if (Schema::hasColumn('personal_access_tokens', 'expires_at')) {
            $this->assertSame('2025-03-12', $this->token(2)->fresh()->getExpirationDate());
            return;
        }

        $original = $this->token();
        $this->artisan('token:generate', ['email' => $this->user->email, '--unique' => true, '--days' => '2'])
            ->expectsConfirmation('This will revoke any existing access tokens. Do you want to continue?', 'yes')
            ->expectsOutput('Sanctum 2 ignores --days. This token may remain valid past the requested date.')
            ->assertExitCode(0);
        $this->assertNull($original->fresh());
        $this->assertSame(1, $this->user->tokens()->count());
    }

    public function testTheUserModelReceivesTheRequestedDateOrAnExplicitNull(): void
    {
        $user = new class extends User {
            public array $arguments;

            public function createToken(string $name, array $abilities = ['*'], ?DateTimeInterface $expiresAt = null): NewAccessToken
            {
                $this->arguments = func_get_args();

                return new NewAccessToken(new PersonalAccessToken(), 'fixture');
            }
        };
        $action = app(CreateTokenAction::class);
        $action->execute($user, 'Example', null);
        $this->assertSame(['Example', ['*'], null], $user->arguments);
        $action->execute($user, 'Example', 2);
        $this->assertSame('2025-03-12', $user->arguments[2]->toDateString());
    }

    public function testBothCommandsWarnOnlyWhenTheGlobalExpiryExceedsTheRequestedDate(): void
    {
        $warning = 'Sanctum 2 ignores --days. This token may remain valid past the requested date.';
        foreach (['short' => 15, 'equal' => 2880, 'long' => 2881, 'unlimited' => null] as $name => $minutes) {
            config(['sanctum.expiration' => $minutes]);
            $warn = !Schema::hasColumn('personal_access_tokens', 'expires_at') && ($minutes === null || $minutes > 2880);
            $commands = [
                'token:generate' => ['email' => $this->user->email],
                'user:create' => ['email' => $name.'@example.test', 'name' => $name, '--token' => true],
            ];
            foreach ($commands as $command => $arguments) {
                $run = $this->artisan($command, $arguments + ['--days' => 2]);
                if ($warn) {
                    $run->expectsOutput($warning);
                } else {
                    $run->doesntExpectOutput($warning);
                }
                $run->assertExitCode(0)->run();
            }
        }
        $this->artisan('token:generate', ['email' => $this->user->email])->doesntExpectOutput($warning)->assertExitCode(0);
        $this->artisan('user:create', ['email' => 'none@example.test', 'name' => 'Example', '--token' => true])
            ->doesntExpectOutput($warning)->assertExitCode(0);
    }

    public function testFutureAndExpiredTokensExtendFromTheCorrectDate(): void
    {
        if (!Schema::hasColumn('personal_access_tokens', 'expires_at')) {
            $this->markTestSkipped('Sanctum 2 has no individual expiration date.');
        }

        $token = $this->token(30);
        $stale = $token->fresh();
        $this->artisan('token:extend', ['id' => $token->id, 'days' => '2'])->assertExitCode(0);
        $this->assertSame('2025-04-11', $token->fresh()->getExpirationDate());
        $this->assertTrue(app(ExtendTokenAction::class)->execute($stale, 3));
        $this->assertTrue($stale->wasChanged('expires_at'));
        $this->assertSame('2025-04-14', $stale->getExpirationDate());
        $this->assertSame('2025-04-14', $token->fresh()->getExpirationDate());
        $this->artisan('token:show', ['id' => $token->id])->expectsOutput('  • Expires: 2025-04-14')->assertExitCode(0);

        Carbon::setTestNow('2025-05-01 12:00:00');
        $this->artisan('token:show', ['id' => $token->id])->expectsOutput('  • Expires: Expired at 2025-04-14')->assertExitCode(0);
        $this->artisan('token:extend', ['id' => $token->id, 'days' => '2'])->assertExitCode(0);
        $this->assertSame('2025-05-03', $token->fresh()->getExpirationDate());
    }

    public function testSavePassesEloquentOptionsAndRetainsLastUsedPolicy(): void
    {
        $token = $this->token();
        $token->setTouchedRelations(['tokenable']);
        $original = $this->user->updated_at->toDateTimeString();
        Carbon::setTestNow('2025-03-11 12:00:00');

        $token->name = 'Changed';
        $this->assertTrue($token->save(['touch' => false]));
        $this->assertSame($original, $this->user->fresh()->updated_at->toDateTimeString());
        $token->name = 'Touch';
        $this->assertTrue($token->save());
        $this->assertSame('2025-03-11', $this->user->fresh()->updated_at->toDateString());

        $token->last_used_at = now();
        $this->assertFalse($token->save());
        $this->assertNull($token->fresh()->last_used_at);
        config(['restful.token.ignore_empty_updates' => false]);
        $this->assertTrue($token->save(['touch' => false]));
        $this->assertSame('2025-03-11', $token->fresh()->last_used_at->toDateString());
    }
}
