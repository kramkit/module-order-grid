<?php

declare(strict_types=1);

namespace KramKit\OrderGrid\Plugin;

use KramKit\OrderGrid\Model\Access;
use KramKit\OrderGrid\Model\GridQuery;
use KramKit\OrderGrid\Model\Partial\PagePlan;
use KramKit\OrderGrid\Model\ReferenceList;
use Magento\Framework\Api\Search\SearchCriteriaInterface;
use Magento\Framework\Api\Search\SearchResultInterface;
use Magento\Framework\Api\SortOrder;
use Magento\Framework\App\RequestInterface;
use Magento\Framework\Data\Collection;
use Magento\Framework\Exception\LocalizedException;
use Magento\Framework\View\Element\UiComponent\ContextInterface;
use Magento\Framework\View\Element\UiComponent\DataProvider\CollectionFactory;
use Magento\Framework\View\Element\UiComponent\DataProvider\Reporting;
use Magento\Sales\Model\ResourceModel\Order\Grid\Collection as OrderGrid;
use Magento\Ui\Component\Filters\FilterModifier;
use Magento\Ui\Model\Export\ConvertToCsv;

class OrderReport
{
    private const REPORT = 'sales_order_grid_data_source';

    /**
     * @param Access $access
     * @param GridQuery $query
     * @param RequestInterface $request
     * @param ReferenceList $references
     */
    public function __construct(
        private readonly Access $access,
        private readonly GridQuery $query,
        private readonly RequestInterface $request,
        private readonly ReferenceList $references
    ) {
    }

    /**
     * Restrict enhanced fields to authorized requests for the native Orders report.
     *
     * @param CollectionFactory $subject
     * @param Collection $result
     * @param string $requestName
     * @return Collection
     * @throws LocalizedException
     */
    public function afterGetReport(CollectionFactory $subject, Collection $result, $requestName): Collection
    {
        if ($requestName !== self::REPORT) {
            return $result;
        }

        $allowed = $result instanceof OrderGrid ? $this->access->fields() : [];
        $this->assertAvailableFilters($allowed);
        if ($result instanceof OrderGrid && $allowed && !$result->getFlag(GridQuery::ACTIVE)) {
            $this->query->apply($result, $allowed);
        }
        return $result;
    }

    /**
     * Reject stale filters and invalid reference lists before Magento opens the CSV download file.
     *
     * @param ConvertToCsv $subject
     * @return void
     * @throws LocalizedException
     */
    public function beforeGetCsvFile(ConvertToCsv $subject): void
    {
        if ($this->request->getParam('namespace') !== 'sales_order_grid') {
            return;
        }
        $this->assertAvailableFilters($this->access->fields());
        $filters = $this->request->getParam(ContextInterface::FILTER_VAR);
        if (is_array($filters)) {
            foreach (array_intersect_key($filters, Access::REFERENCE_FILTERS) as $value) {
                if (!is_string($value)) {
                    throw new LocalizedException(__('Enter a comma-separated list of exact references.'));
                }
                $this->references->parse($value);
            }
        }
    }

    /**
     * Prevent stale role filters from broadening a selection.
     *
     * @param string[] $allowed
     * @return void
     * @throws LocalizedException
     */
    private function assertAvailableFilters(array $allowed): void
    {
        $unavailable = [
            ...array_diff(Access::FIELDS, $allowed),
            ...array_keys(array_diff(Access::REFERENCE_FILTERS, $allowed)),
        ];
        foreach ([ContextInterface::FILTER_VAR, FilterModifier::FILTER_MODIFIER] as $parameter) {
            $filters = $this->request->getParam($parameter);
            if (is_array($filters) && array_intersect($unavailable, array_keys($filters))) {
                throw new LocalizedException(
                    __('Enhanced order filters are unavailable. Switch to a grid view without those filters and retry.')
                );
            }
        }
    }

    /**
     * Keep equal sort values in a stable order across pages of the enhanced report.
     *
     * @param Reporting $subject
     * @param SearchResultInterface $result
     * @param SearchCriteriaInterface $criteria
     * @return SearchResultInterface
     */
    public function afterSearch(
        Reporting $subject,
        SearchResultInterface $result,
        SearchCriteriaInterface $criteria
    ): SearchResultInterface {
        if ($criteria->getRequestName() !== self::REPORT || !$result instanceof OrderGrid
            || (int) $criteria->getPageSize() <= 0 || !$result->getFlag(GridQuery::ACTIVE)
        ) {
            return $result;
        }

        $hasSort = false;
        $direction = SortOrder::SORT_ASC;
        foreach ($criteria->getSortOrders() ?? [] as $sort) {
            $field = $sort->getField();
            if (in_array($field, ['entity_id', 'main_table.entity_id'], true)) {
                return $result;
            }
            if (!$hasSort && $field === 'created_at' && $sort->getDirection() === SortOrder::SORT_DESC
                && $result->getFlag(PagePlan::INDEXED)
            ) {
                $direction = SortOrder::SORT_DESC;
            }
            $hasSort = $hasSort || (bool) $field;
        }
        if ($hasSort) {
            $result->addOrder('entity_id', $direction);
        }

        return $result;
    }
}
