<?php

declare(strict_types=1);

namespace Nikanzo\Tests\Core\Cache;

use Nikanzo\Core\Cache\FileCache;
use PHPUnit\Framework\TestCase;

/**
 * Concurrent processes against one cache directory: a smoke test that parallel writers/readers never crash, never
 * produce a mixed value, never produce a miss for an existing key, and leave no temp files behind.
 *
 * Limits, verified by mutation: replacing the temp-file+rename write with a direct file_put_contents was NOT detected by
 * this test, so it is evidence of absence-of-crashes, not proof of atomicity. Atomicity rests on rename(2) semantics
 * (same directory, same filesystem). No crash durability is claimed (no fsync) and writer ordering is unspecified.
 */
final class FileCacheConcurrencyTest extends TestCase
{
    private string $dir;

    protected function setUp(): void
    {
        $this->dir = sys_get_temp_dir() . '/nzp-fcc-' . bin2hex(random_bytes(4));
    }

    protected function tearDown(): void
    {
        foreach (glob($this->dir . '/*') ?: [] as $f) {
            @unlink($f);
        }
        @rmdir($this->dir);
    }

    public function testConcurrentWritersAndReadersSmoke(): void
    {
        if (!function_exists('proc_open')) {
            self::markTestSkipped('proc_open unavailable');
        }
        $autoload = dirname(__DIR__, 3) . '/vendor/autoload.php';
        $script   = $this->dir . '-worker.php';
        file_put_contents($script, <<<'PHP'
<?php
require $argv[1];
[$role, $dir, $id] = [$argv[2], $argv[3], $argv[4]];
$cache = new Nikanzo\Core\Cache\FileCache($dir, 60);
$bad = 0;
$seen = false;
for ($i = 0; $i < 120; $i++) {
    if ($role === 'w') {
        // a large uniform payload: a partial write would be shorter or contain a parse error
        $cache->set('shared', str_repeat($id, 1500000) . $id);
    } else {
        $v = $cache->get('shared', null);
        if ($v === null) {
            // once an entry has been seen it is only ever replaced, never absent: a miss here is a torn/truncated read
            $bad += $seen ? 1 : 0;
        } else {
            $seen = true;
            if (!is_string($v) || strlen($v) !== 1500001 || strlen(count_chars($v, 3)) !== 1) {
                $bad++;
            }
        }
    }
}
exit($bad === 0 ? 0 : 1);
PHP);
        $procs = [];
        foreach ([['w', 'a'], ['w', 'b'], ['w', 'c'], ['r', '-'], ['r', '-']] as [$role, $id]) {
            $proc = proc_open([PHP_BINARY, $script, $autoload, $role, $this->dir, $id], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
            self::assertNotFalse($proc, 'could not start a worker process');
            $procs[] = $proc;
        }
        $codes = [];
        foreach ($procs as $p) {
            $codes[] = proc_close($p);
        }
        @unlink($script);

        self::assertSame([0, 0, 0, 0, 0], $codes, 'a reader saw a torn value or a worker crashed');
        self::assertSame([], glob($this->dir . '/*.tmp') ?: [], 'completed writers must not leave temp files');
        $final = (new FileCache($this->dir, 60))->get('shared');
        self::assertIsString($final);
        self::assertSame(1500001, strlen($final));
    }

    public function testZeroAndNegativeTtlDeleteTheEntryAsRequiredByPsr16(): void
    {
        $c = new FileCache($this->dir, 60);
        self::assertTrue($c->set('k', 'v'));
        self::assertSame('v', $c->get('k'));
        self::assertTrue($c->set('k', 'v2', 0));
        self::assertNull($c->get('k'));
        self::assertTrue($c->set('k', 'v3'));
        self::assertTrue($c->set('k', 'v4', -5));
        self::assertFalse($c->has('k'));
    }

    public function testCorruptOrForeignEntryIsAMissNotAnError(): void
    {
        $c = new FileCache($this->dir, 60);
        $c->set('k', 'v');
        $file = glob($this->dir . '/*.php')[0] ?? '';
        self::assertNotSame('', $file);
        foreach (['<?php this is not php', '<?php return 42;', "<?php return ['expires' => 'x', 'value' => 1];", "<?php return ['expires' => null];"] as $junk) {
            file_put_contents($file, $junk);
            self::assertSame('fallback', $c->get('k', 'fallback'), $junk);
        }
    }

    public function testClearAlsoRemovesStaleTempFiles(): void
    {
        $c = new FileCache($this->dir, 60);
        $c->set('k', 'v');
        file_put_contents($this->dir . '/orphan.1234.tmp', 'x');
        self::assertTrue($c->clear());
        self::assertSame([], glob($this->dir . '/*') ?: []);
    }

    public function testUncreatableDirectoryFailsLoudly(): void
    {
        $blocker = $this->dir . '-file';
        file_put_contents($blocker, 'x');
        try {
            $this->expectException(\RuntimeException::class);
            new FileCache($blocker . '/sub', 60);
        } finally {
            @unlink($blocker);
        }
    }
}
