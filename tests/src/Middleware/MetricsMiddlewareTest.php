<?php

declare(strict_types=1);

namespace WaffleTests\Commons\Telemetry\Middleware;

use Nyholm\Psr7\Factory\Psr17Factory;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;
use Psr\Log\LoggerInterface;
use Waffle\Commons\Contracts\Http\ClientIpResolverInterface;
use Waffle\Commons\Contracts\Telemetry\Metrics\Enum\MetricType;
use Waffle\Commons\Contracts\Telemetry\Metrics\MetricSample;
use Waffle\Commons\Contracts\Telemetry\Metrics\MetricsCollectorInterface;
use Waffle\Commons\Contracts\Telemetry\Metrics\MetricsRegistryInterface;
use Waffle\Commons\Telemetry\Exception\InvalidMetricsTokenException;
use Waffle\Commons\Telemetry\Exporter\PrometheusExporter;
use Waffle\Commons\Telemetry\Middleware\MetricsMiddleware;
use WaffleTests\Commons\Telemetry\AbstractTestCase;

#[CoversClass(MetricsMiddleware::class)]
#[CoversClass(InvalidMetricsTokenException::class)]
final class MetricsMiddlewareTest extends AbstractTestCase
{
    /** A fresh token exactly at the floor: 32 random bytes, hex-encoded (`openssl rand -hex 32`). */
    private string $token;

    private Psr17Factory $psr17;

    /** @return iterable<string, array{string}> */
    public static function weakTokens(): iterable
    {
        yield 'empty' => [''];
        yield 'one byte' => ['x'];
        yield 'guessable' => ['s3cret'];
        yield 'one byte below the floor' => [bin2hex(random_bytes(31))];
        yield 'one distinct byte' => [str_repeat('k', 32)];
        yield '16 bytes written in hex' => [bin2hex(random_bytes(16))];
        yield 'a repeated 8-byte sequence' => ['abcdefghABCDEFGHIJKLMNO!abcdefgh'];
        yield 'the placeholder' => ['changeme-' . bin2hex(random_bytes(32))];
    }

    #[DataProvider('weakTokens')]
    public function testATokenTheKeyMaterialRuleRefusesAbortsConstruction(#[\SensitiveParameter] string $token): void
    {
        $this->expectException(InvalidMetricsTokenException::class);
        $this->expectExceptionMessage('weaker than 32 bytes of key material');

        $this->middleware($token);
    }

    public function testTheRefusalNeverRepeatsTheToken(): void
    {
        $material = bin2hex(random_bytes(32));

        try {
            $this->middleware('changeme-' . $material);
            static::fail('A placeholder token must abort construction.');
        } catch (InvalidMetricsTokenException $refusal) {
            static::assertStringNotContainsString($material, $refusal->getMessage());
        }
    }

    public function testTheEmptyBearerHeaderNeverMatchesWhenNoTokenIsConfigured(): void
    {
        $request = $this->psr17->createServerRequest('GET', '/waffle-metrics')->withHeader('Authorization', 'Bearer ');

        $response = $this->middleware()->process($request, $this->handlerReturning(204));

        static::assertSame(204, $response->getStatusCode());
    }

    public function testAWrongTokenOfTheRightLengthIsRefused(): void
    {
        $request = $this->psr17->createServerRequest('GET', '/waffle-metrics')->withHeader(
            'Authorization',
            'Bearer ' . bin2hex(random_bytes(32)),
        );

        $response = $this->middleware($this->token)->process($request, $this->handlerReturning(204));

        static::assertSame(204, $response->getStatusCode());
    }

    #[\Override]
    protected function setUp(): void
    {
        parent::setUp();
        $this->psr17 = new Psr17Factory();
        $this->token = bin2hex(random_bytes(32));
    }

    public function testPassesThroughNonMetricsPaths(): void
    {
        $response = $this->middleware()->process(
            $this->psr17->createServerRequest('GET', '/app/home'),
            $this->handlerReturning(204),
        );

        static::assertSame(204, $response->getStatusCode());
    }

    /** The application answers it as it answers any path it does not know, so nothing tells the two apart. */
    public function testAnUnauthorisedRequestReachesTheApplicationUnchanged(): void
    {
        $request = $this->psr17->createServerRequest('GET', '/waffle-metrics');
        $answer = $this->psr17->createResponse(404);
        $handler = $this->createMock(RequestHandlerInterface::class);
        $handler->expects($this->once())->method('handle')->with(static::identicalTo($request))->willReturn($answer);

        static::assertSame($answer, $this->middleware()->process($request, $handler));
    }

    public function testServesMetricsWithAValidBearerToken(): void
    {
        $request = $this->psr17->createServerRequest('GET', '/waffle-metrics')->withHeader(
            'Authorization',
            'Bearer ' . $this->token,
        );

        $response = $this->middleware($this->token)->process($request, $this->handlerReturning(204));

        static::assertSame(200, $response->getStatusCode());
        static::assertStringContainsString('text/plain', $response->getHeaderLine('Content-Type'));
        static::assertStringContainsString('waffle_demo_total', (string) $response->getBody());
    }

    public function testServesMetricsFromAnAllowedIp(): void
    {
        $request = $this->psr17->createServerRequest('GET', '/waffle-metrics', ['REMOTE_ADDR' => '10.0.0.5']);

        $response = $this->middleware(allowedIps: ['10.0.0.5'])->process($request, $this->handlerReturning(204));

        static::assertSame(200, $response->getStatusCode());
    }

    /** @return iterable<string, array{string, string}> */
    public static function forwardingHeaders(): iterable
    {
        yield 'X-Forwarded-For' => ['X-Forwarded-For', '203.0.113.9'];
        yield 'Forwarded' => ['Forwarded', 'for=203.0.113.9'];
        yield 'X-Real-IP' => ['X-Real-IP', '203.0.113.9'];
        yield 'X-Forwarded-Host' => ['X-Forwarded-Host', 'metrics.example.com'];
        yield 'X-Forwarded-Proto' => ['X-Forwarded-Proto', 'https'];
    }

    #[DataProvider('forwardingHeaders')]
    public function testRefusesTheIpAllowListToARequestAProxyForwarded(string $header, string $value): void
    {
        // A local reverse proxy or sidecar connects from loopback for every client it forwards.
        $request = $this->psr17->createServerRequest('GET', '/waffle-metrics', [
            'REMOTE_ADDR' => '127.0.0.1',
        ])->withHeader($header, $value);

        $response = $this->middleware(allowedIps: ['127.0.0.1'])->process($request, $this->handlerReturning(204));

        static::assertSame(204, $response->getStatusCode());
    }

    public function testStillServesAForwardedRequestThatPresentsTheBearerToken(): void
    {
        $request = $this->psr17
            ->createServerRequest('GET', '/waffle-metrics', [
                'REMOTE_ADDR' => '127.0.0.1',
            ])
            ->withHeader('X-Forwarded-For', '203.0.113.9')
            ->withHeader('Authorization', 'Bearer ' . $this->token);

        $response = $this->middleware($this->token, ['127.0.0.1'])->process($request, $this->handlerReturning(204));

        static::assertSame(200, $response->getStatusCode());
    }

    /** A bearer token that does not match is a guess: it is logged with the client and counted, never repeated. */
    public function testARefusedBearerTokenIsLoggedAndCounted(): void
    {
        $guess = bin2hex(random_bytes(32));
        $clientIp = $this->createStub(ClientIpResolverInterface::class);
        $clientIp->method('resolve')->willReturn('198.51.100.7');
        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects($this->once())->method('warning')->with(static::stringContains('{path}'), [
            'path' => '/waffle-metrics',
            'ip' => '198.51.100.7',
            'peer' => '10.0.0.2',
        ]);
        $metrics = $this->createMock(MetricsRegistryInterface::class);
        $metrics->expects($this->once())->method('increment')->with(MetricsMiddleware::DENIALS_METRIC);

        $request = $this->psr17->createServerRequest('GET', '/waffle-metrics', [
            'REMOTE_ADDR' => '10.0.0.2',
        ])->withHeader('Authorization', 'Bearer ' . $guess);
        $response = $this->observed($logger, $clientIp, $metrics)->process($request, $this->handlerReturning(204));

        static::assertSame(204, $response->getStatusCode());
    }

    /** @return iterable<string, array{string, list<string>}> */
    public static function unremarkableRequests(): iterable
    {
        yield 'no token presented' => ['', []];
        yield 'a wrong token from an allow-listed address' => ['Bearer nope', ['10.0.0.2']];
    }

    /** @param list<string> $allowedIps */
    #[DataProvider('unremarkableRequests')]
    public function testOnlyARefusedTokenIsReported(string $authorization, array $allowedIps): void
    {
        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects($this->never())->method('warning');
        $metrics = $this->createMock(MetricsRegistryInterface::class);
        $metrics->expects($this->never())->method('increment');

        $request = $this->psr17->createServerRequest('GET', '/waffle-metrics', ['REMOTE_ADDR' => '10.0.0.2']);
        $response = $this->observed($logger, null, $metrics, $allowedIps)->process(
            $authorization === '' ? $request : $request->withHeader('Authorization', $authorization),
            $this->handlerReturning(204),
        );

        static::assertSame($allowedIps === [] ? 204 : 200, $response->getStatusCode());
    }

    /** @param list<string> $allowedIps */
    private function observed(
        LoggerInterface $logger,
        ?ClientIpResolverInterface $clientIp,
        MetricsRegistryInterface $metrics,
        array $allowedIps = [],
    ): MetricsMiddleware {
        return new MetricsMiddleware(
            new PrometheusExporter([]),
            $this->psr17,
            $this->psr17,
            $this->token,
            $allowedIps,
            $logger,
            $clientIp,
            $metrics,
        );
    }

    /** @param list<string> $allowedIps */
    private function middleware(
        #[\SensitiveParameter]
        ?string $bearerToken = null,
        array $allowedIps = [],
    ): MetricsMiddleware {
        $collector = new class implements MetricsCollectorInterface {
            #[\Override]
            public function collect(): iterable
            {
                yield new MetricSample('waffle_demo_total', MetricType::Counter, 1.0);
            }
        };

        return new MetricsMiddleware(
            new PrometheusExporter([$collector]),
            $this->psr17,
            $this->psr17,
            $bearerToken,
            $allowedIps,
        );
    }

    private function handlerReturning(int $status): RequestHandlerInterface
    {
        return new class($this->psr17, $status) implements RequestHandlerInterface {
            public function __construct(
                private readonly Psr17Factory $psr17,
                private readonly int $status,
            ) {}

            #[\Override]
            public function handle(ServerRequestInterface $request): ResponseInterface
            {
                return $this->psr17->createResponse($this->status);
            }
        };
    }
}
