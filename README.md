# Laravel RESTful API Boilerplate

Boilerplate for RESTful API applications built with Laravel 8/9/10.

This package provides a minimal and simple starting point for building a 
RESTful API application. Among other things, the package allows you to easily 
manage user and API tokens, logs requests and provides uniformed and standardized 
RESTful responses.

This package will add these features:
- Artisan commands to create and delete users
- Artisan commands to generate, extend and revoke API token (with Sanctum)
- Database migration and model for request logging
- Group middleware for automatic request logging
- Middleware for route specific request logging
- Adds a ping endpoint (/api/v1/ping)
- Adds a profile endpoint (/api/v1/me)
- Adds a fallback for all non-existing endpoints
- Adds robots.txt to disallow everything

## Installation

Install the package and its application files.

```sh
composer require kfoobar/laravel-restful
php artisan restful:install
php artisan migrate
```

The installer adds missing Composer requirements for Sanctum and Laravel UUID before copying missing files. Existing constraints in `require` and `require-dev` stay in their original sections. Put dependencies needed in production under `require`. Existing project files and symbolic links are preserved. The optional `--purge` flag removes empty `resources/css`, `resources/js` and `resources/sass` directories.

For each file reported as kept, compare your file with the corresponding file in `vendor/kfoobar/laravel-restful/stubs/`. Merge the routes you want into your existing route files. The example service provider registers the Sanctum token model and response macros. The user model needs Sanctum's `HasApiTokens` trait.

When upgrading a project with previously copied stubs, update `App\Models\Sanctum\PersonalAccessToken::save()` to forward `$options` to `parent::save($options)`. If you previously published the request log migration, use `$table->uuid('uuid')` before first running it on Laravel 8.

## Request logging

Set `RESTFUL_LOGGING=true` to enable logging for the API middleware group, or enable `restful.log` on individual routes. The URL uses the matched route template and omits the query string. Unmatched routes record the application root. Structured request fields and JSON response fields are filtered recursively. Passwords, tokens, secrets, API keys, cookie and authorization fields are masked. Uploaded files and opaque response bodies are omitted. JSON response objects and arrays are stored as filtered JSON text.

Use `restful.log.redact` in `config/restful.php` to mask additional field names at any depth. Matching ignores case, spaces, dots, hyphens and underscores. Use `restful.log.except` to exclude routes that carry sensitive free text. Previously stored logs require separate review.

Each request and response body has a 16 KiB limit. Oversized or excessively nested payloads are omitted. Set `RESTFUL_LOG_MAX_BYTES` to change the limit. Database write failures are reported without including the SQL bindings.

Set `RESTFUL_LOG_RETENTION_DAYS` to the number of days to retain and schedule `restful:prune-logs` daily in the application's console kernel. You can also run `php artisan restful:prune-logs --days=30`. Cleanup requires an explicit positive retention period.

Set `restful.token.ignore_empty_updates` to `false` to persist standalone `last_used_at` updates. Its default of `true` preserves the 1.x write policy.

## Token expiration

`token:extend {id} {days}` adds positive whole days to the current individual expiration, or to the current time for an expired token. A token without an individual expiration keeps that setting. Sanctum's global `expiration` limit still applies. `token:show {id}` displays the individual date.

Sanctum 3 supports individual expiry dates. Stock Sanctum 2 ignores the requested date and uses its global `sanctum.expiration` setting in minutes. This applies to `token:generate`, `user:create --token`, and direct calls to `CreateTokenAction`. Both commands warn when a stock Sanctum 2 token could outlive the requested date. Custom user models receive the requested date, or an explicit `null` when no date is requested.

## Contributing

Contributions are welcome!

## License

The MIT License (MIT). Please see [License File](LICENSE) for more information.
