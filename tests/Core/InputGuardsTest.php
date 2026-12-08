<?php

declare(strict_types=1);

namespace Nikanzo\Tests\Core;

use Nikanzo\Core\Async\AsyncFileReader;
use Nikanzo\Core\Security\CsrfTokenManager;
use PHPUnit\Framework\TestCase;

/** Non-positive sizes used to surface as an engine ValueError from random_bytes()/fread(); they are now rejected explicitly. */
final class InputGuardsTest extends TestCase
{
    public function testCsrfTokenLengthMustBePositive(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        new CsrfTokenManager(0);
    }

    public function testCsrfTokenStillWorksWithAValidLength(): void
    {
        $_SESSION = [];
        $m = new CsrfTokenManager(8);
        self::assertSame(16, strlen($m->getToken()));
    }

    public function testChunkSizeMustBePositive(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        (new AsyncFileReader())->read(__FILE__, static function (): void {
        }, 0);
    }

    public function testReadingStillDeliversTheWholeFile(): void
    {
        $got = '';
        (new AsyncFileReader())->read(__FILE__, static function (string $c) use (&$got): void {
            $got .= $c;
        }, 64);
        self::assertSame(file_get_contents(__FILE__), $got);
    }
}
