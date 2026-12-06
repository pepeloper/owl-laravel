<?php

namespace Pepeloper\Owl\Transport;

use Illuminate\Http\Client\Factory;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Posts payloads to the collector with a private HTTP client factory: it has
 * no event dispatcher (so Owl never traces its own calls) and is never
 * affected by Http::fake() or preventStrayRequests() in the host app.
 */
final class HttpTransport implements Transport
{
    /** Seconds to stop sending after a failure, so a down collector doesn't slow every execution. */
    private const BACKOFF_SECONDS = 30;

    private float $pausedUntil = 0;

    private bool $warned = false;

    public function __construct(
        private readonly string $url,
        private readonly string $token,
        private readonly float $timeout = 2,
        private readonly float $connectTimeout = 1,
        private readonly Factory $http = new Factory,
    ) {}

    public function send(string $json): void
    {
        if (microtime(true) < $this->pausedUntil) {
            return;
        }

        try {
            $response = $this->http
                ->withToken($this->token)
                ->connectTimeout($this->connectTimeout)
                ->timeout($this->timeout)
                ->withBody($json, 'application/json')
                ->post($this->url);

            if ($response->successful()) {
                return;
            }

            $this->failed("HTTP {$response->status()}");
        } catch (Throwable $e) {
            $this->failed($e->getMessage());
        }
    }

    private function failed(string $reason): void
    {
        $this->pausedUntil = microtime(true) + self::BACKOFF_SECONDS;

        if ($this->warned) {
            return;
        }

        $this->warned = true;

        try {
            Log::debug("[owl] Could not ship trace to {$this->url}: {$reason}");
        } catch (Throwable) {
            //
        }
    }
}
