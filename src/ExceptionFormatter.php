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

    private string $basePath;

    public function __construct(string $basePath)
    {
        $this->basePath = rtrim($basePath, '/\\').DIRECTORY_SEPARATOR;
    }

    /**
     * @return array<string, string|int>
     */
    public function attributes(Throwable $e): array
    {
        $frames = $this->frames($e);

        return [
            'exception.type' => $e::class,
            'exception.message' => $this->message($e),
            'exception.stacktrace' => $this->stacktrace($e),
            'code.file.path' => $this->relative($e->getFile()),
            'code.line.number' => $e->getLine(),
            'owl.exception.frames' => json_encode(
                array_slice($frames, 0, self::MAX_FRAMES),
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

        // QueryException messages interpolate the bindings: rebuild it with placeholders.
        if ($e instanceof QueryException) {
            $message = sprintf(
                '%s (Connection: %s, SQL: %s)',
                $e->getPrevious()?->getMessage() ?? 'Database error',
                $e->getConnectionName(),
                $e->getSql(),
            );
        }

        return mb_strcut($message, 0, self::MAX_MESSAGE_LENGTH, 'UTF-8');
    }

    public function stacktrace(Throwable $e): string
    {
        $lines = [];
        $depth = 0;

        do {
            if ($depth > 0) {
                $lines[] = sprintf('Caused by: %s: %s', $e::class, $this->message($e));
            }

            foreach ($this->frames($e) as $index => $frame) {
                $location = $frame['file'] === null ? '[internal]' : "{$frame['file']}({$frame['line']})";
                $function = $frame['class'] === null ? $frame['function'] : "{$frame['class']}->{$frame['function']}";

                $lines[] = "#{$index} {$location}: {$function}";
            }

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
}
