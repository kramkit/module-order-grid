<?php

declare(strict_types=1);

namespace KramKit\OrderGrid\Test\Unit;

use DateTimeImmutable;
use DateTimeZone;
use InvalidArgumentException;
use KramKit\OrderGrid\Model\DispatchTargets;
use Magento\Framework\App\Config\ScopeConfigInterface;
use Magento\Store\Api\Data\StoreInterface;
use Magento\Store\Model\StoreManagerInterface;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class DispatchTargetsTest extends TestCase
{
    private const HOURS = 'kramkit_ordergrid/general/dispatch_hours';
    private const MODE = 'kramkit_ordergrid/general/dispatch_business_days';
    private const CUTOFF = 'kramkit_ordergrid/general/dispatch_cutoff_time';
    private const SHIP_BY = 'kramkit_ordergrid/general/dispatch_ship_by_time';
    private const WEEKDAYS = 'kramkit_ordergrid/general/dispatch_weekdays';
    private const HOLIDAYS = 'kramkit_ordergrid/general/dispatch_holidays';
    private const TIMEZONE = 'general/locale/timezone';

    public function testWholeHoursOnly(): void
    {
        foreach ([1, '24', '8760'] as $value) {
            self::assertSame((string) $value, $this->targets([self::HOURS => $value])->hoursExpression());
        }
        foreach ([0, -1, '8761', '', '08', '1.1', 1.5, '1e2', "8\n", '5 OR 7', [], true, null] as $invalid) {
            $targets = $this->targets([self::HOURS => '36'], [1 => [self::HOURS => $invalid]]);
            self::assertSame('36', $targets->hoursExpression());
        }
    }

    public function testUsesOnlyEffectiveElapsedOverridesAndFallsBackForMissingStores(): void
    {
        $targets = $this->targets([self::HOURS => 'invalid'], [
            1 => [self::HOURS => ''],
            2 => [self::HOURS => 0],
            3 => [self::HOURS => '24'],
        ]);
        self::assertSame('24', $targets->hoursExpression());

        $targets = $this->targets([self::HOURS => '36'], [
            1 => [self::HOURS => '36'],
            2 => [self::HOURS => 48],
            3 => [self::HOURS => '36'],
            4 => [self::HOURS => '8 + 4'],
            7 => [self::HOURS => '1'],
        ]);
        self::assertSame(
            'CASE main_table.store_id WHEN 2 THEN 48 WHEN 7 THEN 1 ELSE 36 END',
            $targets->hoursExpression()
        );
        self::assertSame(
            "CASE main_table.store_id WHEN 2 THEN '2026-12-23 16:00:00' WHEN 7 THEN '2026-12-25 15:00:00'"
            . " ELSE '2026-12-24 04:00:00' END",
            $targets->thresholdExpression('2026-12-25 16:00:00')
        );
        self::assertSame('2026-12-25 16:00:00', $targets->deadline(99, '2026-12-24 04:00:00'));
        self::assertSame('36 elapsed hours', $targets->policyLabel(99));
        self::assertSame('1 elapsed hour', $targets->policyLabel(7));
    }

    public function testMixedPoliciesUseScopedTimezoneAndHolidayOverrides(): void
    {
        $targets = $this->targets([self::MODE => '0'] + $this->calendarDefaults(), [
            2 => [self::MODE => '1', self::TIMEZONE => 'Europe/Amsterdam', self::HOLIDAYS => "2026-12-28\n"],
            7 => [self::HOURS => '12'],
        ]);

        self::assertSame('2026-12-25 16:00:00', $targets->deadline(2, '2026-12-25 13:00:00'));
        self::assertSame('2026-12-29 16:00:00', $targets->deadline(2, '2026-12-25 13:00:01'));
        self::assertSame('2026-12-29 16:00:00', $targets->deadline(2, '2026-12-28 08:00:00'));
        self::assertSame('2026-12-26 13:00:00', $targets->deadline(null, '2026-12-25 13:00:00'));
        self::assertSame('Business days, cutoff 14:00, ship by 17:00 (Europe/Amsterdam)', $targets->policyLabel(2));

        self::assertSame(
            "CASE main_table.store_id WHEN 2 THEN '2026-12-25 13:00:00' WHEN 7 THEN '2026-12-29 03:59:59'"
            . " ELSE '2026-12-28 15:59:59' END",
            $targets->thresholdExpression('2026-12-29 15:59:59')
        );
        self::assertSame(
            "CASE main_table.store_id WHEN 2 THEN '2026-12-29 13:00:00' WHEN 7 THEN '2026-12-29 04:00:00'"
            . " ELSE '2026-12-28 16:00:00' END",
            $targets->thresholdExpression('2026-12-29 16:00:00')
        );
    }

    public function testInvalidDeployedCalendarFallsBackToScopedElapsedHours(): void
    {
        foreach ([
            self::MODE => 'yes',
            self::CUTOFF => '17:01',
            self::SHIP_BY => '25:00',
            self::WEEKDAYS => '',
            self::HOLIDAYS => '2026-02-29',
            self::TIMEZONE => 'unrecognized',
        ] as $path => $invalid) {
            $targets = $this->targets([self::HOURS => '8', $path => $invalid] + $this->calendarDefaults());
            self::assertSame('2026-12-25 16:00:00', $targets->deadline(null, '2026-12-25 08:00:00'));
            self::assertSame("'2026-12-25 08:00:00'", $targets->thresholdExpression('2026-12-25 16:00:00'));
            self::assertSame('8 elapsed hours', $targets->policyLabel(null));
        }
    }

    public function testBusinessCalendarUsesRequestScopedSettingsAcrossCalculations(): void
    {
        $store = $this->createStub(StoreInterface::class);
        $store->method('getId')->willReturn(2);
        $manager = $this->createMock(StoreManagerInterface::class);
        $manager->expects(self::once())->method('getStores')->willReturn([$store]);
        $defaults = $this->calendarDefaults();
        $reads = 0;
        $config = $this->createStub(ScopeConfigInterface::class);
        $config->method('getValue')->willReturnCallback(
            static function ($path, $scope = 'default') use ($defaults, &$reads) {
                ++$reads;
                if ($scope === 'store') {
                    return $path === self::MODE ? '1' : 'invalid';
                }
                return $defaults[$path] ?? null;
            }
        );
        $targets = new DispatchTargets($config, $manager);
        $targets->thresholdExpression('2026-12-25 16:00:00');
        $thresholdReads = $reads;
        self::assertSame('2026-12-26 08:00:00', $targets->deadline(2, '2026-12-25 08:00:00'));
        self::assertSame('24 elapsed hours', $targets->policyLabel(2));
        self::assertSame('24 elapsed hours', $targets->policyLabel(2));
        self::assertSame('2026-12-25 17:00:00', $targets->deadline(null, '2026-12-25 08:00:00'));
        self::assertSame($thresholdReads, $reads);
    }

    #[DataProvider('calendarBoundaries')]
    public function testForwardAndInverseAgreeAtBusinessBoundaries(
        array $configuration,
        string $cutoff,
        string $due,
        string $nextDue
    ): void {
        $targets = $this->targets($configuration + $this->calendarDefaults());
        $secondBefore = $this->shift($cutoff, -1);
        $secondAfter = $this->shift($cutoff, 1);
        self::assertSame($due, $targets->deadline(null, $secondBefore));
        self::assertSame($due, $targets->deadline(null, $cutoff));
        self::assertSame($nextDue, $targets->deadline(null, $secondAfter));
        self::assertSame("'" . $cutoff . "'", $targets->thresholdExpression($due));

        foreach ([$this->shift($due, -1), $due, $this->shift($due, 1), $this->shift($nextDue, -1), $nextDue] as $asOf) {
            $boundary = trim($targets->thresholdExpression($asOf), "'");
            foreach ([$secondBefore, $cutoff, $secondAfter, $boundary, $this->shift($boundary, 1)] as $created) {
                self::assertSame(
                    $targets->deadline(null, $created) <= $asOf,
                    $created <= $boundary,
                    "$created at $asOf"
                );
            }
        }
    }

    public static function calendarBoundaries(): iterable
    {
        yield 'weekend and holiday' => [
            [self::HOLIDAYS => '2026-12-28'],
            '2026-12-25 14:00:00',
            '2026-12-25 17:00:00',
            '2026-12-29 17:00:00',
        ];
        yield 'spring DST gap' => [
            [
                self::TIMEZONE => 'America/New_York',
                self::WEEKDAYS => '7',
                self::CUTOFF => '02:15',
                self::SHIP_BY => '02:45',
            ],
            '2026-03-08 07:00:00',
            '2026-03-08 07:00:00',
            '2026-03-15 06:45:00',
        ];
        yield 'autumn DST overlap' => [
            [
                self::TIMEZONE => 'America/New_York',
                self::WEEKDAYS => '7',
                self::CUTOFF => '01:30',
                self::SHIP_BY => '01:45',
            ],
            '2026-11-01 06:30:00',
            '2026-11-01 06:45:00',
            '2026-11-08 06:45:00',
        ];
        yield 'skipped local calendar date' => [
            [self::TIMEZONE => 'Pacific/Apia'],
            '2011-12-30 00:00:00',
            '2011-12-30 03:00:00',
            '2012-01-02 03:00:00',
        ];
    }

    public function testRejectsMalformedReferenceTime(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->targets([])->thresholdExpression("2026-12-25 16:00:00' OR 1=1");
    }

    private function calendarDefaults(): array
    {
        return [
            self::MODE => '1',
            self::CUTOFF => '14:00',
            self::SHIP_BY => '17:00',
            self::WEEKDAYS => '1,2,3,4,5',
            self::HOLIDAYS => '',
            self::HOURS => '24',
            self::TIMEZONE => 'UTC',
        ];
    }

    private function targets(array $defaults, array $scoped = []): DispatchTargets
    {
        $stores = [];
        foreach (array_keys($scoped) as $id) {
            $store = $this->createStub(StoreInterface::class);
            $store->method('getId')->willReturn($id);
            $stores[] = $store;
        }
        $manager = $this->createStub(StoreManagerInterface::class);
        $manager->method('getStores')->willReturn($stores);
        $config = $this->createStub(ScopeConfigInterface::class);
        $config->method('getValue')->willReturnCallback(
            static fn ($path, $scope = 'default', $id = null) => $scope === 'default'
                ? $defaults[$path] ?? null
                : $scoped[$id][$path] ?? null
        );

        return new DispatchTargets($config, $manager);
    }

    private function shift(string $datetime, int $seconds): string
    {
        $date = new DateTimeImmutable($datetime, new DateTimeZone('UTC'));
        return $date->modify("$seconds seconds")->format('Y-m-d H:i:s');
    }
}
