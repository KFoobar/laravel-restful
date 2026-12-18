<?php

namespace KFoobar\Restful\Tests;

use App\Models\Request\RequestLog;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Route;
use KFoobar\Restful\LaravelRestful;
use KFoobar\Restful\Responses\ServiceResponse;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\StreamedResponse;

class LoggingTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        $this->artisan('migrate')->assertExitCode(0);
    }

    public function testMiddlewareStoresFilteredDataWithoutChangingTheResponse(): void
    {
        $this->app->instance('env', 'local');
        config(['restful.log.redact' => ['tax_id']]);
        Route::post('api/v1/items/{item}', function () {
            return response()->json(['items' => [['id' => 7, 'plainTextToken' => 'response-marker']], 'empty' => (object) []]);
        })->middleware('restful.log')->name('items.store');

        $this->postJson('/api/v1/items/path-marker?api_key=query-marker&locale=sv', [
            'profile' => ['currentPassword' => 'password-marker', 'TAX-ID' => 'tax-marker', 'name' => 'Example'],
            'Authorization' => 'authorization-marker',
            'credentials' => ['value' => 'nested-marker'],
        ], ['Cookie' => 'cookie-marker'])->assertJsonPath('items.0.plainTextToken', 'response-marker');

        $log = RequestLog::query()->sole();
        $this->assertSame('items.store', $log->route);
        $this->assertSame('http://localhost/api/v1/items/{item}', $log->url);
        $this->assertSame('sv', $log->request['locale']);
        $this->assertSame(['currentPassword' => '[REDACTED]', 'TAX-ID' => '[REDACTED]', 'name' => 'Example'], $log->request['profile']);
        $this->assertSame('[REDACTED]', $log->request['api_key']);
        $this->assertSame('[REDACTED]', $log->request['credentials']);
        $this->assertSame('{"items":[{"id":7,"plainTextToken":"[REDACTED]"}],"empty":{}}', $log->response);
        $this->assertStringNotContainsString('-marker', json_encode($log->getAttributes(), JSON_THROW_ON_ERROR));
    }

    public function testFilesAndUnstructuredResponsesAreOmittedAndTerminationIsIdempotent(): void
    {
        $logger = app(LaravelRestful::class);
        $responses = [
            new Response('body-marker'),
            new Response('"string-marker"', 200, ['Content-Type' => 'application/json']),
            new Response('invalid-marker', 200, ['Content-Type' => 'application/json']),
            new Response('{"amount":1e400}', 200, ['Content-Type' => 'application/json']),
            new StreamedResponse(static function (): void { throw new \LogicException('Stream was invoked'); }),
        ];

        foreach ($responses as $response) {
            $request = Request::create('/private/path-marker', 'POST', ['name' => 'Example'], [], ['document' => UploadedFile::fake()->create('file-marker')]);
            $logger->startRequestLogging($request);
            $logger->startRequestLogging($request);
            $logger->stopRequestLogging($request, $response);
            $logger->stopRequestLogging($request, $response);
        }

        $logs = RequestLog::all();
        $this->assertCount(count($responses), $logs);
        foreach ($logs as $log) {
            $this->assertNull($log->response);
            $this->assertNull($log->route);
            $this->assertSame(['name' => 'Example'], $log->request);
            $this->assertStringNotContainsString('-marker', json_encode($log->getAttributes(), JSON_THROW_ON_ERROR));
        }
    }

    public function testDirectLogStorageFiltersStructuredFieldsAndUrlCredentials(): void
    {
        $logger = app(LaravelRestful::class);
        $logger->storeRequestLogging([
            'url' => 'https://user:authority-marker@example.test/path?key=url-marker',
            'request' => ['sessionId' => 'session-marker'],
            'response' => ['records' => [['private_key' => 'key-marker', 'count' => 2]]],
        ]);
        $log = RequestLog::query()->sole();
        $this->assertSame('https://example.test/path', $log->url);
        $this->assertSame('[REDACTED]', $log->request['sessionId']);
        $this->assertSame(['records' => [['private_key' => '[REDACTED]', 'count' => 2]]], $log->response);
        $this->assertStringNotContainsString('-marker', json_encode($log->getAttributes(), JSON_THROW_ON_ERROR));
    }

    public function testExcludedRequestCannotEnableLoggingThroughAnInputField(): void
    {
        $this->app->instance('env', 'local');
        config(['restful.log.except' => ['api/v1/private']]);
        Route::post('api/v1/private', fn () => ServiceResponse::success('ok', null))->middleware('restful.log');

        $this->postJson('/api/v1/private', ['restful' => ['uuid' => 'sample']])->assertOk();
        $this->assertSame(0, RequestLog::count());
    }

    public function testStorageFailureReportsOnlyASanitizedError(): void
    {
        $handler = $this->mock(\Illuminate\Contracts\Debug\ExceptionHandler::class);
        $handler->shouldReceive('report')->once()->withArgs(static function ($error): bool {
            return $error instanceof \RuntimeException
                && $error->getMessage() === 'Unable to store the RESTful request log.'
                && $error->getPrevious() === null;
        });
        \Illuminate\Support\Facades\Schema::drop('request_logs');
        $this->app->instance('env', 'local');
        Route::get('api/v1/status', fn () => response()->json(['status' => 'ok']))->middleware('restful.log');

        $this->getJson('/api/v1/status')->assertOk()->assertJson(['status' => 'ok']);
    }

    public function testOversizedPayloadsAreOmitted(): void
    {
        config(['restful.log.max_bytes' => 32]);
        $logger = app(LaravelRestful::class);
        $logger->storeRequestLogging(['request' => ['name' => str_repeat('a', 100)], 'response' => json_encode(['name' => str_repeat('b', 100)])]);
        $log = RequestLog::query()->sole();
        $this->assertNull($log->request);
        $this->assertNull($log->response);
    }

    public function testPruningRequiresAPeriodAndPreservesCurrentLogs(): void
    {
        $old = RequestLog::create(['created_at' => now()->subDays(31)]);
        $current = RequestLog::create(['created_at' => now()->subDays(29)]);
        $this->artisan('restful:prune-logs')->assertExitCode(1);
        $this->artisan('restful:prune-logs', ['--days' => 0])->assertExitCode(1);
        $this->assertSame(2, RequestLog::count());
        config(['restful.log.retention_days' => 30]);
        $this->artisan('restful:prune-logs')->assertExitCode(0);
        $this->assertNull($old->fresh());
        $this->assertNotNull($current->fresh());
    }
}
