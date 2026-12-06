<?php

namespace Pepeloper\Owl\Recorders;

use Illuminate\Http\Client\Events\ConnectionFailed;
use Illuminate\Http\Client\Events\RequestSending;
use Illuminate\Http\Client\Events\ResponseReceived;
use Illuminate\Http\Client\Request;
use Pepeloper\Owl\Execution;
use Pepeloper\Owl\SpanKind;
use Pepeloper\Owl\Tracer;

final class OutgoingRequestRecorder
{
    public function __construct(
        private readonly Tracer $tracer,
        private readonly ?string $ignoreUrlPrefix = null,
    ) {}

    public function sending(RequestSending $event): void
    {
        $execution = $this->tracer->current();

        if ($execution === null) {
            return;
        }

        $this->tracer->guard(function () use ($execution, $event) {
            $url = $event->request->url();

            if ($this->ignoreUrlPrefix !== null && str_starts_with($url, $this->ignoreUrlPrefix)) {
                return;
            }

            $method = strtoupper($event->request->method());
            $host = (string) parse_url($url, PHP_URL_HOST);

            $span = $execution->child(trim("{$method} {$host}"), SpanKind::CLIENT, $this->tracer->now(), $this->tracer->maxSpans());

            if ($span === null) {
                return;
            }

            $span->setAttributes([
                'http.request.method' => $method,
                'url.full' => self::withoutQuery($url),
                'server.address' => $host !== '' ? $host : null,
            ]);

            $execution->pendingRequests[] = ['request' => $event->request, 'key' => self::key($event->request), 'span' => $span];
        });
    }

    public function received(ResponseReceived $event): void
    {
        $this->complete($event->request, function ($span) use ($event) {
            $status = $event->response->status();

            $span->setAttributes(['http.response.status_code' => $status]);

            if ($status >= 400) {
                $span->setError("HTTP {$status}");
            }
        });
    }

    public function failed(ConnectionFailed $event): void
    {
        $this->complete($event->request, function ($span) use ($event) {
            $span->setAttributes(['error.type' => $event->exception::class]);
            $span->setError($event->exception->getMessage());
        });
    }

    public static function withoutQuery(string $url): string
    {
        $parts = parse_url($url);

        if ($parts === false || ! isset($parts['host'])) {
            return strtok($url, '?#') ?: $url;
        }

        return ($parts['scheme'] ?? 'http').'://'.$parts['host']
            .(isset($parts['port']) ? ':'.$parts['port'] : '')
            .($parts['path'] ?? '');
    }

    private function complete(Request $request, callable $callback): void
    {
        $execution = $this->tracer->current();

        if ($execution === null || $execution->pendingRequests === []) {
            return;
        }

        $this->tracer->guard(function () use ($execution, $request, $callback) {
            $index = $this->find($execution, $request);

            if ($index === null) {
                return;
            }

            $span = $execution->pendingRequests[$index]['span'];
            unset($execution->pendingRequests[$index]);

            $span->end = $this->tracer->now();
            $callback($span);
        });
    }

    /**
     * Match by instance first; ConnectionFailed wraps a new Request, so fall
     * back to the oldest pending request with the same method and URL.
     */
    private function find(Execution $execution, Request $request): ?int
    {
        foreach ($execution->pendingRequests as $index => $pending) {
            if ($pending['request'] === $request) {
                return $index;
            }
        }

        $key = self::key($request);

        foreach ($execution->pendingRequests as $index => $pending) {
            if ($pending['key'] === $key) {
                return $index;
            }
        }

        return null;
    }

    private static function key(Request $request): string
    {
        return strtoupper($request->method()).' '.$request->url();
    }
}
