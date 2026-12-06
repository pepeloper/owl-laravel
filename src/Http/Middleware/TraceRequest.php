<?php

namespace Pepeloper\Owl\Http\Middleware;

use Closure;
use Illuminate\Contracts\Foundation\Application;
use Illuminate\Http\Request;
use Illuminate\Routing\Route;
use Pepeloper\Owl\Clock;
use Pepeloper\Owl\Execution;
use Pepeloper\Owl\SpanKind;
use Pepeloper\Owl\Tracer;
use Symfony\Component\HttpFoundation\Response;

final class TraceRequest
{
    private static bool $firstRequest = true;

    public function __construct(
        private readonly Tracer $tracer,
        private readonly Application $app,
    ) {}

    public function handle(Request $request, Closure $next): mixed
    {
        $execution = $this->tracer->guard(fn () => $this->start($request));

        $response = $next($request);

        if ($execution instanceof Execution && $response instanceof Response) {
            $this->tracer->guard(fn () => $this->record($execution, $request, $response));
        }

        return $response;
    }

    private function start(Request $request): ?Execution
    {
        $current = $this->tracer->current();

        if ($current !== null) {
            // A request handled inside a command or job belongs to it.
            if ($current->type !== Execution::REQUEST) {
                return null;
            }

            // A previous request (Octane) never terminated: drop it.
            $this->tracer->discard();
        }

        $method = $request->getMethod();
        $path = '/'.ltrim($request->path(), '/');

        return $this->tracer->start(Execution::REQUEST, "{$method} {$path}", SpanKind::SERVER, [
            'http.request.method' => $method,
            'url.path' => $path,
        ], $this->startTime());
    }

    private function record(Execution $execution, Request $request, Response $response): void
    {
        $route = $request->route();
        $uri = $route instanceof Route ? '/'.ltrim($route->uri(), '/') : null;
        $status = $response->getStatusCode();

        if ($uri !== null) {
            $execution->root->name = "{$request->getMethod()} {$uri}";
        }

        $execution->root->setAttributes([
            'http.route' => $uri,
            'http.response.status_code' => $status,
            'user.id' => $this->userId(),
        ]);

        if ($status >= 500) {
            $execution->fail("HTTP {$status}");
        }
    }

    /**
     * Only reads a user the app already resolved: never triggers a query.
     */
    private function userId(): ?string
    {
        if (! $this->app->resolved('auth')) {
            return null;
        }

        $guard = $this->app->make('auth')->guard();

        return $guard->hasUser() ? (string) $guard->user()->getAuthIdentifier() : null;
    }

    /**
     * Use LARAVEL_START for the first request of the process so bootstrapping
     * is included in the duration.
     */
    private function startTime(): ?int
    {
        if (! self::$firstRequest) {
            return null;
        }

        self::$firstRequest = false;

        if (! defined('LARAVEL_START')) {
            return null;
        }

        $start = Clock::fromSeconds((float) LARAVEL_START);
        $elapsed = $this->tracer->now() - $start;

        return $elapsed >= 0 && $elapsed < 60_000_000_000 ? $start : null;
    }
}
