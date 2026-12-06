<?php

namespace Pepeloper\Owl;

use Illuminate\Console\Events\CommandFinished;
use Illuminate\Console\Events\CommandStarting;
use Illuminate\Console\Events\ScheduledBackgroundTaskFinished;
use Illuminate\Console\Events\ScheduledTaskFailed;
use Illuminate\Console\Events\ScheduledTaskFinished;
use Illuminate\Console\Events\ScheduledTaskSkipped;
use Illuminate\Console\Events\ScheduledTaskStarting;
use Illuminate\Container\Container;
use Illuminate\Contracts\Debug\ExceptionHandler;
use Illuminate\Contracts\Events\Dispatcher;
use Illuminate\Contracts\Http\Kernel as HttpKernel;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Http\Client\Events\ConnectionFailed;
use Illuminate\Http\Client\Events\RequestSending;
use Illuminate\Http\Client\Events\ResponseReceived;
use Illuminate\Queue\Events\JobExceptionOccurred;
use Illuminate\Queue\Events\JobFailed;
use Illuminate\Queue\Events\JobProcessed;
use Illuminate\Queue\Events\JobProcessing;
use Illuminate\Queue\Events\Looping;
use Illuminate\Queue\Queue;
use Illuminate\Support\ServiceProvider;
use Illuminate\Support\Str;
use Pepeloper\Owl\Http\Middleware\TraceRequest;
use Pepeloper\Owl\Otlp\Encoder;
use Pepeloper\Owl\Recorders\CommandRecorder;
use Pepeloper\Owl\Recorders\JobRecorder;
use Pepeloper\Owl\Recorders\OutgoingRequestRecorder;
use Pepeloper\Owl\Recorders\QueryRecorder;
use Pepeloper\Owl\Recorders\ScheduledTaskRecorder;
use Pepeloper\Owl\Transport\HttpTransport;
use Pepeloper\Owl\Transport\Transport;
use Throwable;

class OwlServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->mergeConfigFrom(__DIR__.'/../config/owl.php', 'owl');
    }

    public function boot(): void
    {
        if ($this->app->runningInConsole()) {
            $this->publishes([__DIR__.'/../config/owl.php' => $this->app->configPath('owl.php')], 'owl-config');
        }

        $config = $this->app->make('config')->get('owl', []);

        if (! static::enabled($config, $this->app->environment())) {
            return;
        }

        $this->registerTracer($config);
        $this->registerRecorders($config);
    }

    /**
     * Owl needs an endpoint and a token. Without an explicit OWL_ENABLED it
     * stays off in the "testing" environment.
     *
     * @param  array<string, mixed>  $config
     */
    public static function enabled(array $config, string $environment): bool
    {
        if (blank($config['endpoint'] ?? null) || blank($config['token'] ?? null)) {
            return false;
        }

        $enabled = $config['enabled'] ?? null;

        if ($enabled === null || $enabled === '') {
            return $environment !== 'testing';
        }

        return filter_var($enabled, FILTER_VALIDATE_BOOL);
    }

    /**
     * @param  array<string, mixed>  $config
     */
    private function registerTracer(array $config): void
    {
        $this->app->singletonIf(Transport::class, fn () => new HttpTransport(
            self::tracesUrl($config['endpoint']),
            (string) $config['token'],
            (float) ($config['timeout'] ?? 2),
            (float) ($config['connect_timeout'] ?? 1),
        ));

        $this->app->singleton(Tracer::class, fn ($app) => new Tracer(
            new Clock,
            new Encoder($this->resource($config)),
            new ExceptionFormatter($app->basePath()),
            fn () => $app->make(Transport::class),
            max(0.0, min(1.0, (float) ($config['sample_rate'] ?? 1.0))),
            max(0, (int) ($config['max_spans'] ?? 500)),
            max(0, (int) ($config['max_events'] ?? 100)),
        ));
    }

    /**
     * @param  array<string, mixed>  $config
     */
    private function registerRecorders(array $config): void
    {
        $tracer = $this->app->make(Tracer::class);
        $events = $this->app->make(Dispatcher::class);

        $events->listen(QueryExecuted::class, new QueryRecorder($tracer));

        $http = new OutgoingRequestRecorder($tracer, self::tracesUrl($config['endpoint']));
        $events->listen(RequestSending::class, $http->sending(...));
        $events->listen(ResponseReceived::class, $http->received(...));
        $events->listen(ConnectionFailed::class, $http->failed(...));

        $jobs = new JobRecorder($tracer, $this->app);
        $this->app->instance(JobRecorder::class, $jobs);
        $events->listen(JobProcessing::class, $jobs->processing(...));
        $events->listen(JobProcessed::class, $jobs->processed(...));
        $events->listen(JobExceptionOccurred::class, $jobs->exceptionOccurred(...));
        $events->listen(JobFailed::class, $jobs->failed(...));
        $events->listen(Looping::class, $jobs->looping(...));

        Queue::createPayloadUsing(static function (?string $connection, ?string $queue, array $payload): array {
            $app = Container::getInstance();

            if (! $app->bound(JobRecorder::class)) {
                return [];
            }

            return $app->make(JobRecorder::class)->payload($connection, $queue, $payload);
        });

        $tasks = new ScheduledTaskRecorder($tracer, (string) config('app.timezone', 'UTC'));
        $events->listen(ScheduledTaskStarting::class, $tasks->starting(...));
        $events->listen(ScheduledTaskFinished::class, $tasks->finished(...));
        $events->listen(ScheduledBackgroundTaskFinished::class, $tasks->backgroundFinished(...));
        $events->listen(ScheduledTaskFailed::class, $tasks->failed(...));
        $events->listen(ScheduledTaskSkipped::class, $tasks->skipped(...));

        $commands = new CommandRecorder($tracer, [...Owl::IGNORED_COMMANDS, ...($config['ignore_commands'] ?? [])]);
        $events->listen(CommandStarting::class, $commands->starting(...));
        $events->listen(CommandFinished::class, $commands->finished(...));

        $this->whenResolved(HttpKernel::class, function ($kernel) {
            if (method_exists($kernel, 'prependMiddleware')) {
                $kernel->prependMiddleware(TraceRequest::class);
            }
        });

        $this->whenResolved(ExceptionHandler::class, function ($handler) use ($tracer) {
            if (method_exists($handler, 'reportable')) {
                $handler->reportable(function (Throwable $e) use ($tracer): void {
                    $tracer->guard(fn () => $tracer->recordException($e));
                });
            }
        });

        $this->app->terminating(function () use ($tracer) {
            if ($tracer->current()?->type === Execution::REQUEST) {
                $tracer->finish();
            }

            $tracer->flushLingering();
        });
    }

    private function whenResolved(string $abstract, callable $callback): void
    {
        if ($this->app->resolved($abstract)) {
            $callback($this->app->make($abstract));

            return;
        }

        $this->app->afterResolving($abstract, $callback);
    }

    /**
     * @param  array<string, mixed>  $config
     * @return array<string, string|null>
     */
    private function resource(array $config): array
    {
        $service = $config['service'] ?? null;

        return [
            'service.name' => filled($service) ? (string) $service : Str::slug((string) config('app.name', 'laravel')),
            'service.version' => filled($config['version'] ?? null) ? (string) $config['version'] : null,
            'deployment.environment.name' => $this->app->environment(),
            'host.name' => gethostname() ?: null,
            'process.runtime.name' => 'php',
            'process.runtime.version' => PHP_VERSION,
            'owl.laravel.version' => $this->app->version(),
            'telemetry.sdk.name' => Owl::NAME,
            'telemetry.sdk.language' => 'php',
            'telemetry.sdk.version' => Owl::VERSION,
        ];
    }

    private static function tracesUrl(string $endpoint): string
    {
        return rtrim($endpoint, '/').'/v1/traces';
    }
}
