<?php
namespace CtiDigital\Configurator\Test\Unit\Component;

use CtiDigital\Configurator\Api\LoggerInterface;
use CtiDigital\Configurator\Component\Pages;
use Magento\Cms\Api\Data\PageInterfaceFactory;
use Magento\Cms\Api\PageRepositoryInterface;
use Magento\Cms\Model\Page;
use Magento\Cms\Model\ResourceModel\Page as PageResource;
use Magento\Cms\Model\ResourceModel\Page\Collection;
use Magento\Cms\Model\ResourceModel\Page\CollectionFactory;
use Magento\Framework\DataObject;
use Magento\Store\Api\Data\StoreInterface;
use Magento\Store\Api\StoreRepositoryInterface;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;

class PagesTest extends TestCase
{
    /**
     * @var Pages
     */
    private $pages;

    /**
     * @var PageRepositoryInterface|MockObject
     */
    private $pageRepository;

    /**
     * @var PageInterfaceFactory|MockObject
     */
    private $pageFactory;

    /**
     * @var StoreRepositoryInterface|MockObject
     */
    private $storeRepository;

    /**
     * @var Collection|MockObject
     */
    private $collection;

    /**
     * @var PageResource|MockObject
     */
    private $pageResource;

    /**
     * @var Page[]
     */
    private $savedPages = [];

    protected function setUp(): void
    {
        $this->pageRepository = $this->createMock(PageRepositoryInterface::class);
        $this->pageRepository->method('save')->willReturnCallback(function ($page) {
            $this->savedPages[] = $page;
            return $page;
        });

        // Existing pages are found through the page collection, not Page::checkIdentifier(), so the stub finds none.
        $this->pageFactory = $this->createMock(PageInterfaceFactory::class);
        $this->pageFactory->method('create')->willReturnCallback(function () {
            return $this->createPage(['checkIdentifier' => false]);
        });

        $this->storeRepository = $this->createMock(StoreRepositoryInterface::class);
        $this->collection = $this->getMockBuilder(Collection::class)
            ->disableOriginalConstructor()
            ->onlyMethods(['addFieldToFilter', 'getIterator'])
            ->getMock();
        $this->collection->method('addFieldToFilter')->willReturnSelf();
        $collectionFactory = $this->createMock(CollectionFactory::class);
        $collectionFactory->method('create')->willReturn($this->collection);
        $this->pageResource = $this->createMock(PageResource::class);

        $this->pages = new Pages(
            $this->pageRepository,
            $this->pageFactory,
            $this->storeRepository,
            $this->createMock(LoggerInterface::class),
            $collectionFactory,
            $this->pageResource
        );
    }

    /**
     * @return array
     */
    public function pageStatusProvider()
    {
        return [
            'active page' => ['1'],
            'disabled page' => ['0'],
        ];
    }

    /**
     * @dataProvider pageStatusProvider
     * @param string $isActive
     */
    public function testExistingPageIsUpdatedInsteadOfDuplicated($isActive)
    {
        $this->givenExistingPages([5 => [0]]);
        $existing = $this->createPage(['page_id' => 5, 'identifier' => 'my-test-page', 'title' => 'Old title']);
        $existing->setData('is_active', $isActive);
        $this->pageRepository->expects($this->once())->method('getById')->with(5)->willReturn($existing);
        $this->collection->expects($this->once())
            ->method('addFieldToFilter')
            ->with('identifier', 'my-test-page')
            ->willReturnSelf();

        $this->pages->execute([
            'my-test-page' => ['page' => [['title' => 'New title', 'is_active' => $isActive]]]
        ]);

        $this->assertCount(1, $this->savedPages);
        $this->assertSame($existing, $this->savedPages[0]);
        $this->assertSame('New title', $existing->getTitle());
    }

    public function testStoreSpecificPageIsPreferredOverAllStoreViewsPage()
    {
        $this->givenExistingPages([3 => [0], 7 => [2]]);
        $store = $this->createMock(StoreInterface::class);
        $store->method('getId')->willReturn('2');
        $this->storeRepository->method('get')->with('uk')->willReturn($store);
        $existing = $this->createPage(['page_id' => 7, 'identifier' => 'about-us', 'title' => 'About']);
        $this->pageRepository->expects($this->once())->method('getById')->with(7)->willReturn($existing);

        $this->pages->execute([
            'about-us' => ['page' => [['title' => 'About UK', 'stores' => ['uk']]]]
        ]);

        $this->assertCount(1, $this->savedPages);
        $this->assertSame($existing, $this->savedPages[0]);
    }

    public function testPageAssignedToAnotherStoreIsNotReused()
    {
        $this->givenExistingPages([4 => [3]]);
        $this->pageRepository->expects($this->never())->method('getById');

        $this->pages->execute([
            'about-us' => ['page' => [['title' => 'About']]]
        ]);

        $this->assertCount(1, $this->savedPages);
        $this->assertNull($this->savedPages[0]->getId());
        $this->assertSame('about-us', $this->savedPages[0]->getIdentifier());
    }

    public function testNewPageIsCreatedWhenIdentifierDoesNotExist()
    {
        $this->givenExistingPages([]);
        $this->pageRepository->expects($this->never())->method('getById');

        $this->pages->execute([
            'new-page' => ['page' => [['title' => 'New page']]]
        ]);

        $this->assertCount(1, $this->savedPages);
        $this->assertNull($this->savedPages[0]->getId());
        $this->assertSame('new-page', $this->savedPages[0]->getIdentifier());
    }

    /**
     * @param array $storeIdsByPageId
     */
    private function givenExistingPages(array $storeIdsByPageId)
    {
        $items = [];
        foreach (array_keys($storeIdsByPageId) as $pageId) {
            $items[] = new DataObject(['id' => $pageId]);
        }
        $this->collection->method('getIterator')->willReturn(new \ArrayIterator($items));
        $this->pageResource->method('lookupStoreIds')->willReturnCallback(function ($pageId) use ($storeIdsByPageId) {
            return array_map('strval', $storeIdsByPageId[$pageId] ?? []);
        });
    }

    /**
     * @return Page|MockObject
     */
    private function createPage(array $data)
    {
        $page = $this->getMockBuilder(Page::class)
            ->disableOriginalConstructor()
            ->onlyMethods(['checkIdentifier'])
            ->getMock();
        if (array_key_exists('checkIdentifier', $data)) {
            $page->method('checkIdentifier')->willReturn($data['checkIdentifier']);
            unset($data['checkIdentifier']);
        }
        $page->setData($data);
        $page->setHasDataChanges(false);
        return $page;
    }
}
