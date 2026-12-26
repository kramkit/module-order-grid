<?php

declare(strict_types=1);

namespace KramKit\OrderGrid\Test\Unit;

use KramKit\OrderGrid\Model\DispatchCalendarConfig;
use Magento\Framework\App\Cache\TypeListInterface;
use Magento\Framework\App\Config\ScopeConfigInterface;
use Magento\Framework\Event\ManagerInterface;
use Magento\Framework\Exception\LocalizedException;
use Magento\Framework\Model\Context;
use Magento\Framework\Registry;
use Magento\Store\Model\Store;
use Magento\Store\Model\StoreManagerInterface;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class DispatchCalendarConfigTest extends TestCase
{
    #[DataProvider('invalidSettings')]
    public function testRejectsInvalidAdminSettings(string $field, mixed $value): void
    {
        $backend = $this->backend($field, $value);
        $this->expectException(LocalizedException::class);
        $backend->beforeSave();
    }

    public static function invalidSettings(): iterable
    {
        yield 'business calendar selector' => ['dispatch_business_days', 'enabled'];
        yield 'malformed cutoff' => ['dispatch_cutoff_time', '9:15'];
        yield 'malformed ship-by' => ['dispatch_ship_by_time', '24:00'];
        yield 'no working days' => ['dispatch_weekdays', []];
        yield 'unknown weekday' => ['dispatch_weekdays', ['0', '1']];
        yield 'invalid holiday date' => ['dispatch_holidays', '2026-02-29'];
    }

    public function testNormalizesWorkingDaysAndHolidayDates(): void
    {
        $weekdays = $this->backend('dispatch_weekdays', ['1', '3', '5']);
        self::assertSame($weekdays, $weekdays->beforeSave());
        self::assertSame('1,3,5', $weekdays->getValue());

        $holidays = $this->backend('dispatch_holidays', "2028-02-29\r\n2028-02-29, 2028-12-25");
        self::assertSame($holidays, $holidays->beforeSave());
        self::assertSame("2028-02-29\n2028-12-25", $holidays->getValue());
    }

    public function testValidatesCutoffAgainstSubmittedShipBy(): void
    {
        $shipBy = ['dispatch_ship_by_time' => ['value' => '15:00']];
        $valid = $this->backend('dispatch_cutoff_time', '15:00', $shipBy);
        self::assertSame($valid, $valid->beforeSave());

        $invalid = $this->backend('dispatch_cutoff_time', '15:01', $shipBy);
        $this->expectExceptionMessage('The ship-by time must be at or after the order cutoff.');
        $invalid->beforeSave();
    }

    public function testValidatesStoreCutoffAgainstInheritedWebsiteShipBy(): void
    {
        $config = $this->createMock(ScopeConfigInterface::class);
        $config->expects(self::once())->method('getValue')
            ->with('kramkit_ordergrid/general/dispatch_ship_by_time', 'website', 3)
            ->willReturn('16:00');

        $backend = $this->backend(
            'dispatch_cutoff_time',
            '16:01',
            ['dispatch_ship_by_time' => ['inherit' => '1']],
            $config
        );
        $backend->setScope('stores')->setScopeId(2);

        $this->expectException(LocalizedException::class);
        $backend->beforeSave();
    }

    private function backend(
        string $field,
        mixed $value,
        array $form = [],
        ?ScopeConfigInterface $config = null
    ): DispatchCalendarConfig {
        $context = $this->createStub(Context::class);
        $context->method('getEventDispatcher')->willReturn($this->createStub(ManagerInterface::class));
        $store = $this->createStub(Store::class);
        $store->method('getWebsiteId')->willReturn(3);
        $manager = $this->createStub(StoreManagerInterface::class);
        $manager->method('getStore')->willReturn($store);
        $backend = new DispatchCalendarConfig(
            $context,
            $this->createStub(Registry::class),
            $config ?? $this->createStub(ScopeConfigInterface::class),
            $this->createStub(TypeListInterface::class),
            $manager
        );
        $backend->addData([
            'field' => $field,
            'value' => $value,
            'group_id' => 'general',
            'groups' => ['general' => ['fields' => $form]],
        ]);

        return $backend;
    }
}
