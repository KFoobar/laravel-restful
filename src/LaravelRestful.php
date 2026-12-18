<?php

namespace KFoobar\Restful;

use App\Models\Request\RequestLog;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use KFoobar\Restful\Http\LogPayload;
use KFoobar\Restful\Responses\ServiceResponse;
use Symfony\Component\HttpFoundation\Response;

class LaravelRestful
{
    private const LOG_ATTRIBUTE = 'kfoobar.restful.log';

    /**
     * Determines if logging is enabled.
     *
     * @return bool
     */
    public function isLoggingEnabled(): bool
    {
        return config('restful.log.enabled');
    }

    /**
     * Starts a request logging.
     *
     * @param \Illuminate\Http\Request $request
     *
     * @return void
     */
    public function startRequestLogging(Request $request): void
    {
        if ($this->isResquestLogged($request)) {
            return;
        }

        $request->attributes->set(self::LOG_ATTRIBUTE, [
            'uuid' => (string) Str::uuid(),
            'start' => microtime(true),
        ]);
    }

    /**
     * Stops a request logging.
     *
     * @param \Illuminate\Http\Request                   $request
     * @param \Symfony\Component\HttpFoundation\Response $response
     *
     *
     * @return void
     */
    public function stopRequestLogging(Request $request, Response $response): void
    {
        $log = $request->attributes->get(self::LOG_ATTRIBUTE);
        if ($log === null) {
            return;
        }

        $request->attributes->remove(self::LOG_ATTRIBUTE);
        $route = $request->route();

        $this->storeRequestLogging([
            'uuid'     => (string) $log['uuid'],
            'user_id'  => auth()->check() ? auth()->id() : null,
            'url'      => $route ? rtrim($request->root(), '/').'/'.ltrim($route->uri(), '/') : $request->root(),
            'route'    => $route?->getName(),
            'method'   => $request->getMethod(),
            'ip'       => $request->getClientIp(),
            'time'     => round(microtime(true) - $log['start'], 4),
            'request'  => $request->input(),
            'response' => LogPayload::responseBody($response),
        ]);
    }

    /**
     * Stores a request logging.
     *
     * @param array $data
     *
     * @return void
     */
    public function storeRequestLogging(array $data): void
    {
        $payload = new LogPayload(config('restful.log.redact', []));
        if (isset($data['request'])) {
            $data['request'] = is_array($data['request']) ? $payload->redact($data['request']) : null;
        }
        if (isset($data['response'])) {
            $data['response'] = $payload->response($data['response']);
        }
        if (isset($data['url'])) {
            $url = str_replace('?}', '}', $data['url']);
            $url = Str::before(Str::before($url, '?'), '#');
            $data['url'] = preg_replace('~^((?:https?:)?//)[^/]*@~i', '$1', $url);
        }

        RequestLog::create($data);
    }

    /**
     * Determines whether the specified request is being logged.
     *
     * @param \Illuminate\Http\Request $request
     *
     * @return bool
     */
    public function isResquestLogged(Request $request): bool
    {
        return $request->attributes->has(self::LOG_ATTRIBUTE);
    }

    /**
     * Adds a message response.
     *
     * @return void
     */
    public function addMessageResponse(): void
    {
        response()->macro('message', function (...$args) {
            return ServiceResponse::message(...$args);
        });
    }

    /**
     * Adds a success response.
     *
     * @return void
     */
    public function addSuccessResponse(): void
    {
        response()->macro('success', function (...$args) {
            return ServiceResponse::success(...$args);
        });
    }

    /**
     * Adds an error response.
     *
     * @return void
     */
    public function addErrorResponse(): void
    {
        response()->macro('error', function (...$args) {
            return ServiceResponse::error(...$args);
        });
    }
}
