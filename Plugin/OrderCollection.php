<?php

declare(strict_types=1);

namespace KramKit\OrderGrid\Plugin;

use KramKit\OrderGrid\Model\Access;
use KramKit\OrderGrid\Model\Fulfillment;
use KramKit\OrderGrid\Model\GridQuery;
use KramKit\OrderGrid\Model\OrderDetails;
use KramKit\OrderGrid\Model\Partial\PagePlan;
use KramKit\OrderGrid\Model\ReferenceList;
use KramKit\OrderGrid\Model\SnapshotReader;
use KramKit\OrderGrid\Model\Team\LabelCatalog;
use Magento\Framework\DB\Select;
use Magento\Framework\DB\Sql\Expression;
use Magento\Framework\Exception\LocalizedException;
use Magento\Sales\Model\ResourceModel\Order\Grid\Collection;

class OrderCollection
{
    private const LOOKUPS = [
        'kk_skus' => ['sales_order_item', 'sku'],
        'kk_products' => ['sales_order_item', 'name'],
        ...OrderDetails::REFERENCES,
    ];

    /**
     * @param SnapshotReader $reader
     * @param GridQuery $query
     * @param ReferenceList $references
     * @param Fulfillment $fulfillment
     * @param PagePlan $pagePlan
     */
    public function __construct(
        private readonly SnapshotReader $reader,
        private readonly GridQuery $query,
        private readonly ReferenceList $references,
        private readonly Fulfillment $fulfillment,
        private readonly PagePlan $pagePlan
    ) {
    }

    /**
     * Prepare a sortable field before Magento translates its name.
     *
     * @param Collection $subject
     * @param mixed $field
     * @return void
     */
    public function beforeSetOrder(Collection $subject, $field): void
    {
        if (is_string($field) && in_array($field, Access::FIELDS, true)) {
            $this->assertAllowed($subject, $field);
            $this->query->prepareField($subject, $field);
        }
    }

    /**
     * Use existence tests for multi-value fields to keep one row per order.
     *
     * @param Collection $subject
     * @param callable $proceed
     * @param string|string[] $field
     * @param mixed $condition
     * @return Collection
     * @throws LocalizedException
     */
    public function aroundAddFieldToFilter(Collection $subject, callable $proceed, $field, $condition = null)
    {
        if (is_array($field)) {
            foreach ($field as $key) {
                if (is_string($key) && $this->isEnhanced($key)) {
                    throw new LocalizedException(__('Apply enhanced order filters separately.'));
                }
            }
        }
        if (!is_string($field) || !$this->isEnhanced($field)) {
            return $proceed($field, $condition);
        }
        $this->assertAllowed($subject, Access::REFERENCE_FILTERS[$field] ?? $field);
        if (isset(Access::REFERENCE_FILTERS[$field])) {
            return $this->applyList($subject, $field, $condition);
        }
        if ($field === 'kk_fulfillment' && $condition === ['eq' => 'partial']
            && $this->fulfillment->applyPartialIndex($subject)
        ) {
            return $subject;
        }
        $this->query->prepareField($subject, $field);
        if (!isset(self::LOOKUPS[$field]) && $field !== 'kk_remaining_skus') {
            if (is_array($condition) && count($condition) === 1 && is_string($condition['eq'] ?? null)
                && $this->query->filterSignal($subject, $field, $condition['eq'])
            ) {
                return $subject;
            }
            return $proceed($field, $condition);
        }
        return $this->lookup($subject, $field, $condition);
    }

    /**
     * Keep ordinary Magento filters untouched, including arrays of native fields.
     *
     * @param string $key
     * @return bool
     */
    private function isEnhanced(string $key): bool
    {
        return isset(Access::REFERENCE_FILTERS[$key]) || in_array($key, Access::FIELDS, true);
    }

    /**
     * Use exact comparisons for pasted lists and Magento's normal text matching for regular filters.
     *
     * @param Collection $subject
     * @param string $field
     * @param mixed $condition
     * @return Collection
     * @throws LocalizedException
     */
    private function applyList(Collection $subject, string $field, mixed $condition): Collection
    {
        if (!is_array($condition) || count($condition) !== 1 || !is_string($condition['eq'] ?? null)) {
            throw new LocalizedException(__('Enter a comma-separated list of exact references.'));
        }
        $values = $this->references->parse($condition['eq']);
        if ($field === 'kk_exact_orders') {
            $subject->getSelect()->where('main_table.increment_id IN (?)', $values);
            return $subject;
        }
        return $this->lookup($subject, Access::REFERENCE_FILTERS[$field], ['in' => $values], true);
    }

    /**
     * Match against the original order lines even when the displayed summary is truncated.
     *
     * @param Collection $subject
     * @param string $field
     * @param mixed $condition
     * @param bool $list
     * @return Collection
     * @throws LocalizedException
     */
    private function lookup(Collection $subject, string $field, mixed $condition, bool $list = false): Collection
    {
        if (!$list && (!is_array($condition) || count($condition) !== 1
            || !in_array(key($condition), ['like', 'eq'], true) || !is_scalar(current($condition)))
        ) {
            throw new LocalizedException(__('Use a valid order detail filter.'));
        }
        if ($field === 'kk_labels'
            && (!is_string($condition['eq'] ?? null) || !LabelCatalog::isApproved($condition['eq']))
        ) {
            throw new LocalizedException(__('Select a valid team label.'));
        }
        $connection = $subject->getConnection();
        if ($field === 'kk_remaining_skus') {
            $match = $this->fulfillment->pendingLines($subject, [new Expression('1')])
                ->where('kk_line.order_id = main_table.entity_id');
            $name = 'kk_line.sku';
        } else {
            [$table, $column] = self::LOOKUPS[$field];
            $match = $connection->select()
                ->from(['kk_detail' => $subject->getTable($table)], [new Expression('1')])
                ->where('kk_detail.order_id = main_table.entity_id');
            $name = 'kk_detail.' . $column;
        }
        $match->where($connection->prepareSqlCondition($name, $condition), null, Select::TYPE_CONDITION);
        if ($field === 'kk_tracking_gaps') {
            $match->where($this->query->missingNumber($subject));
        }
        if ($field === 'kk_products') {
            $match->where('(kk_detail.parent_item_id IS NULL OR kk_detail.parent_item_id = 0)');
        }
        $subject->getSelect()->where('EXISTS (' . $match . ')', null, Select::TYPE_CONDITION);
        return $subject;
    }

    /**
     * Some payment integrations qualify the already qualified purchase date again in beforeLoad.
     *
     * Repair only the resulting native date predicate, leaving text and reference filters alone.
     *
     * @param Collection $subject
     * @return void
     */
    public function beforeLoadWithFilter(Collection $subject): void
    {
        if (!$subject->getFlag(GridQuery::ACTIVE)) {
            return;
        }
        $select = $subject->getSelect();
        $where = $select->getPart(Select::WHERE);
        $changed = false;
        foreach ($where as $index => $condition) {
            if (is_string($condition)
                && preg_match('/^\s*(?:(?:AND|OR)\s+)?(?:\(\s*)+`main_table`\.`main_table`\.`created_at` /', $condition)
            ) {
                $where[$index] = str_replace(
                    '`main_table`.`main_table`.`created_at`',
                    '`main_table`.`created_at`',
                    $condition
                );
                $changed = true;
            }
        }
        if ($changed) {
            $select->setPart(Select::WHERE, $where);
        }
    }

    /**
     * Inspect the rendered date sort and limit immediately before Magento fetches a page.
     *
     * @param Collection $subject
     * @return void
     */
    public function beforeGetData(Collection $subject): void
    {
        $this->pagePlan->prepare($subject);
    }

    /**
     * Attach summaries after pagination for the grid and native exports.
     *
     * @param Collection $subject
     * @param Collection $result
     * @return Collection
     */
    public function afterLoadWithFilter(Collection $subject, Collection $result): Collection
    {
        // Mass-action ID selection uses false and needs no detail rows.
        if ($subject->getFlag(GridQuery::ACTIVE) && $subject->getPageSize() !== false) {
            $this->reader->enrich($subject);
        }
        return $result;
    }

    /**
     * Refuse unavailable enhanced fields even when a criterion is supplied outside the UI.
     *
     * @param Collection $subject
     * @param string $field
     * @return void
     * @throws LocalizedException
     */
    private function assertAllowed(Collection $subject, string $field): void
    {
        if (in_array($field, Access::FIELDS, true) && !$subject->getFlag(GridQuery::ACTIVE . '_' . $field)) {
            throw new LocalizedException(__('This order field is unavailable for your role.'));
        }
    }
}
