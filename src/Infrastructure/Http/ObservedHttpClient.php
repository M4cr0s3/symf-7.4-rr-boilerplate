<?php

declare(strict_types=1);

namespace App\Infrastructure\Http;

use App\Infrastructure\Logging\ChannelLoggerFactory;
use App\Infrastructure\Observability\SentryReporter;
use App\Infrastructure\Observability\Tracing;
use OpenTelemetry\API\Trace\SpanKind;
use Symfony\Contracts\HttpClient\HttpClientInterface;
use Symfony\Contracts\HttpClient\ResponseInterface;
use Symfony\Contracts\HttpClient\ResponseStreamInterface;

/**
 * Decorates Symfony HttpClient for external API calls. Bodies and headers are never logged;
 * query strings are removed from log fields and spans receive W3C trace headers.
 */
final readonly class ObservedHttpClient implements HttpClientInterface
{
    public function __construct(
        private HttpClientInterface $inner,
        private Tracing $tracing,
        private ChannelLoggerFactory $loggers,
        private SentryReporter $sentry,
    ) {
    }

    /**
     * @param array<string, mixed> $options
     */
    public function request(string $method, string $url, array $options = []): ResponseInterface
    {
        $parts = parse_url($url);
        $host = \is_array($parts) ? (string) ($parts['host'] ?? 'unknown') : 'unknown';
        $path = \is_array($parts) ? (string) ($parts['path'] ?? '/') : '/';
        $scheme = \is_array($parts) ? (string) ($parts['scheme'] ?? 'https') : 'https';
        $target = $scheme.'://'.$host.$path;

        $span = $this->tracing->startSpan('http.client.request', [
            'http.request.method' => $method,
            'server.address' => $host,
            'url.path' => $path,
        ], SpanKind::KIND_CLIENT);
        $startedAt = hrtime(true);
        $error = null;
        $status = null;

        try {
            $traceHeaders = $span->inject([]);
            if ([] !== $traceHeaders) {
                $options['headers'] = $this->withTraceHeaders($options['headers'] ?? [], $traceHeaders);
            }
            $response = $this->inner->request($method, $url, $options);
            $status = $response->getStatusCode();

            return $response;
        } catch (\Throwable $exception) {
            $error = $exception;
            throw $exception;
        } finally {
            $durationMs = round((hrtime(true) - $startedAt) / 1_000_000, 2);
            $context = [
                'method' => $method,
                'target' => $target,
                'status' => $status,
                'duration_ms' => $durationMs,
            ];
            try {
                $logger = $this->loggers->get('integrations');
                if (null !== $error) {
                    $context['exception'] = $error;
                    $logger->error('integrations.http_request_failed', $context);
                } else {
                    $logger->info('integrations.http_request', $context);
                }
            } catch (\Throwable) {
            }
            if (null !== $error) {
                $this->sentry->report($error, ['component' => 'http-client'], ['target' => $target, 'method' => $method]);
            }
            $span->end($error);
        }
    }

    public function stream(ResponseInterface|iterable $responses, ?float $timeout = null): ResponseStreamInterface
    {
        return $this->inner->stream($responses, $timeout);
    }

    /**
     * @param array<string, mixed> $options
     */
    public function withOptions(array $options): static
    {
        return new self($this->inner->withOptions($options), $this->tracing, $this->loggers, $this->sentry);
    }

    /**
     * @param array<mixed>          $headers
     * @param array<string, string> $traceHeaders
     *
     * @return array<mixed>
     */
    private function withTraceHeaders(array $headers, array $traceHeaders): array
    {
        foreach ($headers as $key => $value) {
            if (\is_int($key) && \is_string($value) && 1 === preg_match('/^(traceparent|tracestate)\s*:/i', $value)) {
                unset($headers[$key]);
            }
        }
        if (\array_key_exists('traceparent', array_change_key_case($headers, CASE_LOWER))) {
            foreach (array_keys($headers) as $key) {
                if (\is_string($key) && 'traceparent' === strtolower($key)) {
                    unset($headers[$key]);
                }
            }
        }
        foreach ($traceHeaders as $name => $value) {
            $headers[$name] = $value;
        }

        return $headers;
    }
}
