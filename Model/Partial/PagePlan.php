<?php

declare(strict_types=1);

namespace KramKit\OrderGrid\Model\Partial;

use Magento\Framework\DB\Select;
use Magento\Framework\DB\Sql\Expression;
use Magento\Sales\Model\ResourceModel\Order\Grid\Collection;

class PagePlan
{
    public const INDEXED = 'kramkit_ordergrid_partial_indexed';
    private const SAMPLE = 4096;

    /**
     * Avoid sorting the entire result for a dense first page. Keep every original join and predicate.
     *
     * A bounded, covering probe checks whether the requested page can be found near the start
     * of the native purchase-date index. Sparse, deep and compound searches keep the ordinary plan.
     * The sample never supplies order data, IDs or totals to the response.
     *
     * @param Collection $grid
     * @return void
     */
    public function prepare(Collection $grid): void
    {
        if (!$grid->getFlag(self::INDEXED)) {
            return;
        }
        $select = $grid->getSelect();
        $limit = (int) $select->getPart(Select::LIMIT_COUNT);
        $needed = $limit + (int) $select->getPart(Select::LIMIT_OFFSET);
        $columns = $select->getPart(Select::COLUMNS);
        if (!$limit || $needed > self::SAMPLE || count($select->getPart(Select::WHERE)) !== 1
            || ($columns[0] ?? []) !== ['main_table', '*', null] || $select->getPart(Select::DISTINCT)
        ) {
            return;
        }
        $order = $select->getPart(Select::ORDER);
        $first = ($order[0] ?? null) instanceof \Zend_Db_Expr ? (string) $order[0] : '';
        if (!in_array($first, ['main_table.created_at ASC', 'main_table.created_at DESC'], true)) {
            return;
        }
        $direction = str_ends_with($first, 'DESC') ? 'DESC' : 'ASC';
        if (count($order) > 1 && (count($order) !== 2 || !$order[1] instanceof \Zend_Db_Expr
            || (string) $order[1] !== 'main_table.entity_id ' . $direction)
        ) {
            return;
        }

        $db = $grid->getConnection();
        $window = $db->select()->from($grid->getMainTable(), ['entity_id'])
            ->order(['created_at ' . $direction, 'entity_id ' . $direction])->limit(self::SAMPLE);
        $probe = $db->select()->from(['kk_window' => $window], [new Expression('1')])
            ->joinInner(
                ['kk_sample' => $grid->getTable(Storage::INDEX)],
                'kk_sample.order_id = kk_window.entity_id',
                []
            )->where('kk_sample.dirty = 0')->limit(1, $needed - 1);
        if ($db->fetchOne($probe)) {
            // MySQL can walk the native index and stop at LIMIT. Count and ID queries replace the columns.
            $columns[0] = [null, new Expression('/*+ JOIN_PREFIX(main_table) NO_BNL() */ main_table.*'), null];
            $select->setPart(Select::COLUMNS, $columns);
        }
    }
}
