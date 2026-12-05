<?php

// Shared by the tracing benchmarks: boots a Testbench app with Blackbox and, for sdk-* modes,
// a real OpenTelemetry SDK that exports over OTLP/HTTP (OTLP_ENDPOINT).
// Modes: off | noop | sdk-batch | sdk-flush

use Blackbox\BlackboxServiceProvider;
use OpenTelemetry\API\Trace\Propagation\TraceContextPropagator;
use OpenTelemetry\Contrib\Otlp\OtlpHttpTransportFactory;
use OpenTelemetry\Contrib\Otlp\SpanExporter;
use OpenTelemetry\SDK\Common\Attribute\Attributes;
use OpenTelemetry\SDK\Common\Time\ClockFactory;
use OpenTelemetry\SDK\Resource\ResourceInfo;
use OpenTelemetry\SDK\Resource\ResourceInfoFactory;
use OpenTelemetry\SDK\Sdk;
use OpenTelemetry\SDK\Trace\Sampler\AlwaysOnSampler;
use OpenTelemetry\SDK\Trace\Sampler\ParentBased;
use OpenTelemetry\SDK\Trace\SpanProcessor\BatchSpanProcessor;
use OpenTelemetry\SDK\Trace\TracerProvider;
use Orchestra\Testbench\Foundation\Application;

const BENCH_MODES = ['off', 'noop', 'sdk-batch', 'sdk-flush'];

/** @return array{0: Illuminate\Foundation\Application, 1: ?TracerProvider, 2: string} app, SDK provider (sdk-* only), audit file */
function bench_boot(string $mode, string $service = 'blackbox-bench'): array
{
    $path = sys_get_temp_dir().'/blackbox-bench-'.getmypid().'.jsonl';
    $provider = null;

    $app = Application::create(options: ['extra' => ['dont-discover' => ['*']]]);
    $app['config']->set('database.default', 'bench');
    $app['config']->set('database.connections.bench', ['driver' => 'sqlite', 'database' => ':memory:']);
    // Before register(): the provider reads tracing.* in boot().
    $app['config']->set('blackbox.tracing', ['enabled' => $mode !== 'off', 'except' => [], 'database' => true, 'queue' => true]);

    if (str_starts_with($mode, 'sdk')) {
        $transport = (new OtlpHttpTransportFactory)->create(getenv('OTLP_ENDPOINT') ?: 'http://localhost:4318/v1/traces', 'application/json', [], null, 1.0, 100, 0);
        $provider = TracerProvider::builder()
            ->addSpanProcessor(new BatchSpanProcessor(new SpanExporter($transport), ClockFactory::getDefault()))
            ->setResource(ResourceInfoFactory::emptyResource()->merge(ResourceInfo::create(Attributes::create(['service.name' => $service]))))
            ->setSampler(new ParentBased(new AlwaysOnSampler))
            ->build();
        Sdk::builder()->setTracerProvider($provider)->setPropagator(TraceContextPropagator::getInstance())->setAutoShutdown(false)->buildAndRegisterGlobal();
    }

    $app->register(BlackboxServiceProvider::class);
    $app['config']->set('blackbox.sink.path', $path);

    return [$app, $provider, $path];
}
