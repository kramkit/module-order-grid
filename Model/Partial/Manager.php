<?php

declare(strict_types=1);

namespace KramKit\OrderGrid\Model\Partial;

use KramKit\OrderGrid\Model\Fulfillment;
use Magento\Framework\Exception\LocalizedException;
use Magento\Framework\Lock\LockManagerInterface;

class Manager
{
    private const LOCK = 'kramkit_ordergrid_partial_writer';
    private const CRON_BATCHES = 5;

    /**
     * @param Storage $storage
     * @param ChangeCapture $capture
     * @param Fulfillment $fulfillment
     * @param Writer $writer
     * @param LockManagerInterface $locks
     */
    public function __construct(
        private readonly Storage $storage,
        private readonly ChangeCapture $capture,
        private readonly Fulfillment $fulfillment,
        private readonly Writer $writer,
        private readonly LockManagerInterface $locks
    ) {
    }

    /**
     * Show whether readers can use the index and how many orders still require live checks.
     *
     * @return array
     */
    public function status(): array
    {
        $state = $this->storage->state();
        $db = $this->storage->connection();
        $phase = $state['phase'] ?? 'disabled';
        $result = ['Phase' => $phase, 'Filter' => 'live'];
        if ($phase === 'disabled') {
            return $result;
        }
        $signature = $this->storage->signature($this->fulfillment->remaining());
        $valid = $signature !== null && $state['signature'] === $signature;
        if ($phase === 'ready' && $valid) {
            $result['Filter'] = 'indexed';
        }
        $pending = $db->select()->from($this->storage->table(Storage::INDEX), ['COUNT(*)'])->where('dirty = 1');
        return $result + [
            'Capture and rule' => $valid ? 'verified' : 'rebuild required',
            'Last order ID' => (int) $state['last_id'],
            'Build target ID' => (int) $state['target_id'],
            'Pending orders' => (int) $db->fetchOne($pending),
        ];
    }

    /**
     * Start or resume an explicit build. Only this operator action installs change capture.
     *
     * @param bool $restart
     * @param int|null $batches
     * @return array
     */
    public function build(bool $restart = false, ?int $batches = null): array
    {
        return $this->exclusive(function () use ($restart, $batches): void {
            $state = $this->storage->state();
            if ($restart || !$this->valid($state)) {
                $db = $this->storage->connection();
                $state = ['id' => 1, 'phase' => 'installing', 'last_id' => 0, 'target_id' => 0, 'signature' => ''];
                $db->insertOnDuplicate($this->storage->table(Storage::STATE), $state);
                $this->capture->install();
                $state['signature'] = $this->storage->signature($this->fulfillment->remaining());
                if ($state['signature'] === null) {
                    throw new LocalizedException(__('Cannot verify partial shipment change capture.'));
                }
                $state['target_id'] = $this->writer->upperBound();
                $state['phase'] = 'building';
                $db->update($this->storage->table(Storage::STATE), $state, ['id = ?' => 1]);
            }
            $this->process($state, $batches);
        });
    }

    /**
     * Catch up a ready index without changing its capture configuration.
     *
     * @param int|null $batches
     * @return array
     */
    public function refresh(?int $batches = null): array
    {
        return $this->exclusive(function () use ($batches): void {
            $state = $this->storage->state();
            if (($state['phase'] ?? '') !== 'ready' || !$this->valid($state)) {
                throw new LocalizedException(__('Build the partial shipment index before refreshing it.'));
            }
            $this->process($state, $batches);
        });
    }

    /**
     * Switch readers to the live predicate before removing owned triggers.
     *
     * @return array
     */
    public function disable(): array
    {
        return $this->exclusive(function (): void {
            $this->storage->connection()->update(
                $this->storage->table(Storage::STATE),
                ['phase' => 'disabled', 'signature' => ''],
                ['id = ?' => 1]
            );
            $this->capture->uninstall();
        });
    }

    /**
     * Do bounded work only after the merchant has opted in. A busy CLI worker owns the next batch.
     *
     * @return void
     */
    public function tick(): void
    {
        if (!$this->locks->lock(self::LOCK, 0)) {
            return;
        }
        try {
            $state = $this->storage->state();
            if ($this->valid($state)) {
                $this->process($state, self::CRON_BATCHES);
            }
        } finally {
            $this->locks->unlock(self::LOCK);
        }
    }

    /**
     * Protect cursor advancement, publication and change-capture maintenance with the same writer lock.
     *
     * @param callable $operation
     * @return array
     * @throws LocalizedException
     */
    private function exclusive(callable $operation): array
    {
        if (!$this->locks->lock(self::LOCK, 0)) {
            throw new LocalizedException(__('A partial shipment index operation is already running.'));
        }
        try {
            $operation();
            return $this->status();
        } finally {
            $this->locks->unlock(self::LOCK);
        }
    }

    /**
     * Verify the exact trigger installation and the effective core calculation.
     *
     * @param array $state
     * @return bool
     */
    private function valid(array $state): bool
    {
        return in_array($state['phase'] ?? '', ['building', 'ready'], true)
            && isset($state['signature'])
            && $state['signature'] === $this->storage->signature($this->fulfillment->remaining());
    }

    /**
     * Publish after the final committed range. Dirty markers remain queryable during catch-up.
     *
     * @param array $state
     * @param int|null $batches
     * @return void
     * @throws LocalizedException
     */
    private function process(array $state, ?int $batches): void
    {
        $budget = $batches ?? PHP_INT_MAX;
        if ($state['phase'] === 'building') {
            $last = (int) $state['last_id'];
            $target = (int) $state['target_id'];
            while ($last < $target) {
                if ($budget-- <= 0) {
                    return;
                }
                $last = $this->writer->advance($last, $target);
            }
            if (!$this->valid($state)) {
                throw new LocalizedException(__('Change capture was interrupted. Rebuild the partial shipment index.'));
            }
            $this->storage->connection()->update(
                $this->storage->table(Storage::STATE),
                ['phase' => 'ready'],
                ['id = ?' => 1]
            );
        }
        while ($budget-- > 0) {
            if (!$this->writer->refresh()) {
                break;
            }
        }
    }
}
