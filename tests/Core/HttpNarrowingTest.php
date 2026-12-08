<?php

declare(strict_types=1);

namespace Nikanzo\Tests\Core;

use Monolog\Level;
use Nikanzo\Core\Http\ErrorPageRenderer;
use Nikanzo\Core\Logging\LoggerFactory;
use Nikanzo\Core\Middleware\ContentNegotiationMiddleware;
use Nikanzo\Core\Middleware\RateLimitMiddleware;
use Nyholm\Psr7\Response;
use Nyholm\Psr7\ServerRequest;
use PHPUnit\Framework\TestCase;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;

final class RecordingHandler implements RequestHandlerInterface
{
    public ?ServerRequestInterface $seen = null;

    public function handle(ServerRequestInterface $request): ResponseInterface
    {
        $this->seen = $request;

        return new Response(200);
    }
}

/** Request-attribute / server-param narrowing that replaced unchecked casts. */
final class HttpNarrowingTest extends TestCase
{
    private function handler(): RecordingHandler
    {
        return new RecordingHandler();
    }

    /** @return iterable<string, array{string, string}> */
    public static function acceptHeaders(): iterable
    {
        yield 'empty' => ['', 'any'];
        yield 'wildcard' => ['*/*', 'any'];
        yield 'json' => ['application/json', 'json'];
        yield 'q-values prefer html' => ['application/json;q=0.5, text/html;q=0.9', 'html'];
        yield 'plain' => ['text/plain', 'text'];
        yield 'xml' => ['application/xml', 'xml'];
        yield 'unknown' => ['image/png', 'any'];
    }

    /** @dataProvider acceptHeaders */
    public function testContentNegotiation(string $accept, string $expected): void
    {
        $handler = $this->handler();
        (new ContentNegotiationMiddleware())->process((new ServerRequest('GET', '/'))->withHeader('Accept', $accept), $handler);
        self::assertNotNull($handler->seen);
        self::assertSame($expected, $handler->seen->getAttribute('accept.format'));
    }

    public function testJsonClientDetectionIgnoresANonStringFormatAttribute(): void
    {
        $base = new ServerRequest('GET', '/');
        self::assertTrue(ErrorPageRenderer::isJsonClient($base->withAttribute('accept.format', 'json')));
        self::assertTrue(ErrorPageRenderer::isJsonClient($base->withHeader('Accept', 'application/vnd.api+json')));
        self::assertFalse(ErrorPageRenderer::isJsonClient($base->withAttribute('accept.format', ['json'])->withHeader('Accept', 'text/html')));
        self::assertFalse(ErrorPageRenderer::isJsonClient($base));
    }

    public function testRateLimitBucketsPerClientAndTreatsAMissingAddressAsUnknown(): void
    {
        $mw = new RateLimitMiddleware(2, 60);
        $mk = static fn (array $server): ServerRequestInterface => new ServerRequest('GET', '/x', [], null, '1.1', $server);
        $ok = fn (array $server): int => $mw->process($mk($server), $this->handler())->getStatusCode();

        self::assertSame(200, $ok(['REMOTE_ADDR' => '10.0.0.1']));
        self::assertSame(200, $ok(['REMOTE_ADDR' => '10.0.0.1']));
        self::assertSame(429, $ok(['REMOTE_ADDR' => '10.0.0.1']));
        self::assertSame(200, $ok(['REMOTE_ADDR' => '10.0.0.2']));   // another client has its own bucket
        self::assertSame(200, $ok([]));                               // no address -> "unknown" bucket
        self::assertSame(200, $ok(['REMOTE_ADDR' => ['x']]));        // non-string address -> same "unknown" bucket
        self::assertSame(429, $ok([]));
    }

    public function testEveryDocumentedLogLevelNameIsMapped(): void
    {
        $path = sys_get_temp_dir() . '/nzp-lv-' . bin2hex(random_bytes(4)) . '.log';
        try {
            foreach (['debug' => Level::Debug, 'INFO' => Level::Info, 'notice' => Level::Notice, 'warning' => Level::Warning, 'Error' => Level::Error,
                'critical' => Level::Critical, 'alert' => Level::Alert, 'emergency' => Level::Emergency] as $name => $level) {
                $logger = LoggerFactory::create('t', $path, $name, 0);
                self::assertInstanceOf(\Monolog\Logger::class, $logger);
                $h = $logger->getHandlers()[0];
                self::assertInstanceOf(\Monolog\Handler\AbstractHandler::class, $h);
                self::assertSame($level, $h->getLevel(), $name);
            }
        } finally {
            foreach (glob($path . '*') ?: [] as $f) {
                @unlink($f);
            }
        }
    }
}
