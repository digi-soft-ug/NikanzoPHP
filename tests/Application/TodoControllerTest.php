<?php

declare(strict_types=1);

namespace Nikanzo\Tests\Application;

use Nikanzo\Application\TodoController;
use Nyholm\Psr7\ServerRequest;
use PDO;
use PHPUnit\Framework\TestCase;
use Psr\Http\Message\ResponseInterface;

final class TodoControllerTest extends TestCase
{
    private PDO $pdo;
    private TodoController $controller;

    protected function setUp(): void
    {
        $this->pdo = new PDO('sqlite::memory:', null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
        $this->pdo->exec('CREATE TABLE todos (id INTEGER PRIMARY KEY AUTOINCREMENT, title TEXT, description TEXT, completed INTEGER DEFAULT 0)');
        $this->controller = new TodoController($this->pdo);
    }

    /** @return array<string, mixed> */
    private function json(ResponseInterface $r): array
    {
        /** @var array<string, mixed> $data */
        $data = json_decode((string) $r->getBody(), true, 512, JSON_THROW_ON_ERROR);

        return $data;
    }

    private function create(string $title): ResponseInterface
    {
        return $this->controller->create((new ServerRequest('POST', '/todos'))->withParsedBody(['title' => $title, 'description' => ' d ']));
    }

    public function testCreateTrimsAndReturns201WithLocation(): void
    {
        $r = $this->create('  Buy milk  ');
        self::assertSame(201, $r->getStatusCode());
        self::assertSame('/todos/1', $r->getHeaderLine('Location'));
        self::assertSame('Buy milk', $this->json($r)['title']);
        self::assertSame('d', $this->json($r)['description']);
    }

    public function testCreateRejectsMissingBlankAndNonScalarTitles(): void
    {
        foreach ([null, [], ['title' => '   '], ['title' => ['x']], ['other' => 'y']] as $body) {
            $r = $this->controller->create((new ServerRequest('POST', '/todos'))->withParsedBody($body));
            self::assertSame(422, $r->getStatusCode(), json_encode($body, JSON_THROW_ON_ERROR));
        }
    }

    public function testListingPaginatesAndClampsGarbageParameters(): void
    {
        foreach (['a', 'b', 'c'] as $t) {
            $this->create($t);
        }
        $r = $this->controller->index((new ServerRequest('GET', '/todos'))->withQueryParams(['per_page' => '1', 'page' => '2']));
        $body = $this->json($r);
        self::assertSame(['total' => 3, 'page' => 2, 'per_page' => 1], $body['meta']);
        $rows = $body['data'];
        self::assertIsArray($rows);
        self::assertCount(1, $rows);
        self::assertIsArray($rows[0]);
        self::assertSame('b', $rows[0]['title']);

        $clamped = $this->json($this->controller->index((new ServerRequest('GET', '/todos'))->withQueryParams(['per_page' => '9999', 'page' => '-4'])));
        self::assertSame(['total' => 3, 'page' => 1, 'per_page' => 100], $clamped['meta']);
        $arrays = $this->json($this->controller->index((new ServerRequest('GET', '/todos'))->withQueryParams(['per_page' => ['x'], 'page' => ['y']])));
        self::assertSame(['total' => 3, 'page' => 1, 'per_page' => 20], $arrays['meta']);
    }

    public function testShowUpdateAndDeleteIncludingMissingRows(): void
    {
        $this->create('first');
        self::assertSame('first', $this->json($this->controller->show(new ServerRequest('GET', '/todos/1'), '1'))['title']);
        self::assertSame(404, $this->controller->show(new ServerRequest('GET', '/todos/9'), '9')->getStatusCode());

        $upd = $this->controller->update((new ServerRequest('PUT', '/todos/1'))->withParsedBody(['title' => ' second ', 'completed' => 1]), '1');
        self::assertSame(200, $upd->getStatusCode());
        $updated = $this->json($upd);
        self::assertSame('second', $updated['title']);
        self::assertEquals(1, $updated['completed']);
        self::assertSame(404, $this->controller->update((new ServerRequest('PUT', '/todos/9'))->withParsedBody(['title' => 'x']), '9')->getStatusCode());
        self::assertSame(422, $this->controller->update(new ServerRequest('PUT', '/todos/1'), '1')->getStatusCode());
        self::assertSame(200, $this->controller->update((new ServerRequest('PUT', '/todos/1'))->withParsedBody([]), '1')->getStatusCode());

        self::assertSame(204, $this->controller->delete(new ServerRequest('DELETE', '/todos/1'), '1')->getStatusCode());
        self::assertSame(404, $this->controller->delete(new ServerRequest('DELETE', '/todos/1'), '1')->getStatusCode());
    }
}
