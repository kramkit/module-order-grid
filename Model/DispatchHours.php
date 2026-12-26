<?php

declare(strict_types=1);

namespace KramKit\OrderGrid\Model;

use Magento\Framework\App\Config\Value;
use Magento\Framework\Exception\LocalizedException;

class DispatchHours extends Value
{
    use DispatchHourValidation;

    /**
     * Reject invalid targets before persisting configuration.
     *
     * @return $this
     * @throws LocalizedException
     */
    public function beforeSave()
    {
        if ($this->parseHours($this->getValue()) === null) {
            throw new LocalizedException(__('Enter a whole number of hours from 1 to 8760.'));
        }

        return parent::beforeSave();
    }
}
