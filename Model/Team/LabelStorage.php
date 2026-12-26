<?php

declare(strict_types=1);

namespace KramKit\OrderGrid\Model\Team;

use Magento\Framework\App\ResourceConnection;
use Magento\Framework\DB\Adapter\AdapterInterface;
use Psr\Log\LoggerInterface;
use Throwable;

class LabelStorage
{
    public const STATE_TABLE = 'kramkit_ordergrid_label_state';
    public const ASSIGNMENT_TABLE = 'kramkit_ordergrid_label_assignment';
    public const HISTORY_TABLE = 'kramkit_ordergrid_label_history';
    public const HISTORY_LIMIT = 50;
    private const RESOURCE = 'sales';

    /** @var bool|null */
    private ?bool $available = null;

    /**
     * @param ResourceConnection $resources
     * @param LoggerInterface $logger
     */
    public function __construct(
        private readonly ResourceConnection $resources,
        private readonly LoggerInterface $logger
    ) {
    }

    /**
     * Cache the table availability for this request.
     *
     * @return bool
     */
    public function isAvailable(): bool
    {
        if ($this->available === null) {
            try {
                $connection = $this->connection();
                $this->available = $connection->isTableExists($this->table(self::STATE_TABLE))
                    && $connection->isTableExists($this->table(self::ASSIGNMENT_TABLE))
                    && $connection->isTableExists($this->table(self::HISTORY_TABLE));
            } catch (Throwable $exception) {
                $this->logger->error('Unable to verify order team label storage.', ['exception' => $exception]);
                $this->available = false;
            }
        }

        return $this->available;
    }

    /**
     * Read the current labels and their version in one snapshot.
     *
     * @param int $orderId
     * @return array{labels: list<string>, version: int}
     */
    public function read(int $orderId): array
    {
        $connection = $this->connection();
        // Read the version and labels in one statement, even if another admin saves concurrently.
        $select = $connection->select()
            ->from(['label_state' => $this->table(self::STATE_TABLE)], ['version'])
            ->joinLeft(
                ['assignment' => $this->table(self::ASSIGNMENT_TABLE)],
                'assignment.order_id = label_state.order_id',
                ['label_code']
            )
            ->where('label_state.order_id = ?', $orderId)
            ->order('assignment.label_code ASC');
        $rows = $connection->fetchAll($select);
        $labels = array_filter(array_column($rows, 'label_code'), 'is_string');

        return ['labels' => array_values($labels), 'version' => (int) ($rows[0]['version'] ?? 0)];
    }

    /**
     * Read recent changes through the version already shown to the administrator.
     *
     * @param int $orderId
     * @param int $version
     * @return list<array{
     *     actor_id: int, actor_username: string, old_labels: list<string>, new_labels: list<string>, created_at: string
     * }>
     */
    public function history(int $orderId, int $version): array
    {
        $connection = $this->connection();
        $select = $connection->select()
            ->from(
                $this->table(self::HISTORY_TABLE),
                ['actor_id', 'actor_username', 'old_labels', 'new_labels', 'created_at']
            )
            ->where('order_id = ?', $orderId)
            ->where('version <= ?', $version)
            ->order('version DESC')
            ->limit(self::HISTORY_LIMIT);

        return array_map(static fn (array $row): array => [
            'actor_id' => (int) $row['actor_id'],
            'actor_username' => $row['actor_username'],
            'old_labels' => json_decode($row['old_labels'], true, 4, JSON_THROW_ON_ERROR),
            'new_labels' => json_decode($row['new_labels'], true, 4, JSON_THROW_ON_ERROR),
            'created_at' => $row['created_at'],
        ], $connection->fetchAll($select));
    }

    /**
     * Replace labels and record the change in a single transaction.
     *
     * @param int $orderId
     * @param int $expectedVersion
     * @param array $labels
     * @param int $actorId
     * @param string $actorUsername
     * @return array{labels: list<string>, version: int}
     * @throws VersionConflictException
     */
    public function save(int $orderId, int $expectedVersion, array $labels, int $actorId, string $actorUsername): array
    {
        $labels = LabelCatalog::normalize($labels);
        $connection = $this->connection();
        $stateTable = $this->table(self::STATE_TABLE);
        $assignments = $this->table(self::ASSIGNMENT_TABLE);
        $history = $this->table(self::HISTORY_TABLE);
        $where = ['order_id = ?' => $orderId];

        $connection->beginTransaction();
        try {
            if ($expectedVersion === 0 && $labels !== []) {
                // Give competing first writes the same row lock as later edits.
                $connection->insertOnDuplicate($stateTable, ['order_id' => $orderId, 'version' => 0], ['order_id']);
            }
            $select = $connection->select()->from($stateTable, ['version'])
                ->where('order_id = ?', $orderId)->forUpdate();
            /** @var string|int|false $storedVersion PDO returns false when the state row is absent. */
            $storedVersion = $connection->fetchOne($select);
            $version = (int) $storedVersion;
            if ($expectedVersion !== $version || ($storedVersion === false && $labels !== [])) {
                throw new VersionConflictException(__('Team labels changed. Reload the labels and try again.'));
            }
            if ($storedVersion === false) {
                // An untouched order has no assignments. A later query could see a concurrent first write.
                $connection->commit();
                return ['labels' => [], 'version' => 0];
            }

            $select = $connection->select()->from($assignments, ['label_code'])
                ->where('order_id = ?', $orderId)->order('label_code ASC')->forUpdate();
            $previous = $connection->fetchCol($select);
            if ($previous === $labels) {
                $connection->commit();
                return ['labels' => $labels, 'version' => $version];
            }

            $connection->delete($assignments, $where);
            if ($labels !== []) {
                $rows = array_map(
                    static fn (string $code): array => ['order_id' => $orderId, 'label_code' => $code],
                    $labels
                );
                $connection->insertMultiple($assignments, $rows);
            }

            ++$version;
            $connection->update($stateTable, ['version' => $version], $where);
            $connection->insert($history, [
                'order_id' => $orderId,
                'version' => $version,
                'actor_id' => $actorId,
                'actor_username' => $actorUsername,
                'old_labels' => json_encode($previous, JSON_THROW_ON_ERROR),
                'new_labels' => json_encode($labels, JSON_THROW_ON_ERROR),
                'created_at' => gmdate('Y-m-d H:i:s'),
            ]);
            $connection->commit();
        } catch (Throwable $exception) {
            $connection->rollBack();
            throw $exception;
        }

        return ['labels' => $labels, 'version' => $version];
    }

    /**
     * Use the connection configured for the sales resource.
     *
     * @return AdapterInterface
     */
    private function connection(): AdapterInterface
    {
        return $this->resources->getConnection(self::RESOURCE);
    }

    /**
     * Resolve the table on the sales connection, including the configured prefix.
     *
     * @param string $name
     * @return string
     */
    private function table(string $name): string
    {
        return $this->resources->getTableName($name, self::RESOURCE);
    }
}
