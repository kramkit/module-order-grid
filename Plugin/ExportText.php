<?php

declare(strict_types=1);

namespace KramKit\OrderGrid\Plugin;

use Magento\Framework\Api\Search\DocumentInterface;
use Magento\Ui\Model\Export\MetadataProvider;
use Stringable;

class ExportText
{
    private const TEXT_FIELDS = [
        'kk_skus', 'kk_products', 'kk_tracking', 'kk_shipping_method', 'kk_coupon', 'kk_currency',
        'kk_invoices', 'kk_shipments', 'kk_creditmemos', 'kk_country', 'kk_destination_city', 'kk_postcode',
        'kk_company', 'kk_labels', 'kk_policy', 'kk_signals', 'kk_tracking_gaps', 'kk_shipment_tracking',
        'kk_queue', 'kk_tracking_status', 'kk_dispatch', 'kk_order_type', 'kk_shipment_pattern',
        'kk_fulfillment', 'kk_remaining_skus',
    ];

    /**
     * Quote spreadsheet formula prefixes in the extra text fields only.
     *
     * @param MetadataProvider $subject
     * @param array $result
     * @param DocumentInterface $document
     * @param string[] $fields
     * @param array $options
     * @return array
     */
    public function afterGetRowData(
        MetadataProvider $subject,
        array $result,
        DocumentInterface $document,
        $fields,
        $options = []
    ): array {
        foreach (array_values($fields) as $index => $field) {
            if (!in_array($field, self::TEXT_FIELDS, true)) {
                continue;
            }

            $value = $result[$index] ?? null;
            if ($field === 'kk_labels' && isset($options[$field])) {
                // Native export already translates an exact single code. Use the source codes for both cases.
                $codes = $document->getCustomAttribute($field)?->getValue();
                if (is_string($codes)) {
                    $names = array_map(
                        static fn (string $code): string => (string) ($options[$field][$code] ?? $code),
                        explode(',', $codes)
                    );
                    $value = implode(', ', $names);
                }
            }
            if (!is_string($value) && !$value instanceof Stringable) {
                continue;
            }
            // Drop characters that cannot appear in a SpreadsheetML cell before checking the prefix.
            $value = (string) $value;
            $value = preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F\x{FFFE}\x{FFFF}]/u', '', $value) ?? $value;
            if (preg_match('/\A(?:[\r\n\t]|[\p{Z}\p{C}\s]*[=+@\-])/u', $value)) {
                $value = "'" . $value;
            }
            $result[$index] = $value;
        }
        return $result;
    }
}
