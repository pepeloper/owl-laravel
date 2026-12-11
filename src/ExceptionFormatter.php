<?php

namespace Pepeloper\Owl;

use Illuminate\Database\QueryException;
use Throwable;

/**
 * Turns a throwable into OpenTelemetry exception attributes plus the
 * structured frames Owl uses to fingerprint issues.
 */
final class ExceptionFormatter
{
    public const MAX_FRAMES = 50;

    private const MAX_STACKTRACE_FRAMES = 200;

    private const MAX_PREVIOUS = 3;

    private const MAX_MESSAGE_LENGTH = 4096;

    private const MAX_SNIPPET_FRAMES = 10;

    private const SNIPPET_RADIUS = 4;

    private const MAX_LINE_LENGTH = 200;

    private string $basePath;

    public function __construct(string $basePath)
    {
        $this->basePath = rtrim($basePath, '/\\').DIRECTORY_SEPARATOR;
    }

    /**
     * @return array<string, string|int|bool>
     */
    public function attributes(Throwable $e, bool $handled = true): array
    {
        $frames = array_slice($this->frames($e), 0, self::MAX_FRAMES);

        return [
            'exception.type' => $e::class,
            'exception.message' => $this->message($e),
            'exception.stacktrace' => $this->stacktrace($e),
            'code.file.path' => $this->relative($e->getFile()),
            'code.line.number' => $e->getLine(),
            'owl.exception.handled' => $handled,
            'owl.exception.frames' => json_encode(
                $this->withSnippets($frames),
                JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE,
            ),
        ];
    }

    /**
     * Frames ordered from the throw site outwards. Each frame pairs the code
     * location with the function that was executing there.
     *
     * @return list<array{file: string|null, line: int|null, class: string|null, function: string|null, in_app: bool}>
     */
    public function frames(Throwable $e): array
    {
        $trace = $e->getTrace();
        $frames = [];

        $file = $e->getFile();
        $line = $e->getLine();

        foreach ($trace as $index => $call) {
            $frames[] = $this->frame($file, $line, $call['class'] ?? null, $call['function'] ?? null);

            $file = $call['file'] ?? null;
            $line = $call['line'] ?? null;

            if ($index >= self::MAX_STACKTRACE_FRAMES) {
                return $frames;
            }
        }

        $frames[] = $this->frame($file, $line, null, '{main}');

        return $frames;
    }

    public function message(Throwable $e): string
    {
        $message = $e->getMessage();

        // A wrapper can repeat the interpolated query and the driver can echo rejected values.
        for ($cause = $e; $cause !== null; $cause = $cause->getPrevious()) {
            if ($cause instanceof QueryException) {
                $message = sprintf('Database error (Connection: %s, SQL: %s)', $cause->getConnectionName(), $cause->getSql());

                break;
            }
        }

        return mb_strcut($message, 0, self::MAX_MESSAGE_LENGTH, 'UTF-8');
    }

    public function stacktrace(Throwable $e): string
    {
        $lines = [];
        $depth = 0;
        $driverCause = false;

        do {
            if ($depth > 0) {
                $lines[] = $driverCause
                    ? sprintf('Caused by: %s', $e::class)
                    : sprintf('Caused by: %s: %s', $e::class, $this->message($e));
            }

            foreach ($this->frames($e) as $index => $frame) {
                $location = $frame['file'] === null ? '[internal]' : "{$frame['file']}({$frame['line']})";
                $function = $frame['class'] === null ? $frame['function'] : "{$frame['class']}->{$frame['function']}";

                $lines[] = "#{$index} {$location}: {$function}";
            }

            $driverCause = $driverCause || $e instanceof QueryException;
            $e = $e->getPrevious();
        } while ($e !== null && ++$depth <= self::MAX_PREVIOUS);

        return implode("\n", $lines);
    }

    public function relative(?string $file): ?string
    {
        if ($file === null || $file === '') {
            return null;
        }

        return str_starts_with($file, $this->basePath) ? substr($file, strlen($this->basePath)) : $file;
    }

    /**
     * @return array{file: string|null, line: int|null, class: string|null, function: string|null, in_app: bool}
     */
    private function frame(?string $file, ?int $line, ?string $class, ?string $function): array
    {
        $relative = $this->relative($file);

        return [
            'file' => $relative,
            'line' => $line,
            'class' => $class,
            'function' => $function,
            'in_app' => $relative !== null && ! $this->isVendor($relative),
        ];
    }

    private function isVendor(string $path): bool
    {
        $path = str_replace('\\', '/', $path);

        return str_starts_with($path, 'vendor/') || str_contains($path, '/vendor/');
    }

    /**
     * Attach small source snippets to the first in-app frames (or the throw frame
     * when none are in-app).
     *
     * @param  list<array{file: string|null, line: int|null, class: string|null, function: string|null, in_app: bool}>  $frames
     * @return list<array<string, mixed>>
     */
    private function withSnippets(array $frames): array
    {
        $files = [];
        $attached = 0;
        $hasInApp = false;

        foreach ($frames as $frame) {
            if ($frame['in_app']) {
                $hasInApp = true;
                break;
            }
        }

        foreach ($frames as $index => $frame) {
            $shouldAttach = $attached < self::MAX_SNIPPET_FRAMES
                && ($frame['in_app'] || (! $hasInApp && $index === 0));

            if (! $shouldAttach || $frame['file'] === null || $frame['line'] === null || $frame['line'] < 1) {
                continue;
            }

            $snippet = $this->snippet($frame['file'], $frame['line'], $files);

            if ($snippet !== null) {
                $frames[$index]['snippet'] = $snippet;
                $attached++;
            }
        }

        return $frames;
    }

    /**
     * @param  array<string, list<string>|false>  $cache
     * @return array{start_line: int, lines: list<string>}|null
     */
    private function snippet(string $file, int $line, array &$cache): ?array
    {
        $path = str_starts_with($file, '/') || str_starts_with($file, '\\') || preg_match('/^[A-Za-z]:[\\\\\/]/', $file) === 1
            ? $file
            : $this->basePath.$file;

        if (! array_key_exists($path, $cache)) {
            $cache[$path] = is_file($path) && is_readable($path)
                ? (file($path, FILE_IGNORE_NEW_LINES) ?: false)
                : false;
        }

        $all = $cache[$path];

        if ($all === false || $line > count($all)) {
            return null;
        }

        $start = max(1, $line - self::SNIPPET_RADIUS);
        $end = min(count($all), $line + self::SNIPPET_RADIUS);
        $lines = [];

        for ($current = $start; $current <= $end; $current++) {
            $lines[] = mb_strcut($all[$current - 1], 0, self::MAX_LINE_LENGTH, 'UTF-8');
        }

        return [
            'start_line' => $start,
            'lines' => $lines,
        ];
    }
}
