<?php

declare(strict_types=1);

namespace KramKit\OrderGrid\Model;

use Magento\Framework\DB\Select;
use Magento\Framework\DB\Sql\Expression;
use Magento\Sales\Model\ResourceModel\Order\Grid\Collection;

class GridQuery
{
    public const ACTIVE = 'kramkit_order_grid_active';
    private const VALID_TRACK = 't.parent_id = kk_detail.entity_id AND t.order_id = kk_detail.order_id'
        . " AND t.track_number REGEXP '[^[:space:]]'";
    private const ORDER_FIELDS = [
        'kk_queue', 'kk_dispatch', 'kk_tracking_status', 'kk_qty', 'kk_shipping_method',
        'kk_coupon', 'kk_weight', 'kk_order_type', 'kk_tax', 'kk_discount', 'kk_fulfillment', 'kk_remaining_qty',
    ];
    private const DESTINATION = [
        'kk_country' => 'country_id', 'kk_destination_city' => 'city',
        'kk_postcode' => 'postcode', 'kk_company' => 'company',
    ];

    /**
     * @var string
     */
    private readonly string $asOf;

    /**
     * @param DispatchTargets $targets
     * @param Fulfillment $fulfillment
     */
    public function __construct(
        private readonly DispatchTargets $targets,
        private readonly Fulfillment $fulfillment
    ) {
        $this->asOf = gmdate('Y-m-d H:i:s');
    }

    /**
     * Leave the default paging and count queries unchanged.
     *
     * @param Collection $grid
     * @param string $field
     * @return void
     */
    public function prepareField(Collection $grid, string $field): void
    {
        $destination = isset(self::DESTINATION[$field]);
        if ($destination || in_array($field, self::ORDER_FIELDS, true)) {
            $this->joinOrder($grid, $grid->getSelect(), $destination);
        }
    }

    /**
     * Only one-to-one joins may participate in paging, counts or order selection.
     *
     * @param Collection $grid
     * @param Select $select
     * @param bool $destination
     * @return void
     */
    private function joinOrder(Collection $grid, Select $select, bool $destination): void
    {
        $tables = $select->getPart(Select::FROM);
        if (!isset($tables['kk_order'])) {
            $orders = $grid->getConnection()->select()->from($grid->getTable('sales_order'), [
                'kk_order_id' => 'entity_id',
                'kk_state' => 'state',
                'kk_virtual' => 'is_virtual',
                'kk_quantity' => 'total_qty_ordered',
                'kk_method' => 'shipping_method',
                'kk_code' => 'coupon_code',
                'kk_guest' => 'customer_is_guest',
                'kk_mass' => 'weight',
                'kk_tax_amount' => 'tax_amount',
                'kk_discount_amount' => 'discount_amount',
                'kk_address_id' => 'shipping_address_id',
            ]);
            $select->joinLeft(['kk_order' => $orders], 'kk_order.kk_order_id = main_table.entity_id', []);
        }

        if ($destination && !isset($tables['kk_address'])) {
            $addresses = $grid->getConnection()->select()
                ->from($grid->getTable('sales_order_address'), [
                    'kk_id' => 'entity_id', 'kk_parent' => 'parent_id', ...self::DESTINATION,
                ])->where('address_type = ?', 'shipping');
            $select->joinLeft(
                ['kk_address' => $addresses],
                'kk_address.kk_id = kk_order.kk_address_id AND kk_address.kk_parent = main_table.entity_id',
                []
            );
        }
    }

    /**
     * Register only the permitted expressions. The collection is private to this report request.
     *
     * @param Collection $grid
     * @param string[] $fields
     * @return void
     */
    public function apply(Collection $grid, array $fields): void
    {
        foreach ($this->columns($grid, $fields) as $field => $source) {
            $grid->addFilterToMap($field, $source);
        }
        foreach ($fields as $field) {
            $grid->setFlag(self::ACTIVE . '_' . $field, true);
        }
        $grid->setFlag(self::ACTIVE, true);
    }

    /**
     * Match a tracking number to both the shipment and its order, ignoring whitespace-only placeholders.
     *
     * The outer sales_shipment table is always aliased as kk_detail.
     *
     * @param Collection $grid
     * @return string
     */
    public function missingNumber(Collection $grid): string
    {
        $tracks = $grid->getConnection()->select()
            ->from(['t' => $grid->getTable('sales_shipment_track')], [new Expression('1')])
            ->where(self::VALID_TRACK);
        return "NOT EXISTS ({$tracks})";
    }

    /**
     * Let the optimizer start at shipments for a broad tracking filter. Multiple gaps still match one order.
     *
     * @param Collection $grid
     * @return string
     */
    private function ordersWithGaps(Collection $grid): string
    {
        $gaps = $grid->getConnection()->select()->distinct()
            ->from(['kk_detail' => $grid->getTable('sales_shipment')], ['order_id'])
            ->joinLeft(['t' => $grid->getTable('sales_shipment_track')], self::VALID_TRACK, [])
            ->where('t.entity_id IS NULL');
        return "main_table.entity_id IN ({$gaps})";
    }

    /**
     * Build independent signals from the same dispatch rules used by the filters.
     *
     * @param Collection $grid
     * @return array<string, string>
     */
    private function conditions(Collection $grid): array
    {
        $connection = $grid->getConnection();
        $shipments = $connection->select()
            ->from(['kk_detail' => $grid->getTable('sales_shipment')], [new Expression('1')])
            ->where('kk_detail.order_id = main_table.entity_id');
        $untracked = (clone $shipments)->where($this->missingNumber($grid));
        $counts = (clone $shipments)->reset(Select::COLUMNS)->columns(new Expression('COUNT(*)'));
        $now = $this->targets->thresholdExpression($this->asOf);
        $later = $this->targets->thresholdExpression(gmdate('Y-m-d H:i:s', strtotime($this->asOf . ' UTC') + 7200));
        $open = "kk_order.kk_virtual = 0 AND kk_order.kk_state NOT IN ('complete', 'closed', 'canceled')"
            . " AND main_table.created_at IS NOT NULL AND NOT EXISTS ({$shipments})";
        return [
            'sent' => "EXISTS ({$shipments})",
            'count' => "({$counts})",
            'missing' => "EXISTS ({$untracked})",
            'open' => $open,
            'late' => "main_table.created_at <= ({$now})",
            'soon' => "main_table.created_at <= ({$later})",
        ];
    }

    /**
     * Avoid evaluating the entire status expression when looking up a broad operational queue.
     *
     * @param Collection $grid
     * @param string $field
     * @param string $value
     * @return bool
     */
    public function filterSignal(Collection $grid, string $field, string $value): bool
    {
        if ($field === 'kk_fulfillment' && $value === 'partial') {
            $grid->getSelect()->where($this->fulfillment->partiallyShipped($grid), null, Select::TYPE_CONDITION);
            return true;
        }
        if (!in_array($field, ['kk_dispatch', 'kk_tracking_status', 'kk_queue'], true)) {
            return false;
        }
        $rules = $this->conditions($grid);
        $predicate = match ($field . '/' . $value) {
            'kk_dispatch/overdue' => $rules['open'] . ' AND ' . $rules['late'],
            'kk_dispatch/soon' => $rules['open'] . ' AND NOT (' . $rules['late'] . ') AND ' . $rules['soon'],
            'kk_dispatch/awaiting' => $rules['open'] . ' AND NOT (' . $rules['soon'] . ')',
            'kk_tracking_status/missing' => 'COALESCE(kk_order.kk_virtual, 0) = 0 AND kk_order.kk_order_id IS NOT NULL'
                . ' AND ' . $this->ordersWithGaps($grid),
            'kk_queue/missing_tracking' => "kk_order.kk_virtual = 0 AND COALESCE(kk_order.kk_state, '')"
                . " NOT IN ('closed', 'canceled', 'holded', 'payment_review', 'pending_payment')"
                . ' AND ' . $this->ordersWithGaps($grid),
            'kk_queue/overdue' => "kk_order.kk_state IN ('new','processing') AND "
                . $rules['open'] . ' AND ' . $rules['late'],
            default => null,
        };
        if ($predicate === null) {
            return false;
        }
        $grid->getSelect()->where($predicate, null, Select::TYPE_CONDITION);
        return true;
    }

    /**
     * Use the same rules when filtering, showing and exporting the selected orders.
     *
     * @param Collection $grid
     * @param string[] $fields
     * @return array<string, Expression|string>
     */
    private function columns(Collection $grid, array $fields): array
    {
        $r = $this->conditions($grid);
        $asOf = $grid->getConnection()->quote($this->asOf);
        $age = "GREATEST(0, TIMESTAMPDIFF(HOUR, main_table.created_at, {$asOf}))";
        $tracking = "CASE
            WHEN kk_order.kk_order_id IS NULL THEN 'unknown'
            WHEN kk_order.kk_virtual = 1 THEN 'virtual'
            WHEN NOT {$r['sent']} THEN 'none'
            WHEN {$r['missing']} THEN 'missing'
            ELSE 'tracked' END";
        $queue = "CASE
            WHEN kk_order.kk_order_id IS NULL THEN 'unknown'
            WHEN kk_order.kk_state IN ('closed', 'canceled') THEN 'closed'
            WHEN kk_order.kk_state = 'holded' THEN 'hold'
            WHEN kk_order.kk_state = 'payment_review' THEN 'review'
            WHEN kk_order.kk_state = 'pending_payment' THEN 'payment'
            WHEN kk_order.kk_virtual = 0 AND {$r['missing']} THEN 'missing_tracking'
            WHEN kk_order.kk_state = 'complete' THEN 'closed'
            WHEN kk_order.kk_state IN ('new', 'processing') AND {$r['open']}
                THEN CASE WHEN {$r['late']} THEN 'overdue' ELSE 'awaiting' END
            ELSE 'other' END";
        $dispatch = "CASE
            WHEN kk_order.kk_order_id IS NULL OR kk_order.kk_virtual IS NULL THEN 'unknown'
            WHEN kk_order.kk_virtual = 1 THEN 'virtual'
            WHEN {$r['sent']} THEN 'sent'
            WHEN kk_order.kk_state IN ('complete', 'closed', 'canceled') THEN 'closed'
            WHEN main_table.created_at IS NULL OR kk_order.kk_state IS NULL THEN 'unknown'
            WHEN {$r['late']} THEN 'overdue'
            WHEN {$r['soon']} THEN 'soon'
            ELSE 'awaiting' END";
        $columns = [
            'kk_queue' => new Expression($queue),
            'kk_shipment_pattern' => new Expression(
                "CASE {$r['count']} WHEN 0 THEN 'none' WHEN 1 THEN 'single' ELSE 'split' END"
            ),
            'kk_dispatch' => new Expression($dispatch),
            'kk_tracking_status' => new Expression($tracking),
            'kk_age_hours' => new Expression($age),
            'kk_qty' => 'kk_order.kk_quantity',
            'kk_weight' => 'kk_order.kk_mass',
            'kk_order_type' => new Expression(
                "CASE kk_order.kk_guest WHEN 1 THEN 'guest' WHEN 0 THEN 'account' ELSE 'unknown' END"
            ),
            'kk_paid' => new Expression('COALESCE(main_table.total_paid, 0)'),
            'kk_balance' => new Expression(
                'GREATEST(ROUND(main_table.grand_total - COALESCE(main_table.total_paid, 0), 2), 0)'
            ),
            'kk_discount' => new Expression('ABS(kk_order.kk_discount_amount)'),
            'kk_tax' => 'kk_order.kk_tax_amount',
            'kk_currency' => 'main_table.order_currency_code',
            'kk_shipping_method' => 'kk_order.kk_method',
            'kk_coupon' => 'kk_order.kk_code',
        ];
        if (array_intersect(['kk_fulfillment', 'kk_remaining_qty'], $fields)) {
            $columns += $this->fulfillment->columns($grid);
        }
        foreach (array_keys(self::DESTINATION) as $field) {
            $columns[$field] = 'kk_address.' . $field;
        }
        return array_intersect_key($columns, array_flip($fields));
    }

    /**
     * Select only the page IDs and fields permitted by this request.
     *
     * @param Collection $grid
     * @param string[] $fields
     * @return Select
     */
    public function snapshot(Collection $grid, array $fields): Select
    {
        $snapshot = $grid->getConnection()->select()
            ->from(['main_table' => $grid->getMainTable()], ['order_id' => 'entity_id']);
        $this->joinOrder($grid, $snapshot, (bool) array_intersect(array_keys(self::DESTINATION), $fields));
        return $snapshot->columns($this->columns($grid, $fields));
    }
}
