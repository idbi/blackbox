<?php

namespace Blackbox\Tests\Feature;

use Blackbox\Http\Middleware\TraceRequest;
use Blackbox\Tests\TestCase;
use Blackbox\Tracing\Tracing;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Support\Facades\DB;
use OpenTelemetry\API\Globals;
use OpenTelemetry\API\Trace\Propagation\TraceContextPropagator;
use OpenTelemetry\Context\ScopeInterface;
use OpenTelemetry\SDK\Common\Future\CancellationInterface;
use OpenTelemetry\SDK\Sdk;
use OpenTelemetry\SDK\Trace\SpanExporter\InMemoryExporter;
use OpenTelemetry\SDK\Trace\SpanProcessor\NoopSpanProcessor;
use OpenTelemetry\SDK\Trace\SpanProcessor\SimpleSpanProcessor;
use OpenTelemetry\SDK\Trace\TracerProvider;

class TracingTest extends TestCase
{
    private InMemoryExporter $exporter;

    private ScopeInterface $scope;

    private \ArrayObject $flushes;

    protected function setUp(): void
    {
        $this->exporter = new InMemoryExporter;
        $this->flushes = new \ArrayObject;
        $this->scope = Sdk::builder()
            ->setTracerProvider(new TracerProvider([new SimpleSpanProcessor($this->exporter), new CountingFlushProcessor($this->flushes)]))
            ->setPropagator(TraceContextPropagator::getInstance())
            ->setAutoShutdown(false)
            ->buildAndRegisterGlobal();

        parent::setUp();
    }

    protected function tearDown(): void
    {
        $this->scope->detach();
        parent::tearDown();
    }

    protected function defineEnvironment($app): void
    {
        parent::defineEnvironment($app);
        $app['config']->set('blackbox.tracing.enabled', true);
        $app['config']->set('database.default', 'testing');
        $app['config']->set('database.connections.testing', ['driver' => 'sqlite', 'database' => ':memory:']);
    }

    protected function defineRoutes($router): void
    {
        parent::defineRoutes($router);
        $router->middleware(TraceRequest::class)->group(function ($router) {
            $router->get('/orders/{order}', function () {
                DB::select('select * from sqlite_master where name = ?', ['secret@example.com']);

                return 'ok';
            });
            $router->get('/boom', fn () => throw new \RuntimeException('boom'));
        });
    }

    public function test_audit_record_carries_the_trace_id_of_the_request_span(): void
    {
        $response = $this->get('/orders/123');

        $records = $this->records();
        $this->assertCount(1, $records);
        $this->assertSame($response->headers->get('X-Trace-Id'), $records[0]['trace_id']);
        $this->assertSame($response->headers->get('X-Request-Id'), $records[0]['request_id']);
    }

    public function test_request_span_uses_the_route_template_and_hides_params(): void
    {
        $response = $this->get('/orders/123?token=secret');

        $http = collect($this->exporter->getSpans())->first(fn ($s) => $s->getKind() === 2);
        $this->assertSame('GET /orders/{order}', $http->getName());

        $attributes = $http->getAttributes()->toArray();
        $this->assertSame('/orders/{order}', $attributes['http.route']);
        $this->assertSame(200, $attributes['http.response.status_code']);
        $this->assertNotNull($attributes['blackbox.request_id']);
        $this->assertStringNotContainsString('secret', json_encode($attributes));
        $response->assertHeader('X-Trace-Id', $http->getTraceId());
    }

    public function test_it_continues_an_incoming_traceparent(): void
    {
        $this->get('/orders/1', ['traceparent' => '00-0af7651916cd43dd8448eb211c80319c-b7ad6b7169203331-01']);

        $http = collect($this->exporter->getSpans())->first(fn ($s) => $s->getKind() === 2);
        $this->assertSame('0af7651916cd43dd8448eb211c80319c', $http->getTraceId());
        $this->assertSame('b7ad6b7169203331', $http->getParentSpanId());
    }

    public function test_queries_become_child_spans_without_bindings(): void
    {
        $this->get('/orders/1');

        $spans = collect($this->exporter->getSpans());
        $http = $spans->first(fn ($s) => $s->getKind() === 2);
        $db = $spans->first(fn ($s) => $s->getKind() === 1);

        $this->assertSame($http->getSpanId(), $db->getParentSpanId());
        $this->assertSame('SELECT', $db->getAttributes()->get('db.operation.name'));
        $this->assertStringNotContainsString('secret@example.com', json_encode($db->getAttributes()->toArray()));
    }

    public function test_queries_outside_a_trace_create_no_spans(): void
    {
        DB::select('select 1');

        $this->assertCount(0, $this->exporter->getSpans());
    }

    public function test_exceptions_mark_the_span_as_error(): void
    {
        $this->get('/boom')->assertStatus(500);

        $http = collect($this->exporter->getSpans())->first(fn ($s) => $s->getKind() === 2);
        $this->assertSame('Error', $http->getStatus()->getCode());
        $this->assertSame('exception', $http->getEvents()[0]->getName());
    }

    public function test_it_is_inactive_without_an_sdk(): void
    {
        $this->scope->detach();
        Globals::reset();

        $tracing = new Tracing($this->app['config']);
        $this->assertTrue($tracing->enabled());
        $this->assertFalse($tracing->active());
        $this->assertFalse($tracing->hasRecordingSpan());

        $response = $this->get('/orders/1');
        $response->assertOk()->assertHeaderMissing('X-Trace-Id');
        $this->assertCount(0, $this->exporter->getSpans());

        $this->scope = Sdk::builder()->setAutoShutdown(false)->buildAndRegisterGlobal();
    }

    public function test_ignored_paths_are_not_traced(): void
    {
        $this->get('/readyz');

        $this->assertCount(0, $this->exporter->getSpans());
    }

    public function test_sync_jobs_do_not_flush_inside_the_request(): void
    {
        $this->app['config']->set('queue.default', 'sync');
        $this->app['router']->middleware(TraceRequest::class)
            ->get('/dispatch-flush', function () {
                TracedJob::dispatch();

                return 'ok';
            });

        $this->get('/dispatch-flush');

        $this->assertCount(0, $this->flushes);
    }

    public function test_job_span_joins_the_dispatching_trace(): void
    {
        $this->app['config']->set('queue.default', 'sync');
        $this->app['router']->middleware(TraceRequest::class)
            ->get('/dispatch', function () {
                TracedJob::dispatch();

                return 'ok';
            });

        $this->get('/dispatch');

        $spans = collect($this->exporter->getSpans());
        $http = $spans->first(fn ($s) => $s->getKind() === 2);
        $job = $spans->first(fn ($s) => $s->getKind() === 4);

        $this->assertSame($http->getTraceId(), $job->getTraceId());
        $this->assertStringContainsString('TracedJob process', $job->getName());
    }
}

class TracedJob implements ShouldQueue
{
    use Dispatchable, Queueable;

    public function handle(): void {}
}

class CountingFlushProcessor extends NoopSpanProcessor
{
    public function __construct(private \ArrayObject $flushes) {}

    public function forceFlush(?CancellationInterface $cancellation = null): bool
    {
        $this->flushes[] = 1;

        return true;
    }
}
