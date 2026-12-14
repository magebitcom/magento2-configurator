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
use Magebit\Configurator\Component\Rewrites;
use Magebit\Configurator\Model\ComponentContext;
use Magebit\Configurator\Model\ComponentResult;
use Magebit\Configurator\Model\Export\ExportContext;
use Magebit\Configurator\Model\Reconciliation\ReconciliationGate;
use Magento\UrlRewrite\Model\ResourceModel\UrlRewriteCollection as Collection;
use Magento\UrlRewrite\Model\ResourceModel\UrlRewrite as UrlRewriteResource;
use Magento\UrlRewrite\Model\ResourceModel\UrlRewriteCollectionFactory;
use Magento\UrlRewrite\Model\UrlRewrite;
use Magento\UrlRewrite\Model\UrlRewriteFactory;
use Magento\UrlRewrite\Model\UrlPersistInterface;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Magebit\Configurator\Test\Unit\Double\UrlRewriteStub;

class RewritesTest extends TestCase
{
    private UrlPersistInterface&MockObject $urlPersist;
    private UrlRewriteFactory&MockObject $urlRewriteFactory;
    private UrlRewriteResource&MockObject $urlRewriteResource;
    private UrlRewriteCollectionFactory&MockObject $collectionFactory;
    private LoggerInterface&MockObject $log;
    private Rewrites $component;

    protected function setUp(): void
    {
        $this->urlPersist = $this->createMock(UrlPersistInterface::class);
        $this->urlRewriteFactory = $this->getMockBuilder(UrlRewriteFactory::class)
            ->disableOriginalConstructor()
            ->onlyMethods(['create'])
            ->getMock();
        $this->urlRewriteResource = $this->createMock(UrlRewriteResource::class);
        $this->collectionFactory = $this->getMockBuilder(UrlRewriteCollectionFactory::class)
            ->disableOriginalConstructor()
            ->onlyMethods(['create'])
            ->getMock();
        $this->log = $this->createMock(LoggerInterface::class);

        // Real gate over a version store that always reports "not newer".
        $this->component = $this->makeComponent(false);
    }

    public function testCreatesRewriteWhenItDoesNotExist(): void
    {
        $this->givenStoredRewrite(null);
        $rewrite = $this->givenNewRewrite();

        $this->urlRewriteResource->expects($this->once())->method('save')->with($rewrite);

        $result = $this->execute($this->sampleSource());

        $this->assertTrue($result->isSuccessful());
        $this->assertSame(1, $result->getCreated());
        $this->assertSame(0, $result->getUpdated());
    }

    public function testCreatedRewriteHasCustomEntityType(): void
    {
        $this->givenStoredRewrite(null);
        $rewrite = $this->givenNewRewrite();

        $rewrite->expects($this->once())->method('setEntityType')->with('custom')->willReturnSelf();
        $this->urlRewriteResource->expects($this->once())->method('save')->with($rewrite);

        $this->execute($this->sampleSource());
    }

    public function testCreateModeProtectsExistingRewrite(): void
    {
        $this->givenStoredRewrite($this->storedRewrite(['target_path' => 'cms/page/view/page_id/9']));

        $this->urlRewriteResource->expects($this->never())->method('save');

        $result = $this->execute($this->sampleSource());

        $this->assertSame(0, $result->getCreated());
        $this->assertSame(1, $result->getSkipped());
        $this->assertTrue($result->isSuccessful());
    }

    public function testMaintainModeUpdatesExistingRewrite(): void
    {
        $existing = $this->storedRewrite(['target_path' => 'cms/page/view/page_id/9']);
        $this->givenStoredRewrite($existing);

        $this->urlRewriteResource->expects($this->once())->method('save')->with($existing);

        $result = $this->execute($this->sampleSource(), false, ComponentMode::Maintain);

        $this->assertSame(0, $result->getCreated());
        $this->assertSame(1, $result->getUpdated());
        $this->assertTrue($result->isSuccessful());
    }

    public function testMaintainModeUpdatesChangedRewrite(): void
    {
        $existing = $this->storedRewrite(['description' => 'Old description']);
        $this->givenStoredRewrite($existing);

        $this->urlRewriteResource->expects($this->once())->method('save')->with($existing);

        $result = $this->execute($this->sampleSource(), false, ComponentMode::Maintain);

        $this->assertSame(1, $result->getUpdated());
    }

    public function testMaintainModeSkipsUnchangedRewrite(): void
    {
        $this->givenStoredRewrite($this->storedRewrite([]));

        $this->urlRewriteResource->expects($this->never())->method('save');

        $result = $this->execute($this->sampleSource(), false, ComponentMode::Maintain);

        $this->assertSame(1, $result->getSkipped());
        $this->assertSame(0, $result->getUpdated());
        $this->assertTrue($result->isSuccessful());
    }

    public function testUnchangedComparisonIgnoresScalarTypes(): void
    {
        // The database hands back an int redirect type; the CSV always carries strings.
        $this->givenStoredRewrite($this->storedRewrite(['redirect_type' => 301]));

        $this->urlRewriteResource->expects($this->never())->method('save');

        $result = $this->execute($this->sampleSource(), false, ComponentMode::Maintain);

        $this->assertSame(1, $result->getSkipped());
    }

    public function testUnchangedRewriteWithoutEntityTypeIsSaved(): void
    {
        $existing = $this->storedRewrite(['entity_type' => '']);
        $this->givenStoredRewrite($existing);

        $existing->expects($this->once())->method('setEntityType')->with('custom')->willReturnSelf();
        $this->urlRewriteResource->expects($this->once())->method('save')->with($existing);

        $result = $this->execute($this->sampleSource(), false, ComponentMode::Maintain);

        $this->assertSame(1, $result->getUpdated());
    }

    public function testUpdateFillsEmptyEntityType(): void
    {
        $existing = $this->storedRewrite(['entity_type' => null, 'target_path' => 'cms/page/view/page_id/9']);
        $this->givenStoredRewrite($existing);

        $existing->expects($this->once())->method('setEntityType')->with('custom')->willReturnSelf();
        $this->urlRewriteResource->expects($this->once())->method('save')->with($existing);

        $this->execute($this->sampleSource(), false, ComponentMode::Maintain);
    }

    public function testExistingTypedRewriteKeepsItsEntityType(): void
    {
        $existing = $this->storedRewrite(['entity_type' => 'product', 'target_path' => 'catalog/product/view/id/9']);
        $this->givenStoredRewrite($existing);

        $existing->expects($this->never())->method('setEntityType');
        $this->urlRewriteResource->expects($this->once())->method('save')->with($existing);

        $this->execute($this->sampleSource(), false, ComponentMode::Maintain);
    }

    public function testDryRunReportsUnchangedRewriteAsSkipped(): void
    {
        $this->givenStoredRewrite($this->storedRewrite([]));

        $this->urlRewriteResource->expects($this->never())->method('save');

        $result = $this->execute($this->sampleSource(), true, ComponentMode::Maintain);

        $this->assertSame(1, $result->getSkipped());
        $this->assertSame(0, $result->getUpdated());
    }

    public function testExistingRewriteIsLoadedOnce(): void
    {
        $collection = $this->collectionReturning($this->storedRewrite(['target_path' => 'cms/page/view/page_id/9']));
        $this->collectionFactory->expects($this->once())->method('create')->willReturn($collection);

        $this->execute($this->sampleSource(), false, ComponentMode::Maintain);
    }

    public function testVersionBumpForcesUpdateInCreateMode(): void
    {
        // A declared, newer per-row version forces an update of an existing
        // rewrite even in create mode (see ReconciliationGate::decide). The
        // version is read from the CSV `version` column, forwarded to the gate,
        // and committed after a successful save.
        $versionManagement = $this->createMock(VersionManagementInterface::class);
        $versionManagement->method('isNewVersion')->willReturn(true);
        $this->component = new Rewrites(
            $this->urlPersist,
            $this->urlRewriteFactory,
            $this->urlRewriteResource,
            $this->log,
            new ReconciliationGate($versionManagement, $this->log),
            $this->collectionFactory
        );

        $existing = $this->storedRewrite(['target_path' => 'cms/page/view/page_id/9']);
        $this->givenStoredRewrite($existing);

        // Version bump -> the existing rewrite is updated and persisted, then its
        // version is committed under the scope-qualified id.
        $this->urlRewriteResource->expects($this->once())->method('save')->with($existing);
        $versionManagement->expects($this->once())
            ->method('setVersion')
            ->with('rewrites_about-us_1', 5);

        $result = $this->execute([
            ['requestPath', 'targetPath', 'redirectType', 'storeId', 'description', 'version'],
            ['about-us', 'cms/page/view/page_id/2', '301', '1', 'About us redirect', '5'],
        ], false, ComponentMode::Create);

        $this->assertSame(1, $result->getUpdated());
        $this->assertSame(0, $result->getSkipped());
    }

    public function testUnchangedRewriteStillRecordsItsDeclaredVersion(): void
    {
        // Skipping an unchanged rewrite must still store its declared version, or a
        // later manual edit looks like a stale entity to the next create-mode run.
        $versionManagement = $this->createMock(VersionManagementInterface::class);
        $versionManagement->method('isNewVersion')->willReturn(true);
        $this->component = new Rewrites(
            $this->urlPersist,
            $this->urlRewriteFactory,
            $this->urlRewriteResource,
            $this->log,
            new ReconciliationGate($versionManagement, $this->log),
            $this->collectionFactory
        );
        $this->givenStoredRewrite($this->storedRewrite([]));

        $this->urlRewriteResource->expects($this->never())->method('save');
        $versionManagement->expects($this->once())
            ->method('setVersion')
            ->with('rewrites_about-us_1', 5);

        $result = $this->execute([
            ['requestPath', 'targetPath', 'redirectType', 'storeId', 'description', 'version'],
            ['about-us', 'cms/page/view/page_id/2', '301', '1', 'About us redirect', '5'],
        ], false, ComponentMode::Maintain);

        $this->assertSame(1, $result->getSkipped());
    }

    public function testUnchangedRewriteDoesNotRewriteAnUpToDateVersion(): void
    {
        // The stored version is already current (or newer): no version write on every run,
        // and a lower declared version never replaces a higher stored one.
        $versionManagement = $this->createMock(VersionManagementInterface::class);
        $versionManagement->method('isNewVersion')->willReturn(false);
        $this->component = new Rewrites(
            $this->urlPersist,
            $this->urlRewriteFactory,
            $this->urlRewriteResource,
            $this->log,
            new ReconciliationGate($versionManagement, $this->log),
            $this->collectionFactory
        );
        $this->givenStoredRewrite($this->storedRewrite([]));

        $this->urlRewriteResource->expects($this->never())->method('save');
        $versionManagement->expects($this->never())->method('setVersion');

        $result = $this->execute([
            ['requestPath', 'targetPath', 'redirectType', 'storeId', 'description', 'version'],
            ['about-us', 'cms/page/view/page_id/2', '301', '1', 'About us redirect', '3'],
        ], false, ComponentMode::Maintain);

        $this->assertSame(1, $result->getSkipped());
    }

    public function testDryRunRecordsIntentWithoutSaving(): void
    {
        $this->givenStoredRewrite(null);
        $this->givenNewRewrite();

        $this->urlRewriteResource->expects($this->never())->method('save');

        $result = $this->execute($this->sampleSource(), true);

        // Intent is recorded as a create, but nothing is persisted.
        $this->assertSame(1, $result->getCreated());
        $this->assertTrue($result->isSuccessful());
    }

    public function testRecordsErrorWhenNoRowData(): void
    {
        $this->collectionFactory->expects($this->never())->method('create');
        $this->urlRewriteResource->expects($this->never())->method('save');

        // Empty data array -> $data[0] not set -> error, no processing.
        $result = $this->execute([]);

        $this->assertFalse($result->isSuccessful());
        $this->assertNotEmpty($result->getErrors());
    }

    public function testRowMissingRequestPathIsLoggedAndSkippedWithoutSaving(): void
    {
        // Header lacks the requestPath column, so no row yields a request path.
        $source = [
            ['targetPath', 'redirectType', 'storeId', 'description'],
            ['/cms/page', '301', '1', 'No request path'],
        ];

        $this->collectionFactory->expects($this->never())->method('create');
        $this->urlRewriteResource->expects($this->never())->method('save');
        $this->log->expects($this->atLeastOnce())
            ->method('logError')
            ->with(Rewrites::URL_REWRITE_REQUIRES_A_REQUEST_PATH_TO_BE_SET_MESSAGE);

        $result = $this->execute($source);

        // The row is skipped silently (logged only); the run itself stays successful.
        $this->assertTrue($result->isSuccessful());
        $this->assertSame(0, $result->getCreated());
        $this->assertSame(0, $result->getUpdated());
    }

    public function testRemoveDeletesExistingRewrite(): void
    {
        $existing = $this->storedRewrite([]);
        $this->givenStoredRewrite($existing);

        $this->urlRewriteResource->expects($this->once())->method('delete')->with($existing);
        $this->urlRewriteResource->expects($this->never())->method('save');

        $result = $this->execute($this->removeSource());

        $this->assertTrue($result->isSuccessful());
        $this->assertSame(1, $result->getRemoved());
        $this->assertSame(0, $result->getCreated());
        $this->assertSame(0, $result->getUpdated());
    }

    public function testRemoveAbsentRewriteIsSkipped(): void
    {
        $this->givenStoredRewrite(null);

        $this->urlRewriteResource->expects($this->never())->method('delete');
        $this->urlRewriteResource->expects($this->never())->method('save');

        $result = $this->execute($this->removeSource());

        $this->assertTrue($result->isSuccessful());
        $this->assertSame(0, $result->getRemoved());
        $this->assertSame(1, $result->getSkipped());
    }

    public function testRemoveDryRunRecordsIntentWithoutDeleting(): void
    {
        $this->givenStoredRewrite($this->storedRewrite([]));

        $this->urlRewriteResource->expects($this->never())->method('delete');
        $this->urlRewriteResource->expects($this->never())->method('save');

        $result = $this->execute($this->removeSource(), true);

        $this->assertTrue($result->isSuccessful());
        $this->assertSame(1, $result->getRemoved());
    }

    public function testExportFullDumpsEveryNonAutogeneratedRewrite(): void
    {
        $rewrite = $this->givenRewriteRecord([
            'request_path' => 'about-us',
            'target_path' => 'cms/page/view/page_id/2',
            'redirect_type' => '301',
            'store_id' => '1',
            'description' => 'About us redirect',
        ]);
        $this->givenExportCollection([$rewrite]);

        $out = $this->component->export(new ExportContext([], true));

        // Header row first, then one data row per rewrite.
        $this->assertCount(2, $out);
        $this->assertSame(
            ['requestPath', 'targetPath', 'redirectType', 'storeId', 'description'],
            $out[0]
        );
        $row = array_combine($out[0], $out[1]);
        $this->assertSame('about-us', $row['requestPath']);
        $this->assertSame('cms/page/view/page_id/2', $row['targetPath']);
        $this->assertSame('301', $row['redirectType']);
        $this->assertSame('1', $row['storeId']);
        $this->assertSame('About us redirect', $row['description']);
    }

    public function testExportFullAppliesRequestPathFilter(): void
    {
        $collection = $this->createMock(Collection::class);
        $collection->method('getIterator')->willReturn(new \ArrayIterator([]));
        // First filter pins to non-autogenerated rows; the filter prefix is a LIKE clause.
        $collection->expects($this->exactly(2))
            ->method('addFieldToFilter')
            ->willReturnSelf();
        $this->collectionFactory->method('create')->willReturn($collection);

        $out = $this->component->export(new ExportContext([], true, 'about'));

        // Only the header row survives an empty filtered collection.
        $this->assertCount(1, $out);
        $this->assertSame(
            ['requestPath', 'targetPath', 'redirectType', 'storeId', 'description'],
            $out[0]
        );
    }

    public function testExportRefreshRebuildsOnlyTrackedRewrites(): void
    {
        $existing = [
            ['requestPath', 'targetPath', 'redirectType', 'storeId', 'description'],
            ['about-us', 'cms/page/view/page_id/2', '301', '1', 'About'],
            ['gone', 'cms/page/view/page_id/9', '301', '1', 'Removed'],
        ];

        // Only about-us still exists in the DB, with a refreshed target.
        $rewrite = $this->givenRewriteRecord([
            'request_path' => 'about-us',
            'target_path' => 'cms/page/view/page_id/22',
            'redirect_type' => '302',
            'store_id' => '1',
            'description' => 'About refreshed',
            'id' => 7,
        ]);
        // First loadRewrite() returns the live record; second returns an empty (id 0) one.
        $missing = $this->givenRewriteRecord(['id' => 0]);
        $this->givenLoadResults([$rewrite, $missing]);

        $out = $this->component->export(new ExportContext($existing, false));

        $this->assertSame($existing[0], $out[0]);
        // Tracked + present -> rebuilt from current DB values, in the file's column order.
        $tracked = array_combine($out[0], $out[1]);
        $this->assertSame('about-us', $tracked['requestPath']);
        $this->assertSame('cms/page/view/page_id/22', $tracked['targetPath']);
        $this->assertSame('302', $tracked['redirectType']);
        $this->assertSame('About refreshed', $tracked['description']);
        // Tracked but no longer in the DB -> existing row preserved untouched.
        $this->assertSame(['gone', 'cms/page/view/page_id/9', '301', '1', 'Removed'], $out[2]);
    }

    public function testExportRefreshReturnsExistingWhenNoHeader(): void
    {
        $this->collectionFactory->expects($this->never())->method('create');

        // No header row -> nothing to refresh, return the input verbatim.
        $out = $this->component->export(new ExportContext([], false));

        $this->assertSame([], $out);
    }

    private function makeComponent(bool $newVersion): Rewrites
    {
        $versionManagement = $this->createMock(VersionManagementInterface::class);
        $versionManagement->method('isNewVersion')->willReturn($newVersion);

        return new Rewrites(
            $this->urlPersist,
            $this->urlRewriteFactory,
            $this->urlRewriteResource,
            $this->log,
            new ReconciliationGate($versionManagement, $this->log),
            $this->collectionFactory
        );
    }

    /**
     * @param array $rows full source override (list of rows, index 0 is the header)
     */
    private function execute(
        array $rows,
        bool $dryRun = false,
        ComponentMode $mode = ComponentMode::Create,
        ?int $version = null
    ): ComponentResult {
        $context = new ComponentContext(
            'test.yaml',
            $mode,
            'test',
            $dryRun,
            static fn (): array => $rows,
            $version
        );

        return $this->component->execute($context);
    }

    /**
     * A minimal two-row source (header + one rewrite).
     *
     * @return array
     */
    private function sampleSource(): array
    {
        return [
            ['requestPath', 'targetPath', 'redirectType', 'storeId', 'description'],
            ['about-us', 'cms/page/view/page_id/2', '301', '1', 'About us redirect'],
        ];
    }

    /**
     * A two-row source (header + one rewrite) carrying a truthy `remove` column.
     *
     * @return array
     */
    private function removeSource(): array
    {
        return [
            ['requestPath', 'targetPath', 'redirectType', 'storeId', 'description', 'remove'],
            ['about-us', 'cms/page/view/page_id/2', '301', '1', 'About us redirect', '1'],
        ];
    }

    /**
     * Build a UrlRewrite mock. UrlRewriteStub declares the magic request/target/
     * store/etc accessors as real methods, so they are mocked through onlyMethods()
     * next to getId().
     *
     * @param string[] $magicMethods
     */
    private function makeUrlRewriteMock(array $magicMethods = []): UrlRewrite&MockObject
    {
        return $this->getMockBuilder(UrlRewriteStub::class)
            ->disableOriginalConstructor()
            ->onlyMethods(array_merge(['getId'], $magicMethods))
            ->getMock();
    }

    /**
     * The set of magic setter methods used on the create/update path.
     *
     * @return string[]
     */
    private function setterMethods(): array
    {
        return [
            'setIsAutogenerated',
            'setStoreId',
            'setRequestPath',
            'setTargetPath',
            'setRedirectType',
            'setDescription',
            'setEntityType',
        ];
    }

    /**
     * The set of magic getter methods used when comparing or exporting a rewrite.
     *
     * @return string[]
     */
    private function getterMethods(): array
    {
        return [
            'getRequestPath',
            'getTargetPath',
            'getRedirectType',
            'getStoreId',
            'getDescription',
            'getEntityType',
        ];
    }

    /**
     * The model the UrlRewriteFactory hands out for a new rewrite: every setter is fluent.
     */
    private function givenNewRewrite(): UrlRewrite&MockObject
    {
        $rewrite = $this->makeUrlRewriteMock($this->setterMethods());
        foreach ($this->setterMethods() as $setter) {
            $rewrite->method($setter)->willReturnSelf();
        }
        $this->urlRewriteFactory->method('create')->willReturn($rewrite);

        return $rewrite;
    }

    /**
     * A stored rewrite matching sampleSource() unless $values overrides a field.
     * Setters are fluent, except setEntityType, which a test may set expectations on.
     *
     * @param array<string, mixed> $values
     */
    private function storedRewrite(array $values): UrlRewrite&MockObject
    {
        $values += [
            'request_path' => 'about-us',
            'target_path' => 'cms/page/view/page_id/2',
            'redirect_type' => '301',
            'store_id' => '1',
            'description' => 'About us redirect',
            'entity_type' => 'custom',
        ];
        $rewrite = $this->makeUrlRewriteMock(array_merge($this->setterMethods(), $this->getterMethods()));
        foreach ($this->setterMethods() as $setter) {
            if ($setter !== 'setEntityType') {
                $rewrite->method($setter)->willReturnSelf();
            }
        }
        $rewrite->method('getId')->willReturn(7);
        $rewrite->method('getRequestPath')->willReturn($values['request_path']);
        $rewrite->method('getTargetPath')->willReturn($values['target_path']);
        $rewrite->method('getRedirectType')->willReturn($values['redirect_type']);
        $rewrite->method('getStoreId')->willReturn($values['store_id']);
        $rewrite->method('getDescription')->willReturn($values['description']);
        $rewrite->method('getEntityType')->willReturn($values['entity_type']);

        return $rewrite;
    }

    /**
     * Wire the collection factory so the lookup by request path + store finds $existing,
     * or an empty model (no id) when it is null.
     */
    private function givenStoredRewrite(?UrlRewrite $existing): void
    {
        $this->collectionFactory->method('create')->willReturn($this->collectionReturning($existing));
    }

    private function collectionReturning(?UrlRewrite $existing): Collection&MockObject
    {
        $collection = $this->createMock(Collection::class);
        $collection->method('addFieldToFilter')->willReturnSelf();
        $collection->method('getFirstItem')->willReturn($existing ?? $this->givenRewriteRecord(['id' => null]));

        return $collection;
    }

    /**
     * A UrlRewrite record exposing the getter values used when building an export row.
     *
     * @param array<string, mixed> $values
     */
    private function givenRewriteRecord(array $values): UrlRewrite&MockObject
    {
        $rewrite = $this->makeUrlRewriteMock($this->getterMethods());
        $rewrite->method('getRequestPath')->willReturn($values['request_path'] ?? '');
        $rewrite->method('getTargetPath')->willReturn($values['target_path'] ?? '');
        $rewrite->method('getRedirectType')->willReturn($values['redirect_type'] ?? '');
        $rewrite->method('getStoreId')->willReturn($values['store_id'] ?? '');
        $rewrite->method('getDescription')->willReturn($values['description'] ?? '');
        $rewrite->method('getId')->willReturn($values['id'] ?? null);

        return $rewrite;
    }

    /**
     * Wire the collection factory so a full export iterates the given rewrites.
     *
     * @param array $rewrites
     */
    private function givenExportCollection(array $rewrites): void
    {
        $collection = $this->createMock(Collection::class);
        $collection->method('getIterator')->willReturn(new \ArrayIterator($rewrites));
        $collection->method('addFieldToFilter')->willReturnSelf();
        $this->collectionFactory->method('create')->willReturn($collection);
    }

    /**
     * Wire the collection factory so each loadRewrite() call (one collection per call)
     * returns the next record from getFirstItem() in sequence.
     *
     * @param UrlRewrite[] $records
     */
    private function givenLoadResults(array $records): void
    {
        $collections = [];
        foreach ($records as $record) {
            $collection = $this->createMock(Collection::class);
            $collection->method('addFieldToFilter')->willReturnSelf();
            $collection->method('getFirstItem')->willReturn($record);
            $collections[] = $collection;
        }

        $this->collectionFactory->method('create')->willReturnOnConsecutiveCalls(...$collections);
    }
}
