<?php
/**
 * Copyright (c) 2016 CTI Digital
 * Copyright (c) 2026 Magebit, Ltd.
 *
 * Licensed under the MIT License; see the LICENSE file in the project root.
 */

declare(strict_types=1);

namespace Magebit\Configurator\Test\Unit\Component;

use Magebit\Configurator\Api\ComponentMode;
use Magebit\Configurator\Api\LoggerInterface;
use Magebit\Configurator\Component\Media;
use Magebit\Configurator\Model\ComponentContext;
use Magebit\Configurator\Model\ComponentResult;
use Magento\Framework\App\Filesystem\DirectoryList;
use Magento\MediaGalleryApi\Api\GetAssetsByPathsInterface;
use Magento\MediaGalleryApi\Api\SaveAssetsInterface;
use Magento\MediaGallerySynchronizationApi\Model\CreateAssetFromFileInterface;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;

class MediaTest extends TestCase
{
    private DirectoryList&MockObject $directoryList;
    private LoggerInterface&MockObject $log;
    private CreateAssetFromFileInterface&MockObject $createAssetFromFile;
    private SaveAssetsInterface&MockObject $saveAssets;
    private GetAssetsByPathsInterface&MockObject $getAssetsByPaths;
    private Media $component;

    /** Real, unique temp directory that holds the media root; removed after each test. */
    private string $sandbox;

    /** Stands in for the Magento media root, two levels inside the sandbox like pub/media. */
    private string $mediaRoot;

    protected function setUp(): void
    {
        $this->directoryList = $this->createMock(DirectoryList::class);
        $this->log = $this->createMock(LoggerInterface::class);
        $this->createAssetFromFile = $this->createMock(CreateAssetFromFileInterface::class);
        $this->saveAssets = $this->createMock(SaveAssetsInterface::class);
        $this->getAssetsByPaths = $this->createMock(GetAssetsByPathsInterface::class);

        $this->sandbox = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'configurator-media-' . uniqid('', true);
        $this->mediaRoot = $this->sandbox . DIRECTORY_SEPARATOR . 'pub' . DIRECTORY_SEPARATOR . 'media';
        mkdir($this->mediaRoot, 0777, true);
        $this->directoryList->method('getPath')->willReturn($this->mediaRoot);

        $this->component = new Media(
            $this->directoryList,
            $this->log,
            $this->createAssetFromFile,
            $this->saveAssets,
            $this->getAssetsByPaths
        );
    }

    protected function tearDown(): void
    {
        $this->removeTree($this->sandbox);
    }

    public function testRecordsErrorWhenNoMediaNodePresent(): void
    {
        // Empty source data -> nothing to process, surfaced as an error.
        $this->saveAssets->expects($this->never())->method('execute');

        $result = $this->execute([]);

        $this->assertFalse($result->isSuccessful());
        $this->assertNotEmpty($result->getErrors());
    }

    public function testDryRunCreatesDirectoryWithoutTouchingDisk(): void
    {
        // A folder node that does not yet exist on disk.
        $result = $this->execute(['wysiwyg' => []], true);

        $this->assertTrue($result->isSuccessful());
        $this->assertSame(1, $result->getCreated());
        // Dry-run must not actually create the directory.
        $this->assertDirectoryDoesNotExist($this->mediaRoot . DIRECTORY_SEPARATOR . 'wysiwyg');
    }

    public function testDryRunDownloadsNothingButRecordsIntent(): void
    {
        // A file item (numeric index) inside a folder; dry-run must not fetch it.
        $data = [
            'catalog' => [
                ['name' => 'logo.png', 'location' => 'http://example.test/logo.png'],
            ],
        ];

        $result = $this->execute($data, true);

        $this->assertTrue($result->isSuccessful());
        // One create for the parent folder + one for the would-be download.
        $this->assertSame(2, $result->getCreated());
        $this->assertFileDoesNotExist($this->mediaRoot . DIRECTORY_SEPARATOR . 'catalog' . DIRECTORY_SEPARATOR . 'logo.png');
    }

    public function testSkipsExistingDirectory(): void
    {
        // Pre-create the directory so the component sees it as already present.
        mkdir($this->mediaRoot . DIRECTORY_SEPARATOR . 'wysiwyg', 0777, true);

        $result = $this->execute(['wysiwyg' => []], true);

        $this->assertTrue($result->isSuccessful());
        $this->assertSame(0, $result->getCreated());
        $this->assertSame(1, $result->getSkipped());
    }

    public function testSkipsExistingFile(): void
    {
        // Pre-create both the folder and the target file.
        $dir = $this->mediaRoot . DIRECTORY_SEPARATOR . 'catalog';
        mkdir($dir, 0777, true);
        file_put_contents($dir . DIRECTORY_SEPARATOR . 'logo.png', 'already here');

        $data = [
            'catalog' => [
                ['name' => 'logo.png', 'location' => 'http://example.test/logo.png'],
            ],
        ];

        $result = $this->execute($data, true);

        $this->assertTrue($result->isSuccessful());
        $this->assertSame(0, $result->getCreated());
        // The pre-existing folder and the pre-existing file are both skipped.
        $this->assertSame(2, $result->getSkipped());
    }

    public function testFileItemWithoutNameIsSkippedQuietly(): void
    {
        // A numeric child lacking a "name" key throws internally and is logged,
        // never persisted; the run still completes successfully.
        $this->log->expects($this->atLeastOnce())->method('logError');
        $this->saveAssets->expects($this->never())->method('execute');

        $data = [
            'catalog' => [
                ['location' => 'http://example.test/logo.png'],
            ],
        ];

        $result = $this->execute($data, true);

        $this->assertTrue($result->isSuccessful());
        $this->assertSame(0, $result->getSkipped());
    }

    public function testFileItemWithoutLocationIsSkippedQuietly(): void
    {
        // A numeric child lacking a "location" key is logged and not downloaded.
        $this->log->expects($this->atLeastOnce())->method('logError');
        $this->saveAssets->expects($this->never())->method('execute');

        $data = [
            'catalog' => [
                ['name' => 'logo.png'],
            ],
        ];

        $result = $this->execute($data, true);

        $this->assertTrue($result->isSuccessful());
    }

    public function testDownloadsFileIntoMediaFolder(): void
    {
        $source = $this->createSourceFile('image bytes');

        $result = $this->execute(['catalog' => [['name' => 'logo.png', 'location' => $source]]]);

        $this->assertTrue($result->isSuccessful());
        $this->assertStringEqualsFile($this->mediaPath('catalog/logo.png'), 'image bytes');
    }

    public function testRejectsFileNameThatLeavesMediaFolder(): void
    {
        $source = $this->createSourceFile('<?php echo "pwned";');

        $result = $this->execute(['catalog' => [['name' => '../../escaped.php', 'location' => $source]]]);

        $this->assertFalse($result->isSuccessful());
        // catalog/../../escaped.php from pub/media lands in pub/.
        $escaped = $this->sandbox . DIRECTORY_SEPARATOR . 'pub' . DIRECTORY_SEPARATOR . 'escaped.php';
        $this->assertFileDoesNotExist($escaped);
    }

    public function testRejectsFolderNameThatLeavesMediaFolder(): void
    {
        $source = $this->createSourceFile('<?php echo "pwned";');

        $result = $this->execute(['../escaped' => [['name' => 'file.php', 'location' => $source]]]);

        $this->assertFalse($result->isSuccessful());
        $escapedDir = $this->sandbox . DIRECTORY_SEPARATOR . 'pub' . DIRECTORY_SEPARATOR . 'escaped';
        $this->assertDirectoryDoesNotExist($escapedDir);
    }

    public function testRejectsFileNameContainingDirectorySeparator(): void
    {
        $source = $this->createSourceFile('image bytes');
        mkdir($this->mediaPath('catalog/sub'), 0777, true);

        $result = $this->execute(['catalog' => [['name' => 'sub/logo.png', 'location' => $source]]]);

        $this->assertFalse($result->isSuccessful());
        $this->assertFileDoesNotExist($this->mediaPath('catalog/sub/logo.png'));
    }

    public function testRefusesToWriteThroughSymlinkedDestination(): void
    {
        // A dangling symlink at the destination does not "exist", so without a check
        // the download would be written wherever the link points.
        $source = $this->createSourceFile('<?php echo "pwned";');
        $outside = $this->sandbox . DIRECTORY_SEPARATOR . 'outside.php';
        mkdir($this->mediaPath('catalog'), 0777, true);
        symlink($outside, $this->mediaPath('catalog/logo.png'));

        $result = $this->execute(['catalog' => [['name' => 'logo.png', 'location' => $source]]]);

        $this->assertFalse($result->isSuccessful());
        $this->assertFileDoesNotExist($outside);
    }

    public function testDryRunRejectsNameThatLeavesMediaFolder(): void
    {
        $result = $this->execute(['catalog' => [['name' => '../x.php', 'location' => 'http://example.test/x']]], true);

        $this->assertFalse($result->isSuccessful());
    }

    /**
     * @param array $data full parsed source (iterated directly by the component)
     */
    private function execute(
        array $data,
        bool $dryRun = false,
        ComponentMode $mode = ComponentMode::Create
    ): ComponentResult {
        $context = new ComponentContext('test.yaml', $mode, 'test', $dryRun, static fn (): array => $data);

        return $this->component->execute($context);
    }

    private function createSourceFile(string $contents): string
    {
        $path = $this->sandbox . DIRECTORY_SEPARATOR . 'source-' . uniqid('', true);
        file_put_contents($path, $contents);

        return $path;
    }

    private function mediaPath(string $relative): string
    {
        return $this->mediaRoot . DIRECTORY_SEPARATOR . str_replace('/', DIRECTORY_SEPARATOR, $relative);
    }

    private function removeTree(string $path): void
    {
        if (!is_dir($path)) {
            return;
        }

        $items = scandir($path) ?: [];
        foreach ($items as $item) {
            if ($item === '.' || $item === '..') {
                continue;
            }

            $full = $path . DIRECTORY_SEPARATOR . $item;
            if (is_dir($full)) {
                $this->removeTree($full);
            } else {
                unlink($full);
            }
        }

        rmdir($path);
    }
}
