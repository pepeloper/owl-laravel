<?php

namespace Pepeloper\Owl\Recorders;

use Illuminate\Database\Events\QueryExecuted;
use Pepeloper\Owl\SpanKind;
use Pepeloper\Owl\Tracer;

final class QueryRecorder
{
    private const MAX_SQL_LENGTH = 10_000;

    private const SYSTEMS = [
        'pgsql' => 'postgresql',
        'sqlsrv' => 'microsoft.sql_server',
    ];

    private const IDENTIFIER = '((?:[`"\[]?\w+[`"\]]?\.)?[`"\[]?\w+[`"\]]?)';

    public function __construct(private readonly Tracer $tracer) {}

    public function __invoke(QueryExecuted $event): void
    {
        $execution = $this->tracer->current();

        if ($execution === null) {
            return;
        }

        $this->tracer->guard(function () use ($execution, $event) {
            $end = $this->tracer->now();
            [$operation, $table] = self::describe($event->sql);

            $span = $execution->child(
                $operation === null ? 'db.query' : trim("{$operation} {$table}"),
                SpanKind::CLIENT,
                $end - (int) round((float) $event->time * 1_000_000),
                $this->tracer->maxSpans(),
            );

            if ($span === null) {
                return;
            }

            $driver = $event->connection->getDriverName();

            $span->end = $end;
            $span->setAttributes([
                'db.system.name' => self::SYSTEMS[$driver] ?? $driver,
                'db.namespace' => (string) $event->connection->getDatabaseName(),
                'db.operation.name' => $operation,
                'db.collection.name' => $table,
                'db.query.text' => mb_strcut($event->sql, 0, self::MAX_SQL_LENGTH, 'UTF-8'),
                'owl.db.connection' => $event->connectionName,
            ]);
        });
    }

    /**
     * The SQL operation and, when it is easy to tell, the main table.
     *
     * @return array{0: string|null, 1: string|null}
     */
    public static function describe(string $sql): array
    {
        if (! preg_match('/^\s*([a-z]+)\b/i', $sql, $match)) {
            return [null, null];
        }

        $operation = strtoupper($match[1]);

        $pattern = match ($operation) {
            'SELECT', 'DELETE' => '/\bfrom\s+'.self::IDENTIFIER.'/i',
            'INSERT', 'REPLACE' => '/\binto\s+'.self::IDENTIFIER.'/i',
            'UPDATE' => '/^\s*update\s+'.self::IDENTIFIER.'/i',
            default => null,
        };

        $table = $pattern !== null && preg_match($pattern, $sql, $match)
            ? str_replace(['`', '"', '[', ']'], '', $match[1])
            : null;

        return [$operation, $table];
    }
}
