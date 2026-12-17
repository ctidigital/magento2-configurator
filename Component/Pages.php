<?php

namespace CtiDigital\Configurator\Component;

use CtiDigital\Configurator\Api\ComponentInterface;
use CtiDigital\Configurator\Exception\ComponentException;
use CtiDigital\Configurator\Api\LoggerInterface;
use Magento\Cms\Api\Data\PageInterfaceFactory;
use Magento\Cms\Api\PageRepositoryInterface;
use Magento\Cms\Model\ResourceModel\Page as PageResource;
use Magento\Cms\Model\ResourceModel\Page\CollectionFactory as PageCollectionFactory;
use Magento\Framework\Exception\NoSuchEntityException;
use Magento\Store\Api\StoreRepositoryInterface;
use Magento\Store\Model\Store;
use Magento\Store\Model\StoreManagerInterface;

class Pages implements ComponentInterface
{
    protected $alias = 'pages';
    protected $name = 'Pages';
    protected $description = 'Component to create/maintain pages.';
    protected $requiredFields = ['title'];
    protected $defaultValues = ['page_layout' => 'empty', 'is_active' => '1'];

    /** @var PageRepositoryInterface */
    protected $pageRepository;

    /** @var PageInterfaceFactory */
    protected $pageFactory;

    /** @var StoreManagerInterface */
    protected $storeManager;

    /**
     * @var StoreRepositoryInterface
     */
    private $storeRepository;

    /**
     * @var LoggerInterface
     */
    private $log;

    /**
     * @var PageCollectionFactory
     */
    private $pageCollectionFactory;

    /**
     * @var PageResource
     */
    private $pageResource;

    /**
     * Pages constructor.
     * @param PageRepositoryInterface $pageRepository
     * @param PageInterfaceFactory $pageFactory
     * @param StoreRepositoryInterface $storeRepository
     * @param LoggerInterface $log
     * @param PageCollectionFactory $pageCollectionFactory
     * @param PageResource $pageResource
     */
    public function __construct(
        PageRepositoryInterface $pageRepository,
        PageInterfaceFactory $pageFactory,
        StoreRepositoryInterface $storeRepository,
        LoggerInterface $log,
        PageCollectionFactory $pageCollectionFactory,
        PageResource $pageResource
    ) {
        $this->pageFactory = $pageFactory;
        $this->pageRepository = $pageRepository;
        $this->storeRepository = $storeRepository;
        $this->log = $log;
        $this->pageCollectionFactory = $pageCollectionFactory;
        $this->pageResource = $pageResource;
    }

    /**
     * Loop through the data array and process page data
     *
     * @param $data
     * @return void
     */
    public function execute($data = null)
    {
        try {
            foreach ($data as $identifier => $data) {
                $this->processPage($identifier, $data);
            }
        } catch (ComponentException $e) {
            $this->log->logError($e->getMessage());
        }
    }

    /**
     * Create or update page data
     *
     * @param $identifier
     * @param $data
     * @SuppressWarnings(PHPMD)
     */
    protected function processPage($identifier, $data)
    {

        try {
            foreach ($data['page'] as $pageData) {
                if (isset($pageData['stores'])) {
                    foreach ($pageData['stores'] as $storeCode) {
                        $store = $this->storeRepository->get($storeCode);
                        $pageId = $this->getPageIdByIdentifier($identifier, $store->getId());
                    }
                } else {
                    $pageId = $this->getPageIdByIdentifier($identifier, Store::DEFAULT_STORE_ID);
                }

                /** @var \Magento\Cms\Api\Data\PageInterface $page */
                if ($pageId) {
                    $page = $this->pageRepository->getById($pageId);
                } else {
                    $page = $this->pageFactory->create();
                    $page->setIdentifier($identifier);
                }

                $this->checkRequiredFields($pageData);
                $this->setDefaultFields($pageData);

                // Loop through each attribute of the data array
                foreach ($pageData as $key => $value) {
                    // Check if content is from a file source
                    if ($key == "source") {
                        $key = 'content';
                        // phpcs:ignore Magento2.Functions.DiscouragedFunction
                        $value = file_get_contents(BP . '/' . $value);
                    }

                    // Skip stores
                    if ($key == "stores") {
                        continue;
                    }

                    // Log the old value if any
                    $this->log->logComment(sprintf(
                        "Checking page %s, key %s => %s",
                        $identifier . ' (' . $page->getId() . ')',
                        $key,
                        $page->getData($key)
                    ), 1);

                    // Check if there is a difference in value
                    if ($page->getData($key) != $value) {
                        $page->setData($key, $value);

                        $this->log->logInfo(sprintf(
                            "Set page %s, key %s => %s",
                            $identifier . ' (' . $page->getId() . ')',
                            $key,
                            $value
                        ), 1);
                    }
                }

                // Process stores
                $page->setStores([0]);
                if (isset($pageData['stores'])) {
                    $page->unsetData('store_id');
                    $page->unsetData('store_data');

                    $stores = [];
                    foreach ($pageData['stores'] as $code) {
                        $stores[] = $store = $this->storeRepository->get($code)->getId();
                    }

                    $page->setStores($stores);
                }

                //we only need to save if the model has changed
                if ($page->hasDataChanges()) {
                    $this->pageRepository->save($page);
                    $this->log->logInfo(sprintf(
                        "Save page %s",
                        $identifier . ' (' . $page->getId() . ')'
                    ));
                }
            }
        } catch (NoSuchEntityException $e) {
            $this->log->logError($e->getMessage());
        }
    }

    /**
     * Find the id of the page with this identifier that is assigned to the store or to all store views
     *
     * @param string $identifier
     * @param int|string $storeId
     * @return int|string|false The page id, or false when no page matches
     */
    private function getPageIdByIdentifier($identifier, $storeId)
    {
        $pages = $this->pageCollectionFactory->create()
            ->addFieldToFilter('identifier', $identifier);

        $pageId = false;
        $matchedStoreId = null;
        $allowedStoreIds = [Store::DEFAULT_STORE_ID, (int) $storeId];
        // Like checkIdentifier(), a page assigned to the store wins over one assigned to all store views.
        foreach ($pages as $page) {
            foreach ($this->pageResource->lookupStoreIds($page->getId()) as $pageStoreId) {
                $pageStoreId = (int) $pageStoreId;
                if (!in_array($pageStoreId, $allowedStoreIds, true)) {
                    continue;
                }
                if ($matchedStoreId === null || $pageStoreId > $matchedStoreId) {
                    $matchedStoreId = $pageStoreId;
                    $pageId = $page->getId();
                }
            }
        }

        return $pageId;
    }

    /**
     * Check the required fields are set
     * @param $pageData
     * @throws ComponentException
     */
    protected function checkRequiredFields($pageData)
    {
        foreach ($this->requiredFields as $key) {
            if (!array_key_exists($key, $pageData)) {
                throw new ComponentException('Required Data Missing ' . $key);
            }
        }
    }

    /**
     * Add default page data if fields not set
     * @param $pageData
     */
    protected function setDefaultFields(&$pageData)
    {
        foreach ($this->defaultValues as $key => $value) {
            if (!array_key_exists($key, $pageData)) {
                $pageData[$key] = $value;
            }
        }
    }

    /**
     * @return string
     */
    public function getAlias()
    {
        return $this->alias;
    }

    /**
     * @return string
     */
    public function getDescription()
    {
        return $this->description;
    }
}
