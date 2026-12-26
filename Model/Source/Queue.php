<?php

declare(strict_types=1);

namespace KramKit\OrderGrid\Model\Source;

use Magento\Framework\Data\OptionSourceInterface;

class Queue implements OptionSourceInterface
{
    /**
     * Return translated order queue labels for the grid and exports.
     *
     * @return array[]
     */
    public function toOptionArray(): array
    {
        return [
            ['value' => 'unknown', 'label' => __('Order unavailable')],
            ['value' => 'closed', 'label' => __('Finished')],
            ['value' => 'hold', 'label' => __('On hold')],
            ['value' => 'review', 'label' => __('Payment review')],
            ['value' => 'payment', 'label' => __('Pending payment')],
            ['value' => 'missing_tracking', 'label' => __('Missing tracking')],
            ['value' => 'overdue', 'label' => __('Dispatch overdue')],
            ['value' => 'awaiting', 'label' => __('Awaiting shipment')],
            ['value' => 'other', 'label' => __('Other')],
        ];
    }
}
