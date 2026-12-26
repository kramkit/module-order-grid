<?php

declare(strict_types=1);

namespace KramKit\OrderGrid\Model\Partial;

use Magento\Framework\App\ResourceConnection;
use Magento\Framework\DB\Adapter\AdapterInterface;
use Psr\Log\LoggerInterface;
use Throwable;

class Storage
{
    public const INDEX = 'kramkit_ordergrid_partial';
    public const STATE = 'kramkit_ordergrid_partial_state';

    /**
     * @param ResourceConnection $resource
     * @param ChangeCapture $capture
     * @param LoggerInterface $logger
     */
    public function __construct(
        private readonly ResourceConnection $resource,
        private readonly ChangeCapture $capture,
        private readonly LoggerInterface $logger
    ) {
    }

    /**
     * Resolve the same sales connection used for transactional change capture.
     *
     * @return AdapterInterface
     */
    public function connection(): AdapterInterface
    {
        return $this->resource->getConnection('sales');
    }

    /**
     * Resolve the configured table prefix.
     *
     * @param string $name
     * @return string
     */
    public function table(string $name): string
    {
        return $this->resource->getTableName($name, 'sales');
    }

    /**
     * No state row means that acceleration has never been enabled.
     *
     * @return array
     */
    public function state(): array
    {
        $db = $this->connection();
        $table = $this->table(self::STATE);
        if (!$db->isTableExists($table) || !$db->isTableExists($this->table(self::INDEX))) {
            return [];
        }
        return $db->fetchRow($db->select()->from($table)->where('id = 1')) ?: [];
    }

    /**
     * Invalidate prior results after a capture gap or a change in the installed refund calculation.
     *
     * @param string $rule
     * @return string|null
     */
    public function signature(string $rule): ?string
    {
        $capture = $this->capture->fingerprint();
        return $capture === null ? null : hash('sha256', 'partial-v1|' . $rule . '|' . $capture);
    }

    /**
     * Use live calculations for disabled, incomplete, changed or unavailable installations.
     *
     * @param AdapterInterface $connection
     * @param string $rule
     * @return bool
     */
    public function ready(AdapterInterface $connection, string $rule): bool
    {
        try {
            if ($connection !== $this->connection()) {
                return false;
            }
            $state = $this->state();
            return ($state['phase'] ?? '') === 'ready' && isset($state['signature'])
                && $state['signature'] === $this->signature($rule);
        } catch (Throwable $error) {
            $this->logger->warning('Could not verify the partial shipment index.', ['exception' => $error]);
            return false;
        }
    }
}
