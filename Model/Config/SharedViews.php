<?php

declare(strict_types=1);

namespace KramKit\OrderGrid\Model\Config;

use KramKit\OrderGrid\Model\WorkViews;
use Magento\Framework\App\Config\Value;

class SharedViews extends Value
{
    /**
     * Reject unsupported filters before saving shared work views.
     *
     * @return $this
     */
    public function beforeSave()
    {
        (new WorkViews())->parse((string) $this->getValue());
        return parent::beforeSave();
    }
}
