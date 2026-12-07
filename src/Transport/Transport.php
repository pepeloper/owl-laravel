<?php

namespace Pepeloper\Owl\Transport;

interface Transport
{
    public const TRACES = 'traces';

    public const LOGS = 'logs';

    /**
     * Ship an OTLP/HTTP JSON payload for a signal ("traces" or "logs"). Must
     * never throw.
     */
    public function send(string $json, string $signal = self::TRACES): void;
}
