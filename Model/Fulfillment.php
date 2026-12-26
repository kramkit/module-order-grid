<?php

declare(strict_types=1);

namespace KramKit\OrderGrid\Model;

use KramKit\OrderGrid\Model\Partial\PagePlan;
use KramKit\OrderGrid\Model\Partial\Storage;
use Magento\Framework\DB\Adapter\AdapterInterface;
use Magento\Framework\DB\Select;
use Magento\Framework\DB\Sql\Expression;
use Magento\Sales\Model\Order\ItemFactory;
use Magento\Sales\Model\ResourceModel\Order\Grid\Collection;

class Fulfillment
{
    private const CLOSED = "kk_order.kk_state IN ('complete', 'closed', 'canceled')";

    /** @var string|null */
    private ?string $remaining = null;

    /**
     * @param ItemFactory $items
     * @param Storage $storage
     */
    public function __construct(
        private readonly ItemFactory $items,
        private readonly Storage $storage
    ) {
    }

    /**
     * Match the installed sales model, including patches that change how refunds overlap with shipments.
     *
     * An unsaved line distinguishes the two core rules once per request, without loading any orders.
     *
     * @return string
     */
    public function remaining(): string
    {
        if ($this->remaining === null) {
            $line = $this->items->create(['data' => [
                'qty_ordered' => 3, 'qty_shipped' => 1, 'qty_refunded' => 1, 'qty_canceled' => 0,
            ]]);
            $shipped = 'COALESCE(kk_line.qty_shipped, 0)';
            $refunded = 'COALESCE(kk_line.qty_refunded, 0)';
            $used = (float) $line->getSimpleQtyToShip() === 2.0
                ? "GREATEST($shipped, $refunded)"
                : "($shipped + $refunded)";
            $this->remaining = "GREATEST(COALESCE(kk_line.qty_ordered, 0) - $used"
                . ' - COALESCE(kk_line.qty_canceled, 0), 0)';
        }
        return $this->remaining;
    }

    /**
     * Use the stored shipment mode for bundles. For a unit shipped together only the parent contributes.
     *
     * For separate shipping only physical children contribute. Never attach a parent from another order.
     *
     * @param AdapterInterface $connection
     * @param string $table
     * @param array $columns
     * @return Select
     */
    private function physicalLines(AdapterInterface $connection, string $table, array $columns): Select
    {
        $options = 'IF(kk_parent.item_id IS NULL, kk_line.product_options, kk_parent.product_options)';
        $separate = "COALESCE(JSON_UNQUOTE(JSON_EXTRACT(IF(JSON_VALID($options), $options, '{}'),"
            . " '$.shipment_type')), '0') = '1'";
        $children = $connection->select()
            ->from(['kk_child' => $table], [new Expression('1')])
            ->where('kk_child.order_id = kk_line.order_id AND kk_child.parent_item_id = kk_line.item_id');
        return $connection->select()
            ->from(['kk_line' => $table], $columns)
            ->joinLeft(
                ['kk_parent' => $table],
                'kk_parent.item_id = kk_line.parent_item_id AND kk_parent.order_id = kk_line.order_id',
                []
            )
            ->where('COALESCE(kk_line.is_virtual, 0) = 0')
            ->where("CASE WHEN COALESCE(kk_line.parent_item_id, 0) = 0"
                . " THEN NOT (($separate) AND EXISTS ($children))"
                . " ELSE kk_parent.item_id IS NOT NULL AND ($separate) END");
    }

    /**
     * Use the native collection's table mappings on live reads.
     *
     * @param Collection $grid
     * @param array $columns
     * @return Select
     */
    private function gridLines(Collection $grid, array $columns): Select
    {
        return $this->physicalLines($grid->getConnection(), $grid->getTable('sales_order_item'), $columns);
    }

    /**
     * A shipped line and an outstanding line need not be the same item.
     *
     * Reuse this exact query for backfill, refresh and dirty candidates in the current statement.
     *
     * @return Select
     */
    public function partialOrders(): Select
    {
        $lines = $this->physicalLines(
            $this->storage->connection(),
            $this->storage->table('sales_order_item'),
            ['order_id']
        );
        $lines->joinInner(
            ['kk_open' => $this->storage->table('sales_order')],
            'kk_open.entity_id = kk_line.order_id',
            []
        )->where("kk_open.is_virtual = 0 AND kk_open.state NOT IN ('complete', 'closed', 'canceled')")
            ->group('kk_line.order_id')
            ->having('MAX(kk_line.qty_shipped) > 0 AND MAX(' . $this->remaining() . ') > 0');
        return $lines;
    }

    /**
     * Preserve Magento's native filter groups and visibility constraints with a single membership predicate.
     *
     * @param Collection $grid
     * @return bool
     */
    public function applyPartialIndex(Collection $grid): bool
    {
        $connection = $grid->getConnection();
        if (!$this->storage->ready($connection, $this->remaining())
            || $grid->getTable('sales_order_item') !== $this->storage->table('sales_order_item')
            || $grid->getTable('sales_order') !== $this->storage->table('sales_order')
        ) {
            return false;
        }
        $live = $this->partialOrders()->where('kk_line.order_id = kk_match.order_id');
        $matches = $connection->select()
            ->from(['kk_match' => $this->storage->table(Storage::INDEX)], ['order_id'])
            ->where("CASE WHEN kk_match.dirty = 0 THEN 1 ELSE EXISTS ($live) END");
        $grid->getSelect()->where("main_table.entity_id IN ($matches)", null, Select::TYPE_CONDITION);
        $grid->setFlag(PagePlan::INDEXED, true);
        return true;
    }

    /**
     * Expose the same line calculations to filters, selection, page snapshots and exports.
     *
     * @param Collection $grid
     * @return array<string, Expression>
     */
    public function columns(Collection $grid): array
    {
        $total = 'SUM(' . $this->remaining() . ')';
        $progress = "CASE WHEN COUNT(*) = 0 THEN 'unknown' WHEN $total = 0 THEN 'cleared'"
            . " WHEN MAX(kk_line.qty_shipped) > 0 THEN 'partial' ELSE 'open' END";
        $quantities = $this->gridLines($grid, [new Expression($total)])
            ->where('kk_line.order_id = main_table.entity_id');
        $states = $this->gridLines($grid, [new Expression($progress)])
            ->where('kk_line.order_id = main_table.entity_id');
        $closed = self::CLOSED;
        $unknown = 'kk_order.kk_state IS NULL OR kk_order.kk_virtual IS NULL';
        return [
            'kk_fulfillment' => new Expression("CASE WHEN $unknown THEN 'unknown'"
                . " WHEN kk_order.kk_virtual = 1 THEN 'virtual' WHEN $closed THEN 'closed' ELSE ($states) END"),
            'kk_remaining_qty' => new Expression("CASE WHEN $unknown THEN NULL"
                . " WHEN kk_order.kk_virtual = 1 OR $closed THEN 0 ELSE ($quantities) END"),
        ];
    }

    /**
     * A shipped line and a pending line may be different items. Let the database stop at each first match.
     *
     * @param Collection $grid
     * @return string
     */
    public function partiallyShipped(Collection $grid): string
    {
        $lines = $this->gridLines($grid, [new Expression('1')])
            ->where('kk_line.order_id = main_table.entity_id');
        $shipped = (clone $lines)->where('kk_line.qty_shipped > 0');
        $pending = $lines->where($this->remaining() . ' > 0');
        return 'kk_order.kk_virtual = 0 AND NOT (' . self::CLOSED . ')'
            . " AND EXISTS ($shipped) AND EXISTS ($pending)";
    }

    /**
     * Return only lines carrying a positive quantity on an open physical order.
     *
     * @param Collection $grid
     * @param array $columns
     * @return Select
     */
    public function pendingLines(Collection $grid, array $columns): Select
    {
        return $this->gridLines($grid, $columns)
            ->joinInner(['kk_open' => $grid->getTable('sales_order')], 'kk_open.entity_id = kk_line.order_id', [])
            ->where("kk_open.is_virtual = 0 AND kk_open.state NOT IN ('complete', 'closed', 'canceled')")
            ->where($this->remaining() . ' > 0');
    }
}
