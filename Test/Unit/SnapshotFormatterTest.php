<?php

declare(strict_types=1);

namespace KramKit\OrderGrid\Test\Unit;

use KramKit\OrderGrid\Model\SnapshotFormatter;
use PHPUnit\Framework\TestCase;

class SnapshotFormatterTest extends TestCase
{
    public function testIncludesChildSkusAndPreservesTopLevelProductsAndDecimalQuantities(): void
    {
        $items = [
            ['parent_item_id' => null, 'sku' => 'Kit', 'name' => 'Café & 茶', 'qty_ordered' => '2.0000'],
            ['parent_item_id' => '10', 'sku' => 'Kit-青', 'name' => 'Child', 'qty_ordered' => '2.0000'],
            ['parent_item_id' => null, 'sku' => 'Mix', 'name' => 'Mix < 3', 'qty_ordered' => '0.1250'],
            ['parent_item_id' => '12', 'sku' => 'Kit-青', 'name' => 'Child', 'qty_ordered' => '1.0000'],
            ['parent_item_id' => '0', 'sku' => 'Kit', 'name' => 'Café & 茶', 'qty_ordered' => '10.0010'],
            ['parent_item_id' => null, 'sku' => null, 'name' => "\u{00A0}", 'qty_ordered' => null],
        ];

        self::assertSame([
            'kk_skus' => 'Kit, Kit-青, Mix',
            'kk_products' => 'Café & 茶 × 2, Mix < 3 × 0.125, Café & 茶 × 10.001',
        ], (new SnapshotFormatter())->formatItems($items));
    }

    public function testPreservesUniqueTrackingNumbersInOrderAndSkipsBlankValues(): void
    {
        $tracks = [
            ['track_number' => null],
            ['track_number' => ' AB-2 '],
            ['track_number' => "\t\u{3000}"],
            ['track_number' => 'AB-2'],
            ['track_number' => '00'],
            ['track_number' => '0'],
            ['track_number' => '日本-1'],
        ];

        self::assertSame('AB-2, 00, 0, 日本-1', (new SnapshotFormatter())->formatTracking($tracks));
    }

    public function testCapsIndividualValuesAndCountsOnlyDistinctOmittedEntries(): void
    {
        $tracks = [];
        foreach (range(1, 5) as $number) {
            $tracks[] = ['track_number' => $number . str_repeat('茶', 400)];
        }
        $tracks[] = $tracks[4];

        $result = (new SnapshotFormatter())->formatTracking($tracks);

        self::assertTrue(mb_check_encoding($result, 'UTF-8'));
        self::assertLessThanOrEqual(1024, mb_strlen($result, 'UTF-8'));
        self::assertSame([
            '1' . str_repeat('茶', 318) . '…',
            '2' . str_repeat('茶', 318) . '…',
            '3' . str_repeat('茶', 318) . '…',
            '… (+2)',
        ], explode(', ', $result));
    }

    public function testShipmentPairsDeduplicateWithinEachShipmentAndSkipUnrelatedTracks(): void
    {
        $tracks = [
            ['parent_item_id' => 1, 'sku' => ' T-01 '],
            ['parent_item_id' => 1, 'sku' => 'T-01'],
            ['parent_item_id' => 1, 'sku' => 'T-02'],
            ['parent_item_id' => 2, 'sku' => 'T-01'],
            ['parent_item_id' => 2, 'sku' => "\u{2003}"],
            ['parent_item_id' => 9, 'sku' => 'OTHER'],
        ];
        self::assertSame(
            '001 → T-01, 001 → T-02, 002 → T-01',
            (new SnapshotFormatter())->formatShipmentTracking([1 => '001', 2 => '002'], $tracks)
        );
    }

    public function testPreservesValuesThatExactlyFillTheSummary(): void
    {
        $values = [str_repeat('é', 320), str_repeat('á', 320), str_repeat('ó', 320), str_repeat('ü', 58)];
        $tracks = array_map(static fn (string $value): array => ['track_number' => $value], $values);

        self::assertSame(implode(', ', $values), (new SnapshotFormatter())->formatTracking($tracks));
    }
}
