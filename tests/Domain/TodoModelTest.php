<?php

declare(strict_types=1);

namespace Nikanzo\Tests\Domain;

use PDO;
use PHPUnit\Framework\TestCase;

require_once dirname(__DIR__, 2) . '/src/Domain/Todo.php'; // App\Model\Todo is not PSR-4 autoloadable (legacy sample model)

final class TodoModelTest extends TestCase
{
    private PDO $pdo;

    protected function setUp(): void
    {
        $this->pdo = new PDO('sqlite::memory:', null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
        $this->pdo->exec('CREATE TABLE todos (id INTEGER PRIMARY KEY AUTOINCREMENT, title TEXT, description TEXT, completed INTEGER DEFAULT 0)');
    }

    public function testSaveInsertsThenUpdatesAndDeleteRemoves(): void
    {
        $t = new \App\Model\Todo(null, 'a', 'b', 0);
        self::assertTrue($t->save($this->pdo));
        self::assertNotNull($t->id);

        $t->title = 'changed';
        self::assertTrue($t->save($this->pdo));

        $found = \App\Model\Todo::find($this->pdo, $t->id);
        self::assertInstanceOf(\App\Model\Todo::class, $found);
        self::assertSame('changed', $found->title);

        self::assertCount(1, \App\Model\Todo::all($this->pdo));
        self::assertTrue($t->delete($this->pdo));
        self::assertFalse(\App\Model\Todo::find($this->pdo, $t->id));
        self::assertSame([], \App\Model\Todo::all($this->pdo));
        self::assertFalse((new \App\Model\Todo())->delete($this->pdo));
    }
}
