<?php

declare(strict_types=1);

namespace KramKit\OrderGrid\Test\Unit;

use KramKit\OrderGrid\Model\ReferenceList;
use Magento\Framework\Exception\LocalizedException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class ReferenceListTest extends TestCase
{
    public function testPreservesAndDeduplicatesLiteralReferences(): void
    {
        self::assertSame(
            ['001', 'sku %_?', 'SKU %_?', '商品 12', '0'],
            (new ReferenceList())->parse(" 001,sku %_?\r\nSKU %_?\n商品 12,001,0\n")
        );
    }

    public function testLimitsCountBeforeDeduplication(): void
    {
        self::assertSame(['x'], (new ReferenceList())->parse(implode(',', array_fill(0, 50, 'x'))));
        $this->expectException(LocalizedException::class);
        (new ReferenceList())->parse(implode(',', array_fill(0, 51, 'x')));
    }

    public function testCharacterAndByteLimits(): void
    {
        self::assertSame([str_repeat('é', 255)], (new ReferenceList())->parse(str_repeat('é', 255)));
        self::assertCount(9, (new ReferenceList())->parse(implode(',', array_map(
            static fn (int $i): string => $i . str_repeat('x', 225),
            range(1, 9)
        ))));
    }

    #[DataProvider('invalidLists')]
    public function testRejectsInvalidLists(string $value): void
    {
        $this->expectException(LocalizedException::class);
        (new ReferenceList())->parse($value);
    }

    public static function invalidLists(): array
    {
        return [
            [''], [' '], [',a'], ['a,'], ['a,,b'], ["a\n\nb"], ["a\n\n"],
            ["a,\n"], ["a\tb"], ["a\0b"], ["a\xC2\x85b"], ["\xFF"],
            [str_repeat('é', 256)], [str_repeat('x', 2049)],
        ];
    }
}
