<?php

declare(strict_types=1);

namespace KramKit\OrderGrid\Test\Unit;

use KramKit\OrderGrid\Model\Access;
use KramKit\OrderGrid\Model\DispatchTargets;
use KramKit\OrderGrid\Model\Fulfillment;
use KramKit\OrderGrid\Model\GridQuery;
use KramKit\OrderGrid\Model\OrderDetails;
use KramKit\OrderGrid\Model\SnapshotReader;
use KramKit\OrderGrid\Model\Team\LabelStorage;
use Magento\Framework\Api\AttributeValue;
use Magento\Framework\Api\AttributeValueFactory;
use Magento\Framework\App\Config\ScopeConfigInterface;
use Magento\Framework\AuthorizationInterface;
use Magento\Framework\DB\Adapter\Pdo\Mysql;
use Magento\Framework\DB\Select;
use Magento\Framework\DB\Select\SelectRenderer;
use Magento\Framework\View\Element\UiComponent\DataProvider\Document;
use Magento\Sales\Model\ResourceModel\Order\Grid\Collection;
use Magento\Store\Model\StoreManagerInterface;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;

class SnapshotReaderTest extends TestCase
{
    private const CREATED = '2026-12-25 08:00:00';

    public function testLeavesUnloadedCollectionUntouched(): void
    {
        $collection = $this->createMock(Collection::class);
        $collection->method('isLoaded')->willReturn(false);
        $collection->expects(self::never())->method('getItems');
        $collection->expects(self::never())->method('getConnection');

        $this->readerWithoutQueries()->enrich($collection);
    }

    public function testSkipsQueriesForAnEmptyLoadedCollection(): void
    {
        $collection = $this->createMock(Collection::class);
        $collection->method('isLoaded')->willReturn(true);
        $collection->method('getFlag')->willReturn(true);
        $collection->method('getItems')->willReturn([]);
        $collection->expects(self::never())->method('getConnection');

        $this->readerWithoutQueries()->enrich($collection);
    }

    public function testEnriches501DocumentsUsingTwoDisjointSelectsAndDetailsBatches(): void
    {
        $documents = $this->documents(range(1, 501));
        $connection = $this->connection();
        $collection = $this->collection($connection, $documents, Access::FIELDS);
        $batches = [range(1, 500), [501]];
        $snapshotBatches = $batches;
        $detailsBatches = $batches;
        $connection->expects(self::exactly(2))->method('fetchAll')->willReturnCallback(
            static function (Select $select) use (&$snapshotBatches): array {
                $ids = array_shift($snapshotBatches);
                self::assertSame(
                    ['(main_table.entity_id IN (' . implode(',', $ids) . '))'],
                    $select->getPart(Select::WHERE)
                );

                return array_map(
                    static fn (int $id): array => [
                        'order_id' => (string) $id,
                        'kk_queue' => $id === 1 ? 'hold' : 'other',
                        'kk_dispatch' => $id === 501 ? 'sent' : 'overdue',
                        'kk_tracking_status' => $id === 501 ? 'tracked' : 'none',
                    ],
                    $ids
                );
            }
        );

        $details = $this->createMock(OrderDetails::class);
        $details->expects(self::exactly(2))->method('read')
            ->with($collection, self::anything(), Access::FIELDS)
            ->willReturnCallback(static function (Collection $grid, array $ids) use (&$detailsBatches): array {
                self::assertSame(array_shift($detailsBatches), $ids);

                return $ids[0] === 1
                    ? [1 => ['kk_skus' => 'KIT, KIT-1', 'kk_products' => 'Components × 3.5']]
                    : [501 => ['kk_skus' => 'TAPE', 'kk_tracking' => 'Z-1, A-2']];
            });

        $targets = $this->targets();
        (new SnapshotReader(
            $details,
            new GridQuery($targets, $this->createStub(Fulfillment::class)),
            $targets
        ))->enrich($collection);

        self::assertSame('KIT, KIT-1', $documents[1]->getCustomAttribute('kk_skus')->getValue());
        self::assertSame('Components × 3.5', $documents[1]->getCustomAttribute('kk_products')->getValue());
        self::assertSame('hold', $documents[1]->getData('kk_queue'));
        self::assertSame('overdue', $documents[1]->getData('kk_dispatch'));
        self::assertSame('On hold · Dispatch overdue', $documents[1]->getData('kk_signals'));
        self::assertSame('2026-12-26 08:00:00', $documents[1]->getData('kk_deadline'));
        self::assertSame('24 elapsed hours', $documents[1]->getData('kk_policy'));
        self::assertFalse($documents[1]->hasData('order_id'));
        self::assertSame('overdue', $documents[500]->getData('kk_dispatch'));
        self::assertSame('TAPE', $documents[501]->getCustomAttribute('kk_skus')->getValue());
        self::assertSame('Z-1, A-2', $documents[501]->getCustomAttribute('kk_tracking')->getValue());
        self::assertSame('tracked', $documents[501]->getData('kk_tracking_status'));
        self::assertSame('', $documents[501]->getData('kk_deadline'));
    }

    public function testOmitsProtectedFieldsFromTheRoleSnapshotAndDocuments(): void
    {
        $config = $this->createStub(ScopeConfigInterface::class);
        $config->method('isSetFlag')->willReturn(true);
        $authorization = $this->createStub(AuthorizationInterface::class);
        $authorization->method('isAllowed')->willReturnCallback(
            static fn (string $resource): bool => in_array($resource, [
                'Magento_Sales::sales_order', 'Magento_Sales::actions_view', 'KramKit_OrderGrid::view',
            ], true)
        );
        $fields = (new Access($config, $authorization, $this->createStub(LabelStorage::class)))->fields();
        $documents = $this->documents([25]);
        $connection = $this->connection();
        $collection = $this->collection($connection, $documents, $fields);

        $connection->expects(self::once())->method('fetchAll')->willReturnCallback(
            static function (Select $select): array {
                $columns = array_column($select->getPart(Select::COLUMNS), 2);
                self::assertSame(['main_table', 'kk_order'], array_keys($select->getPart(Select::FROM)));
                self::assertContains('kk_dispatch', $columns);
                self::assertNotContains('kk_coupon', $columns);
                self::assertNotContains('kk_company', $columns);

                return [[
                    'order_id' => '25',
                    'kk_queue' => 'hold',
                    'kk_dispatch' => 'soon',
                    'kk_tracking_status' => 'none',
                    'kk_tax' => '5.50',
                ]];
            }
        );
        $details = $this->createMock(OrderDetails::class);
        $details->expects(self::once())->method('read')->with(
            $collection,
            [25],
            self::callback(static function (array $requested) use ($fields): bool {
                self::assertSame($fields, array_values($requested));
                return true;
            })
        )->willReturn([25 => ['kk_skus' => 'PRIVATE-ITEM', 'kk_tracking' => 'PRIVATE-TRACKING']]);

        $targets = $this->targets();
        (new SnapshotReader(
            $details,
            new GridQuery($targets, $this->createStub(Fulfillment::class)),
            $targets
        ))->enrich($collection);

        self::assertSame('On hold · Due within 2 hours', $documents[25]->getData('kk_signals'));
        self::assertSame('2026-12-26 08:00:00', $documents[25]->getData('kk_deadline'));
        self::assertFalse($documents[25]->hasData('kk_tax'));
        self::assertFalse($documents[25]->hasData('kk_skus'));
        self::assertFalse($documents[25]->hasData('kk_tracking'));
    }

    public function testLeavesOmittedSignalsAndDeadlineUncomputedForASparseProjection(): void
    {
        $documents = $this->documents([7]);
        $connection = $this->connection();
        $collection = $this->collection($connection, $documents, ['kk_shipping_method']);
        $connection->expects(self::once())->method('fetchAll')->willReturn([
            ['order_id' => '7', 'kk_shipping_method' => 'flatrate_flatrate'],
        ]);
        $targets = $this->createMock(DispatchTargets::class);
        $targets->method('thresholdExpression')->willReturn("'2026-12-25 08:00:00'");
        $targets->expects(self::never())->method('policyLabel');
        $targets->expects(self::never())->method('deadline');

        $reader = new SnapshotReader($this->createStub(OrderDetails::class), new GridQuery($targets, $this
            ->createStub(Fulfillment::class)), $targets);
        $reader->enrich($collection);

        self::assertSame('flatrate_flatrate', $documents[7]->getData('kk_shipping_method'));
        self::assertFalse($documents[7]->hasData('kk_signals'));
        self::assertFalse($documents[7]->hasData('kk_deadline'));
        self::assertFalse($documents[7]->hasData('kk_policy'));
    }

    private function readerWithoutQueries(): SnapshotReader
    {
        $query = $this->createMock(GridQuery::class);
        $query->expects(self::never())->method('snapshot');
        $details = $this->createMock(OrderDetails::class);
        $details->expects(self::never())->method('read');

        return new SnapshotReader($details, $query, $this->targets());
    }

    private function targets(): DispatchTargets
    {
        $stores = $this->createStub(StoreManagerInterface::class);
        $stores->method('getStores')->willReturn([]);
        return new DispatchTargets($this->createStub(ScopeConfigInterface::class), $stores);
    }

    private function documents(array $ids): array
    {
        $factory = $this->createStub(AttributeValueFactory::class);
        $factory->method('create')->willReturnCallback(static fn (): AttributeValue => new AttributeValue());
        $documents = [];
        foreach ($ids as $id) {
            $document = new Document($factory);
            $document->setIdFieldName('entity_id');
            $document->setData([
                'entity_id' => (string) $id,
                'store_id' => '2',
                'created_at' => self::CREATED,
            ]);
            $documents[$id] = $document;
        }
        return $documents;
    }

    private function connection(): Mysql&MockObject
    {
        $connection = $this->createMock(Mysql::class);
        $connection->method('quote')->willReturnCallback(static fn (string $value): string => "'$value'");
        $connection->method('quoteInto')->willReturnCallback(
            static fn (string $sql, array|string $value): string => str_replace(
                '?',
                is_array($value) ? implode(',', $value) : "'$value'",
                $sql
            )
        );
        $connection->method('select')->willReturnCallback(
            static fn (): Select => new Select($connection, new SelectRenderer([]))
        );
        return $connection;
    }

    private function collection(Mysql $connection, array $documents, array $fields): Collection
    {
        $collection = $this->createStub(Collection::class);
        $collection->method('isLoaded')->willReturn(true);
        $collection->method('getItems')->willReturn($documents);
        $collection->method('getConnection')->willReturn($connection);
        $collection->method('getMainTable')->willReturn('example_sales_order_grid');
        $collection->method('getTable')->willReturnCallback(static fn (string $name): string => 'example_' . $name);
        $flags = array_map(static fn (string $field): string => GridQuery::ACTIVE . '_' . $field, $fields);
        $collection->method('getFlag')->willReturnCallback(
            static fn (string $flag): bool => in_array($flag, $flags, true)
        );
        return $collection;
    }
}
