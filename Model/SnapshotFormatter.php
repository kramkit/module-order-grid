<?php

declare(strict_types=1);

namespace KramKit\OrderGrid\Model;

class SnapshotFormatter
{
    private const SEPARATOR = ', ';
    private const MAX_ENTRY_LENGTH = 320;
    private const MAX_SUMMARY_LENGTH = 1024;

    /**
     * Format order items in the order returned by Magento's sales tables.
     *
     * @param array[] $items
     * @return array{kk_skus: string, kk_products: string}
     */
    public function formatItems(array $items): array
    {
        $skus = [];
        $products = [];
        foreach ($items as $item) {
            $sku = $this->trimValue((string) $item['sku']);
            if ($sku !== '') {
                $skus[] = $sku;
            }

            if ($item['parent_item_id']) {
                continue;
            }

            $name = $this->trimValue((string) $item['name']);
            if ($name !== '') {
                $quantity = (string) ($item['qty_ordered'] ?? '0');
                if (str_contains($quantity, '.')) {
                    $quantity = rtrim(rtrim($quantity, '0'), '.');
                }
                $products[] = $name . ' × ' . $quantity;
            }
        }

        return [
            'kk_skus' => $this->summarize(array_unique($skus)),
            'kk_products' => $this->summarize($products),
        ];
    }

    /**
     * Format the distinct tracking numbers in shipment track order.
     *
     * @param array[] $tracks
     */
    public function formatTracking(array $tracks): string
    {
        return $this->formatReferences(array_column($tracks, 'track_number'));
    }

    /**
     * Pair each number only with its recorded parent shipment inside the same order.
     *
     * @param array $shipments
     * @param array[] $tracks
     * @return string
     */
    public function formatShipmentTracking(array $shipments, array $tracks): string
    {
        $pairs = [];
        foreach ($tracks as $track) {
            $shipment = $this->trimValue((string) ($shipments[$track['parent_item_id']] ?? ''));
            $number = $this->trimValue((string) $track['sku']);
            if ($shipment !== '' && $number !== '') {
                $pairs[] = $shipment . ' → ' . $number;
            }
        }
        return $this->summarize(array_unique($pairs));
    }

    /**
     * Format references in record order, preserving leading zeroes.
     *
     * @param array $values
     * @return string
     */
    public function formatReferences(array $values): string
    {
        $numbers = [];
        foreach ($values as $value) {
            $number = $this->trimValue((string) $value);
            if ($number !== '') {
                $numbers[] = $number;
            }
        }

        return $this->summarize(array_unique($numbers));
    }

    /**
     * Discard surrounding Unicode whitespace.
     *
     * @param string $value
     * @return string
     */
    private function trimValue(string $value): string
    {
        return preg_replace('/\A[\p{Z}\s]+|[\p{Z}\s]+\z/u', '', $value) ?? trim($value);
    }

    /**
     * Bound the cell length and identify any omitted entries.
     *
     * @param string[] $values
     * @return string
     */
    private function summarize(array $values): string
    {
        $entries = [];
        $length = 0;
        $separatorLength = strlen(self::SEPARATOR);
        foreach ($values as $value) {
            if (mb_strlen($value, 'UTF-8') > self::MAX_ENTRY_LENGTH) {
                $value = mb_substr($value, 0, self::MAX_ENTRY_LENGTH - 1, 'UTF-8') . '…';
            }

            $entryLength = mb_strlen($value, 'UTF-8') + ($entries ? $separatorLength : 0);
            if ($length + $entryLength > self::MAX_SUMMARY_LENGTH) {
                $omitted = count($values) - count($entries);
                $suffix = self::SEPARATOR . '… (+' . $omitted . ')';
                while ($length + mb_strlen($suffix, 'UTF-8') > self::MAX_SUMMARY_LENGTH) {
                    $length -= $separatorLength + mb_strlen(array_pop($entries), 'UTF-8');
                    ++$omitted;
                    $suffix = self::SEPARATOR . '… (+' . $omitted . ')';
                }

                return implode(self::SEPARATOR, $entries) . $suffix;
            }

            $entries[] = $value;
            $length += $entryLength;
        }

        return implode(self::SEPARATOR, $entries);
    }
}
