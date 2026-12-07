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
use Throwable;

final class TraceRequest
{
    private const MAX_HEADERS_LENGTH = 8_192;

    private const MAX_HEADER_VALUE_LENGTH = 2_048;

    private static bool $firstRequest = true;

    /**
     * @param  list<string>  $redactHeaders  Lowercase header names whose values are never sent.
     */
    public function __construct(
        private readonly Tracer $tracer,
        private readonly Application $app,
        private readonly array $redactHeaders = [],
    ) {}

    public function handle(Request $request, Closure $next): mixed
    {
        $execution = $this->tracer->guard(fn () => $this->start($request));

        try {
            $response = $next($request);
        } catch (Throwable $e) {
            $this->tracer->guard(fn () => $this->tracer->markUnhandled($e));
            throw $e;
        }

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

        if (property_exists($response, 'exception') && $response->exception instanceof Throwable) {
            $this->tracer->markUnhandled($response->exception);
        }

        $user = self::resolvedUser($this->app);

        $execution->root->setAttributes([
            'http.route' => $uri,
            'http.response.status_code' => $status,
            'user.id' => $user['id'],
            'user.name' => $user['name'],
        ]);

        $this->tracer->guard(fn () => $execution->root->setAttributes([
            'http.request.body.size' => self::requestBodySize($request),
            'http.response.body.size' => self::responseBodySize($response),
            'client.address' => $request->ip(),
            'user_agent.original' => $request->userAgent(),
            'owl.request.headers' => $this->headers($request),
        ]));

        if ($status >= 500) {
            $execution->fail("HTTP {$status}");
        }
    }

    /**
     * The Content-Length header, or the size of a body the app already read
     * (never reads the input stream itself).
     */
    private static function requestBodySize(Request $request): ?int
    {
        $length = $request->headers->get('Content-Length');

        if (is_numeric($length)) {
            return (int) $length;
        }

        $content = (fn () => $this->content)->call($request);

        return is_string($content) ? strlen($content) : null;
    }

    private static function responseBodySize(Response $response): ?int
    {
        $content = $response->getContent();

        if (is_string($content)) {
            return strlen($content);
        }

        // Streamed and binary file responses.
        $length = $response->headers->get('Content-Length');

        return is_numeric($length) ? (int) $length : null;
    }

    /**
     * Request headers as a JSON object, with sensitive values redacted.
     */
    private function headers(Request $request): ?string
    {
        $headers = [];
        $length = 2;

        foreach ($request->headers->all() as $name => $values) {
            $name = strtolower((string) $name);
            $value = implode(', ', array_map(fn ($value) => (string) $value, (array) $values));

            $value = in_array($name, $this->redactHeaders, true)
                ? '['.strlen($value).' bytes redacted]'
                : mb_strcut($value, 0, self::MAX_HEADER_VALUE_LENGTH, 'UTF-8');

            $entry = strlen(json_encode([$name => $value], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE)) - 1;

            if ($length + $entry > self::MAX_HEADERS_LENGTH) {
                continue;
            }

            $headers[$name] = $value;
            $length += $entry;
        }

        if ($headers === []) {
            return null;
        }

        return json_encode($headers, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE | JSON_THROW_ON_ERROR);
    }

    /**
     * Only reads a user the app already resolved: never triggers a query.
     *
     * @return array{id: string|null, name: string|null}
     */
    public static function resolvedUser(Application $app): array
    {
        if (! $app->resolved('auth')) {
            return ['id' => null, 'name' => null];
        }

        $guard = $app->make('auth')->guard();

        if (! $guard->hasUser()) {
            return ['id' => null, 'name' => null];
        }

        $user = $guard->user();
        $id = $user?->getAuthIdentifier();
        $name = null;

        if ($user !== null) {
            $rawName = method_exists($user, 'getAttribute') ? $user->getAttribute('name') : ($user->name ?? null);
            if (is_string($rawName) && $rawName !== '') {
                $name = $rawName;
            }
        }

        return [
            'id' => $id !== null ? (string) $id : null,
            'name' => $name,
        ];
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
