<?php

declare(strict_types=1);

namespace Nikanzo\Tests\Core\Console;

use Nikanzo\Core\Console\Command\MakeUsecaseCommand;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Console\Tester\CommandTester;

final class MakeUsecaseCommandTest extends TestCase
{
    private string $base;

    protected function setUp(): void
    {
        $this->base = sys_get_temp_dir() . '/nzp-usecase-' . bin2hex(random_bytes(4));
        mkdir($this->base, 0775, true);
    }

    protected function tearDown(): void
    {
        /** @var iterable<\SplFileInfo> $files */
        $files = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($this->base, \FilesystemIterator::SKIP_DOTS), \RecursiveIteratorIterator::CHILD_FIRST);
        foreach ($files as $f) {
            $f->isDir() ? rmdir($f->getPathname()) : unlink($f->getPathname());
        }
        rmdir($this->base);
    }

    public function testGeneratedUseCaseKeepsItsInputParameterAndIsValidPhp(): void
    {
        $tester = new CommandTester(new MakeUsecaseCommand($this->base));
        $tester->execute(['name' => 'Billing/CreateInvoice']);

        $files = glob($this->base . '/src/Domain/UseCase/Billing/CreateInvoice.php') ?: [];
        self::assertCount(1, $files, $tester->getDisplay());
        $code = (string) file_get_contents($files[0]);

        self::assertStringContainsString('public function __invoke(array $input = []): array', $code);
        self::assertStringContainsString('return $input;', $code);
        self::assertStringNotContainsString('array  =', $code);
        self::assertNotEmpty(token_get_all($code, TOKEN_PARSE)); // throws ParseError on invalid PHP
    }
}
