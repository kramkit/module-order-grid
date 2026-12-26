<?php

declare(strict_types=1);

namespace KramKit\OrderGrid\Model\Team;

use Magento\Framework\Exception\InputException;
use Magento\Framework\Phrase;

// phpcs:disable Magento2.Functions.StaticFunction.StaticFunction -- The approved label vocabulary is fixed.
class LabelCatalog
{
    public const CODES = ['priority', 'contact', 'address', 'fraud_review', 'warehouse', 'resolved'];

    /**
     * Check a stable label code.
     *
     * @param string $code
     * @return bool
     */
    public static function isApproved(string $code): bool
    {
        return in_array($code, self::CODES, true);
    }

    /**
     * Return the translated choices in display order.
     *
     * @return list<array{code: string, label: Phrase}>
     */
    public static function options(): array
    {
        return [
            ['code' => 'priority', 'label' => __('Priority')],
            ['code' => 'contact', 'label' => __('Contact customer')],
            ['code' => 'address', 'label' => __('Address check')],
            ['code' => 'fraud_review', 'label' => __('Fraud review')],
            ['code' => 'warehouse', 'label' => __('Warehouse follow-up')],
            ['code' => 'resolved', 'label' => __('Resolved')],
        ];
    }

    /**
     * Validate the requested labels and sort them for comparison with stored labels.
     *
     * @param mixed $codes
     * @return list<string>
     * @throws InputException
     */
    public static function normalize(mixed $codes): array
    {
        if (!is_array($codes) || !array_is_list($codes) || count($codes) > count(self::CODES)) {
            throw new InputException(__('Select labels from the approved list.'));
        }

        foreach ($codes as $code) {
            if (!is_string($code) || !self::isApproved($code)) {
                throw new InputException(__('Select labels from the approved list.'));
            }
        }

        if (count(array_unique($codes)) !== count($codes)) {
            throw new InputException(__('Select each label only once.'));
        }

        sort($codes, SORT_STRING);
        return $codes;
    }
}
