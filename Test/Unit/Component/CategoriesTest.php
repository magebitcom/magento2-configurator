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
use Magebit\Configurator\Component\Categories;
use Magebit\Configurator\Model\ComponentContext;
use Magebit\Configurator\Model\ComponentResult;
use Magebit\Configurator\Model\Export\ExportContext;
use Magebit\Configurator\Model\Reconciliation\ReconciliationGate;
use Magento\Catalog\Model\Category;
use Magento\Catalog\Model\CategoryFactory;
use Magento\Catalog\Model\ResourceModel\Category as CategoryResource;
use Magento\Catalog\Model\ResourceModel\Category\Collection as CategoryCollection;
use Magento\Catalog\Model\ResourceModel\Category\CollectionFactory as CategoryCollectionFactory;
use Magento\Cms\Model\BlockFactory;
use Magento\Cms\Model\ResourceModel\Block as BlockResource;
use Magento\Eav\Model\Entity\Type as EntityType;
use Magento\Framework\App\Filesystem\DirectoryList;
use Magento\Store\Model\Group;
use Magento\Store\Model\ResourceModel\Group\Collection as GroupCollection;
use Magento\Store\Model\ResourceModel\Group\CollectionFactory as GroupCollectionFactory;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;

class CategoriesTest extends TestCase
{
    private CategoryFactory&MockObject $categoryFactory;
    private DirectoryList&MockObject $dirList;
    private LoggerInterface&MockObject $log;
    private BlockFactory&MockObject $blockFactory;
    private BlockResource&MockObject $blockResource;
    private CategoryResource&MockObject $categoryResource;
    private CategoryCollectionFactory&MockObject $categoryCollectionFactory;
    private GroupCollectionFactory&MockObject $groupCollectionFactory;
    /** @var CategoryCollection[] collections the category collection factory hands out, in order */
    private array $categoryCollections = [];
    private Categories $component;

    protected function setUp(): void
    {
        $this->categoryFactory = $this->getMockBuilder(CategoryFactory::class)
            ->disableOriginalConstructor()
            ->onlyMethods(['create'])
            ->getMock();
        $this->dirList = $this->createMock(DirectoryList::class);
        $this->log = $this->createMock(LoggerInterface::class);
        $this->blockFactory = $this->getMockBuilder(BlockFactory::class)
            ->disableOriginalConstructor()
            ->onlyMethods(['create'])
            ->getMock();
        $this->blockResource = $this->createMock(BlockResource::class);
        $this->categoryResource = $this->createMock(CategoryResource::class);
        $entityType = $this->createMock(EntityType::class);
        $entityType->method('getDefaultAttributeSetId')->willReturn(3);
        $this->categoryResource->method('getEntityType')->willReturn($entityType);
        $this->categoryCollectionFactory = $this->getMockBuilder(CategoryCollectionFactory::class)
            ->disableOriginalConstructor()
            ->onlyMethods(['create'])
            ->getMock();
        $this->categoryCollectionFactory->method('create')->willReturnCallback(
            fn () => array_shift($this->categoryCollections)
        );
        $this->groupCollectionFactory = $this->getMockBuilder(GroupCollectionFactory::class)
            ->disableOriginalConstructor()
            ->onlyMethods(['create'])
            ->getMock();

        $versionManagement = $this->createMock(VersionManagementInterface::class);
        $versionManagement->method('isNewVersion')->willReturn(false);
        $gate = new ReconciliationGate($versionManagement, $this->log);

        $this->component = new Categories(
            $this->categoryFactory,
            $this->dirList,
            $this->log,
            $this->blockFactory,
            $this->blockResource,
            $this->categoryResource,
            $gate,
            $this->categoryCollectionFactory,
            $this->groupCollectionFactory
        );
    }

    public function testRecordsErrorWhenCategoriesNodeMissing(): void
    {
        $this->categoryResource->expects($this->never())->method('save');

        $result = $this->execute(['something_else' => []]);

        $this->assertFalse($result->isSuccessful());
        $this->assertNotEmpty($result->getErrors());
    }

    public function testRecordsErrorWhenStoreGroupNotFound(): void
    {
        // No matching store group -> getDefaultCategory throws -> error, no save.
        $this->givenStoreGroup(0, 2);
        $this->categoryResource->expects($this->never())->method('save');

        $result = $this->execute([
            'categories' => [
                ['store_group' => 'Nope', 'categories' => [['name' => 'Shirts']]],
            ],
        ]);

        $this->assertFalse($result->isSuccessful());
        $this->assertNotEmpty($result->getErrors());
    }

    public function testCreatesCategoryWhenItDoesNotExist(): void
    {
        $this->givenStoreGroup(1, 2);
        $root = $this->givenRootCategory(2);

        // The lookup of the configured child returns a brand new (id-less) category.
        $newCategory = $this->givenNewCategory();
        $this->givenChildLookupReturns($newCategory);

        $this->categoryFactory->method('create')->willReturn($root);
        $this->categoryResource->expects($this->once())->method('load')->with($root, 2);

        $this->categoryResource->expects($this->once())->method('save')->with($newCategory);

        $result = $this->execute([
            'categories' => [
                ['store_group' => 'Main Website Store', 'categories' => [['name' => 'Shirts']]],
            ],
        ]);

        $this->assertTrue($result->isSuccessful());
        $this->assertSame(1, $result->getCreated());
        $this->assertSame(0, $result->getUpdated());
    }

    public function testCreateModeProtectsExistingCategory(): void
    {
        $this->givenStoreGroup(1, 2);
        $root = $this->givenRootCategory(2);

        // The child already exists (has an id) -> create mode must skip, no save.
        $existing = $this->givenExistingCategory(55);
        $this->givenChildLookupReturns($existing);

        $this->categoryFactory->method('create')->willReturn($root);

        $this->categoryResource->expects($this->never())->method('save');

        $result = $this->execute([
            'categories' => [
                ['store_group' => 'Main Website Store', 'categories' => [['name' => 'Shirts']]],
            ],
        ]);

        $this->assertSame(0, $result->getCreated());
        $this->assertSame(1, $result->getSkipped());
    }

    public function testMaintainModeUpdatesExistingCategory(): void
    {
        $this->givenStoreGroup(1, 2);
        $root = $this->givenRootCategory(2);

        $existing = $this->givenExistingCategory(55);
        $this->givenChildLookupReturns($existing);

        $this->categoryFactory->method('create')->willReturn($root);

        $this->categoryResource->expects($this->once())->method('save')->with($existing);

        $result = $this->execute([
            'categories' => [
                ['store_group' => 'Main Website Store', 'categories' => [['name' => 'Shirts']]],
            ],
        ], false, ComponentMode::Maintain);

        $this->assertSame(0, $result->getCreated());
        $this->assertSame(1, $result->getUpdated());
    }

    public function testMaintainModeSkipsUnchangedCategory(): void
    {
        $this->givenStoreGroup(1, 2);
        $root = $this->givenRootCategory(2);

        // An existing category whose tracked fields already match the source.
        $existing = $this->createMock(Category::class);
        $existing->method('getId')->willReturn(55);
        $existing->method('getName')->willReturn('Shirts');
        $existing->method('getStoreId')->willReturn(0);
        $existing->method('getData')->willReturnCallback(
            static fn (string $field) => [
                'name' => 'Shirts',
                'is_active' => '1',
                'url_key' => 'shirts',
            ][$field] ?? null
        );
        $this->givenChildLookupReturns($existing);

        $this->categoryFactory->method('create')->willReturn($root);

        // Unchanged -> the gate skips and the resource model is never touched, so
        // no URL rewrite regeneration can occur.
        $this->categoryResource->expects($this->never())->method('save');

        $result = $this->execute([
            'categories' => [
                [
                    'store_group' => 'Main Website Store',
                    'categories' => [
                        ['name' => 'Shirts', 'is_active' => '1', 'url_key' => 'shirts'],
                    ],
                ],
            ],
        ], false, ComponentMode::Maintain);

        $this->assertSame(0, $result->getUpdated());
        $this->assertSame(1, $result->getSkipped());
    }

    public function testLocalImageResolvesAgainstTheMagentoRoot(): void
    {
        $this->givenStoreGroup(1, 2);
        $this->categoryFactory->method('create')->willReturn($this->givenRootCategory(2));
        $this->givenChildLookupReturns($this->givenNewCategory());
        $this->dirList->method('getPath')->with('media')->willReturn('/configurator-media');
        $this->dirList->method('getRoot')->willReturn('/configurator-root');

        $errors = [];
        $this->log->method('logError')->willReturnCallback(
            static function (string $message) use (&$errors): void {
                $errors[] = $message;
            }
        );

        $this->execute([
            'categories' => [
                [
                    'store_group' => 'Main Website Store',
                    'categories' => [['name' => 'Shirts', 'image' => 'media/import/shirts.jpg']],
                ],
            ],
        ], true);

        $this->assertContains('Failed to find image: /configurator-root/media/import/shirts.jpg', $errors);
    }

    public function testDryRunDoesNotPersist(): void
    {
        $this->givenStoreGroup(1, 2);
        $root = $this->givenRootCategory(2);

        $newCategory = $this->givenNewCategory();
        $this->givenChildLookupReturns($newCategory);

        $this->categoryFactory->method('create')->willReturn($root);

        // Dry-run records the intent but never touches the resource model.
        $this->categoryResource->expects($this->never())->method('save');

        $result = $this->execute([
            'categories' => [
                ['store_group' => 'Main Website Store', 'categories' => [['name' => 'Shirts']]],
            ],
        ], true);

        $this->assertTrue($result->isSuccessful());
        $this->assertSame(1, $result->getCreated());
    }

    public function testCreatesNestedChildCategory(): void
    {
        $this->givenStoreGroup(1, 2);
        $root = $this->givenRootCategory(2);

        // Each created category's own lookup collection yields itself, so the
        // category written for a node is the one the factory just produced.
        $parent = $this->givenNewCategory();
        $this->givenChildLookupReturns($parent);
        $child = $this->givenNewCategory();
        $this->givenChildLookupReturns($child);

        // Lookups run in order: parent ("Shirts"), then child ("Polo Shirts").
        $this->categoryFactory->method('create')->willReturn($root);

        $this->categoryResource->expects($this->exactly(2))->method('save');

        $result = $this->execute([
            'categories' => [
                [
                    'store_group' => 'Main Website Store',
                    'categories' => [
                        [
                            'name' => 'Shirts',
                            'categories' => [['name' => 'Polo Shirts']],
                        ],
                    ],
                ],
            ],
        ]);

        $this->assertTrue($result->isSuccessful());
        $this->assertSame(2, $result->getCreated());
    }

    public function testRemovesExistingCategory(): void
    {
        $this->givenStoreGroup(1, 2);
        $root = $this->givenRootCategory(2);

        // The configured child resolves to an existing category (has an id).
        $existing = $this->givenExistingCategory(55);
        $this->givenChildLookupReturns($existing);

        $this->categoryFactory->method('create')->willReturn($root);

        // remove: true -> delete once, never save.
        $this->categoryResource->expects($this->once())->method('delete')->with($existing);
        $this->categoryResource->expects($this->never())->method('save');

        $result = $this->execute([
            'categories' => [
                ['store_group' => 'Main Website Store', 'categories' => [['name' => 'Shirts', 'remove' => true]]],
            ],
        ]);

        $this->assertTrue($result->isSuccessful());
        $this->assertSame(1, $result->getRemoved());
        $this->assertSame(0, $result->getCreated());
        $this->assertSame(0, $result->getUpdated());
    }

    public function testRemoveAbsentCategoryIsSkipped(): void
    {
        $this->givenStoreGroup(1, 2);
        $root = $this->givenRootCategory(2);

        // The configured child resolves to a brand new (id-less) category -> absent.
        $newCategory = $this->givenNewCategory();
        $this->givenChildLookupReturns($newCategory);

        $this->categoryFactory->method('create')->willReturn($root);

        // Absent entity -> no delete, no save.
        $this->categoryResource->expects($this->never())->method('delete');
        $this->categoryResource->expects($this->never())->method('save');

        $result = $this->execute([
            'categories' => [
                ['store_group' => 'Main Website Store', 'categories' => [['name' => 'Shirts', 'remove' => true]]],
            ],
        ]);

        $this->assertTrue($result->isSuccessful());
        $this->assertSame(0, $result->getRemoved());
        $this->assertSame(1, $result->getSkipped());
    }

    public function testDryRunDoesNotDeleteButRecordsRemoval(): void
    {
        $this->givenStoreGroup(1, 2);
        $root = $this->givenRootCategory(2);

        $existing = $this->givenExistingCategory(55);
        $this->givenChildLookupReturns($existing);

        $this->categoryFactory->method('create')->willReturn($root);

        // Dry-run records the intent but never deletes.
        $this->categoryResource->expects($this->never())->method('delete');
        $this->categoryResource->expects($this->never())->method('save');

        $result = $this->execute([
            'categories' => [
                ['store_group' => 'Main Website Store', 'categories' => [['name' => 'Shirts', 'remove' => true]]],
            ],
        ], true);

        $this->assertTrue($result->isSuccessful());
        $this->assertSame(1, $result->getRemoved());
    }

    public function testFullExportDumpsTreeUnderEachGroup(): void
    {
        // One store group "Main Website Store" with root category id 2.
        $group = $this->createMock(Group::class);
        $group->method('getName')->willReturn('Main Website Store');
        $group->method('getRootCategoryId')->willReturn(2);

        $groupCollection = $this->createMock(GroupCollection::class);
        $groupCollection->method('addFieldToFilter')->willReturnSelf();
        $groupCollection->method('getSize')->willReturn(1);
        $groupCollection->method('getFirstItem')->willReturn($group);
        // Full export also iterates the group collection directly.
        $groupCollection->method('getIterator')->willReturn(new \ArrayIterator([$group]));

        $this->groupCollectionFactory->method('create')->willReturn($groupCollection);

        // Root category (id 2) with a single child "Shirts" (id 10), no grandchildren.
        $root = $this->createMock(Category::class);
        $root->method('getId')->willReturn(2);

        $shirts = $this->createMock(Category::class);
        $shirts->method('getId')->willReturn(10);
        $shirts->method('getName')->willReturn('Shirts');
        $shirts->method('getData')->willReturnCallback(
            static fn (string $field) => ['is_active' => '1', 'url_key' => 'shirts'][$field] ?? null
        );

        // exportChildren reads the root's children, then the shirts child's children.
        $this->categoryCollections = [
            $this->givenChildrenCollection([$shirts]),
            $this->givenChildrenCollection([]),
        ];

        // getDefaultCategory loads the root through the resource model.
        $this->categoryFactory->method('create')->willReturn($root);
        $this->categoryResource->expects($this->once())->method('load')->with($root, 2);

        $result = $this->component->export(new ExportContext([], true));

        $this->assertArrayHasKey('categories', $result);
        $this->assertCount(1, $result['categories']);
        $this->assertSame('Main Website Store', $result['categories'][0]['store_group']);

        $children = $result['categories'][0]['categories'];
        $this->assertCount(1, $children);
        $this->assertSame('Shirts', $children[0]['name']);
        $this->assertSame('1', $children[0]['is_active']);
        $this->assertSame('shirts', $children[0]['url_key']);
        $this->assertArrayNotHasKey('categories', $children[0]);
    }

    public function testRefreshExportKeepsUntrackedAndPreservesExtraKeys(): void
    {
        // Tracked group with one tracked category "Shirts" carrying a non-exported
        // key (version) that must survive the refresh.
        $existing = [
            'categories' => [
                [
                    'store_group' => 'Main Website Store',
                    'categories' => [
                        ['name' => 'Shirts', 'version' => 3],
                    ],
                ],
            ],
        ];

        $group = $this->createMock(Group::class);
        $group->method('getName')->willReturn('Main Website Store');
        $group->method('getRootCategoryId')->willReturn(2);

        $groupCollection = $this->createMock(GroupCollection::class);
        $groupCollection->method('addFieldToFilter')->willReturnSelf();
        $groupCollection->method('getSize')->willReturn(1);
        $groupCollection->method('getFirstItem')->willReturn($group);

        $this->groupCollectionFactory->method('create')->willReturn($groupCollection);

        $root = $this->createMock(Category::class);
        $root->method('getId')->willReturn(2);

        // findChildByName locates "Shirts" -> id 10.
        $shirtsLookup = $this->createMock(Category::class);
        $shirtsLookup->method('getId')->willReturn(10);
        $findCollection = $this->createMock(CategoryCollection::class);
        $findCollection->method('addAttributeToSelect')->willReturnSelf();
        $findCollection->method('addFieldToFilter')->willReturnSelf();
        $findCollection->method('setPageSize')->willReturnSelf();
        $findCollection->method('getFirstItem')->willReturn($shirtsLookup);

        // The loaded "Shirts" category with its current admin fields and no children.
        $shirts = $this->createMock(Category::class);
        $shirts->method('getId')->willReturn(10);
        $shirts->method('getName')->willReturn('Shirts');
        $shirts->method('getData')->willReturnCallback(
            static fn (string $field) => $field === 'is_active' ? '1' : null
        );
        // Collections: findChildByName, then exportChildren for shirts.
        $this->categoryCollections = [$findCollection, $this->givenChildrenCollection([])];

        // Models loaded through the resource model: the root, then "Shirts".
        $this->categoryFactory->method('create')->willReturnOnConsecutiveCalls($root, $shirts);
        $this->categoryResource->expects($this->exactly(2))->method('load');

        $result = $this->component->export(new ExportContext($existing, false));

        $this->assertArrayHasKey('categories', $result);
        $entry = $result['categories'][0]['categories'][0];
        $this->assertSame('Shirts', $entry['name']);
        $this->assertSame('1', $entry['is_active']);
        // Non-exported tracked key must be preserved.
        $this->assertSame(3, $entry['version']);
    }

    /**
     * @param array $data full source array passed to the component
     */
    private function execute(
        array $data,
        bool $dryRun = false,
        ComponentMode $mode = ComponentMode::Create
    ): ComponentResult {
        $context = new ComponentContext('test.yaml', $mode, 'test', $dryRun, static fn (): array => $data);

        return $this->component->execute($context);
    }

    /**
     * Configure the store-group lookup used by getDefaultCategory().
     */
    private function givenStoreGroup(int $size, int $rootCategoryId): void
    {
        $group = $this->createMock(Group::class);
        $group->method('getRootCategoryId')->willReturn($rootCategoryId);

        $collection = $this->createMock(GroupCollection::class);
        $collection->method('addFieldToFilter')->willReturnSelf();
        $collection->method('getSize')->willReturn($size);
        $collection->method('getFirstItem')->willReturn($group);

        $this->groupCollectionFactory->method('create')->willReturn($collection);
    }

    /**
     * The root category getDefaultCategory() loads.
     */
    private function givenRootCategory(int $id): Category&MockObject
    {
        $root = $this->createMock(Category::class);
        $root->method('getId')->willReturn($id);
        $root->method('getPath')->willReturn('1/' . $id);

        return $root;
    }

    /**
     * A not-yet-persisted category (no id) ready to be configured and saved.
     */
    private function givenNewCategory(): Category&MockObject
    {
        return $this->makeWritableCategory(null);
    }

    /**
     * An already-persisted category with the given id.
     */
    private function givenExistingCategory(int $id): Category&MockObject
    {
        return $this->makeWritableCategory($id);
    }

    /**
     * Build a category mock that can absorb every setter the writer path calls.
     */
    private function makeWritableCategory(?int $id): Category&MockObject
    {
        $category = $this->createMock(Category::class);
        $category->method('getId')->willReturn($id);
        $category->method('getName')->willReturn('Shirts');
        $category->method('getPath')->willReturn($id === null ? '' : '1/2/' . $id);
        $category->method('getLevel')->willReturn(2);
        $category->method('getStoreId')->willReturn(0);
        $category->method('setData')->willReturnSelf();

        return $category;
    }

    /**
     * Queue a child-lookup collection whose getFirstItem() yields the given category.
     */
    private function givenChildLookupReturns(Category&MockObject $category): void
    {
        $collection = $this->createMock(CategoryCollection::class);
        $collection->method('addAttributeToSelect')->willReturnSelf();
        $collection->method('addFieldToFilter')->willReturnSelf();
        $collection->method('setPageSize')->willReturnSelf();
        $collection->method('getFirstItem')->willReturn($category);
        $this->categoryCollections[] = $collection;
    }

    /**
     * A children collection (used by exportChildren) yielding the given categories.
     *
     * @param Category[] $children
     */
    private function givenChildrenCollection(array $children): CategoryCollection&MockObject
    {
        $collection = $this->createMock(CategoryCollection::class);
        $collection->method('addAttributeToSelect')->willReturnSelf();
        $collection->method('addFieldToFilter')->willReturnSelf();
        $collection->method('setOrder')->willReturnSelf();
        $collection->method('getIterator')->willReturn(new \ArrayIterator($children));

        return $collection;
    }
}
