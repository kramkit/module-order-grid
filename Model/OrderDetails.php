<?php

declare(strict_types=1);

namespace KramKit\OrderGrid\Model;

use KramKit\OrderGrid\Model\Team\LabelCatalog;
use KramKit\OrderGrid\Model\Team\LabelStorage;
use Magento\Framework\DB\Select;
use Magento\Framework\DB\Sql\Expression;
use Magento\Sales\Model\ResourceModel\Order\Grid\Collection;

class OrderDetails
{
    public const REFERENCES = [
        'kk_tracking' => ['sales_shipment_track', 'track_number'],
        'kk_invoices' => ['sales_invoice', 'increment_id'],
        'kk_shipments' => ['sales_shipment', 'increment_id'],
        'kk_tracking_gaps' => ['sales_shipment', 'increment_id'],
        'kk_creditmemos' => ['sales_creditmemo', 'increment_id'],
        'kk_labels' => [LabelStorage::ASSIGNMENT_TABLE, 'label_code'],
    ];

    /**
     * @param SnapshotFormatter $formatter
     * @param GridQuery $query
     * @param Fulfillment $fulfillment
     */
    public function __construct(
        private readonly SnapshotFormatter $formatter,
        private readonly GridQuery $query,
        private readonly Fulfillment $fulfillment
    ) {
    }

    /**
     * Use a tagged union to avoid multiplication between independent sets of items and documents.
     *
     * @param Collection $grid
     * @param int[] $ids
     * @param string[] $fields
     * @return array<int, array<string, string>>
     */
    public function read(Collection $grid, array $ids, array $fields): array
    {
        $connection = $grid->getConnection();
        $parts = [];
        $items = in_array('kk_skus', $fields, true);
        if ($items) {
            $parts[] = $connection->select()->from($grid->getTable('sales_order_item'), [
                'order_id', 'kind' => new Expression("'items'"), 'position' => 'item_id',
                'sku' => $this->referenceValue('sku'), 'parent_item_id', 'name', 'qty_ordered',
            ])->where('order_id IN (?)', $ids);
        }

        $references = array_intersect_key(self::REFERENCES, array_flip($fields));
        $null = new Expression('NULL');
        foreach ($references as $key => [$table, $column]) {
            $part = $connection->select()->from(['kk_detail' => $grid->getTable($table)], [
                'order_id',
                'kind' => new Expression($connection->quote($key)),
                'position' => $key === 'kk_labels' ? new Expression('0') : 'entity_id',
                'sku' => $this->referenceValue($column),
                'parent_item_id' => $key === 'kk_tracking' ? 'parent_id' : $null,
                'name' => $null,
                'qty_ordered' => $null,
            ])->where('order_id IN (?)', $ids);
            if ($key === 'kk_tracking_gaps') {
                $part->where($this->query->missingNumber($grid));
            }
            $parts[] = $part;
        }

        $pending = in_array('kk_remaining_skus', $fields, true);
        if ($pending) {
            $parts[] = $this->fulfillment->pendingLines($grid, [
                'order_id', 'kind' => new Expression("'kk_remaining_skus'"), 'position' => 'item_id',
                'sku' => $this->referenceValue('kk_line.sku'), 'parent_item_id' => $null,
                'name' => $null, 'qty_ordered' => $null,
            ])->where('kk_line.order_id IN (?)', $ids);
        }
        if (!$parts) {
            return [];
        }
        $statement = $parts[0];
        if (count($parts) > 1) {
            $statement = $connection->select();
            $statement->union($parts, Select::SQL_UNION_ALL);
        }
        $statement->order(['order_id ASC', 'kind ASC', 'position ASC']);
        $rows = [];
        foreach ($connection->fetchAll($statement) as $row) {
            $rows[(int) $row['order_id']][$row['kind']][] = $row;
        }

        $output = [];
        foreach ($ids as $id) {
            $group = $rows[$id] ?? [];
            $output[$id] = $items ? $this->formatter->formatItems($group['items'] ?? []) : [];
            if ($pending) {
                $output[$id]['kk_remaining_skus'] = $this->formatter->formatReferences(
                    array_column($group['kk_remaining_skus'] ?? [], 'sku')
                );
            }
            if (in_array('kk_shipment_tracking', $fields, true)) {
                $output[$id]['kk_shipment_tracking'] = $this->formatter->formatShipmentTracking(
                    array_column($group['kk_shipments'] ?? [], 'sku', 'position'),
                    $group['kk_tracking'] ?? []
                );
            }
            foreach (array_keys($references) as $key) {
                $values = array_column($group[$key] ?? [], 'sku');
                if ($key === 'kk_labels') {
                    $output[$id][$key] = implode(',', array_intersect(LabelCatalog::CODES, $values));
                } else {
                    $output[$id][$key] = $this->formatter->formatReferences($values);
                }
            }
        }
        return $output;
    }

    /**
     * Normalize identifiers from tables created with different default collations during upgrades.
     *
     * @param string $column
     * @return Expression
     */
    private function referenceValue(string $column): Expression
    {
        return new Expression("CONVERT({$column} USING utf8mb4) COLLATE utf8mb4_general_ci");
    }
}
