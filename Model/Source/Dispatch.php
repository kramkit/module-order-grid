<?php

declare(strict_types=1);

namespace KramKit\OrderGrid\Model\Source;

use Magento\Framework\Data\OptionSourceInterface;

class Dispatch implements OptionSourceInterface
{
    /**
     * Return chronological first-shipment signals independently of payment or hold status.
     *
     * @return array[]
     */
    public function toOptionArray(): array
    {
        return [
            ['value' => 'overdue', 'label' => __('Dispatch overdue')],
            ['value' => 'soon', 'label' => __('Due within 2 hours')],
            ['value' => 'awaiting', 'label' => __('Awaiting shipment')],
            ['value' => 'sent', 'label' => __('First shipment recorded')],
            ['value' => 'virtual', 'label' => __('No shipping required')],
            ['value' => 'closed', 'label' => __('Finished without shipment')],
            ['value' => 'unknown', 'label' => __('Unavailable')],
        ];
    }
}
