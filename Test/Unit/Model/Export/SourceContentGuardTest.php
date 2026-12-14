<?php
/**
 * Copyright (c) 2026 Magebit, Ltd.
 *
 * Licensed under the MIT License; see the LICENSE file in the project root.
 */

declare(strict_types=1);

namespace Magebit\Configurator\Test\Unit\Model\Export;

use Magebit\Configurator\Model\Export\SourceContentGuard;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class SourceContentGuardTest extends TestCase
{
    private string $sandbox;

    protected function setUp(): void
    {
        $this->sandbox = sys_get_temp_dir() . '/configurator-guard-' . uniqid('', true);
        mkdir($this->sandbox . '/export', 0777, true);
        mkdir($this->sandbox . '/outside', 0777, true);
    }

    protected function tearDown(): void
    {
        foreach (['export/linked', 'export'] as $item) {
            $path = $this->sandbox . '/' . $item;
            is_link($path) ? unlink($path) : (is_dir($path) ? rmdir($path) : null);
        }
        rmdir($this->sandbox . '/outside');
        rmdir($this->sandbox);
    }

    /**
     * @dataProvider relativePaths
     */
    #[DataProvider('relativePaths')]
    public function testRelativePathContainment(string $path, bool $contained): void
    {
        $this->assertSame($contained, SourceContentGuard::isContainedRelativePath($path));
    }

    public static function relativePaths(): array
    {
        return [
            'plain' => ['footer-links', true],
            'nested' => ['company/about', true],
            'parent' => ['../x', false],
            'nested parent' => ['a/../../x', false],
            'dot' => ['./x', false],
            'absolute' => ['/etc/x', false],
            'trailing slash' => ['a/', false],
            'backslash' => ['a\\..\\x', false],
            'null byte' => ["a\0b", false],
            'empty' => ['', false],
        ];
    }

    /**
     * @dataProvider phpContent
     */
    #[DataProvider('phpContent')]
    public function testDetectsPhpOpenTags(string $content, bool $hasPhp): void
    {
        $this->assertSame($hasPhp, SourceContentGuard::containsPhp($content));
    }

    public static function phpContent(): array
    {
        return [
            'html' => ['<p>Hello</p>', false],
            'php tag' => ['<?php echo 1; ?>', true],
            'upper case' => ['<?PHP echo 1;', true],
            'short echo' => ['<?= 1 ?>', true],
            'short tag' => ['<? echo 1; ?>', true],
        ];
    }

    public function testPathInsideDirectoryIsAccepted(): void
    {
        $root = $this->sandbox . '/export';

        $this->assertTrue(SourceContentGuard::isInsideDirectory($root . '/a/b/file.html', $root));
    }

    public function testPathThroughSymlinkLeavingDirectoryIsRejected(): void
    {
        $root = $this->sandbox . '/export';
        symlink($this->sandbox . '/outside', $root . '/linked');

        $this->assertFalse(SourceContentGuard::isInsideDirectory($root . '/linked/file.html', $root));
    }
}
