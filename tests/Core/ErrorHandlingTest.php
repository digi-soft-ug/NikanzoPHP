<?php

declare(strict_types=1);

namespace Nikanzo\Tests\Core;

use Nikanzo\Core\Http\ErrorPageRenderer;
use Nikanzo\Core\Middleware\ErrorHandlerMiddleware;
use Nyholm\Psr7\Response;
use Nyholm\Psr7\ServerRequest;
use PHPUnit\Framework\TestCase;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;

final class ErrorHandlingTest extends TestCase
{
    private function throwing(\Throwable $e): RequestHandlerInterface
    {
        return new class ($e) implements RequestHandlerInterface {
            public function __construct(private readonly \Throwable $e)
            {
            }

            public function handle(ServerRequestInterface $request): ResponseInterface
            {
                throw $this->e;
            }
        };
    }

    public function testBuiltInPagesPerStatusAreNeutralHtml(): void
    {
        $r = new ErrorPageRenderer();
        $req = new ServerRequest('GET', '/');
        self::assertStringContainsString('Page not found', $r->renderHtml(404, $req));
        self::assertStringContainsString('Something went wrong', $r->renderHtml(500, $req));
        $other = $r->renderHtml(418, $req);
        self::assertStringContainsString('418 — Error 418', $other);
        self::assertStringContainsString('<!doctype html>', $other);
    }

    public function testCustomTemplateIsUsedAndEveryFailureModeFallsBackToTheBuiltInPage(): void
    {
        $req = new ServerRequest('GET', '/');
        self::assertSame('<b>custom 404</b>', (new ErrorPageRenderer(static fn (int $s): string => "<b>custom $s</b>"))->renderHtml(404, $req));
        foreach ([
            'null' => static fn (): ?string => null,
            'empty' => static fn (): string => '',
            'throws' => static function (): string {
                throw new \RuntimeException('template broken');
            },
        ] as $name => $cb) {
            self::assertStringContainsString('Page not found', (new ErrorPageRenderer($cb))->renderHtml(404, $req), $name);
        }
    }

    public function testHtmlClientsGetAnHtml500AndTheExceptionMessageIsNotLeaked(): void
    {
        $mw = new ErrorHandlerMiddleware(true);
        $res = $mw->process(new ServerRequest('GET', '/'), $this->throwing(new \RuntimeException('secret-detail')));
        self::assertSame(500, $res->getStatusCode());
        self::assertStringContainsString('text/html', $res->getHeaderLine('Content-Type'));
        self::assertStringNotContainsString('secret-detail', (string) $res->getBody());
    }

    public function testJsonClientsGetJsonAndDebugOnlyAddsMessageAndTrace(): void
    {
        $req = (new ServerRequest('GET', '/'))->withHeader('Accept', 'application/json');
        $prod = (new ErrorHandlerMiddleware(false))->process($req, $this->throwing(new \RuntimeException('secret-detail')));
        self::assertSame(['error' => 'internal_error'], json_decode((string) $prod->getBody(), true, 512, JSON_THROW_ON_ERROR));

        $dbg = (new ErrorHandlerMiddleware(true))->process($req, $this->throwing(new \RuntimeException('secret-detail')));
        $body = json_decode((string) $dbg->getBody(), true, 512, JSON_THROW_ON_ERROR);
        self::assertIsArray($body);
        self::assertSame('secret-detail', $body['message']);
        self::assertArrayHasKey('trace', $body);
    }

    public function testSuccessfulResponsesPassThroughUntouched(): void
    {
        $ok = new class () implements RequestHandlerInterface {
            public function handle(ServerRequestInterface $request): ResponseInterface
            {
                return new Response(201, [], 'fine');
            }
        };
        $res = (new ErrorHandlerMiddleware())->process(new ServerRequest('GET', '/'), $ok);
        self::assertSame([201, 'fine'], [$res->getStatusCode(), (string) $res->getBody()]);
    }
}
