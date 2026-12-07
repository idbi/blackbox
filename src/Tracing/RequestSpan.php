<?php

namespace Blackbox\Tracing;

use Blackbox\RequestTrace;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use OpenTelemetry\API\Globals;
use OpenTelemetry\API\Trace\SpanInterface;
use OpenTelemetry\API\Trace\SpanKind;
use OpenTelemetry\API\Trace\StatusCode;
use OpenTelemetry\Context\ScopeInterface;
use Symfony\Component\HttpFoundation\Response;
use Throwable;

/**
 * Root SERVER span of a request. Continues an incoming W3C `traceparent`.
 * Records no route parameters, query string or body: they carry PII.
 */
final class RequestSpan
{
    private ?SpanInterface $span = null;

    private ?ScopeInterface $scope = null;

    public function __construct(private Tracing $tracing) {}

    public function start(Request $request, RequestTrace $trace): void
    {
        if (! $this->tracing->active() || $this->tracing->ignores($request->path())) {
            return;
        }

        $carrier = array_filter([
            'traceparent' => $request->headers->get('traceparent'),
            'tracestate' => $request->headers->get('tracestate'),
        ]);

        $this->span = $this->tracing->tracer()
            ->spanBuilder($request->method())
            ->setParent(Globals::propagator()->extract($carrier))
            ->setSpanKind(SpanKind::KIND_SERVER)
            ->setAttribute('http.request.method', $request->method())
            ->setAttribute('url.path', '/'.ltrim($request->path(), '/'))
            ->setAttribute('url.scheme', $request->getScheme())
            ->setAttribute('server.address', $request->getHost())
            ->setAttribute('client.address', $request->ip())
            ->setAttribute('user_agent.original', $request->userAgent())
            ->setAttribute('blackbox.request_id', $trace->requestId)
            ->startSpan();

        $this->scope = $this->span->activate();

        $context = $this->span->getContext();
        $trace->traceId = $context->getTraceId();
        Log::withContext([
            'otel_trace_id' => $context->getTraceId(),
            'otel_span_id' => $context->getSpanId(),
        ]);
    }

    public function finish(Request $request, mixed $response, ?Throwable $error = null): void
    {
        if ($this->span === null) {
            return;
        }

        $span = $this->span;
        $scope = $this->scope;
        $this->span = $this->scope = null;

        // The route is only known once the router has run.
        if ($route = $request->route()) {
            $template = '/'.ltrim($route->uri(), '/');
            $span->updateName($request->method().' '.$template);
            $span->setAttribute('http.route', $template);
        }

        // The router turns exceptions into responses; they surface as `$response->exception`.
        $error ??= isset($response->exception) && $response->exception instanceof Throwable ? $response->exception : null;
        if ($error) {
            $span->recordException($error);
        }

        $status = $response instanceof Response ? $response->getStatusCode() : ($error ? 500 : null);
        if ($status !== null) {
            $span->setAttribute('http.response.status_code', $status);
        }

        if (($status ?? 500) >= 500) {
            $span->setStatus(StatusCode::STATUS_ERROR, $error?->getMessage());
        }

        if ($response instanceof Response) {
            $response->headers->set('X-Trace-Id', $span->getContext()->getTraceId());
        }

        $scope?->detach();
        $span->end();
    }
}
