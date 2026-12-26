<?php

declare(strict_types=1);

namespace KramKit\OrderGrid\Test\Unit;

use KramKit\OrderGrid\Plugin\ExportText;
use Magento\Framework\Api\AttributeValue;
use Magento\Framework\Api\Search\DocumentInterface;
use Magento\Framework\Locale\ResolverInterface;
use Magento\Framework\Phrase;
use Magento\Framework\Stdlib\DateTime\TimezoneInterface;
use Magento\Ui\Component\MassAction\Filter;
use Magento\Ui\Model\Export\MetadataProvider;
use PHPUnit\Framework\TestCase;

class ExportTextTest extends TestCase
{
    public function testTranslatesMultipleLabelsAndProtectsDocumentAndDestinationText(): void
    {
        $row = (new ExportText())->afterGetRowData(
            $this->createStub(MetadataProvider::class),
            ['priority,address', '=REF', '+12', '00100'],
            $this->document(['kk_labels' => 'priority,address']),
            ['kk_labels', 'kk_tracking_gaps', 'kk_company', 'kk_postcode'],
            ['kk_labels' => ['priority' => 'Priority', 'address' => 'Address check']]
        );
        self::assertSame(['Priority, Address check', "'=REF", "'+12", '00100'], $row);
    }

    public function testNativeTranslationOfASingleLabelDoesNotGetRemappedOrSplit(): void
    {
        $provider = new MetadataProvider(
            $this->createStub(Filter::class),
            $this->createStub(TimezoneInterface::class),
            $this->createStub(ResolverInterface::class)
        );
        $options = ['kk_labels' => [
            'priority' => new Phrase('address, contact'),
            'address' => 'Address check',
            'contact' => 'Contact customer',
            'warehouse' => 'contact',
        ]];

        foreach (['priority' => 'address, contact', 'warehouse' => 'contact', '' => ''] as $code => $expected) {
            $document = $this->document(['kk_labels' => $code]);
            $fields = ['kk_labels'];
            $nativeRow = $provider->getRowData($document, $fields, $options);
            self::assertSame(
                [$expected],
                (new ExportText())->afterGetRowData($provider, $nativeRow, $document, $fields, $options)
            );
        }
    }

    public function testTranslatedValuesAndInvalidXmlCharactersUseTheSamePlainTextHandling(): void
    {
        $row = (new ExportText())->afterGetRowData(
            $this->createStub(MetadataProvider::class),
            [new Phrase('=Queued'), "\x00 @A", "配送\u{FFFF}42", '000123', -3.25],
            $this->createStub(DocumentInterface::class),
            ['kk_queue', 'kk_remaining_skus', 'kk_tracking', 'kk_postcode', 'kk_paid']
        );

        self::assertSame(["'=Queued", "' @A", '配送42', '000123', -3.25], $row);
    }

    public function testProtectsSpreadsheetTextAndPreservesNativeAndNumericFields(): void
    {
        $plugin = new ExportText();
        $provider = $this->createStub(MetadataProvider::class);
        $document = $this->createStub(DocumentInterface::class);
        $fields = ['kk_skus', 'kk_products', 'kk_coupon', 'kk_tracking', 'kk_shipping_method', 'kk_currency'];
        foreach (['=1+2', '+A', ' @A', '-12', "\tvalue", "\rval", "\nval", "\u{FEFF}=1"] as $input) {
            $output = $plugin->afterGetRowData($provider, array_fill(0, 6, $input), $document, $fields);
            self::assertSame(array_fill(0, 6, "'" . $input), $output);
        }
        $row = ['=unchanged', '-8.50', 'A + B', null, '125', '日本-1'];
        self::assertSame($row, $plugin->afterGetRowData(
            $provider,
            $row,
            $document,
            ['name', 'kk_paid', 'kk_products', 'kk_skus', 'kk_tracking', 'kk_coupon']
        ));
    }

    private function document(array $attributes): DocumentInterface
    {
        $document = $this->createStub(DocumentInterface::class);
        $document->method('getCustomAttribute')->willReturnCallback(
            static fn (string $field): AttributeValue => (new AttributeValue())->setValue($attributes[$field] ?? null)
        );

        return $document;
    }
}
