<?php

declare(strict_types=1);

namespace Nikanzo\Tests\Core;

use Monolog\Level;
use Nikanzo\Application\BillingController;
use Nikanzo\Core\Database\QueryBuilder;
use Nikanzo\Core\Logging\LoggerFactory;
use Nikanzo\Services\LemonSqueezyClientInterface;
use Nikanzo\Services\LicenseManager;
use Nikanzo\Services\LicenseManagerInterface;
use Nyholm\Psr7\ServerRequest;
use PDO;
use PHPUnit\Framework\TestCase;

/** Behaviour that was made explicit while resolving the PHPStan max findings; each case pins one of those corrections. */
final class StaticAnalysisCorrectionsTest extends TestCase
{
    private function db(): PDO
    {
        $pdo = new PDO('sqlite::memory:', null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
        $pdo->exec('CREATE TABLE t (id INTEGER PRIMARY KEY, name TEXT, note TEXT)');
        $pdo->exec("INSERT INTO t (name, note) VALUES ('a', NULL), ('b', 'x'), ('c', 'y'), ('d', NULL)");

        return $pdo;
    }

    public function testQueryBuilderMixesColumnAndRawWhereClauses(): void
    {
        $qb = new QueryBuilder($this->db(), 't');
        $rows = $qb->select('name')->whereIn('name', ['a', 'b', 'c'])->whereNotNull('note')->orWhere('name', 'a')->orderBy('name')->get();
        self::assertSame([['name' => 'a'], ['name' => 'b'], ['name' => 'c']], $rows);
    }

    public function testQueryBuilderEmptyWhereInMatchesNothingAndCountIsInt(): void
    {
        $pdo = $this->db();
        self::assertSame([], (new QueryBuilder($pdo, 't'))->whereIn('id', [])->get());
        self::assertSame(0, (new QueryBuilder($pdo, 't'))->whereIn('id', [])->count());
        self::assertSame(4, (new QueryBuilder($pdo, 't'))->count());
        self::assertSame(2, (new QueryBuilder($pdo, 't'))->whereNull('note')->count());
        self::assertNull((new QueryBuilder($pdo, 't'))->find(999));
        self::assertSame('b', (new QueryBuilder($pdo, 't'))->find(2)['name'] ?? null);
    }

    public function testUnknownLogLevelFallsBackToDebugInsteadOfFailingBootstrap(): void
    {
        $path = sys_get_temp_dir() . '/nzp-log-' . bin2hex(random_bytes(4)) . '.log';
        try {
            self::assertSame(Level::Debug, $this->handlerLevel(LoggerFactory::create('t', $path, 'definitely-not-a-level', 1)));
            self::assertSame(Level::Warning, $this->handlerLevel(LoggerFactory::create('t', $path, 'WARNING', 1)));
        } finally {
            foreach (glob($path . '*') ?: [] as $f) {
                @unlink($f);
            }
        }
    }

    private function handlerLevel(\Psr\Log\LoggerInterface $logger): Level
    {
        self::assertInstanceOf(\Monolog\Logger::class, $logger);
        $handler = $logger->getHandlers()[0];
        self::assertInstanceOf(\Monolog\Handler\AbstractHandler::class, $handler);

        return $handler->getLevel();
    }

    public function testPremiumUntilThatIsNotADateValueFailsSafe(): void
    {
        $manager = new LicenseManager($this->db());
        self::assertFalse($manager->isPremium(['membership_level' => 'premium', 'premium_until' => ['2099-01-01']]));
        self::assertFalse($manager->isPremium(['membership_level' => 'premium', 'premium_until' => 'not a date']));
        self::assertTrue($manager->isPremium(['membership_level' => 'premium', 'premium_until' => '2099-01-01']));
        self::assertTrue($manager->isPremium(['membership_level' => 'premium', 'premium_until' => null]));
        self::assertFalse($manager->isPremium(['membership_level' => 'free']));
    }

    public function testCheckoutPassesAnIntegerUserIdEvenWhenTheDriverReturnsStrings(): void
    {
        $ls = $this->createMock(LemonSqueezyClientInterface::class);
        $lm = $this->createMock(LicenseManagerInterface::class);
        $lm->method('findUser')->willReturn(['id' => '7', 'email' => 'u@example.test']);
        $ls->expects(self::once())->method('createCheckout')
            ->with('v1', 7, 'u@example.test', '/dashboard')
            ->willReturn('https://example.test/checkout');

        $request = (new ServerRequest('POST', '/api/billing/checkout'))
            ->withParsedBody(['variant_id' => 'v1'])
            ->withAttribute('auth.claims', ['sub' => '7']);
        $response = (new BillingController($ls, $lm))->checkout($request);

        self::assertSame(200, $response->getStatusCode());
    }
}
