<?php

declare(strict_types=1);

namespace Nikanzo\Tests\Core\Database;

use Nikanzo\Core\Database\MigrationInterface;
use Nikanzo\Core\Database\MigrationRunner;
use PDO;
use PHPUnit\Framework\TestCase;

final class MigrationRunnerTest extends TestCase
{
    private string $dir;

    protected function setUp(): void
    {
        $this->dir = sys_get_temp_dir() . '/nzp-mig-' . bin2hex(random_bytes(4));
        mkdir($this->dir, 0775, true);
    }

    protected function tearDown(): void
    {
        array_map('unlink', glob($this->dir . '/*') ?: []);
        @rmdir($this->dir);
    }

    private function migration(string $name, string $body): void
    {
        file_put_contents($this->dir . '/' . $name, '<?php return new class implements \\Nikanzo\\Core\\Database\\MigrationInterface {
            public function up(\\PDO $pdo): void { ' . $body . ' }
            public function down(\\PDO $pdo): void {}
        };');
    }

    public function testMigrationInterfaceIsAutoloadableOnItsOwn(): void
    {
        self::assertTrue(interface_exists(MigrationInterface::class));
    }

    public function testAppliesMigrationsOnceAndRecordsThem(): void
    {
        $pdo = new PDO('sqlite::memory:', null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
        $this->migration('001_a.php', '$pdo->exec("CREATE TABLE a (id INTEGER)");');
        $r = new MigrationRunner($pdo);
        self::assertSame(['001_a.php'], $r->migrate($this->dir)['ran']);
        self::assertSame([], $r->migrate($this->dir)['ran']);
    }

    /** MySQL/MariaDB commit implicitly on DDL; the runner must not then fail on commit() ("There is no active transaction"). */
    public function testSucceedsWhenTheMigrationEndsTheTransactionItself(): void
    {
        $pdo = new PDO('sqlite::memory:', null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
        $this->migration('001_implicit.php', '$pdo->commit(); $pdo->exec("CREATE TABLE b (id INTEGER)");');
        self::assertSame(['001_implicit.php'], (new MigrationRunner($pdo))->migrate($this->dir)['ran']);
    }

    public function testFailureStillRollsBackAndReportsTheMigration(): void
    {
        $pdo = new PDO('sqlite::memory:', null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
        $this->migration('001_bad.php', '$pdo->exec("CREATE TABLE c (id INTEGER)"); throw new \\RuntimeException("boom");');
        $this->expectExceptionMessage('Migration 001_bad.php failed: boom');
        (new MigrationRunner($pdo))->migrate($this->dir);
    }
}
