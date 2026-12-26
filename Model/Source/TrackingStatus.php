<?php

declare(strict_types=1);

namespace KramKit\OrderGrid\Model\Source;

use Magento\Framework\Data\OptionSourceInterface;

class TrackingStatus implements OptionSourceInterface
{
    /**
     * Return translated tracking coverage labels for the grid and exports.
     *
     * @return array[]
     */
    public function toOptionArray(): array
    {
        return [
            ['value' => 'unknown', 'label' => __('Order unavailable')],
            ['value' => 'virtual', 'label' => __('No shipping required')],
            ['value' => 'none', 'label' => __('No shipments')],
            ['value' => 'missing', 'label' => __('Missing tracking')],
            ['value' => 'tracked', 'label' => __('All shipments tracked')],
        ];
    }
}
