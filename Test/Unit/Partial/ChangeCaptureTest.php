<?php

declare(strict_types=1);

namespace KramKit\OrderGrid\Test\Unit\Partial;

use KramKit\OrderGrid\Model\Partial\ChangeCapture;
use Magento\Framework\App\ResourceConnection;
use Magento\Framework\DB\Adapter\Pdo\Mysql;
use Magento\Framework\DB\Ddl\Trigger;
use Magento\Framework\Exception\LocalizedException;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;

class ChangeCaptureTest extends TestCase
{
    private const PREFIX = 'store_';
    private const PROJECTION = self::PREFIX . 'kramkit_ordergrid_partial';

    /**
     * @var array<string, array<string, string>>
     */
    private array $installed = [];

    /**
     * @var array<string, Trigger>
     */
    private array $created = [];

    /**
     * @return void
     */
    public function testInstallUsesScopedNamesAndCapturesOnlyRelevantWrites(): void
    {
        $connection = $this->connection();
        $this->captureCreates($connection, 6);
        $connection->expects(self::never())->method('dropTrigger');
        $capture = $this->capture($connection);
        $capture->install();
        $capture->install();

        self::assertCount(6, $this->created);
        foreach (['sales_order', 'sales_order_item'] as $table) {
            foreach (['INSERT', 'UPDATE', 'DELETE'] as $event) {
                $body = $this->statement($table, $event);
                self::assertStringContainsString('DECLARE CONTINUE HANDLER FOR 1146 BEGIN END;', $body);
                self::assertStringContainsString('INSERT INTO `' . self::PROJECTION . '`', $body);
                self::assertStringContainsString('ON DUPLICATE KEY UPDATE `dirty` = 1;', $body);
            }
        }
        self::assertStringContainsString('VALUES (NEW.`entity_id`, 1)', $this->statement('sales_order', 'INSERT'));
        self::assertStringContainsString('VALUES (OLD.`entity_id`, 1)', $this->statement('sales_order', 'DELETE'));
        self::assertStringContainsString('VALUES (NEW.`order_id`, 1)', $this->statement('sales_order_item', 'INSERT'));
        self::assertStringContainsString('VALUES (OLD.`order_id`, 1)', $this->statement('sales_order_item', 'DELETE'));

        $order = $this->statement('sales_order', 'UPDATE');
        self::assertStringContainsString('NOT (OLD.`state` <=> NEW.`state`)', $order);
        self::assertStringContainsString('NOT (OLD.`is_virtual` <=> NEW.`is_virtual`)', $order);
        self::assertStringNotContainsString('updated_at', $order);

        $item = $this->statement('sales_order_item', 'UPDATE');
        foreach ([
            'order_id', 'item_id', 'parent_item_id', 'is_virtual',
            'qty_ordered', 'qty_shipped', 'qty_refunded', 'qty_canceled',
        ] as $column) {
            self::assertStringContainsString("NOT (OLD.`$column` <=> NEW.`$column`)", $item);
        }
        self::assertStringContainsString(
            'NOT (CAST(OLD.`product_options` AS BINARY) <=> CAST(NEW.`product_options` AS BINARY))',
            $item
        );
        self::assertStringContainsString('LEAST(OLD.`order_id`, NEW.`order_id`)', $item);
        self::assertStringContainsString('GREATEST(OLD.`order_id`, NEW.`order_id`)', $item);
        self::assertStringNotContainsString('updated_at', $item);
    }

    /**
     * @return void
     */
    public function testFingerprintChangesOnReplacementAndRequiresCompleteVerifiedDefinitions(): void
    {
        $connection = $this->connection();
        $this->captureCreates($connection, 6);
        $capture = $this->capture($connection);
        self::assertNull($capture->fingerprint());
        $capture->install();
        $fingerprint = $capture->fingerprint();
        self::assertIsString($fingerprint);
        self::assertMatchesRegularExpression('/^[a-f0-9]{64}$/', $fingerprint);

        $this->installed = array_reverse($this->installed, true);
        self::assertSame($fingerprint, $capture->fingerprint());

        $name = array_key_first($this->installed);
        $this->installed[$name]['created'] = '2026-12-26 12:34:56.01';
        $replacement = $capture->fingerprint();
        self::assertIsString($replacement);
        self::assertNotSame($fingerprint, $replacement);

        $this->installed[$name]['statement'] = 'BEGIN SET @unrelated = 1; END';
        self::assertNull($capture->fingerprint());
        unset($this->installed[$name]);
        self::assertNull($capture->fingerprint());
    }

    /**
     * @return void
     */
    public function testInstallRejectsForeignDefinitionsBeforeCreatingMissingTriggers(): void
    {
        $connection = $this->connection();
        $connection->expects(self::never())->method('createTrigger');
        $connection->expects(self::never())->method('dropTrigger');
        $this->installForeignTrigger();

        $this->expectException(LocalizedException::class);
        $this->expectExceptionMessage('has an unexpected definition');
        $this->capture($connection)->install();
    }

    /**
     * @return void
     */
    public function testUninstallRejectsForeignDefinitionsBeforeDroppingOwnedTriggers(): void
    {
        $connection = $this->connection();
        $connection->expects(self::never())->method('dropTrigger');
        $this->captureCreates($connection, 6);
        $capture = $this->capture($connection);
        $capture->install();
        $this->installForeignTrigger();

        $this->expectException(LocalizedException::class);
        $this->expectExceptionMessage('has an unexpected definition');
        $capture->uninstall();
    }

    /**
     * @return void
     */
    public function testUninstallRemovesOnlyExistingVerifiedTriggers(): void
    {
        $connection = $this->connection();
        $this->captureCreates($connection, 6);
        $capture = $this->capture($connection);
        $capture->install();
        unset($this->installed[array_key_first($this->installed)]);
        $this->installed['foreign_trigger'] = ['name' => 'foreign_trigger'];
        $connection->expects(self::exactly(5))->method('dropTrigger')->willReturnCallback(function (string $name) {
            self::assertArrayHasKey($name, $this->created);
            unset($this->installed[$name]);
            return true;
        });

        $capture->uninstall();
        self::assertSame(['foreign_trigger'], array_keys($this->installed));
        self::assertNull($capture->fingerprint());
    }

    /**
     * @return Mysql&MockObject
     */
    private function connection(): Mysql&MockObject
    {
        $connection = $this->createMock(Mysql::class);
        $connection->method('isTableExists')->with(self::PROJECTION)->willReturn(true);
        $connection->method('quoteIdentifier')->willReturnCallback(static fn (string $name): string => "`$name`");
        $connection->method('fetchAll')->willReturnCallback(function (string $sql, array $names): array {
            self::assertStringContainsString('FROM information_schema.TRIGGERS', $sql);
            self::assertStringContainsString('TRIGGER_SCHEMA = DATABASE()', $sql);
            self::assertCount(6, array_unique($names));
            return array_values(array_intersect_key($this->installed, array_flip($names)));
        });
        return $connection;
    }

    /**
     * @param Mysql $connection
     * @return ChangeCapture
     */
    private function capture(Mysql $connection): ChangeCapture
    {
        $resource = $this->createMock(ResourceConnection::class);
        $resource->method('getConnection')->with('sales')->willReturn($connection);
        $resource->method('getTableName')->willReturnCallback(static function (string $table, string $resource) {
            self::assertSame('sales', $resource);
            return self::PREFIX . $table;
        });
        return new ChangeCapture($resource);
    }

    /**
     * @param MockObject $connection
     * @param int $count
     * @return void
     */
    private function captureCreates(MockObject $connection, int $count): void
    {
        $connection->expects(self::exactly($count))->method('createTrigger')->willReturnCallback(
            function (Trigger $trigger): void {
                $table = trim($trigger->getTable(), '`');
                $name = $trigger->getName();
                $event = $trigger->getEvent();
                self::assertSame($this->triggerName($table, $event), $name);
                $this->created[$name] = $trigger;
                $this->installed[$name] = [
                    'name' => $name,
                    'subject' => $table,
                    'event' => $event,
                    'timing' => $trigger->getTime(),
                    'statement' => "BEGIN\n" . implode("\n", $trigger->getStatements()) . "\nEND",
                    'created' => '2026-12-26 12:34:56.00',
                ];
            }
        );
    }

    /**
     * @param string $table
     * @param string $event
     * @return string
     */
    private function statement(string $table, string $event): string
    {
        return $this->installed[$this->triggerName(self::PREFIX . $table, $event)]['statement'];
    }

    /**
     * @param string $table
     * @param string $event
     * @return string
     */
    private function triggerName(string $table, string $event): string
    {
        return 'kk_ordergrid_partial_' . substr(hash('sha256', "$table/" . self::PROJECTION . "/$event"), 0, 24);
    }

    /**
     * @return void
     */
    private function installForeignTrigger(): void
    {
        $name = $this->triggerName(self::PREFIX . 'sales_order', 'INSERT');
        $this->installed[$name] = [
            'name' => $name,
            'subject' => 'unrelated_table',
            'event' => 'INSERT',
            'timing' => 'AFTER',
            'statement' => 'BEGIN SET @unrelated = 1; END',
            'created' => '2026-12-26 12:34:56.00',
        ];
    }
}
