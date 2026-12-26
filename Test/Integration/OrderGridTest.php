<?php

declare(strict_types=1);

namespace KramKit\OrderGrid\Test\Integration;

use KramKit\OrderGrid\Model\Access;
use KramKit\OrderGrid\Model\Fulfillment;
use KramKit\OrderGrid\Model\GridQuery;
use KramKit\OrderGrid\Model\Team\LabelStorage;
use Magento\Framework\Api\FilterBuilder;
use Magento\Framework\Api\Search\SearchCriteriaBuilder;
use Magento\Framework\App\ResourceConnection;
use Magento\Framework\DB\Adapter\AdapterInterface;
use Magento\Framework\View\Element\UiComponent\DataProvider\FilterPool;
use Magento\Sales\Model\Order\Item;
use Magento\Sales\Model\ResourceModel\Order\Grid\Collection;
use Magento\TestFramework\Fixture\AppArea;
use Magento\TestFramework\Fixture\DbIsolation;
use Magento\TestFramework\Helper\Bootstrap;
use PHPUnit\Framework\TestCase;

#[AppArea('adminhtml')]
#[DbIsolation]
class OrderGridTest extends TestCase
{
    /** @var ResourceConnection */
    private ResourceConnection $resource;
    /** @var AdapterInterface */
    private AdapterInterface $db;

    protected function setUp(): void
    {
        $this->resource = Bootstrap::getObjectManager()->get(ResourceConnection::class);
        $this->db = $this->resource->getConnection();
        self::assertGreaterThan(
            0,
            $this->db->getTransactionLevel(),
            'Run inside the isolated integration transaction.'
        );
    }

    public function testMissingTrackingIsPerShipmentAndDoesNotDuplicateRows(): void
    {
        $id = $this->order('complete');
        $first = $this->insert('sales_shipment', ['order_id' => $id]);
        $second = $this->insert('sales_shipment', ['order_id' => $id]);
        foreach (['A-100', 'A-100', 'B-200'] as $number) {
            $this->track($id, $first, $number);
        }
        $this->track($id, $second, " \t ");

        $grid = $this->grid([$id]);
        $grid->addFieldToFilter('kk_tracking', ['like' => '%A-100%']);
        $grid->addFieldToFilter('kk_queue', ['eq' => 'missing_tracking']);
        $grid->addFieldToFilter('kk_tracking_status', ['eq' => 'missing']);
        self::assertSame(1, (int) $grid->getSize());
        self::assertSame([$id], array_map('intval', $grid->getAllIds()));
        self::assertSame('A-100, B-200', $grid->getItems()[$id]->getData('kk_tracking'));

        self::assertSame('split', $grid->getItems()[$id]->getData('kk_shipment_pattern'));
        $this->track($id, $second, 'C-300');
        $next = $this->grid([$id])->getItems()[$id];
        self::assertSame('tracked', $next->getData('kk_tracking_status'));
        self::assertSame('closed', $next->getData('kk_queue'));
    }

    public function testSearchIncludesChildrenButProductsUseTopLevelOrderSnapshots(): void
    {
        $id = $this->order('processing');
        $parent = $this->insert('sales_order_item', [
            'order_id' => $id, 'name' => 'Café', 'sku' => 'Bag', 'qty_ordered' => '1.2500',
        ]);
        $this->insert('sales_order_item', [
            'order_id' => $id, 'parent_item_id' => $parent, 'name' => 'Child', 'sku' => 'Bag_10%?',
        ]);
        $other = $this->order('processing');
        $this->insert('sales_order_item', ['order_id' => $other, 'sku' => 'BagA101?']);
        $grid = $this->grid([$id, $other])->addFieldToFilter('kk_skus', ['like' => '%Bag\\_10\\%?%']);
        self::assertSame([$id], array_keys($grid->getItems()));
        self::assertSame('Bag, Bag_10%?', $grid->getItems()[$id]->getData('kk_skus'));
        self::assertSame('Café × 1.25', $grid->getItems()[$id]->getData('kk_products'));
        self::assertSame(0, (int) $this->grid([$id])->addFieldToFilter('kk_products', ['like' => '%Child%'])
            ->getSize());
    }

    public function testQueuePriorityAndPagingUseOrderStateEvenWithCustomStatus(): void
    {
        $ids = [
            $this->order('new', 0),
            $this->order('processing', 24),
            $this->order('processing', 25),
            $this->order('holded', 48),
            $this->order('pending_payment', 48),
            $this->order('payment_review', 48),
            $this->order('processing', 48, true),
            $this->order('canceled', 48),
        ];
        $grid = $this->grid($ids);
        self::assertStringNotContainsString('kk_order', (string) $grid->getSelect());
        $queues = array_map(static fn ($row) => $row->getData('kk_queue'), $grid->getItems());
        self::assertSame(
            ['awaiting', 'overdue', 'overdue', 'hold', 'payment', 'review', 'other', 'closed'],
            array_values($queues)
        );
        $filtered = $this->grid($ids)->setPageSize(1)->setCurPage(2)
            ->addFieldToFilter('kk_queue', ['eq' => 'overdue'])
            ->addFieldToFilter('status', ['eq' => 'dispatch_custom']);
        self::assertSame(2, (int) $filtered->getSize());
        self::assertSame([$ids[2]], array_keys($filtered->getItems()));
    }

    public function testHoldAndDispatchAreIndependentAndCanBeCombined(): void
    {
        $id = $this->order('holded', 48);
        $other = $this->order('processing', 23);
        $ids = [$id, $other];
        $grid = $this->grid($ids)
            ->addFieldToFilter('kk_dispatch', ['eq' => 'overdue'])
            ->addFieldToFilter('kk_queue', ['eq' => 'hold']);
        self::assertSame([$id], array_map('intval', $grid->getAllIds()));
        $row = $grid->getItems()[$id];
        self::assertSame('On hold · Dispatch overdue', $row->getData('kk_signals'));
        self::assertSame('24 elapsed hours', $row->getData('kk_policy'));
        self::assertSame(gmdate('Y-m-d H:i:s', $_SERVER['REQUEST_TIME'] - 86400), $row->getData('kk_deadline'));
        $soon = $this->grid($ids)->addFieldToFilter('kk_dispatch', ['eq' => 'soon']);
        self::assertSame([$other], array_keys($soon->getItems()));
    }

    public function testDocumentAndDestinationFiltersDoNotMultiplyOrdersOrMatchBilling(): void
    {
        $id = $this->order('processing');
        $shipping = $this->insert('sales_order_address', [
            'parent_id' => $id, 'address_type' => 'shipping', 'country_id' => 'DE', 'city' => 'Köln',
        ]);
        $billing = $this->insert('sales_order_address', [
            'parent_id' => $id, 'address_type' => 'billing', 'country_id' => 'FR', 'city' => 'Paris',
        ]);
        $this->db->update($this->resource->getTableName('sales_order'), [
            'shipping_address_id' => $shipping, 'billing_address_id' => $billing,
        ], ['entity_id = ?' => $id]);
        foreach (['sales_invoice', 'sales_shipment', 'sales_creditmemo'] as $table) {
            foreach (['A', 'B'] as $suffix) {
                $this->insert($table, ['order_id' => $id, 'increment_id' => 'TEST-' . $id . $suffix]);
            }
        }
        $grid = $this->grid([$id])->addFieldToFilter('kk_country', ['eq' => 'DE']);
        $fields = ['kk_invoices', 'kk_shipments', 'kk_creditmemos'];
        foreach ($fields as $field) {
            $grid->addFieldToFilter($field, ['like' => '%TEST-%']);
        }
        self::assertSame(1, (int) $grid->getSize());
        self::assertSame([$id], array_map('intval', $grid->getAllIds()));
        $row = $grid->getItems()[$id];
        self::assertSame('Köln', $row->getData('kk_destination_city'));
        foreach ($fields as $field) {
            self::assertSame("TEST-{$id}A, TEST-{$id}B", $row->getData($field));
        }
        $this->track($id, (int) $this->db->fetchOne(
            $this->db->select()->from($this->resource->getTableName('sales_shipment'), ['entity_id'])
                ->where('order_id = ?', $id)->order('entity_id ASC')->limit(1)
        ), 'TRACK-A');
        $split = $this->grid([$id])
            ->addFieldToFilter('kk_shipment_pattern', ['eq' => 'split'])
            ->addFieldToFilter('kk_tracking_gaps', ['like' => '%B']);
        self::assertSame([$id], array_map('intval', $split->getAllIds()));
        self::assertSame("TEST-{$id}B", $split->getItems()[$id]->getData('kk_tracking_gaps'));
        self::assertSame("TEST-{$id}A → TRACK-A", $split->getItems()[$id]->getData('kk_shipment_tracking'));
        $covered = $this->grid([$id])->addFieldToFilter('kk_tracking_gaps', ['like' => '%A']);
        self::assertSame(0, (int) $covered->getSize());
        $billingOnly = $this->grid([$id])->addFieldToFilter('kk_destination_city', ['eq' => 'Paris']);
        self::assertSame(0, (int) $billingOnly->getSize());
    }

    public function testTeamLabelsFilterAndAuditWithoutChangingNativeState(): void
    {
        $id = $this->order('new');
        $ids = [$id, $this->order('new')];
        $storage = Bootstrap::getObjectManager()->get(LabelStorage::class);
        $labels = ['warehouse', 'priority'];
        $storage->save($id, 0, $labels, 7, 'pilot');
        $unchanged = $storage->save($id, 1, array_reverse($labels), 9, 'reviewer');
        self::assertSame(1, $unchanged['version']);
        $grid = $this->grid($ids)->addFieldToFilter('kk_labels', ['eq' => 'priority']);
        self::assertSame(1, (int) $grid->getSize());
        self::assertSame([$id], array_keys($grid->getItems()));
        self::assertSame('priority,warehouse', $grid->getItems()[$id]->getData('kk_labels'));
        $storage->save($id, 1, [], 9, 'reviewer');
        self::assertSame(['labels' => [], 'version' => 2], $storage->read($id));
        $history = $storage->history($id, 2);
        self::assertSame(['reviewer', 'pilot'], array_column($history, 'actor_username'));
        self::assertSame(['priority', 'warehouse'], $history[0]['old_labels']);
        self::assertSame('awaiting', $this->grid([$id])->getItems()[$id]->getData('kk_queue'));
        self::assertSame(0, (int) $this->grid($ids)->addFieldToFilter('kk_labels', ['eq' => 'priority'])->getSize());
    }

    public function testExactReferenceListsPreserveLiteralsAndPagination(): void
    {
        $first = $this->order('processing');
        $second = $this->order('processing');
        $other = $this->order('processing');
        foreach ([$first => '000101', $second => '000102', $other => '000103'] as $id => $reference) {
            $this->db->update(
                $this->resource->getTableName('sales_order_grid'),
                ['increment_id' => $reference],
                ['entity_id = ?' => $id]
            );
        }
        $ids = [$first, $second, $other];
        $parent = $this->insert('sales_order_item', ['order_id' => $first, 'sku' => 'parent']);
        $this->insert('sales_order_item', [
            'order_id' => $first, 'parent_item_id' => $parent, 'sku' => 'SKU_%?',
        ]);
        $this->insert('sales_order_item', ['order_id' => $second, 'sku' => 'SKU-%?']);
        $this->insert('sales_order_item', ['order_id' => $other, 'sku' => 'SKU-X?']);
        $shipment = $this->insert('sales_shipment', ['order_id' => $first]);
        $split = $this->insert('sales_shipment', ['order_id' => $first]);
        $this->track($first, $shipment, 'TR_%?');
        $this->track($first, $shipment, 'TR_%?');
        $this->track($first, $split, 'TR-SECOND');
        $otherShipment = $this->insert('sales_shipment', ['order_id' => $other]);
        $this->track($other, $otherShipment, 'TR-XX?');

        $orders = $this->grid($ids)->addFieldToFilter('kk_exact_orders', ['eq' => "000101,000102,000101"])
            ->setPageSize(1)->setCurPage(2);
        self::assertSame(2, (int) $orders->getSize());
        self::assertSame([$second], array_keys($orders->getItems()));
        self::assertSame([$first, $second], array_map('intval', $this->grid($ids)
            ->addFieldToFilter('kk_exact_skus', ['eq' => "SKU_%?\nSKU-%?"])->getAllIds()));
        $tracking = $this->grid($ids)->addFieldToFilter('kk_exact_tracking', ['eq' => 'TR_%?,TR-SECOND']);
        self::assertSame(1, (int) $tracking->getSize());
        self::assertSame([$first], array_map('intval', $tracking->getAllIds()));
    }

    public function testRemainingPhysicalLinesAndFulfillmentFilters(): void
    {
        $partial = $this->order('processing');
        $open = $this->order('processing');
        $cleared = $this->order('processing');
        $closed = $this->order('closed');
        $virtual = $this->order('processing', 0, true);
        $ids = [$partial, $open, $cleared, $closed, $virtual];
        $this->insert('sales_order_item', [
            'order_id' => $partial, 'sku' => 'fractional', 'qty_ordered' => '5.5000',
            'qty_shipped' => '1.2500', 'qty_refunded' => '0.5000', 'qty_canceled' => '0.7500',
        ]);
        $this->insert('sales_order_item', [
            'order_id' => $partial, 'sku' => 'already-cleared', 'qty_ordered' => '1', 'qty_shipped' => '1',
        ]);
        $this->insert('sales_order_item', [
            'order_id' => $partial, 'sku' => 'virtual-line', 'is_virtual' => 1, 'qty_ordered' => '20',
        ]);
        $config = $this->insert('sales_order_item', [
            'order_id' => $partial, 'sku' => 'config-parent', 'product_type' => 'configurable', 'qty_ordered' => '2',
        ]);
        $this->insert('sales_order_item', [
            'order_id' => $partial, 'parent_item_id' => $config, 'sku' => 'config-child', 'qty_ordered' => '2',
        ]);
        $this->insert('sales_order_item', ['order_id' => $open, 'sku' => 'open-line', 'qty_ordered' => '1']);
        $this->insert('sales_order_item', [
            'order_id' => $cleared, 'sku' => 'cleared-line', 'qty_ordered' => '1', 'qty_canceled' => '1',
        ]);
        $this->insert('sales_order_item', ['order_id' => $closed, 'sku' => 'closed-line', 'qty_ordered' => '3']);
        $this->insert('sales_order_item', [
            'order_id' => $virtual, 'sku' => 'virtual-order', 'qty_ordered' => '3', 'is_virtual' => 1,
        ]);
        $rows = $this->grid($ids)->getItems();
        self::assertSame(['partial', 'open', 'cleared', 'closed', 'virtual'], array_values(array_map(
            static fn ($row) => $row->getData('kk_fulfillment'),
            $rows
        )));
        $line = Bootstrap::getObjectManager()->create(Item::class, ['data' => [
            'qty_ordered' => 5.5, 'qty_shipped' => 1.25, 'qty_refunded' => 0.5, 'qty_canceled' => 0.75,
        ]]);
        $expected = 2 + $line->getQtyToShip();
        self::assertEquals($expected, (float) $rows[$partial]->getData('kk_remaining_qty'));
        self::assertEquals(0.0, (float) $rows[$closed]->getData('kk_remaining_qty'));
        self::assertEquals(0.0, (float) $rows[$virtual]->getData('kk_remaining_qty'));
        self::assertSame('fractional, config-parent', $rows[$partial]->getData('kk_remaining_skus'));
        self::assertSame([$partial], array_map('intval', $this->grid($ids)
            ->addFieldToFilter('kk_fulfillment', ['eq' => 'partial'])->getAllIds()));
        self::assertSame([$partial], array_map('intval', $this->grid($ids)
            ->addFieldToFilter('kk_remaining_qty', ['eq' => (string) $expected])->getAllIds()));
        self::assertSame([$partial], array_map('intval', $this->grid($ids)
            ->addFieldToFilter('kk_remaining_skus', ['eq' => 'fractional'])
            ->addFieldToFilter('kk_remaining_skus', ['eq' => 'config-parent'])->getAllIds()));
        foreach (['already-cleared', 'virtual-line', 'config-child', 'closed-line', 'virtual-order'] as $sku) {
            self::assertSame(0, (int) $this->grid($ids)
                ->addFieldToFilter('kk_remaining_skus', ['eq' => $sku])->getSize());
        }
    }

    public function testPurchaseDateRangeCombinesWithPartialShipments(): void
    {
        $id = $this->order('processing', 12);
        $old = $this->order('processing', 240);
        foreach ([$id, $old] as $orderId) {
            $this->insert('sales_order_item', [
                'order_id' => $orderId, 'sku' => 'tea', 'qty_ordered' => 3, 'qty_shipped' => 1,
            ]);
        }
        $manager = Bootstrap::getObjectManager();
        $grid = $manager->create(Collection::class);
        $manager->get(GridQuery::class)->apply($grid, Access::FIELDS);
        $criteria = $manager->create(SearchCriteriaBuilder::class);
        foreach (['gteq' => -3, 'lteq' => 1] as $condition => $days) {
            $criteria->addFilter($manager->create(FilterBuilder::class)
                ->setField('created_at')
                ->setValue(gmdate('Y-m-d H:i:s', time() + $days * 86400))
                ->setConditionType($condition)
                ->create());
        }
        $manager->get(FilterPool::class)->applyFilters($grid, $criteria->create());
        $grid->addFieldToFilter('entity_id', ['in' => [$id, $old]])
            ->addFieldToFilter('kk_fulfillment', ['eq' => 'partial'])
            ->setPageSize(30);
        self::assertSame(1, (int) $grid->getSize());
        self::assertSame([$id], array_keys($grid->getItems()));
        self::assertSame('tea', $grid->getFirstItem()->getData('kk_remaining_skus'));
    }

    public function testPartialShipmentCanSpanDifferentItems(): void
    {
        $id = $this->order('processing');
        $this->insert('sales_order_item', ['order_id' => $id, 'sku' => 'sent', 'qty_ordered' => 1, 'qty_shipped' => 1]);
        $this->insert('sales_order_item', ['order_id' => $id, 'sku' => 'next', 'qty_ordered' => 1]);
        $grid = $this->grid([$id])->addFieldToFilter('kk_fulfillment', ['eq' => 'partial']);
        self::assertSame(1, (int) $grid->getSize());
        self::assertSame('next', $grid->getFirstItem()->getData('kk_remaining_skus'));
        self::assertSame('partial', $grid->getFirstItem()->getData('kk_fulfillment'));
    }

    public function testOverlappingRefundsMatchTheInstalledOrderItemModel(): void
    {
        $id = $this->order('processing');
        $data = ['order_id' => $id, 'sku' => 'overlap', 'qty_ordered' => 3, 'qty_shipped' => 2, 'qty_refunded' => 1];
        $this->insert('sales_order_item', $data);
        $quantity = Bootstrap::getObjectManager()->create(Item::class, ['data' => $data])->getQtyToShip();
        $row = $this->grid([$id])->getFirstItem();
        self::assertEquals($quantity, (float) $row->getData('kk_remaining_qty'));
        self::assertSame($quantity > 0 ? 'partial' : 'cleared', $row->getData('kk_fulfillment'));
        self::assertSame($quantity > 0 ? 'overlap' : '', (string) $row->getData('kk_remaining_skus'));
        self::assertSame((int) ($quantity > 0), (int) $this->grid([$id])
            ->addFieldToFilter('kk_remaining_skus', ['eq' => 'overlap'])->getSize());
    }

    public function testBundleShipmentModeDoesNotDoubleCount(): void
    {
        $separate = $this->order('processing');
        $together = $this->order('processing');
        foreach ([$separate => '1', $together => '0'] as $id => $mode) {
            $parent = $this->insert('sales_order_item', [
                'order_id' => $id, 'sku' => 'bundle-' . $mode, 'product_type' => 'bundle',
                'product_options' => json_encode(['shipment_type' => $mode]), 'qty_ordered' => '2',
            ]);
            $this->insert('sales_order_item', [
                'order_id' => $id, 'parent_item_id' => $parent, 'sku' => 'child-a-' . $mode,
                'qty_ordered' => '4', 'qty_shipped' => '1.5',
            ]);
            $this->insert('sales_order_item', [
                'order_id' => $id, 'parent_item_id' => $parent, 'sku' => 'child-b-' . $mode,
                'qty_ordered' => '3', 'qty_canceled' => '1',
            ]);
        }
        $rows = $this->grid([$separate, $together])->getItems();
        self::assertEquals(4.5, (float) $rows[$separate]->getData('kk_remaining_qty'));
        self::assertSame('partial', $rows[$separate]->getData('kk_fulfillment'));
        self::assertSame('child-a-1, child-b-1', $rows[$separate]->getData('kk_remaining_skus'));
        self::assertEquals(2.0, (float) $rows[$together]->getData('kk_remaining_qty'));
        self::assertSame('open', $rows[$together]->getData('kk_fulfillment'));
        self::assertSame('bundle-0', $rows[$together]->getData('kk_remaining_skus'));
    }

    public function testPartialFilterMatchesProjectionAfterOrderChanges(): void
    {
        $split = $this->order('processing');
        $this->insert('sales_order_item', [
            'order_id' => $split, 'sku' => 'sent', 'qty_ordered' => 1, 'qty_shipped' => 1,
        ]);
        $pending = $this->insert('sales_order_item', [
            'order_id' => $split, 'sku' => 'pending', 'qty_ordered' => 2,
        ]);
        $refunded = $this->order('processing');
        $this->insert('sales_order_item', [
            'order_id' => $refunded, 'sku' => 'refunded', 'qty_ordered' => 3,
            'qty_shipped' => 2, 'qty_refunded' => 1,
        ]);
        $canceled = $this->order('processing');
        $this->insert('sales_order_item', [
            'order_id' => $canceled, 'sku' => 'canceled', 'qty_ordered' => 3,
            'qty_shipped' => 1, 'qty_canceled' => 2,
        ]);
        $edited = $this->order('processing');
        $editedLine = $this->insert('sales_order_item', [
            'order_id' => $edited, 'sku' => 'edited', 'qty_ordered' => 3, 'qty_shipped' => 1,
        ]);
        $virtual = $this->order('processing', 0, true);
        $closed = $this->order('closed');
        foreach ([$virtual, $closed] as $id) {
            $this->insert('sales_order_item', [
                'order_id' => $id, 'sku' => 'excluded', 'qty_ordered' => 3, 'qty_shipped' => 1,
            ]);
        }
        $bundle = $this->order('processing');
        $parent = $this->insert('sales_order_item', [
            'order_id' => $bundle, 'sku' => 'bundle', 'product_type' => 'bundle',
            'product_options' => json_encode(['shipment_type' => '1']), 'qty_ordered' => 2,
        ]);
        $this->insert('sales_order_item', [
            'order_id' => $bundle, 'parent_item_id' => $parent, 'sku' => 'bundle-sent',
            'qty_ordered' => 1, 'qty_shipped' => 1,
        ]);
        $this->insert('sales_order_item', [
            'order_id' => $bundle, 'parent_item_id' => $parent, 'sku' => 'bundle-pending', 'qty_ordered' => 1,
        ]);
        $ids = [$split, $refunded, $canceled, $edited, $virtual, $closed, $bundle];
        $rows = $this->grid($ids)->getItems();
        self::assertSame('partial', $rows[$split]->getData('kk_fulfillment'));
        self::assertSame('partial', $rows[$bundle]->getData('kk_fulfillment'));
        self::assertSame('cleared', $rows[$canceled]->getData('kk_fulfillment'));
        self::assertSame('virtual', $rows[$virtual]->getData('kk_fulfillment'));
        self::assertSame('closed', $rows[$closed]->getData('kk_fulfillment'));
        $this->assertPartialFilterMatchesProjection($ids);

        $this->db->update($this->resource->getTableName('sales_order_item'), [
            'qty_canceled' => 2,
        ], ['item_id = ?' => $editedLine]);
        $this->db->delete($this->resource->getTableName('sales_order_item'), ['item_id = ?' => $pending]);
        $this->db->delete($this->resource->getTableName('sales_order'), ['entity_id = ?' => $bundle]);
        $this->db->insertOnDuplicate($this->resource->getTableName('sales_order_grid'), [
            'entity_id' => $bundle, 'status' => 'dispatch_custom',
            'created_at' => gmdate('Y-m-d H:i:s', $_SERVER['REQUEST_TIME']),
        ], ['entity_id']);
        $rows = $this->grid($ids)->getItems();
        self::assertSame('cleared', $rows[$split]->getData('kk_fulfillment'));
        self::assertSame('cleared', $rows[$edited]->getData('kk_fulfillment'));
        self::assertSame('unknown', $rows[$bundle]->getData('kk_fulfillment'));
        $this->assertPartialFilterMatchesProjection($ids);
    }

    private function assertPartialFilterMatchesProjection(array $ids): void
    {
        $expected = [];
        foreach ($this->grid($ids)->getItems() as $id => $row) {
            if ($row->getData('kk_fulfillment') === 'partial') {
                $expected[] = (int) $id;
            }
        }
        $candidates = Bootstrap::getObjectManager()->get(Fulfillment::class)->partialOrders()
            ->where('kk_line.order_id IN (?)', $ids)->order('kk_line.order_id ASC');
        self::assertSame($expected, array_map('intval', $this->db->fetchCol($candidates)));
        $filtered = $this->grid($ids)->addFieldToFilter('kk_fulfillment', ['eq' => 'partial']);
        $expectedCount = count($expected);
        self::assertSame($expectedCount, (int) $filtered->getSize());
        self::assertSame($expected, array_map('intval', $filtered->getAllIds()));
        $pageSize = 1;
        for ($page = 1; $page <= $expectedCount; $page++) {
            $filteredPage = $this->grid($ids)->addFieldToFilter('kk_fulfillment', ['eq' => 'partial'])
                ->setPageSize($pageSize)->setCurPage($page);
            self::assertSame($expectedCount, (int) $filteredPage->getSize());
            self::assertSame(array_slice($expected, $page - 1, $pageSize), array_keys($filteredPage->getItems()));
        }
    }

    private function grid(array $ids): Collection
    {
        $manager = Bootstrap::getObjectManager();
        $grid = $manager->create(Collection::class);
        $manager->get(GridQuery::class)->apply($grid, Access::FIELDS);
        return $grid->addFieldToFilter('entity_id', ['in' => $ids])->setOrder('entity_id', 'ASC')->setPageSize(30);
    }

    private function order(string $state, int $hours = 0, bool $virtual = false): int
    {
        $id = $this->insert('sales_order', ['state' => $state, 'is_virtual' => (int) $virtual]);
        $this->db->insert($this->resource->getTableName('sales_order_grid'), [
            'entity_id' => $id,
            'status' => 'dispatch_custom',
            'created_at' => gmdate('Y-m-d H:i:s', $_SERVER['REQUEST_TIME'] - $hours * 3600),
        ]);
        return $id;
    }

    private function track(int $orderId, int $shipmentId, string $number): void
    {
        $this->insert('sales_shipment_track', [
            'order_id' => $orderId, 'parent_id' => $shipmentId, 'track_number' => $number,
        ]);
    }

    private function insert(string $table, array $data): int
    {
        $name = $this->resource->getTableName($table);
        $this->db->insert($name, $data);
        return (int) $this->db->lastInsertId($name);
    }
}
