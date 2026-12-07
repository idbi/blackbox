<?php

namespace Blackbox\Tracing;

use Illuminate\Contracts\Events\Dispatcher;
use Illuminate\Queue\Events\JobExceptionOccurred;
use Illuminate\Queue\Events\JobFailed;
use Illuminate\Queue\Events\JobProcessed;
use Illuminate\Queue\Events\JobProcessing;
use Illuminate\Queue\Queue;
use OpenTelemetry\API\Globals;
use OpenTelemetry\API\Trace\SpanInterface;
use OpenTelemetry\API\Trace\SpanKind;
use OpenTelemetry\API\Trace\StatusCode;
use OpenTelemetry\Context\Context;
use OpenTelemetry\Context\ScopeInterface;
use Throwable;

/**
 * CONSUMER span per job run, linked to the dispatching trace through a `traceparent`
 * in the job payload. Flushes after each job on a real queue: workers never reach PHP shutdown.
 */
final class QueueSpans
{
    /** @var array<int, array{0: SpanInterface, 1: ScopeInterface, 2: bool}> span, scope, flush when done; keyed by spl_object_id(job) */
    private array $running = [];

    public function __construct(private Tracing $tracing) {}

    public function register(Dispatcher $events): void
    {
        Queue::createPayloadUsing(function () {
            if (! $this->tracing->hasRecordingSpan()) {
                return [];
            }

            $carrier = [];
            Globals::propagator()->inject($carrier);

            return array_intersect_key($carrier, ['traceparent' => 1, 'tracestate' => 1]);
        });

        $events->listen(JobProcessing::class, fn (JobProcessing $e) => $this->start($e));
        $events->listen(JobProcessed::class, fn (JobProcessed $e) => $this->end($e->job));
        $events->listen(JobExceptionOccurred::class, fn (JobExceptionOccurred $e) => $this->end($e->job, $e->exception));
        $events->listen(JobFailed::class, fn (JobFailed $e) => $this->end($e->job, $e->exception));
    }

    private function start(JobProcessing $event): void
    {
        if (! $this->tracing->active()) {
            return;
        }

        $payload = $event->job->payload();
        $carrier = array_filter([
            'traceparent' => $payload['traceparent'] ?? null,
            'tracestate' => $payload['tracestate'] ?? null,
        ]);

        // No traceparent (sync queue, scheduler): continue whatever is active.
        $parent = $carrier ? Globals::propagator()->extract($carrier) : Context::getCurrent();

        $span = $this->tracing->tracer()
            ->spanBuilder($event->job->resolveName().' process')
            ->setParent($parent)
            ->setSpanKind(SpanKind::KIND_CONSUMER)
            ->setAttribute('messaging.system', $event->connectionName)
            ->setAttribute('messaging.destination.name', $event->job->getQueue())
            ->setAttribute('messaging.operation.type', 'process')
            ->setAttribute('messaging.message.id', (string) $event->job->getJobId())
            ->setAttribute('blackbox.job.attempts', $event->job->attempts())
            ->startSpan();

        // Sync jobs run inside a request, which flushes at its own end; only real workers flush here.
        $this->running[spl_object_id($event->job)] = [$span, $span->activate(), $event->connectionName !== 'sync'];
    }

    private function end(object $job, ?Throwable $error = null): void
    {
        $key = spl_object_id($job);

        // JobExceptionOccurred and JobFailed can both fire for one run; the first ends the span.
        if (! isset($this->running[$key])) {
            return;
        }

        [$span, $scope, $flush] = $this->running[$key];
        unset($this->running[$key]);

        if ($error) {
            $span->recordException($error);
            $span->setStatus(StatusCode::STATUS_ERROR, $error->getMessage());
        }

        $scope->detach();
        $span->end();

        if ($flush) {
            $this->tracing->flush();
        }
    }
}
