<?php

namespace Pepeloper\Owl;

/**
 * Wall-clock nanoseconds with monotonic precision: a wall-clock anchor plus
 * the hrtime() offset since that anchor.
 */
final class Clock
{
    private int $wallAnchor;

    private int $hrAnchor;

    public function __construct()
    {
        $this->resync();
    }

    /**
     * Re-anchor to the wall clock (called at the start of every execution so
     * long-lived workers don't drift).
     */
    public function resync(): void
    {
        [$fraction, $seconds] = explode(' ', microtime());

        $this->hrAnchor = hrtime(true);
        $this->wallAnchor = (int) $seconds * 1_000_000_000 + (int) round((float) $fraction * 1_000_000_000);
    }

    public function now(): int
    {
        return $this->wallAnchor + (hrtime(true) - $this->hrAnchor);
    }

    public static function fromSeconds(float $seconds): int
    {
        return (int) round($seconds * 1_000_000_000);
    }
}
