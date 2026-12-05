<?php

namespace Blackbox\Tracing;

use Illuminate\Contracts\Config\Repository;
use OpenTelemetry\API\Globals;
use OpenTelemetry\API\Trace\Span;
use OpenTelemetry\API\Trace\TracerInterface;

/**
 * Entry point to the OpenTelemetry API. Only needs open-telemetry/api: without an SDK
 * registered by the app the tracer is a no-op, so nothing here can fail the request.
 */
final class Tracing
{
    public function __construct(private Repository $config) {}

    public static function available(): bool
    {
        return class_exists(Globals::class);
    }

    public function enabled(): bool
    {
        return self::available() && (bool) $this->config->get('blackbox.tracing.enabled', false);
    }

    public function tracer(): TracerInterface
    {
        return Globals::tracerProvider()->getTracer('idbi/blackbox');
    }

    /** True when there is an active span that is actually being recorded. */
    public function hasRecordingSpan(): bool
    {
        $span = Span::getCurrent();

        return $span->getContext()->isValid() && $span->isRecording();
    }

    /** Request::is() style patterns from `blackbox.tracing.except`. */
    public function ignores(string $path): bool
    {
        foreach ($this->config->get('blackbox.tracing.except', []) as $pattern) {
            if (fnmatch($pattern, trim($path, '/'))) {
                return true;
            }
        }

        return false;
    }

    /** Workers (Horizon) never reach PHP shutdown between jobs, so push spans out explicitly. */
    public function flush(): void
    {
        $provider = Globals::tracerProvider();

        if (method_exists($provider, 'forceFlush')) {
            $provider->forceFlush();
        }
    }
}
