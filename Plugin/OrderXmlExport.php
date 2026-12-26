<?php

declare(strict_types=1);

namespace KramKit\OrderGrid\Plugin;

use Generator;
use KramKit\OrderGrid\Model\Access;
use KramKit\OrderGrid\Model\Export\OrderWorkbook;
use Magento\Framework\Api\Search\DocumentInterface;
use Magento\Framework\App\RequestInterface;
use Magento\Framework\Exception\LocalizedException;
use Magento\Framework\View\Element\UiComponent\DataProvider\DataProvider;
use Magento\Sales\Model\ResourceModel\Order\Grid\Collection;
use Magento\Ui\Component\MassAction\Filter;
use Magento\Ui\Model\Export\ConvertToXml;
use Magento\Ui\Model\Export\MetadataProvider;

class OrderXmlExport
{
    private const COMPONENT = 'sales_order_grid';
    private const PROVIDER = 'sales_order_grid_data_source';
    private const PAGE_SIZE = 200;

    /**
     * @param RequestInterface $request
     * @param Access $access
     * @param Filter $selection
     * @param MetadataProvider $metadata
     * @param OrderWorkbook $workbook
     */
    public function __construct(
        private readonly RequestInterface $request,
        private readonly Access $access,
        private readonly Filter $selection,
        private readonly MetadataProvider $metadata,
        private readonly OrderWorkbook $workbook
    ) {
    }

    /**
     * Stream the enhanced Orders grid through the native export selection and metadata.
     *
     * @param ConvertToXml $subject
     * @param callable $proceed
     * @return array
     */
    public function aroundGetXmlFile(ConvertToXml $subject, callable $proceed): array
    {
        if ($this->request->getParam('namespace') !== self::COMPONENT || !$this->access->isAllowed()) {
            return $proceed();
        }

        $component = $this->selection->getComponent();
        $provider = $component->getContext()->getDataProvider();
        if ($component->getName() !== self::COMPONENT || !$provider instanceof DataProvider
            || $provider->getName() !== self::PROVIDER
        ) {
            return $proceed();
        }

        $this->selection->prepareComponent($component);
        $this->selection->applySelectionOnTargetProvider();

        return $this->workbook->write(
            $this->metadata->getHeaders($component),
            $this->metadata->getFields($component),
            $this->rows($provider, $subject)
        );
    }

    /**
     * Read one native search result page at a time.
     *
     * @param DataProvider $provider
     * @param ConvertToXml $subject
     * @return Generator<int, array>
     */
    private function rows(DataProvider $provider, ConvertToXml $subject): Generator
    {
        $criteria = $provider->getSearchCriteria();
        $currentPage = $criteria->getCurrentPage();
        $pageSize = $criteria->getPageSize();
        $criteria->setPageSize(self::PAGE_SIZE);
        $page = 1;
        $remaining = null;
        try {
            do {
                $criteria->setCurrentPage($page);
                $result = $provider->getSearchResult();
                if (!$result instanceof Collection) {
                    throw new LocalizedException(__('This order grid does not support paginated Excel export.'));
                }

                $remaining ??= $result->getTotalCount();
                $items = $result->getItems();
                $count = count($items);
                if ($count !== min(self::PAGE_SIZE, $remaining)) {
                    throw new LocalizedException(
                        __('The order selection changed during export. Export the orders again.')
                    );
                }

                foreach ($items as $document) {
                    if (!$document instanceof DocumentInterface) {
                        throw new LocalizedException(__('This order grid returned an unsupported export row.'));
                    }
                    $this->metadata->convertDate($document, self::COMPONENT);
                    yield $subject->getRowData($document);
                }

                $remaining -= $count;
                ++$page;
                unset($items, $result, $document);
            } while ($remaining > 0);
        } finally {
            $criteria->setCurrentPage($currentPage);
            $criteria->setPageSize($pageSize);
        }
    }
}
