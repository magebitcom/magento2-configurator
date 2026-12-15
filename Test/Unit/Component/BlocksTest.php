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
use Magebit\Configurator\Api\VersionManagementInterface;
use Magebit\Configurator\Component\Blocks;
use Magebit\Configurator\Model\ComponentContext;
use Magebit\Configurator\Model\ComponentResult;
use Magebit\Configurator\Model\Export\ExportContext;
use Magebit\Configurator\Model\Reconciliation\ReconciliationGate;
use Magento\Cms\Api\BlockRepositoryInterface;
use Magento\Cms\Api\Data\BlockInterfaceFactory;
use Magento\Cms\Model\Block;
use Magento\Cms\Model\ResourceModel\Block\Collection;
use Magento\Cms\Model\ResourceModel\Block\CollectionFactory as BlockCollectionFactory;
use Magento\Framework\App\Filesystem\DirectoryList;
use Magento\Framework\Escaper;
use Magento\Framework\ObjectManagerInterface;
use Magento\Store\Model\ResourceModel\Store as StoreResource;
use Magento\Store\Model\Store;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Filesystem\Filesystem;
use Magebit\Configurator\Test\Unit\Double\BlockStub;

class BlocksTest extends TestCase
{
    private BlockInterfaceFactory&MockObject $blockFactory;
    private BlockRepositoryInterface&MockObject $blockRepository;
    private Store&MockObject $storeManager;
    private LoggerInterface&MockObject $log;
    private Filesystem&MockObject $filesystem;
    private Escaper&MockObject $escaper;
    private ObjectManagerInterface&MockObject $objectManager;
    private VersionManagementInterface&MockObject $versionManagement;
    private BlockCollectionFactory&MockObject $blockCollectionFactory;
    private StoreResource&MockObject $storeResource;
    private DirectoryList&MockObject $directoryList;
    private string $root;
    private Blocks $component;

    protected function setUp(): void
    {
        $this->blockFactory = $this->getMockBuilder(BlockInterfaceFactory::class)
            ->disableOriginalConstructor()
            ->onlyMethods(['create'])
            ->getMock();
        $this->blockRepository = $this->createMock(BlockRepositoryInterface::class);
        $this->storeManager = $this->createMock(Store::class);
        $this->log = $this->createMock(LoggerInterface::class);
        $this->filesystem = $this->createMock(Filesystem::class);
        $this->escaper = $this->createMock(Escaper::class);
        $this->objectManager = $this->createMock(ObjectManagerInterface::class);
        $this->blockCollectionFactory = $this->getMockBuilder(BlockCollectionFactory::class)
            ->disableOriginalConstructor()
            ->onlyMethods(['create'])
            ->getMock();
        $this->storeResource = $this->createMock(StoreResource::class);
        // Content files resolve against the Magento root; point it at the temp dir.
        $this->root = sys_get_temp_dir();
        $this->directoryList = $this->createMock(DirectoryList::class);
        $this->directoryList->method('getRoot')->willReturn($this->root);

        // Real gate over a version store that reports "not newer" by default.
        $this->versionManagement = $this->createMock(VersionManagementInterface::class);
        $this->versionManagement->method('isNewVersion')->willReturn(false);
        $gate = new ReconciliationGate($this->versionManagement, $this->log);

        $this->component = new Blocks(
            $this->blockFactory,
            $this->blockRepository,
            $this->storeManager,
            $this->log,
            $this->filesystem,
            $this->escaper,
            $gate,
            $this->objectManager,
            $this->blockCollectionFactory,
            $this->storeResource,
            $this->directoryList
        );
    }

    public function testCreatesBlockWhenItDoesNotExist(): void
    {
        // Empty collection -> no existing block -> create path.
        $collection = $this->givenCollection([]);
        $newBlock = $this->givenBlockMock();
        $this->blockCollectionFactory->method('create')->willReturn($collection);
        $this->blockFactory->method('create')->willReturn($newBlock);

        $newBlock->expects($this->once())->method('setIdentifier')->with('my-block');
        $this->blockRepository->expects($this->once())->method('save')->with($newBlock);

        $result = $this->execute([
            'my-block' => ['block' => [['title' => 'Hello', 'content' => 'World']]],
        ]);

        $this->assertTrue($result->isSuccessful());
        $this->assertSame(1, $result->getCreated());
        $this->assertSame(0, $result->getUpdated());
    }

    public function testCreateModeProtectsExistingBlock(): void
    {
        // One existing block, no stores -> getBlockToProcess returns it. Create
        // mode with no version bump must skip it without saving.
        $existing = $this->givenBlockMock(['title' => 'Old']);
        $collection = $this->givenCollection([$existing]);

        $this->blockCollectionFactory->method('create')->willReturn($collection);

        $this->blockRepository->expects($this->never())->method('save');

        $result = $this->execute([
            'my-block' => ['block' => [['title' => 'New title']]],
        ]);

        $this->assertTrue($result->isSuccessful());
        $this->assertSame(0, $result->getCreated());
        $this->assertSame(1, $result->getSkipped());
    }

    public function testMaintainModeUpdatesExistingChangedBlock(): void
    {
        // Existing block whose title differs -> maintain mode updates and saves.
        $existing = $this->givenBlockMock(['title' => 'Old']);
        $collection = $this->givenCollection([$existing]);

        $this->blockCollectionFactory->method('create')->willReturn($collection);

        $existing->expects($this->atLeastOnce())->method('setData');
        $this->blockRepository->expects($this->once())->method('save')->with($existing);

        $result = $this->execute([
            'my-block' => ['block' => [['title' => 'New title']]],
        ], false, ComponentMode::Maintain);

        $this->assertTrue($result->isSuccessful());
        $this->assertSame(0, $result->getCreated());
        $this->assertSame(1, $result->getUpdated());
    }

    public function testSaveKeepsThePerStoreBlockOnItsOwnStores(): void
    {
        // BlockRepository::save() replaces an empty store_id with the current (default) store view, so
        // the block's own stores must be in store_id, not only in `stores`.
        $existing = $this->givenBlockMock(['title' => 'Old']);
        $collection = $this->givenCollection([$existing]);
        $this->blockCollectionFactory->method('create')->willReturn($collection);
        $this->storeResource->expects($this->atLeastOnce())->method('load')
            ->with($this->storeManager, 'be', 'code');
        $this->storeManager->method('getId')->willReturn(5);

        $existing->expects($this->once())->method('setStores')->with([5]);
        $existing->expects($this->once())->method('setStoreId')->with([5]);
        $this->blockRepository->expects($this->once())->method('save')->with($existing);

        $this->execute([
            'my-block' => ['block' => [['title' => 'New title', 'stores' => ['be']]]],
        ], false, ComponentMode::Maintain);
    }

    public function testSaveKeepsADefaultScopeBlockOnAllStoreViews(): void
    {
        $existing = $this->givenBlockMock(['title' => 'Old']);
        $collection = $this->givenCollection([$existing]);
        $this->blockCollectionFactory->method('create')->willReturn($collection);

        $existing->expects($this->once())->method('setStores')->with([Store::DEFAULT_STORE_ID]);
        $existing->expects($this->once())->method('setStoreId')->with([Store::DEFAULT_STORE_ID]);
        $this->blockRepository->expects($this->once())->method('save')->with($existing);

        $this->execute([
            'my-block' => ['block' => [['title' => 'New title']]],
        ], false, ComponentMode::Maintain);
    }

    public function testMaintainModeSkipsUnchangedBlock(): void
    {
        // Existing block already matching the config -> no field differs -> no save,
        // and since the block is neither created nor updated nothing is recorded.
        $existing = $this->givenBlockMock(['title' => 'Same']);
        $collection = $this->givenCollection([$existing]);

        $this->blockCollectionFactory->method('create')->willReturn($collection);

        $this->blockRepository->expects($this->never())->method('save');

        $result = $this->execute([
            'my-block' => ['block' => [['title' => 'Same']]],
        ], false, ComponentMode::Maintain);

        $this->assertTrue($result->isSuccessful());
        $this->assertSame(0, $result->getCreated());
        $this->assertSame(0, $result->getUpdated());
    }

    public function testCreateModeVersionBumpForcesUpdate(): void
    {
        // Existing block + a newer declared version -> the gate forces an update
        // even in create mode.
        $this->versionManagement = $this->createMock(VersionManagementInterface::class);
        $this->versionManagement->method('isNewVersion')->willReturn(true);
        $gate = new ReconciliationGate($this->versionManagement, $this->log);
        $this->component = new Blocks(
            $this->blockFactory,
            $this->blockRepository,
            $this->storeManager,
            $this->log,
            $this->filesystem,
            $this->escaper,
            $gate,
            $this->objectManager,
            $this->blockCollectionFactory,
            $this->storeResource,
            $this->directoryList
        );

        $existing = $this->givenBlockMock(['title' => 'Old']);
        $collection = $this->givenCollection([$existing]);
        $this->blockCollectionFactory->method('create')->willReturn($collection);

        $this->blockRepository->expects($this->once())->method('save')->with($existing);

        $result = $this->execute([
            'my-block' => ['block' => [['title' => 'New', 'version' => 2]]],
        ]);

        $this->assertSame(1, $result->getUpdated());
    }

    public function testDryRunDoesNotPersist(): void
    {
        $collection = $this->givenCollection([]);
        $newBlock = $this->givenBlockMock();
        $this->blockCollectionFactory->method('create')->willReturn($collection);
        $this->blockFactory->method('create')->willReturn($newBlock);

        $this->blockRepository->expects($this->never())->method('save');

        $result = $this->execute([
            'my-block' => ['block' => [['title' => 'Hello']]],
        ], true);

        // Dry-run still records the intent to create.
        $this->assertSame(1, $result->getCreated());
    }

    public function testEmptySourceProcessesNothing(): void
    {
        // No identifiers in the source -> nothing loaded, nothing saved, clean run.
        $this->blockFactory->expects($this->never())->method('create');
        $this->blockCollectionFactory->expects($this->never())->method('create');
        $this->blockRepository->expects($this->never())->method('save');

        $result = $this->execute([]);

        $this->assertTrue($result->isSuccessful());
        $this->assertSame(0, $result->getCreated());
        $this->assertSame(0, $result->getUpdated());
        $this->assertSame(0, $result->getSkipped());
    }

    public function testExportAllWritesContentToSourceFile(): void
    {
        $block = $this->getMockBuilder(BlockStub::class)
            ->disableOriginalConstructor()
            ->onlyMethods(['getIdentifier', 'getTitle', 'getContent', 'getIsActive', 'getStoreId'])
            ->getMock();
        $block->method('getIdentifier')->willReturn('footer-links');
        $block->method('getTitle')->willReturn('Footer Links');
        $block->method('getContent')->willReturn('<p>links</p>');
        $block->method('getIsActive')->willReturn(1);
        $block->method('getStoreId')->willReturn([0]); // default scope -> no stores key

        $collection = $this->givenIterableCollection([$block]);
        $this->blockCollectionFactory->method('create')->willReturn($collection);

        // Full export + dry-run: content is referenced via `source:` (written to an
        // external .html file), never inlined; dry-run keeps the filesystem untouched.
        $out = $this->component->export(new ExportContext([], true, null, true));

        $this->assertArrayHasKey('footer-links', $out);
        $this->assertSame([
            'title' => 'Footer Links',
            'source' => 'app/etc/configurator/Blocks/content/footer-links.html',
            'is_active' => 1,
        ], $out['footer-links']['block'][0]);
        $this->assertArrayNotHasKey('content', $out['footer-links']['block'][0]);
        $this->assertArrayNotHasKey('stores', $out['footer-links']['block'][0]);
    }

    public function testExportAllResolvesStoreIdsThroughTheStoreResource(): void
    {
        $block = $this->getMockBuilder(BlockStub::class)
            ->disableOriginalConstructor()
            ->onlyMethods(['getIdentifier', 'getTitle', 'getContent', 'getIsActive', 'getStoreId'])
            ->getMock();
        $block->method('getIdentifier')->willReturn('footer-links');
        $block->method('getTitle')->willReturn('Footer Links');
        $block->method('getContent')->willReturn('<p>links</p>');
        $block->method('getIsActive')->willReturn(1);
        $block->method('getStoreId')->willReturn([0, 3]);
        $this->blockCollectionFactory->method('create')->willReturn($this->givenIterableCollection([$block]));

        // Store id 0 is the default scope and is never loaded; id 3 is loaded by the resource model.
        $this->storeResource->expects($this->once())->method('load')->with($this->storeManager, 3);
        $this->storeManager->method('getId')->willReturn(3);
        $this->storeManager->method('getCode')->willReturn('lv');

        $out = $this->component->export(new ExportContext([], true, null, true));

        $this->assertSame(['lv'], $out['footer-links']['block'][0]['stores']);
    }

    public function testExportAllSkipsBlockWhoseContentContainsPhp(): void
    {
        // Source files are run as PHP templates, so DB content with a PHP tag must
        // never be written into one: an admin edit would become code on the next run.
        $block = $this->givenExportBlock('footer-links', '<p>links</p><?php echo `id`; ?>');
        $collection = $this->givenIterableCollection([$block]);
        $this->blockCollectionFactory->method('create')->willReturn($collection);

        $this->log->expects($this->atLeastOnce())->method('logError');

        $out = $this->component->export(new ExportContext([], true, null, true));

        $this->assertArrayNotHasKey('footer-links', $out);
    }

    public function testExportAllSkipsBlockWhoseIdentifierLeavesContentFolder(): void
    {
        $block = $this->givenExportBlock('../../../../../pub/escaped', '<p>x</p>');
        $collection = $this->givenIterableCollection([$block]);
        $this->blockCollectionFactory->method('create')->willReturn($collection);

        $this->log->expects($this->atLeastOnce())->method('logError');

        $out = $this->component->export(new ExportContext([], true, null, true));

        $this->assertSame([], $out);
    }

    public function testRefreshTrackedSkipsSourceWhenDbContentContainsPhp(): void
    {
        $existing = $this->givenRefreshBlock('<?= `id` ?>');
        $collection = $this->givenCollection([$existing]);
        $this->blockCollectionFactory->method('create')->willReturn($collection);

        $this->log->expects($this->atLeastOnce())->method('logError');

        $tracked = [
            'tpl-block' => ['block' => [['source' => 'app/blocks/tpl-block.html', 'title' => 'Kept']]],
        ];

        $out = $this->component->export(new ExportContext($tracked, false, null, true));

        // Only the file write is refused; the entry still refreshes and keeps its source.
        $entry = $out['tpl-block']['block'][0];
        $this->assertSame('From DB', $entry['title']);
        $this->assertSame('app/blocks/tpl-block.html', $entry['source']);
        $this->assertArrayNotHasKey('content', $entry);
    }

    public function testRefreshTrackedDoesNotOverwritePhpTemplate(): void
    {
        // A source that is a PHP template holds code, not the rendered DB content;
        // writing the DB content over it would destroy the template.
        $dir = 'var/configurator-test-' . uniqid();
        $template = $this->root . '/' . $dir . '/tpl-block.phtml';
        mkdir(dirname($template), 0777, true);
        file_put_contents($template, '<?= $escaper->escapeHtml("hi") ?>');

        try {
            $existing = $this->givenRefreshBlock('hi');
            $collection = $this->givenCollection([$existing]);
            $this->blockCollectionFactory->method('create')->willReturn($collection);

            $this->log->expects($this->atLeastOnce())->method('logError');

            $tracked = ['tpl-block' => ['block' => [['source' => $dir . '/tpl-block.phtml']]]];
            $out = $this->component->export(new ExportContext($tracked, false));

            $this->assertStringEqualsFile($template, '<?= $escaper->escapeHtml("hi") ?>');
            $this->assertSame($dir . '/tpl-block.phtml', $out['tpl-block']['block'][0]['source']);
        } finally {
            unlink($template);
            rmdir(dirname($template));
        }
    }

    public function testExportAllRecordsRefusalOnTheContext(): void
    {
        $block = $this->givenExportBlock('footer-links', '<?php echo `id`; ?>');
        $collection = $this->givenIterableCollection([$block]);
        $this->blockCollectionFactory->method('create')->willReturn($collection);

        $context = new ExportContext([], true, null, true);
        $this->component->export($context);

        $this->assertNotEmpty($context->getErrors());
    }

    public function testExportAllSkipsBlockWhoseFolderIsASymlinkLeavingTheExportFolder(): void
    {
        $outside = sys_get_temp_dir() . '/configurator-outside-' . uniqid();
        mkdir($outside);
        $contentDir = $this->root . '/app/etc/configurator/Blocks/content';
        $createdDir = !is_dir($contentDir);
        if ($createdDir) {
            mkdir($contentDir, 0777, true);
        }
        $link = $contentDir . '/linked-' . uniqid();
        symlink($outside, $link);

        try {
            $block = $this->givenExportBlock(basename($link) . '/footer', '<p>x</p>');
            $collection = $this->givenIterableCollection([$block]);
            $this->blockCollectionFactory->method('create')->willReturn($collection);

            $context = new ExportContext([], true, null, false);
            $out = $this->component->export($context);

            $this->assertSame([], $out);
            $this->assertNotEmpty($context->getErrors());
            $this->assertFileDoesNotExist($outside . '/footer.html');
        } finally {
            if (file_exists($outside . '/footer.html')) {
                unlink($outside . '/footer.html');
            }
            unlink($link);
            rmdir($outside);
            if ($createdDir) {
                rmdir($contentDir);
            }
        }
    }

    public function testRefreshTrackedRefusesToWriteThroughSymlinkedSource(): void
    {
        $outside = sys_get_temp_dir() . '/configurator-outside-' . uniqid() . '.php';
        $dir = 'var/configurator-test-' . uniqid();
        mkdir($this->root . '/' . $dir, 0777, true);
        symlink($outside, $this->root . '/' . $dir . '/tpl-block.html');

        try {
            $existing = $this->givenRefreshBlock('<p>from db</p>');
            $collection = $this->givenCollection([$existing]);
            $this->blockCollectionFactory->method('create')->willReturn($collection);

            $context = new ExportContext(['tpl-block' => ['block' => [['source' => $dir . '/tpl-block.html']]]], false);
            $this->component->export($context);

            $this->assertNotEmpty($context->getErrors());
            $this->assertFileDoesNotExist($outside);
        } finally {
            if (file_exists($outside)) {
                unlink($outside);
            }
            unlink($this->root . '/' . $dir . '/tpl-block.html');
            rmdir($this->root . '/' . $dir);
        }
    }

    public function testRefreshTrackedRewritesOnlyTrackedIdentifiers(): void
    {
        // Refresh mode reads only the tracked identifier, re-pulling DB fields and
        // preserving structural keys (e.g. version) on the entry.
        $existing = $this->getMockBuilder(BlockStub::class)
            ->disableOriginalConstructor()
            ->onlyMethods(['getTitle', 'getContent', 'getIsActive', 'getStoreId'])
            ->getMock();
        $existing->method('getTitle')->willReturn('Refreshed Title');
        $existing->method('getContent')->willReturn('Refreshed content');
        $existing->method('getIsActive')->willReturn(0);
        $existing->method('getStoreId')->willReturn([0]);

        $collection = $this->givenCollection([$existing]);
        $this->blockCollectionFactory->method('create')->willReturn($collection);

        $tracked = [
            'my-block' => ['block' => [['title' => 'Stale', 'content' => 'old', 'version' => 5]]],
        ];

        $out = $this->component->export(new ExportContext($tracked, false));

        $this->assertArrayHasKey('my-block', $out);
        $entry = $out['my-block']['block'][0];
        $this->assertSame('Refreshed Title', $entry['title']);
        $this->assertSame('Refreshed content', $entry['content']);
        $this->assertSame(0, $entry['is_active']);
        // Structural (non-DB) key preserved.
        $this->assertSame(5, $entry['version']);
    }

    public function testRefreshTrackedWritesSourceTemplatedContentBack(): void
    {
        // A tracked entry using a `source` template gets the DB content written
        // to that file (not inlined) and the entry keeps the `source` key without
        // a `content` key.
        $existing = $this->getMockBuilder(BlockStub::class)
            ->disableOriginalConstructor()
            ->onlyMethods(['getTitle', 'getContent', 'getIsActive', 'getStoreId'])
            ->getMock();
        $existing->method('getTitle')->willReturn('Tpl Title');
        $existing->method('getContent')->willReturn('templated content');
        $existing->method('getIsActive')->willReturn(1);
        $existing->method('getStoreId')->willReturn([0]);

        $collection = $this->givenCollection([$existing]);
        $this->blockCollectionFactory->method('create')->willReturn($collection);

        $tracked = [
            'tpl-block' => ['block' => [['source' => 'app/blocks/tpl-block.phtml']]],
        ];

        // Dry-run so writeSourceContent does not touch the filesystem.
        $out = $this->component->export(new ExportContext($tracked, false, null, true));

        $entry = $out['tpl-block']['block'][0];
        $this->assertSame('Tpl Title', $entry['title']);
        $this->assertSame('app/blocks/tpl-block.phtml', $entry['source']);
        $this->assertArrayNotHasKey('content', $entry);
    }

    public function testRefreshTrackedKeepsDefinitionWhenBlockMissing(): void
    {
        // No matching DB block -> the tracked definition is returned unchanged.
        $empty = $this->givenCollection([]);
        $this->blockCollectionFactory->method('create')->willReturn($empty);

        $tracked = [
            'gone' => ['block' => [['title' => 'Stays', 'content' => 'as-is']]],
        ];

        $out = $this->component->export(new ExportContext($tracked, false));

        $this->assertSame($tracked['gone'], $out['gone']);
    }

    public function testRemoveDeletesExistingBlock(): void
    {
        // `remove: true` on an existing block deletes it (in either mode) without
        // going through the create/update path.
        $existing = $this->givenBlockMock(['title' => 'Old']);
        $collection = $this->givenCollection([$existing]);
        $this->blockCollectionFactory->method('create')->willReturn($collection);

        $this->blockRepository->expects($this->never())->method('save');
        $this->blockRepository->expects($this->once())->method('deleteById')->with(1);

        $result = $this->execute([
            'my-block' => ['block' => [['remove' => true]]],
        ]);

        $this->assertTrue($result->isSuccessful());
        $this->assertSame(1, $result->getRemoved());
        $this->assertSame(0, $result->getCreated());
    }

    public function testRemoveSkipsWhenBlockAbsent(): void
    {
        // `remove: true` on a block that does not exist is idempotent: skip, no delete.
        $collection = $this->givenCollection([]);
        $this->blockCollectionFactory->method('create')->willReturn($collection);

        $this->blockRepository->expects($this->never())->method('deleteById');
        $this->blockRepository->expects($this->never())->method('save');

        $result = $this->execute([
            'my-block' => ['block' => [['remove' => true]]],
        ]);

        $this->assertTrue($result->isSuccessful());
        $this->assertSame(0, $result->getRemoved());
        $this->assertSame(1, $result->getSkipped());
    }

    public function testRemoveDryRunDoesNotDelete(): void
    {
        // Dry-run records the removal intent but performs no delete.
        $existing = $this->givenBlockMock(['title' => 'Old']);
        $collection = $this->givenCollection([$existing]);
        $this->blockCollectionFactory->method('create')->willReturn($collection);

        $this->blockRepository->expects($this->never())->method('deleteById');

        $result = $this->execute([
            'my-block' => ['block' => [['remove' => true]]],
        ], true);

        $this->assertSame(1, $result->getRemoved());
    }

    /**
     * @param array $blocks value of the source data (keyed by block identifier)
     */
    private function execute(
        array $blocks,
        bool $dryRun = false,
        ComponentMode $mode = ComponentMode::Create
    ): ComponentResult {
        $context = new ComponentContext(
            'test.yaml',
            $mode,
            'test',
            $dryRun,
            static fn (): array => $blocks
        );

        return $this->component->execute($context);
    }

    /**
     * A Block mock usable both as the new block and as an existing block. Given
     * field values back getData() so the diff logic resolves naturally; missing
     * keys return null (so every configured value is treated as a change).
     *
     * @param array<string, mixed> $data
     */
    private function givenBlockMock(array $data = []): Block&MockObject
    {
        $block = $this->getMockBuilder(BlockStub::class)
            ->disableOriginalConstructor()
            ->onlyMethods(['getData', 'getId', 'setData', 'setIdentifier', 'unsetData', 'setStoreId', 'setStores'])
            ->getMock();
        $block->method('getData')->willReturnCallback(
            static fn (string $key = '') => $data[$key] ?? null
        );
        $block->method('getId')->willReturn(1);
        $block->method('setData')->willReturnSelf();
        $block->method('setIdentifier')->willReturnSelf();
        $block->method('setStoreId')->willReturnSelf();
        $block->method('unsetData')->willReturnSelf();
        $block->method('setStores')->willReturnSelf();

        return $block;
    }

    /**
     * Build a Collection mock seeded with the given items: count() reflects size
     * and getFirstItem() returns the first item (used by getBlockToProcess()).
     *
     * @param array<int, Block&MockObject> $items
     */
    private function givenExportBlock(string $identifier, string $content): Block&MockObject
    {
        $block = $this->getMockBuilder(BlockStub::class)
            ->disableOriginalConstructor()
            ->onlyMethods(['getIdentifier', 'getTitle', 'getContent', 'getIsActive', 'getStoreId'])
            ->getMock();
        $block->method('getIdentifier')->willReturn($identifier);
        $block->method('getTitle')->willReturn('Title');
        $block->method('getContent')->willReturn($content);
        $block->method('getIsActive')->willReturn(1);
        $block->method('getStoreId')->willReturn([0]);

        return $block;
    }

    private function givenRefreshBlock(string $content): Block&MockObject
    {
        $block = $this->getMockBuilder(BlockStub::class)
            ->disableOriginalConstructor()
            ->onlyMethods(['getTitle', 'getContent', 'getIsActive', 'getStoreId'])
            ->getMock();
        $block->method('getTitle')->willReturn('From DB');
        $block->method('getContent')->willReturn($content);
        $block->method('getIsActive')->willReturn(1);
        $block->method('getStoreId')->willReturn([0]);

        return $block;
    }

    private function givenCollection(array $items): Collection&MockObject
    {
        $collection = $this->createMock(Collection::class);
        $collection->method('addFieldToFilter')->willReturnSelf();
        $collection->method('addStoreFilter')->willReturnSelf();
        $collection->method('count')->willReturn(count($items));
        $collection->method('getFirstItem')->willReturn($items[0] ?? $this->createMock(Block::class));

        return $collection;
    }

    /**
     * An iterable Collection mock (for exportAll(), which foreach-iterates it).
     *
     * @param array<int, Block&MockObject> $items
     */
    private function givenIterableCollection(array $items): Collection&MockObject
    {
        $collection = $this->createMock(Collection::class);
        $collection->method('addFieldToFilter')->willReturnSelf();
        $collection->method('getIterator')->willReturn(new \ArrayIterator($items));

        return $collection;
    }
}
