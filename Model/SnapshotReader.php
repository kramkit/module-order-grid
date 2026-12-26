<?php

declare(strict_types=1);

namespace KramKit\OrderGrid\Model;

use Magento\Sales\Model\ResourceModel\Order\Grid\Collection;

class SnapshotReader
{
    private const CHUNK_SIZE = 500;

    /**
     * @param OrderDetails $details
     * @param GridQuery $query
     * @param DispatchTargets $targets
     */
    public function __construct(
        private readonly OrderDetails $details,
        private readonly GridQuery $query,
        private readonly DispatchTargets $targets
    ) {
    }

    /**
     * Populate only the documents and fields selected for this report.
     *
     * @param Collection $collection
     * @return void
     */
    public function enrich(Collection $collection): void
    {
        if (!$collection->isLoaded()) {
            return;
        }
        $fields = array_filter(
            Access::FIELDS,
            static fn (string $field) => $collection->getFlag(GridQuery::ACTIVE . '_' . $field)
        );
        $documents = [];
        foreach ($collection->getItems() as $document) {
            $documents[(int) $document->getData('entity_id')] = $document;
        }
        if (!$documents || !$fields) {
            return;
        }

        $snapshot = $this->query->snapshot($collection, $fields);
        $allowed = array_flip($fields);
        foreach (array_chunk(array_keys($documents), self::CHUNK_SIZE) as $ids) {
            $batch = (clone $snapshot)->where('main_table.entity_id IN (?)', $ids);
            $rows = $collection->getConnection()->fetchAll($batch);
            $details = $this->details->read($collection, $ids, $fields);
            foreach ($rows as $row) {
                $id = (int) $row['order_id'];
                $document = $documents[$id];
                $store = (int) $document->getData('store_id');
                $created = (string) $document->getData('created_at');
                if (isset($allowed['kk_policy'])) {
                    $row['kk_policy'] = $this->targets->policyLabel($store);
                }
                if (isset($allowed['kk_deadline'])) {
                    $open = in_array($row['kk_dispatch'] ?? null, ['awaiting', 'soon', 'overdue'], true);
                    $row['kk_deadline'] = $open && $created !== ''
                        ? $this->targets->deadline($store, $created)
                        : '';
                }
                if (isset($allowed['kk_signals'])) {
                    $row['kk_signals'] = $this->signals($row);
                }
                $document->addData(array_intersect_key($row + ($details[$id] ?? []), $allowed));
            }
        }
    }

    /**
     * Keep concurrent risks visible even when a higher-priority status wins the main badge.
     *
     * @param array $row
     * @return string
     */
    private function signals(array $row): string
    {
        $signals = [
            match ($row['kk_queue'] ?? null) {
                'hold' => __('On hold'),
                'review' => __('Payment review'),
                'payment' => __('Pending payment'),
                default => null,
            },
            match ($row['kk_dispatch'] ?? null) {
                'overdue' => __('Dispatch overdue'),
                'soon' => __('Due within 2 hours'),
                default => null,
            },
            ($row['kk_fulfillment'] ?? null) === 'partial' ? __('Partially shipped') : null,
            ($row['kk_tracking_status'] ?? null) === 'missing' ? __('Missing tracking') : null,
        ];
        return implode(' · ', array_filter($signals));
    }
}
