<?php

use Pepeloper\Owl\GitVersion;

return [

    /*
    |--------------------------------------------------------------------------
    | Enabled
    |--------------------------------------------------------------------------
    |
    | When null, Owl is enabled only when both the endpoint and the token are
    | set and the app is not running in the "testing" environment. Set it to
    | true or false to force it (an endpoint and a token are still required).
    |
    */

    'enabled' => env('OWL_ENABLED'),

    /*
    |--------------------------------------------------------------------------
    | Collector
    |--------------------------------------------------------------------------
    |
    | Base URL of the OpenTelemetry Collector's OTLP/HTTP receiver. Traces are
    | posted to "{endpoint}/v1/traces" and logs to "{endpoint}/v1/logs", with
    | "Authorization: Bearer {token}".
    |
    */

    'endpoint' => env('OWL_ENDPOINT'),

    'token' => env('OWL_TOKEN'),

    /*
    |--------------------------------------------------------------------------
    | Service
    |--------------------------------------------------------------------------
    |
    | Reported as the "service.name" resource attribute. Defaults to the slug
    | of the application name.
    |
    | "service.version" is OWL_VERSION when set. Otherwise it is the short SHA
    | (7 characters) of the app's git checkout, read from the ".git" files
    | without running git. It is only sent when one of them is available.
    | With "config:cache" it is read once, when the cache is built.
    |
    */

    'service' => env('OWL_SERVICE'),

    'version' => env('OWL_VERSION') ?: GitVersion::detect(base_path()),

    /*
    |--------------------------------------------------------------------------
    | Sampling
    |--------------------------------------------------------------------------
    |
    | Fraction (0-1) of executions that are shipped. Executions that report an
    | exception, return a 5xx, fail or exit with a non-zero code are always
    | shipped, whatever the sample rate.
    |
    */

    'sample_rate' => (float) env('OWL_SAMPLE_RATE', 1.0),

    /*
    |--------------------------------------------------------------------------
    | Limits
    |--------------------------------------------------------------------------
    |
    | Maximum number of child spans (queries, outgoing HTTP calls, cache,
    | mail, notifications...) and exception events recorded per execution.
    | Extra ones are counted in the root span's "owl.spans.dropped" attribute.
    |
    */

    'max_spans' => (int) env('OWL_MAX_SPANS', 500),

    'max_events' => 100,

    /*
    |--------------------------------------------------------------------------
    | Logs
    |--------------------------------------------------------------------------
    |
    | Log messages are shipped as OTLP log records, linked to the execution
    | they happened in. Records below "level" are skipped. Each execution
    | keeps at most "max_records"; extra ones are counted in the root span's
    | "owl.logs.dropped" attribute.
    |
    */

    'logs' => [
        'enabled' => (bool) env('OWL_LOGS', true),
        'level' => env('OWL_LOG_LEVEL', 'debug'),
        'max_records' => (int) env('OWL_MAX_LOGS', 1000),
    ],

    /*
    |--------------------------------------------------------------------------
    | Ignored commands
    |--------------------------------------------------------------------------
    |
    | Artisan commands that never start a trace, on top of the built-in list
    | (queue:work, horizon*, schedule:run, octane*, tinker...). Wildcards are
    | allowed.
    |
    */

    'ignore_commands' => [],

    /*
    |--------------------------------------------------------------------------
    | Redacted headers
    |--------------------------------------------------------------------------
    |
    | Request headers whose values are never sent. Owl keeps the header name
    | and replaces the value with "[N bytes redacted]".
    |
    */

    'redact_headers' => [
        'cookie',
        'authorization',
        'proxy-authorization',
        'x-csrf-token',
        'x-xsrf-token',
        'php-auth-pw',
    ],

    /*
    |--------------------------------------------------------------------------
    | Transport
    |--------------------------------------------------------------------------
    */

    'timeout' => 2,

    'connect_timeout' => 1,

];
