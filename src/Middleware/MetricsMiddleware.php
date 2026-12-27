<?php

declare(strict_types=1);

namespace Waffle\Commons\Telemetry\Middleware;

use Psr\Http\Message\ResponseFactoryInterface;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Message\StreamFactoryInterface;
use Psr\Http\Server\MiddlewareInterface;
use Psr\Http\Server\RequestHandlerInterface;
use Psr\Log\LoggerInterface;
use Waffle\Commons\Contracts\Http\ClientIpResolverInterface;
use Waffle\Commons\Contracts\Telemetry\Metrics\MetricsRegistryInterface;
use Waffle\Commons\Telemetry\Exception\InvalidMetricsTokenException;
use Waffle\Commons\Telemetry\Exporter\PrometheusExporter;
use Waffle\Commons\Utils\Security\KeyMaterial;

use function hash_equals;
use function in_array;
use function is_string;

/**
 * Serves the Prometheus scrape endpoint at `/waffle-metrics`. **Fail-closed:** a
 * request is answered ONLY when it presents the configured bearer token or comes
 * from an allow-listed client IP. Any other request goes on to the application, which
 * answers it as it answers any path it does not know: the router's 404, a catch-all
 * route's page, a 401 for a token its authentication refuses. So nothing tells the
 * endpoint apart from an unknown path (mirrors AXE 0 LEAK-03). Every other path passes
 * straight through. Stateless.
 *
 * The IP allow-list trusts the TCP peer (`REMOTE_ADDR`) alone. Behind a reverse proxy
 * or a sidecar on the same host, that peer is the proxy for every client, so a request
 * that carries a proxy-forwarding header is never authorised by its IP; it needs the
 * bearer token. A proxy that adds no such header still makes every client the proxy:
 * there, configure the token and leave the allow-list empty.
 *
 * A bearer token that is presented and refused is logged and counted; a request without one is not.
 */
final readonly class MetricsMiddleware implements MiddlewareInterface
{
    public const string PATH = '/waffle-metrics';

    /** The fewest bytes of key material a bearer token must carry, under the rule every other secret follows. */
    public const int MIN_TOKEN_BYTES = 32;

    /** Bearer tokens presented and refused. */
    public const string DENIALS_METRIC = 'waffle_metrics_auth_denials_total';

    private const string REFUSAL_MESSAGE = '[metrics] Bearer token refused on {path}.';

    /** Headers a proxy adds to a request it forwards: their presence means the peer is not the client. */
    private const array FORWARDING_HEADERS = [
        'Forwarded',
        'X-Forwarded-For',
        'X-Real-IP',
        'X-Forwarded-Host',
        'X-Forwarded-Proto',
    ];

    /**
     * @param ?string $bearerToken The token permitted to scrape; `null` (the default) disables token access,
     *        leaving only the IP allow-list. It must pass {@see KeyMaterial::isStrong()} with `MIN_TOKEN_BYTES`:
     *        `openssl rand -hex 32` does, 32 hex characters (16 bytes) do not.
     * @param list<string> $allowedIps Exact `REMOTE_ADDR` values permitted to scrape.
     * @param LoggerInterface|null $logger The SECURITY channel: told of each refused bearer token.
     * @param ClientIpResolverInterface|null $clientIp Names the client in that log behind trusted proxies; without
     *        it, `ip` is the TCP peer. The access rule never uses it.
     * @param MetricsRegistryInterface|null $metrics Counts them, as {@see self::DENIALS_METRIC}.
     *
     * @throws InvalidMetricsTokenException A token the key-material rule refuses, the empty token included.
     */
    public function __construct(
        private PrometheusExporter $exporter,
        private ResponseFactoryInterface $responseFactory,
        private StreamFactoryInterface $streamFactory,
        #[\SensitiveParameter]
        private ?string $bearerToken = null,
        private array $allowedIps = [],
        private ?LoggerInterface $logger = null,
        private ?ClientIpResolverInterface $clientIp = null,
        private ?MetricsRegistryInterface $metrics = null,
    ) {
        if ($bearerToken !== null && !KeyMaterial::isStrong($bearerToken, self::MIN_TOKEN_BYTES)) {
            throw InvalidMetricsTokenException::weak(self::MIN_TOKEN_BYTES);
        }
    }

    /** @throws \InvalidArgumentException From the PSR-17 factories on an invalid status code or stream. */
    #[\Override]
    public function process(ServerRequestInterface $request, RequestHandlerInterface $handler): ResponseInterface
    {
        if ($request->getUri()->getPath() !== self::PATH || !$this->authorised($request)) {
            return $handler->handle($request);
        }

        return $this->responseFactory
            ->createResponse(200)
            ->withHeader('Content-Type', PrometheusExporter::CONTENT_TYPE)
            ->withBody($this->streamFactory->createStream($this->exporter->render()));
    }

    private function authorised(ServerRequestInterface $request): bool
    {
        $presented = $this->bearerToken === null ? '' : $request->getHeaderLine('Authorization');
        if ($presented !== '' && hash_equals('Bearer ' . ($this->bearerToken ?? ''), $presented)) {
            return true;
        }

        if ($this->ipAllowed($request)) {
            return true;
        }

        if ($presented !== '') {
            $this->recordRefusedToken($request);
        }

        return false;
    }

    /** A token that does not match may be a guess: logged with its origin and counted, the header never repeated. */
    private function recordRefusedToken(ServerRequestInterface $request): void
    {
        $this->metrics?->increment(self::DENIALS_METRIC);
        $this->logger?->warning(self::REFUSAL_MESSAGE, [
            'path' => self::PATH,
            // The client, behind the trusted proxies when a resolver is given, and the TCP peer it came through.
            'ip' => $this->clientIp?->resolve($request) ?? $request->getServerParams()['REMOTE_ADDR'] ?? 'unknown',
            'peer' => $request->getServerParams()['REMOTE_ADDR'] ?? 'unknown',
        ]);
    }

    private function ipAllowed(ServerRequestInterface $request): bool
    {
        if ($this->allowedIps === [] || $this->forwarded($request)) {
            return false;
        }

        // Narrowed in place, in its array slot: no untyped local.
        $params = $request->getServerParams();

        return is_string($params['REMOTE_ADDR'] ?? null) && in_array($params['REMOTE_ADDR'], $this->allowedIps, true);
    }

    private function forwarded(ServerRequestInterface $request): bool
    {
        foreach (self::FORWARDING_HEADERS as $header) {
            if ($request->hasHeader($header)) {
                return true;
            }
        }

        return false;
    }
}
