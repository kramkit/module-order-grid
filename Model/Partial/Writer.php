<?php

declare(strict_types=1);

namespace KramKit\OrderGrid\Model\Partial;

use KramKit\OrderGrid\Model\Fulfillment;
use Magento\Framework\DB\Adapter\AdapterInterface;
use Magento\Framework\Exception\LocalizedException;
use Throwable;

class Writer
{
    private const BATCH = 1000;

    /**
     * @param Storage $storage
     * @param Fulfillment $fulfillment
     */
    public function __construct(
        private readonly Storage $storage,
        private readonly Fulfillment $fulfillment
    ) {
    }

    /**
     * Include stale candidate IDs in the walk, even if their parent orders no longer exist.
     *
     * @return int
     */
    public function upperBound(): int
    {
        $db = $this->storage->connection();
        $orders = $db->select()->from($this->storage->table('sales_order'), ['MAX(entity_id)']);
        $previous = $db->select()->from($this->storage->table(Storage::INDEX), ['MAX(order_id)']);
        return max((int) $db->fetchOne($orders), (int) $db->fetchOne($previous));
    }

    /**
     * Reconcile a bounded range and commit the cursor with its rows.
     *
     * @param int $cursor
     * @param int $target
     * @return int
     */
    public function advance(int $cursor, int $target): int
    {
        $db = $this->storage->connection();
        $upper = $target;
        foreach (['sales_order' => 'entity_id', Storage::INDEX => 'order_id'] as $table => $key) {
            $boundary = $db->select()->from($this->storage->table($table), [$key])
                ->where($key . ' > ?', $cursor)->where($key . ' <= ?', $upper)
                ->order($key . ' ASC')->limit(1, self::BATCH - 1);
            $last = $db->fetchOne($boundary);
            if ($last !== false) {
                $upper = (int) $last;
            }
        }
        $this->writeBatch($db, $cursor, $upper);
        return $upper;
    }

    /**
     * Consume one batch of committed source changes.
     *
     * @return int
     */
    public function refresh(): int
    {
        return $this->writeBatch($this->storage->connection(), null, null);
    }

    /**
     * Lock the markers before the first consistent read. Writers changing these orders will then
     * publish a new dirty marker after the batch commits. A concurrent insert of a previously
     * absent marker must retain its dirty flag, even under READ COMMITTED.
     *
     * @param AdapterInterface $db
     * @param int|null $cursor
     * @param int|null $upper
     * @return int
     * @throws Throwable
     */
    private function writeBatch(AdapterInterface $db, ?int $cursor, ?int $upper): int
    {
        if ($db->getTransactionLevel() !== 0) {
            throw new LocalizedException(__('Run the partial shipment index outside an existing transaction.'));
        }
        $table = $this->storage->table(Storage::INDEX);
        $markers = $db->select()->from($table, ['order_id'])->order('order_id ASC')->forUpdate();
        if ($cursor === null) {
            $markers->where('dirty = 1')->limit(self::BATCH);
        } else {
            $markers->where('order_id > ?', $cursor)->where('order_id <= ?', $upper);
        }
        $db->beginTransaction();
        try {
            $locked = $db->fetchCol($markers);
            if ($cursor !== null || $locked) {
                $matches = $this->fulfillment->partialOrders();
                if ($cursor === null) {
                    $matches->where('kk_line.order_id IN (?)', $locked);
                } else {
                    $matches->where('kk_line.order_id > ?', $cursor)->where('kk_line.order_id <= ?', $upper);
                }
                $this->publish($db, $table, $locked, $db->fetchCol($matches));
            }
            if ($cursor !== null) {
                $db->update($this->storage->table(Storage::STATE), ['last_id' => $upper], ['id = ?' => 1]);
            }
            $db->commit();
            return count($locked);
        } catch (Throwable $error) {
            $db->rollBack();
            throw $error;
        }
    }

    /**
     * Keep only clean matches and changes that have yet to be reconciled.
     *
     * @param AdapterInterface $db
     * @param string $table
     * @param array $locked
     * @param array $partial
     * @return void
     */
    private function publish(AdapterInterface $db, string $table, array $locked, array $partial): void
    {
        $removed = array_diff($locked, $partial);
        $retained = array_intersect($locked, $partial);
        $added = array_diff($partial, $locked);
        if ($removed) {
            $db->delete($table, ['order_id IN (?)' => $removed]);
        }
        if ($retained) {
            $db->update($table, ['dirty' => 0], ['order_id IN (?)' => $retained]);
        }
        if ($added) {
            $rows = array_map(static fn ($id) => ['order_id' => $id, 'dirty' => 0], array_values($added));
            $db->insertOnDuplicate($table, $rows, ['order_id']);
        }
    }
}
