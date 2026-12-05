<?php

namespace Blackbox\Tracing;

use Illuminate\Contracts\Events\Dispatcher;
use Illuminate\Database\Events\QueryExecuted;
use OpenTelemetry\API\Trace\SpanKind;

/**
 * One CLIENT span per query, only inside an existing recording trace so scheduler and
 * worker queries do not become orphan root traces. Parameterised SQL only, never bindings.
 */
final class DatabaseSpans
{
    private const MAX_STATEMENT = 2000;

    public function __construct(private Tracing $tracing) {}

    public function register(Dispatcher $events): void
    {
        $events->listen(QueryExecuted::class, function (QueryExecuted $query) {
            if (! $this->tracing->hasRecordingSpan()) {
                return;
            }

            $operation = strtoupper(strtok(ltrim($query->sql), " \t\n(") ?: 'QUERY');
            $database = (string) $query->connection->getDatabaseName();
            $endNs = (int) (microtime(true) * 1e9);

            $this->tracing->tracer()
                ->spanBuilder(trim($operation.' '.$database))
                ->setSpanKind(SpanKind::KIND_CLIENT)
                ->setStartTimestamp($endNs - (int) ($query->time * 1e6))
                ->setAttribute('db.system.name', $query->connection->getDriverName())
                ->setAttribute('db.namespace', $database)
                ->setAttribute('db.operation.name', $operation)
                ->setAttribute('db.query.text', mb_substr($query->sql, 0, self::MAX_STATEMENT))
                ->startSpan()
                ->end($endNs);
        });
    }
}
