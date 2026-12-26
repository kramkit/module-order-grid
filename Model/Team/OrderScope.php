<?php

declare(strict_types=1);

namespace KramKit\OrderGrid\Model\Team;

use Magento\Framework\DB\Sql\Expression;
use Magento\Framework\View\Element\UiComponent\DataProvider\CollectionFactory;
use Magento\Sales\Model\ResourceModel\Order\Grid\Collection;

class OrderScope
{
    /**
     * @param CollectionFactory $collectionFactory
     */
    public function __construct(private readonly CollectionFactory $collectionFactory)
    {
    }

    /**
     * Check the order against the current administrator's native order grid.
     *
     * @param int $orderId
     * @return bool
     */
    public function contains(int $orderId): bool
    {
        if ($orderId < 1) {
            return false;
        }

        $grid = $this->collectionFactory->getReport('sales_order_grid_data_source');
        if (!$grid instanceof Collection) {
            return false;
        }

        // Keep native collection restrictions and require a live order behind the grid row.
        $orders = $grid->getConnection()->select()
            ->from(['kk_label_order' => $grid->getTable('sales_order')], [new Expression('1')])
            ->where('kk_label_order.entity_id = main_table.entity_id');
        $grid->getSelect()->where("EXISTS ({$orders})");
        $grid->addFieldToFilter('entity_id', ['eq' => $orderId]);
        $grid->setPageSize(1);

        return (int) $grid->getFirstItem()->getData('entity_id') === $orderId;
    }
}
