<?php

declare(strict_types=1);

namespace KramKit\OrderGrid\Test\Unit\Team;

use KramKit\OrderGrid\Model\Team\LabelStorage;
use KramKit\OrderGrid\Model\Team\VersionConflictException;
use Magento\Framework\App\ResourceConnection;
use Magento\Framework\DB\Adapter\Pdo\Mysql;
use Magento\Framework\DB\Select;
use Magento\Framework\DB\Select\SelectRenderer;
use Magento\Framework\Exception\InputException;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use RuntimeException;

class LabelStorageTest extends TestCase
{
    private const ORDER_ID = 42;
    private const STATE = 'test_' . LabelStorage::STATE_TABLE;
    private const ASSIGNMENT = 'test_' . LabelStorage::ASSIGNMENT_TABLE;
    private const HISTORY = 'test_' . LabelStorage::HISTORY_TABLE;

    public function testAvailabilityIsMemoizedAndRequiresAllTables(): void
    {
        $connection = $this->createMock(Mysql::class);
        $checked = [];
        $connection->expects(self::exactly(3))->method('isTableExists')->willReturnCallback(
            static function (string $table) use (&$checked): bool {
                $checked[] = $table;
                return $table !== self::HISTORY;
            }
        );

        $storage = $this->storage($connection);
        self::assertFalse($storage->isAvailable());
        self::assertFalse($storage->isAvailable());
        self::assertSame([self::STATE, self::ASSIGNMENT, self::HISTORY], $checked);
    }

    public function testStateAndLabelsAreReadTogetherAndAnUntouchedOrderStartsAtVersionZero(): void
    {
        $connection = $this->createMock(Mysql::class);
        $results = [[], [['version' => '2', 'label_code' => null]], [
            ['version' => '3', 'label_code' => 'contact'],
            ['version' => '3', 'label_code' => 'priority'],
        ]];
        $connection->expects(self::exactly(3))->method('fetchAll')->willReturnCallback(
            static function (Select $query) use (&$results): array {
                $tables = $query->getPart(Select::FROM);
                self::assertSame(self::STATE, $tables['label_state']['tableName']);
                self::assertSame(self::ASSIGNMENT, $tables['assignment']['tableName']);
                self::assertSame(['(label_state.order_id = 42)'], $query->getPart(Select::WHERE));
                return array_shift($results);
            }
        );

        $storage = $this->storage($connection);
        self::assertSame(['labels' => [], 'version' => 0], $storage->read(self::ORDER_ID));
        self::assertSame(['labels' => [], 'version' => 2], $storage->read(self::ORDER_ID));
        self::assertSame(['labels' => ['contact', 'priority'], 'version' => 3], $storage->read(self::ORDER_ID));
    }

    public function testHistoryIsScopedBoundedAndConsistentWithTheReadVersion(): void
    {
        $connection = $this->createMock(Mysql::class);
        $connection->expects(self::once())->method('fetchAll')
            ->willReturnCallback(static function (Select $query): array {
                self::assertSame([self::HISTORY], array_keys($query->getPart(Select::FROM)));
                self::assertSame(['(order_id = 42)', 'AND (version <= 3)'], $query->getPart(Select::WHERE));
                self::assertSame([['version', 'DESC']], $query->getPart(Select::ORDER));
                self::assertSame(LabelStorage::HISTORY_LIMIT, $query->getPart(Select::LIMIT_COUNT));
                return [[
                'actor_id' => '7', 'actor_username' => 'team-admin', 'old_labels' => '["address"]',
                'new_labels' => '["contact","priority"]', 'created_at' => '2026-12-26 12:34:56',
                ]];
            });

        self::assertSame([[
            'actor_id' => 7, 'actor_username' => 'team-admin', 'old_labels' => ['address'],
            'new_labels' => ['contact', 'priority'], 'created_at' => '2026-12-26 12:34:56',
        ]], $this->storage($connection)->history(self::ORDER_ID, 3));
    }

    public function testLabelChangeLocksTheVersionAndCommitsAssignmentsAndAudit(): void
    {
        $connection = $this->createMock(Mysql::class);
        $connection->expects(self::once())->method('beginTransaction');
        $connection->expects(self::once())->method('insertOnDuplicate')
            ->with(self::STATE, ['order_id' => self::ORDER_ID, 'version' => 0], ['order_id']);
        $this->lockedState($connection, 0);
        $connection->expects(self::once())->method('fetchCol')->willReturn([]);
        $connection->expects(self::once())->method('delete')->with(
            self::ASSIGNMENT,
            ['order_id = ?' => self::ORDER_ID]
        );
        $connection->expects(self::once())->method('insertMultiple')->with(self::ASSIGNMENT, [
            ['order_id' => self::ORDER_ID, 'label_code' => 'address'],
            ['order_id' => self::ORDER_ID, 'label_code' => 'priority'],
        ]);
        $connection->expects(self::once())->method('update')
            ->with(self::STATE, ['version' => 1], ['order_id = ?' => self::ORDER_ID]);
        $connection->expects(self::once())->method('insert')->with(
            self::HISTORY,
            self::callback(static function (array $row): bool {
                self::assertSame(self::ORDER_ID, $row['order_id']);
                self::assertSame(1, $row['version']);
                self::assertSame(7, $row['actor_id']);
                self::assertSame('team-admin', $row['actor_username']);
                self::assertSame('[]', $row['old_labels']);
                self::assertSame('["address","priority"]', $row['new_labels']);
                self::assertLessThanOrEqual(5, abs(time() - strtotime($row['created_at'] . ' UTC')));
                return true;
            })
        );
        $connection->expects(self::once())->method('commit');
        $connection->expects(self::never())->method('rollBack');

        self::assertSame(
            ['labels' => ['address', 'priority'], 'version' => 1],
            $this->storage($connection)->save(self::ORDER_ID, 0, ['priority', 'address'], 7, 'team-admin')
        );
    }

    public function testStaleSaveRollsBackWithoutChangingLabels(): void
    {
        $connection = $this->createMock(Mysql::class);
        $this->lockedState($connection, 2);
        $connection->expects(self::never())->method('fetchCol');
        $connection->expects(self::never())->method('delete');
        $connection->expects(self::never())->method('insert');
        $connection->expects(self::never())->method('commit');
        $connection->expects(self::once())->method('rollBack');

        $this->expectException(VersionConflictException::class);
        $this->storage($connection)->save(self::ORDER_ID, 1, ['priority'], 7, 'team-admin');
    }

    public function testUnchangedLabelsDoNotCreateAuditOrNewVersion(): void
    {
        $connection = $this->createMock(Mysql::class);
        $this->lockedState($connection, 2);
        $connection->expects(self::once())->method('fetchCol')->willReturn(['address', 'priority']);
        $connection->expects(self::never())->method('delete');
        $connection->expects(self::never())->method('insert');
        $connection->expects(self::never())->method('update');
        $connection->expects(self::once())->method('commit');
        $connection->expects(self::never())->method('rollBack');

        self::assertSame(
            ['labels' => ['address', 'priority'], 'version' => 2],
            $this->storage($connection)->save(self::ORDER_ID, 2, ['priority', 'address'], 7, 'team-admin')
        );
    }

    public function testUntouchedOrderWithEmptyLabelsDoesNotCreateState(): void
    {
        $connection = $this->createMock(Mysql::class);
        $connection->expects(self::once())->method('fetchOne')->willReturn(false);
        $connection->expects(self::never())->method('fetchCol');
        $connection->expects(self::never())->method('insertOnDuplicate');
        $connection->expects(self::never())->method('insert');
        $connection->expects(self::once())->method('commit');
        $connection->expects(self::never())->method('rollBack');

        self::assertSame(
            ['labels' => [], 'version' => 0],
            $this->storage($connection)->save(self::ORDER_ID, 0, [], 7, 'team-admin')
        );
    }

    public function testClearingLabelsRollsBackWhenTheAuditWriteFails(): void
    {
        $connection = $this->createMock(Mysql::class);
        $this->lockedState($connection, 2);
        $connection->expects(self::once())->method('fetchCol')->willReturn(['priority']);
        $connection->expects(self::once())->method('delete')->with(
            self::ASSIGNMENT,
            ['order_id = ?' => self::ORDER_ID]
        );
        $connection->expects(self::never())->method('insertMultiple');
        $connection->expects(self::once())->method('insert')->with(self::HISTORY, self::callback(
            static fn (array $row): bool => $row['old_labels'] === '["priority"]' && $row['new_labels'] === '[]'
        ))->willThrowException(new RuntimeException('Audit write failed.'));
        $connection->expects(self::never())->method('commit');
        $connection->expects(self::once())->method('rollBack');

        $this->expectExceptionMessage('Audit write failed.');
        $this->storage($connection)->save(self::ORDER_ID, 2, [], 7, 'team-admin');
    }

    public function testClearingAndReassigningLabelsKeepsTheAuditSequence(): void
    {
        $connection = $this->createMock(Mysql::class);
        $connection->expects(self::exactly(2))->method('fetchOne')->willReturnOnConsecutiveCalls('2', '3');
        $connection->expects(self::exactly(2))->method('fetchCol')->willReturnOnConsecutiveCalls(['priority'], []);
        $connection->expects(self::never())->method('insertOnDuplicate');
        $connection->expects(self::once())->method('insertMultiple')->with(self::ASSIGNMENT, [
            ['order_id' => self::ORDER_ID, 'label_code' => 'address'],
        ]);
        $history = [];
        $connection->expects(self::exactly(2))->method('insert')->willReturnCallback(
            static function (string $table, array $values) use (&$history): int {
                self::assertSame(self::HISTORY, $table);
                $history[] = [$values['version'], $values['actor_id'], $values['old_labels'], $values['new_labels']];
                return 1;
            }
        );
        $connection->expects(self::exactly(2))->method('commit');
        $connection->expects(self::never())->method('rollBack');

        $storage = $this->storage($connection);
        self::assertSame(['labels' => [], 'version' => 3], $storage->save(self::ORDER_ID, 2, [], 7, 'team-admin'));
        self::assertSame(
            ['labels' => ['address'], 'version' => 4],
            $storage->save(self::ORDER_ID, 3, ['address'], 8, 'team-lead')
        );
        self::assertSame([[3, 7, '["priority"]', '[]'], [4, 8, '[]', '["address"]']], $history);
    }

    public function testInvalidLabelsAreRejectedBeforeStartingATransaction(): void
    {
        $connection = $this->createMock(Mysql::class);
        $connection->expects(self::never())->method('beginTransaction');
        $storage = $this->storage($connection);

        foreach ([['custom'], ['Priority'], ['priority', 'priority'], [1], ['name' => 'priority']] as $labels) {
            try {
                $storage->save(self::ORDER_ID, 2, $labels, 7, 'team-admin');
                self::fail('An invalid list was accepted.');
            } catch (InputException $exception) {
                self::assertNotSame('', $exception->getMessage());
            }
        }
    }

    private function lockedState(Mysql $connection, int $version): void
    {
        $connection->expects(self::once())->method('fetchOne')->willReturnCallback(
            static function (Select $query) use ($version): int {
                self::assertSame([self::STATE], array_keys($query->getPart(Select::FROM)));
                self::assertTrue($query->getPart(Select::FOR_UPDATE));
                return $version;
            }
        );
    }

    private function storage(Mysql $connection): LabelStorage
    {
        $connection->method('select')->willReturnCallback(static fn (): Select => new Select(
            $connection,
            new SelectRenderer([])
        ));
        $connection->method('quoteInto')->willReturnCallback(
            static fn (string $condition, int $value): string => str_replace('?', (string) $value, $condition)
        );
        $resources = $this->createStub(ResourceConnection::class);
        $resources->method('getConnection')->willReturn($connection);
        $resources->method('getTableName')->willReturnCallback(static fn (string $table): string => 'test_' . $table);

        return new LabelStorage($resources, new NullLogger());
    }
}
