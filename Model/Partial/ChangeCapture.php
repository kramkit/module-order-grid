<?php

declare(strict_types=1);

namespace KramKit\OrderGrid\Model\Partial;

use Magento\Framework\App\ResourceConnection;
use Magento\Framework\DB\Adapter\AdapterInterface;
use Magento\Framework\DB\Ddl\Trigger;
use Magento\Framework\Exception\LocalizedException;

class ChangeCapture
{
    private const RESOURCE = 'sales';
    private const PROJECTION = 'kramkit_ordergrid_partial';
    private const SOURCES = [
        'sales_order' => ['entity_id', 'state', 'is_virtual'],
        'sales_order_item' => [
            'order_id', 'item_id', 'parent_item_id', 'is_virtual', 'qty_ordered', 'qty_shipped',
            'qty_refunded', 'qty_canceled', 'product_options',
        ],
    ];

    /**
     * @param ResourceConnection $resource
     */
    public function __construct(private readonly ResourceConnection $resource)
    {
    }

    /**
     * Create missing capture triggers after checking every reserved name.
     *
     * @return void
     * @throws LocalizedException
     */
    public function install(): void
    {
        $connection = $this->resource->getConnection(self::RESOURCE);
        if (!$connection->isTableExists($this->resource->getTableName(self::PROJECTION, self::RESOURCE))) {
            throw new LocalizedException(__('The partial shipment index table is unavailable.'));
        }

        $definitions = $this->definitions($connection);
        $installed = $this->installed($connection, $definitions);
        $this->assertOwnership($definitions, $installed);
        foreach (array_diff_key($definitions, $installed) as $name => $definition) {
            $trigger = (new Trigger())->setName($name)
                ->setTable($connection->quoteIdentifier($definition['table']))
                ->setTime(Trigger::TIME_AFTER)
                ->setEvent($definition['event'])
                ->addStatement($definition['statement']);
            $connection->createTrigger($trigger);
        }

        if ($this->fingerprint() === null) {
            throw new LocalizedException(__('The partial shipment change capture could not be verified.'));
        }
    }

    /**
     * Remove only verified capture triggers after checking every reserved name.
     *
     * @return void
     * @throws LocalizedException
     */
    public function uninstall(): void
    {
        $connection = $this->resource->getConnection(self::RESOURCE);
        $definitions = $this->definitions($connection);
        $installed = $this->installed($connection, $definitions);
        $this->assertOwnership($definitions, $installed);
        foreach (array_keys($installed) as $name) {
            $connection->dropTrigger($name);
        }
    }

    /**
     * Identify the complete verified installation, including the lifetime of each trigger.
     *
     * @return string|null
     */
    public function fingerprint(): ?string
    {
        try {
            $connection = $this->resource->getConnection(self::RESOURCE);
            $definitions = $this->definitions($connection);
            $installed = $this->installed($connection, $definitions);
            if (count($installed) !== count($definitions)) {
                return null;
            }
            $this->assertOwnership($definitions, $installed);
            foreach ($installed as $row) {
                if (empty($row['created'])) {
                    return null;
                }
            }
            ksort($installed);
            return hash('sha256', json_encode($installed, JSON_THROW_ON_ERROR));
        } catch (\Exception) {
            return null;
        }
    }

    /**
     * Build distinct trigger names from the resolved source and projection tables.
     *
     * @param AdapterInterface $connection
     * @return array<string, array<string, string>>
     */
    private function definitions(AdapterInterface $connection): array
    {
        $projection = $this->resource->getTableName(self::PROJECTION, self::RESOURCE);
        // phpcs:ignore Magento2.SQL.RawQuery -- A trigger body requires SQL with row references.
        $insert = 'INSERT INTO ' . $connection->quoteIdentifier($projection) . ' (`order_id`, `dirty`) VALUES ';
        $update = ' ON DUPLICATE KEY UPDATE `dirty` = 1;';
        $definitions = [];
        foreach (self::SOURCES as $source => $columns) {
            $table = $this->resource->getTableName($source, self::RESOURCE);
            $old = 'OLD.' . $connection->quoteIdentifier($columns[0]);
            $new = 'NEW.' . $connection->quoteIdentifier($columns[0]);
            $single = $insert . "($new, 1)" . $update;
            $moved = $insert . "(LEAST($old, $new), 1), (GREATEST($old, $new), 1)" . $update;
            $conditions = [];
            foreach ($columns as $column) {
                $identifier = $connection->quoteIdentifier($column);
                $conditions[] = $column === 'product_options'
                    ? "NOT (CAST(OLD.$identifier AS BINARY) <=> CAST(NEW.$identifier AS BINARY))"
                    : "NOT (OLD.$identifier <=> NEW.$identifier)";
            }
            $changed = implode(' OR ', $conditions);
            $statements = [
                Trigger::EVENT_INSERT => $single,
                Trigger::EVENT_UPDATE => "IF $changed THEN\n"
                    . "IF $old <=> $new THEN\n$single\nELSE\n$moved\nEND IF;\nEND IF;",
                Trigger::EVENT_DELETE => $insert . "($old, 1)" . $update,
            ];
            foreach ($statements as $event => $statement) {
                $hash = substr(hash('sha256', $table . '/' . $projection . '/' . $event), 0, 24);
                $name = 'kk_ordergrid_partial_' . $hash;
                $definitions[$name] = [
                    'table' => $table,
                    'event' => $event,
                    'statement' => "DECLARE CONTINUE HANDLER FOR 1146 BEGIN END;\n" . $statement,
                ];
            }
        }
        return $definitions;
    }

    /**
     * Read only reserved names within the active sales database.
     *
     * @param AdapterInterface $connection
     * @param array $definitions
     * @return array
     */
    private function installed(AdapterInterface $connection, array $definitions): array
    {
        $names = array_keys($definitions);
        $placeholders = implode(', ', array_fill(0, count($names), '?'));
        $rows = $connection->fetchAll(
            'SELECT TRIGGER_NAME AS name, EVENT_OBJECT_TABLE AS subject, EVENT_MANIPULATION AS event, '
            . 'ACTION_TIMING AS timing, ACTION_STATEMENT AS statement, CREATED AS created, '
            . 'DEFINER AS definer, SQL_MODE AS sql_mode, COLLATION_CONNECTION AS connection_collation '
            . 'FROM information_schema.TRIGGERS '
            . "WHERE TRIGGER_SCHEMA = DATABASE() AND TRIGGER_NAME IN ($placeholders)",
            $names
        );
        return array_column($rows, null, 'name');
    }

    /**
     * Stop before touching DDL when any reserved name belongs to another definition.
     *
     * @param array $definitions
     * @param array $installed
     * @return void
     * @throws LocalizedException
     */
    private function assertOwnership(array $definitions, array $installed): void
    {
        foreach ($installed as $name => $row) {
            $definition = $definitions[$name] ?? null;
            if ($definition === null || $row['subject'] !== $definition['table']
                || $row['event'] !== $definition['event'] || $row['timing'] !== Trigger::TIME_AFTER
                || $row['statement'] !== "BEGIN\n" . $definition['statement'] . "\nEND"
            ) {
                throw new LocalizedException(__('The database trigger %1 has an unexpected definition.', $name));
            }
        }
    }
}
