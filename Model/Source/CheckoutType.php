<?php

declare(strict_types=1);

namespace KramKit\OrderGrid\Model\Source;

use Magento\Framework\Data\OptionSourceInterface;

class CheckoutType implements OptionSourceInterface
{
    /**
     * Classify the checkout as recorded at purchase.
     *
     * @return array[]
     */
    public function toOptionArray(): array
    {
        return [
            ['value' => 'guest', 'label' => __('Guest')],
            ['value' => 'account', 'label' => __('Registered customer')],
            ['value' => 'unknown', 'label' => __('Unavailable')],
        ];
    }
}
