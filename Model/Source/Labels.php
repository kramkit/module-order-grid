<?php

declare(strict_types=1);

namespace KramKit\OrderGrid\Model\Source;

use KramKit\OrderGrid\Model\Team\LabelCatalog;
use Magento\Framework\Data\OptionSourceInterface;

class Labels implements OptionSourceInterface
{
    /**
     * Expose the approved label vocabulary to the native select filter.
     *
     * @return array[]
     */
    public function toOptionArray(): array
    {
        return array_map(
            static fn (array $option) => ['value' => $option['code'], 'label' => $option['label']],
            LabelCatalog::options()
        );
    }
}
