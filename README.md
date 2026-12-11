# Owl for Laravel

Sends traces and logs from a Laravel app to Owl, a self-hosted observability panel. Requests, queued jobs, Artisan commands, database queries, outgoing HTTP calls, cache operations, mail, notifications, exceptions and log messages are captured and shipped as OTLP/HTTP JSON to an OpenTelemetry Collector, which writes them to ClickHouse.

```
Laravel app → owl-laravel → OTLP/HTTP JSON → OpenTelemetry Collector → ClickHouse → Owl
```

No OpenTelemetry extension or SDK is needed: the package builds the OTLP payload itself and depends only on `illuminate/*`.

## Requirements

- PHP 8.3+
- Laravel 12 or 13

## Installation

The package is not on Packagist yet. Add a repository to your app's `composer.json`, either a local path:

```json
"repositories": [
    { "type": "path", "url": "../owl-laravel" }
]
```

or a Git repository once it is published:

```json
"repositories": [
    { "type": "vcs", "url": "git@github.com:pepeloper/owl-laravel.git" }
]
```

Then require it:

```bash
composer require pepeloper/owl-laravel:@dev
```

The service provider is auto-discovered. Optionally publish the config file:

```bash
php artisan vendor:publish --tag=owl-config
```

## Configuration

```dotenv
OWL_ENDPOINT=http://127.0.0.1:4318
OWL_TOKEN=your-collector-token
```

| Variable | Default | Description |
| --- | --- | --- |
| `OWL_ENDPOINT` | | Collector OTLP/HTTP base URL. Traces are posted to `{endpoint}/v1/traces` and logs to `{endpoint}/v1/logs`. |
| `OWL_TOKEN` | | Sent as `Authorization: Bearer <token>`. |
| `OWL_ENABLED` | see below | Force Owl on or off. |
| `OWL_SERVICE` | slug of `APP_NAME` | `service.name` resource attribute. |
| `OWL_VERSION` | short git SHA | `service.version` resource attribute. See [Version](#version). |
| `OWL_SAMPLE_RATE` | `1.0` | Fraction (0–1) of executions shipped. |
| `OWL_MAX_SPANS` | `500` | Maximum child spans per execution. |
| `OWL_LOGS` | `true` | Ship log messages as OTLP logs. |
| `OWL_LOG_LEVEL` | `debug` | Minimum level shipped (`debug`, `info`, `notice`, `warning`, `error`, `critical`, `alert`, `emergency`). |
| `OWL_MAX_LOGS` | `1000` | Maximum log records per execution. |

Owl is enabled when both `OWL_ENDPOINT` and `OWL_TOKEN` are set and the app is not running in the `testing` environment. Set `OWL_ENABLED=true` to send traces from tests, or `OWL_ENABLED=false` to turn it off. When it is disabled the package registers no listeners or middleware, so it is safe to install in every app.

### Version

`service.version` tells Owl which deploy an issue first appeared in. When `OWL_VERSION` is empty, Owl uses the first 7 characters of the commit the app is checked out at (`9697bd6`), so it changes on every deploy without touching `.env`. It reads `.git/HEAD` and resolves the branch through `.git/refs/...` or `.git/packed-refs` (detached HEADs and `.git` files pointing to another directory work too); it never runs `git`. With no readable `.git` directory, `service.version` is not sent.

With `config:cache` the version is read once, when the cache is built, so build the cache inside each release after the code is checked out. Without it, each request reads one or two small files.

An explicit `OWL_VERSION` always wins. If you published `config/owl.php` before 1.2, copy the new `version` line from the package's config to get the fallback.

`config/owl.php` also has `ignore_commands` (extra Artisan commands to skip, wildcards allowed), `redact_headers` (request headers whose values are never sent), `max_events` and the HTTP timeouts.

### Sampling

The sampling decision is made when an execution starts. Executions that report an exception, return a 5xx, fail (jobs) or exit with a non-zero code (commands) are always shipped, with all their spans. Every root span carries `owl.sample_rate` so the panel can extrapolate counts.

## What is captured

Each request, job or command is one trace, with a root span and child spans. Every root span carries `owl.memory.peak`, the peak memory in bytes during that execution (reset when each execution starts, so it is per job in long-lived workers).

### Requests

Root span of kind `SERVER`, named `{METHOD} {route uri}` (for example `GET /users/{user}`), or `{METHOD} {path}` when no route matched.

Attributes: `owl.execution.type=request`, `http.request.method`, `http.route`, `url.path`, `http.response.status_code`, `http.request.body.size` and `http.response.body.size` (bytes, when known), `client.address`, `user_agent.original`, `owl.request.headers` (a JSON object of request headers, see [Privacy](#privacy)), and `user.id` / `user.name` when a user was already resolved. The status is `ERROR` for 5xx responses or when an exception was reported.

The trace is shipped after the response has been sent, from the app's `terminating` callback.

### Queued jobs

Root span of kind `CONSUMER`, named after the job's display name (usually its class). It starts on `JobProcessing` and ends on `JobProcessed`, `JobExceptionOccurred` or `JobFailed`.

Attributes: `owl.execution.type=job`, `messaging.destination.name` (queue), `messaging.message.id`, `owl.job.connection`, `owl.job.attempts` and `owl.job.status` (`processed`, `released` or `failed`). Failed jobs have status `ERROR`.

When an async job is dispatched inside another execution, Owl records a `PRODUCER` child span on the dispatching trace and injects `owl` trace/user metadata into the job payload so the job span carries `owl.parent.trace_id`, `owl.parent.span_id`, `owl.parent.execution`, and the dispatching user.

Jobs on the `sync` connection that run inside a request, command or job are part of that execution. State is reset between jobs, so long-lived workers don't accumulate anything.

### Scheduled tasks

Root span of kind `INTERNAL`, named after the task's description or normalized Artisan command, with `owl.execution.type=scheduled_task`, `owl.task.expression`, `owl.task.timezone`, `owl.task.mutex`, `owl.task.status` (`processed`, `failed` or `skipped`), and the scheduler flags (`without_overlapping`, `on_one_server`, `run_in_background`, `even_in_maintenance_mode`). Failed tasks attach their exception and set status `ERROR`.

For background tasks, upgrade the panel first so missed-run monitoring recognizes the launch signal (a span with `owl.execution.type=scheduled_task_dispatch` and `owl.task.status=dispatched`). Only the separate `schedule:finish` process reports a `scheduled_task` execution. It sets `owl.task.background=true`, records `process.exit.code` and marks non-zero exits as failed. Laravel passes no start time to this process, so the completion has zero duration. Older panels see only the completion and may report a missed run while a long command is still running.

### Artisan commands

Root span of kind `INTERNAL`, named after the command, with `owl.execution.type=command` and `process.exit.code`. A non-zero exit code sets status `ERROR`.

Long-running and interactive commands are never traced: `queue:work`, `queue:listen`, `horizon*`, `schedule:work`, `schedule:run`, `schedule:finish`, `octane:*`, `reverb:*`, `inertia:start-ssr`, `pail`, `tinker` and anything in `owl.ignore_commands`. Commands called from inside another execution (`Artisan::call()`) are part of it.

### Database queries

Child spans of kind `CLIENT`, named after the operation and main table (`SELECT users`), or `db.query` when the SQL can't be parsed. Attributes: `db.system.name`, `db.namespace`, `db.operation.name`, `db.collection.name`, `db.query.text` and `owl.db.connection`. The duration comes from Laravel's query time.

### Outgoing HTTP calls

Child spans of kind `CLIENT` from the Laravel HTTP client, named `{METHOD} {host}`. Attributes: `http.request.method`, `url.full` (without query string, fragment or credentials), `server.address`, `http.response.status_code`, and `error.type` on connection failures. 4xx and 5xx responses set the span status to `ERROR` without failing the execution.

### Cache

Child spans of kind `CLIENT` for cache reads, writes and deletes, named `cache {event}`. Attributes: `owl.span.type=cache`, `owl.cache.event` (`hit`, `miss`, `write`, `delete`, `write_failed` or `delete_failed`), `owl.cache.key` and `owl.cache.store`. Failed writes and deletes set the span status to `ERROR`. The framework's own `illuminate:*` keys are skipped.

### Mail

Child spans of kind `CLIENT` for every sent message, named `mail {class}`. Attributes: `owl.span.type=mail`, `owl.mail.class` (the mailable, the notification for mail notifications, or `unknown`) and `owl.mail.mailer`.

### Notifications

Child spans of kind `INTERNAL` for every notification and channel, named `notification {class}`. Attributes: `owl.span.type=notification`, `owl.notification.class` and `owl.notification.channel`. Failed notifications set the span status to `ERROR` and `error.type`.

### Exceptions

Every exception that goes through Laravel's exception handler (so `dontReport` is respected) becomes an `exception` span event on the current root span, and sets the root status to `ERROR`. Exceptions reported outside any execution are shipped as a standalone trace with `owl.execution.type=exception`.

Event attributes: `exception.type`, `exception.message`, `exception.stacktrace`, `code.file.path`, `code.line.number`, `owl.exception.handled` (`true` for manually reported exceptions, `false` for uncaught failures), and `owl.exception.frames`, a JSON array (max 50) of `{file, line, class, function, in_app, snippet?}` frames from the throw site outwards. Source snippets (up to 9 lines of context) are included for the first 10 in-app frames. Paths are relative to `base_path()`, and `in_app` is false for files under `vendor/`. Owl fingerprints issues from the exception type and the first in-app frame.

### Logs

Every message written through Laravel's logger (`Log::info()`, `logger()`, exception reports...) at or above `OWL_LOG_LEVEL` becomes an OTLP log record:

- `traceId` and `spanId` of the root span of the execution it was written in, so the panel can show each request's, job's or command's logs. The report of an exception that was attached to an execution is linked to that execution, even when it is logged after it ended (a failed job or command). Records outside any execution have empty ids.
- `timeUnixNano` and `observedTimeUnixNano`.
- `severityText` (`DEBUG`, `INFO`, `NOTICE`, `WARNING`, `ERROR`, `CRITICAL`, `ALERT`, `EMERGENCY`) and `severityNumber` (5, 9, 10, 13, 17, 18, 19, 21).
- `body`: the message, cut to 8 KB.

Attributes: `owl.log.context` (the context as a JSON object, without `exception`, at most 8 KB: keys that don't fit are dropped whole so it stays valid JSON), `exception.type` and `exception.message` when `context['exception']` is a `Throwable`, and `log.channel` when Laravel exposes it (it currently doesn't, so it is not sent).

Logs are not sampled: records of sampled-out executions are shipped too. They are batched and posted to `{endpoint}/v1/logs` with the resource attributes of traces, when an execution's trace is shipped (end of a request, job, command or scheduled task), between queue jobs, when 1000 records are waiting, and when the app terminates. Messages Owl itself logs while shipping (an unreachable collector) are never recorded.

### Limits

Each execution keeps at most `max_spans` child spans (500), `max_events` exception events (100) and `logs.max_records` log records (1000). Anything beyond is counted in the root's `owl.spans.dropped`, `owl.events.dropped` and `owl.logs.dropped` attributes.

### Resource attributes

`service.name`, `service.version` (when known), `deployment.environment.name` (`APP_ENV`), `host.name`, `telemetry.sdk.name=owl-laravel`, `telemetry.sdk.language=php` and `telemetry.sdk.version`.

## Privacy

- Query bindings are never sent: `db.query.text` keeps the `?` placeholders. `QueryException` messages are rebuilt from the connection name and SQL template. Driver messages are omitted from the exception chain because they can repeat a rejected value.
- Request and response bodies and query strings are never sent.
- Request headers are sent, but the values of `cookie`, `authorization`, `proxy-authorization`, `x-csrf-token`, `x-xsrf-token` and `php-auth-pw` (or whatever `redact_headers` lists) are replaced with `[N bytes redacted]`. Values are cut at 2 KB and the whole object at 8 KB.
- Cache values and mail contents are never sent, only cache keys and class names.
- Outgoing HTTP URLs are sent without their query string, fragment or credentials.
- The authenticated user's ID is sent, but only when the app already loaded the user (Owl never triggers an auth query).
- Log messages and their context are sent as they are (cut at 8 KB each), so avoid logging secrets. Set `OWL_LOGS=false` to send no logs. When an exception report logs a `QueryException`, the message is rebuilt without the bindings.
- Exception messages are sent as they are, so avoid putting secrets in them. Stack traces include file, line, class and function names, never argument values.

## Delivery

Each execution sends one POST to `/v1/traces`. Log batches go to `/v1/logs` in order, split at record boundaries to keep each JSON body within 16 MiB. Both use a 1 second connect timeout and a 2 second total timeout. Owl never throws into your app. If the collector is unreachable Owl logs a single `debug` message and pauses the affected signal for 30 seconds. An HTTP 413 response discards only the rejected batch.

Owl uses its own HTTP client instance, so its calls don't show up as outgoing HTTP spans and are not affected by `Http::fake()` or `Http::preventStrayRequests()` in your tests.

## Testing your app

Nothing is sent in the `testing` environment unless `OWL_ENABLED=true`. To assert what would be sent, enable Owl in the test environment (with any endpoint and token) and bind the fake transport:

```php
use Pepeloper\Owl\Testing\FakeTransport;
use Pepeloper\Owl\Transport\Transport;

$this->app->instance(Transport::class, $transport = new FakeTransport);

$this->get('/');

expect($transport->roots()[0]['name'])->toBe('GET /');
expect($transport->logs())->toBeEmpty();
```

## Development

```bash
composer install
vendor/bin/pest
vendor/bin/pint
```
