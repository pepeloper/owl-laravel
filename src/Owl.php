<?php

namespace Pepeloper\Owl;

final class Owl
{
    public const NAME = 'owl-laravel';

    public const VERSION = '0.1.0';

    /**
     * Commands that never start a trace: long-running processes and REPLs.
     *
     * @var list<string>
     */
    public const IGNORED_COMMANDS = [
        'queue:work',
        'queue:listen',
        'horizon',
        'horizon:*',
        'schedule:work',
        'schedule:run',
        'schedule:finish',
        'octane:*',
        'reverb:*',
        'inertia:start-ssr',
        'pail',
        'tinker',
    ];
}
