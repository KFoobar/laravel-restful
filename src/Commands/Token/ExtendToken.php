<?php

namespace KFoobar\Restful\Commands\Token;

use App\Models\Sanctum\PersonalAccessToken;
use Illuminate\Console\Command;
use KFoobar\Restful\Actions\Token\ExtendTokenAction;
use KFoobar\Restful\Actions\Token\FindTokenByIdAction;

class ExtendToken extends Command
{
    /**
     * The name and signature of the console command.
     *
     * @var string
     */
    protected $signature = 'token:extend {id} {days}';

    /**
     * The console command description.
     *
     * @var string
     */
    protected $description = 'Extend expiration date for given access token';

    /**
     * Execute the console command.
     *
     * @return int
     */
    public function handle()
    {
        if (filter_var($this->argument('days'), FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]) === false) {
            $this->error('Days must be a positive integer.');

            return Command::FAILURE;
        }

        $this->extendToken(
            token: $this->findToken()
        );

        return Command::SUCCESS;
    }

    /**
     * Prompts the user for confirmation.
     *
     * @return bool
     */
    protected function confirmAction(): bool
    {
        return $this->confirm(
            'This will revoke any existing access tokens. Do you want to continue?'
        );
    }

    /**
     * Finds a token by id.
     *
     * @return \App\Models\Sanctum\PersonalAccessToken
     */
    protected function findToken(): PersonalAccessToken
    {
        return app(FindTokenByIdAction::class)->execute(
            id: $this->argument('id')
        );
    }

    /**
     * Extends given access token.
     *
     * @param \App\Models\Sanctum\PersonalAccessToken $token
     */
    protected function extendToken(PersonalAccessToken $token): void
    {
        $saved = app(ExtendTokenAction::class)->execute(
            token: $token,
            days: $this->argument('days'),
        );

        if (!$saved) {
            throw new \RuntimeException('Could not extend the access token.');
        }

        $this->info(!$token->hasExpirationDate()
            ? 'Access token [ID: '.$token->id.'] has no individual expiration date.'
            : 'Access token [ID: '.$token->id.'] extended successfully.');
    }
}
