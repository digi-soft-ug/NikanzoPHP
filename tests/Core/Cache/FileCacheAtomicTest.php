<?php

declare(strict_types=1);

namespace Nikanzo\Tests\Core\Cache;

use Nikanzo\Core\Cache\FileCache;
use PHPUnit\Framework\TestCase;

final class FileCacheAtomicTest extends TestCase
{
    public function testRapidOverwritesAlwaysReturnTheLatestValueAndLeaveNoTempFiles(): void
    {
        $dir = sys_get_temp_dir() . '/nzp-fc-' . bin2hex(random_bytes(4));
        $c = new FileCache($dir, 60);
        for ($i = 0; $i < 50; $i++) {
            self::assertTrue($c->set('counter', $i));
            self::assertSame($i, $c->get('counter'));
        }
        self::assertSame([], glob($dir . '/*.tmp') ?: []);
        self::assertTrue($c->delete('counter'));
        self::assertNull($c->get('counter'));
        $c->clear();
        @rmdir($dir);
    }
}
