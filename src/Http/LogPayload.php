<?php

namespace KFoobar\Restful\Http;

use Illuminate\Support\Str;
use LengthException;
use stdClass;
use Symfony\Component\HttpFoundation\Response;

final class LogPayload
{
    private const SENSITIVE_PARTS = [
        'password', 'passwd', 'passphrase', 'secret', 'token', 'apikey', 'authorization',
        'cookie', 'credential', 'privatekey', 'sessionid', 'sessionkey', 'cardnumber', 'securitycode',
    ];

    private const SENSITIVE_NAMES = [
        'auth', 'pwd', 'pin', 'otp', 'cvv', 'cvc', 'csrf', 'xsrf', 'phpsessid', 'phpauthpw', 'key',
    ];

    private array $fields;

    public function __construct(array $fields)
    {
        $this->fields = array_merge(self::SENSITIVE_NAMES, array_map([$this, 'normalize'], $fields));
    }

    public function redact(array|stdClass $data): array|stdClass|null
    {
        $limit = max(0, (int) config('restful.log.max_bytes', 16384));
        $remaining = $limit;

        try {
            $values = $this->filter($data, $remaining, 0);
        } catch (LengthException $exception) {
            return null;
        }

        $encoded = json_encode($values, JSON_PRESERVE_ZERO_FRACTION);

        return is_string($encoded) && strlen($encoded) <= $limit ? $values : null;
    }

    private function filter(array|stdClass $data, int &$remaining, int $depth): array|stdClass
    {
        if ($depth >= 64) {
            throw new LengthException('Log payload exceeds the nesting limit.');
        }

        $values = [];

        foreach ($data as $key => $value) {
            $remaining -= strlen((string) $key) + 1;
            if ($remaining < 0) {
                throw new LengthException('Log payload exceeds the size limit.');
            }

            $name = $this->normalize((string) $key);

            if (in_array($name, $this->fields, true) || Str::contains($name, self::SENSITIVE_PARTS)) {
                $values[$key] = '[REDACTED]';
            } elseif (is_array($value) || $value instanceof stdClass) {
                $values[$key] = $this->filter($value, $remaining, $depth + 1);
            } else {
                if (is_string($value)) {
                    $remaining -= strlen($value);
                    if ($remaining < 0) {
                        throw new LengthException('Log payload exceeds the size limit.');
                    }
                }
                $values[$key] = is_scalar($value) ? $value : null;
            }
        }

        return $data instanceof stdClass ? (object) $values : $values;
    }

    public static function responseBody(Response $response): ?string
    {
        $type = strtolower(trim(Str::before((string) $response->headers->get('Content-Type'), ';')));
        if ($type !== 'application/json' && !str_ends_with($type, '+json')) {
            return null;
        }

        $body = $response->getContent();

        return is_string($body) ? $body : null;
    }

    public function response(mixed $body): array|stdClass|string|null
    {
        if (is_array($body) || $body instanceof stdClass) {
            return $this->redact($body);
        }

        if (!is_string($body) || strlen($body) > max(0, (int) config('restful.log.max_bytes', 16384))) {
            return null;
        }

        $data = json_decode($body, false, 512, JSON_BIGINT_AS_STRING);
        if (!is_array($data) && !$data instanceof stdClass) {
            return null;
        }

        $filtered = $this->redact($data);
        if ($filtered === null) {
            return null;
        }

        $json = json_encode($filtered, JSON_PRESERVE_ZERO_FRACTION);

        return $json === false ? null : $json;
    }

    private function normalize(string $name): string
    {
        return strtolower(str_replace(['_', '-', '.', ' '], '', $name));
    }
}
