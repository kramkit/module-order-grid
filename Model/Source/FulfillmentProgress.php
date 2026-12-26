<?php

declare(strict_types=1);

namespace KramKit\OrderGrid\Model\Source;

use Magento\Framework\Data\OptionSourceInterface;

class FulfillmentProgress implements OptionSourceInterface
{
    /**
     * Describe the recorded physical quantities, independently of tracking or payment.
     *
     * @return array[]
     */
    public function toOptionArray(): array
    {
        return [
            ['value' => 'open', 'label' => __('Awaiting fulfillment')],
            ['value' => 'partial', 'label' => __('Partially shipped')],
            ['value' => 'cleared', 'label' => __('No quantity left')],
            ['value' => 'virtual', 'label' => __('No shipping required')],
            ['value' => 'closed', 'label' => __('Finished')],
            ['value' => 'unknown', 'label' => __('Unavailable')],
        ];
    }
}
