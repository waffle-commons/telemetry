<?php

declare(strict_types=1);

namespace Waffle\Commons\Telemetry\Middleware;

use Psr\Http\Message\ResponseFactoryInterface;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Message\StreamFactoryInterface;
use Psr\Http\Server\MiddlewareInterface;
use Psr\Http\Server\RequestHandlerInterface;
use Waffle\Commons\Telemetry\Exception\InvalidMetricsTokenException;
use Waffle\Commons\Telemetry\Exporter\PrometheusExporter;
use Waffle\Commons\Utils\Security\KeyMaterial;

use function hash_equals;
use function in_array;
use function is_string;

/**
 * Serves the Prometheus scrape endpoint at `/waffle-metrics`. **Fail-closed:** a
 * request is answered ONLY when it presents the configured bearer token or comes
 * from an allow-listed client IP; otherwise it gets a `404` (the endpoint's
 * existence is never revealed, mirroring AXE 0 LEAK-03). Every other path passes
 * straight through. Stateless.
 *
 * The IP allow-list trusts the TCP peer (`REMOTE_ADDR`) alone. Behind a reverse proxy
 * or a sidecar on the same host, that peer is the proxy for every client, so a request
 * that carries a proxy-forwarding header is never authorised by its IP; it needs the
 * bearer token. A proxy that adds no such header still makes every client the proxy:
 * there, configure the token and leave the allow-list empty.
 */
final readonly class MetricsMiddleware implements MiddlewareInterface
{
    public const string PATH = '/waffle-metrics';

    /** The fewest bytes of key material a bearer token must carry, under the rule every other secret follows. */
    public const int MIN_TOKEN_BYTES = 32;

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
    ) {
        if ($bearerToken !== null && !KeyMaterial::isStrong($bearerToken, self::MIN_TOKEN_BYTES)) {
            throw InvalidMetricsTokenException::weak(self::MIN_TOKEN_BYTES);
        }
    }

    /** @throws \InvalidArgumentException From the PSR-17 factories on an invalid status code or stream. */
    #[\Override]
    public function process(ServerRequestInterface $request, RequestHandlerInterface $handler): ResponseInterface
    {
        if ($request->getUri()->getPath() !== self::PATH) {
            return $handler->handle($request);
        }

        if (!$this->authorised($request)) {
            return $this->responseFactory->createResponse(404);
        }

        return $this->responseFactory
            ->createResponse(200)
            ->withHeader('Content-Type', PrometheusExporter::CONTENT_TYPE)
            ->withBody($this->streamFactory->createStream($this->exporter->render()));
    }

    private function authorised(ServerRequestInterface $request): bool
    {
        return $this->tokenMatches($request) || $this->ipAllowed($request);
    }

    private function tokenMatches(ServerRequestInterface $request): bool
    {
        if ($this->bearerToken === null) {
            return false;
        }

        $presented = $request->getHeaderLine('Authorization');

        return $presented !== '' && hash_equals('Bearer ' . $this->bearerToken, $presented);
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
