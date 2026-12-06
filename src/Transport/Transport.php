<?php

namespace Pepeloper\Owl\Transport;

interface Transport
{
    /**
     * Ship an OTLP/HTTP JSON payload. Must never throw.
     */
    public function send(string $json): void;
}
