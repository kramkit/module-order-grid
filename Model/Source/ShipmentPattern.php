<?php

declare(strict_types=1);

namespace KramKit\OrderGrid\Model\Source;

use Magento\Framework\Data\OptionSourceInterface;

class ShipmentPattern implements OptionSourceInterface
{
    /**
     * Classify shipment records without assuming all items have shipped.
     *
     * @return array[]
     */
    public function toOptionArray(): array
    {
        return [
            ['value' => 'none', 'label' => __('No shipments')],
            ['value' => 'single', 'label' => __('One shipment')],
            ['value' => 'split', 'label' => __('Multiple shipments')],
        ];
    }
}
