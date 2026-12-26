<?php

declare(strict_types=1);

namespace KramKit\OrderGrid\Test\Unit;

use KramKit\OrderGrid\Model\Access;
use KramKit\OrderGrid\Model\GridQuery;
use KramKit\OrderGrid\Model\Partial\PagePlan;
use KramKit\OrderGrid\Model\ReferenceList;
use KramKit\OrderGrid\Plugin\OrderReport;
use Magento\Framework\Api\Search\SearchCriteria;
use Magento\Framework\Api\SortOrder;
use Magento\Framework\App\RequestInterface;
use Magento\Framework\View\Element\UiComponent\DataProvider\CollectionFactory;
use Magento\Framework\View\Element\UiComponent\DataProvider\FilterPool;
use Magento\Framework\View\Element\UiComponent\DataProvider\Reporting;
use Magento\Sales\Model\ResourceModel\Order\Grid\Collection;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class OrderReportSortTest extends TestCase
{
    private const ORDER_REPORT = 'sales_order_grid_data_source';

    #[DataProvider('sortContexts')]
    public function testAppendsTheTieBreakerOnlyForExplicitNativeOrderPaging(
        string $report,
        bool $active,
        int|false $pageSize,
        ?string $field,
        bool $append,
        bool $indexed = false
    ): void {
        $sort = $field === null ? new SortOrder() : new SortOrder([
            SortOrder::FIELD => $field,
            SortOrder::DIRECTION => SortOrder::SORT_DESC,
        ]);
        $criteria = (new SearchCriteria())->setRequestName($report)->setPageSize($pageSize)->setSortOrders([$sort]);
        $grid = $this->createMock(Collection::class);
        $grid->method('getFlag')->willReturnCallback(static fn ($flag) => match ($flag) {
            GridQuery::ACTIVE => $active,
            PagePlan::INDEXED => $indexed,
            default => false,
        });
        if ($field === null) {
            $grid->expects(self::never())->method('setOrder');
        } else {
            $grid->expects(self::once())->method('setOrder')->with($field, SortOrder::SORT_DESC);
        }
        $grid->expects($append ? self::once() : self::never())->method('addOrder')
            ->with('entity_id', $indexed && $field === 'created_at' ? SortOrder::SORT_DESC : SortOrder::SORT_ASC);
        $factory = $this->createStub(CollectionFactory::class);
        $factory->method('getReport')->willReturn($grid);
        $reporting = new Reporting($factory, $this->createStub(FilterPool::class));
        $plugin = new OrderReport(
            $this->createStub(Access::class),
            $this->createStub(GridQuery::class),
            $this->createStub(RequestInterface::class),
            new ReferenceList()
        );

        self::assertSame($grid, $plugin->afterSearch($reporting, $reporting->search($criteria), $criteria));
        self::assertSame([$sort], $criteria->getSortOrders());
    }

    public static function sortContexts(): iterable
    {
        yield 'indexed purchase date' => [self::ORDER_REPORT, true, 50, 'created_at', true, true];
        yield 'indexed other column' => [self::ORDER_REPORT, true, 50, 'status', true, true];
        yield 'explicit sort' => [self::ORDER_REPORT, true, 200, 'created_at', true];
        yield 'existing unique descending sort' => [self::ORDER_REPORT, true, 20, 'entity_id', false];
        yield 'native blank sort' => [self::ORDER_REPORT, true, 20, null, false];
        yield 'disabled or denied grid' => [self::ORDER_REPORT, false, 20, 'created_at', false];
        yield 'unrelated report' => ['sales_invoice_grid_data_source', true, 20, 'created_at', false];
        yield 'unlimited export' => [self::ORDER_REPORT, true, 0, 'created_at', false];
        yield 'mass-action selection' => [self::ORDER_REPORT, true, false, 'created_at', false];
    }
}
