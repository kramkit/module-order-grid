<?php

declare(strict_types=1);

namespace KramKit\OrderGrid\Model\Team;

use KramKit\OrderGrid\Model\Access;
use Magento\Framework\AuthorizationInterface;

class LabelAccess
{
    public const VIEW = 'KramKit_OrderGrid::labels';
    public const MANAGE = 'KramKit_OrderGrid::manage_labels';
    public const HISTORY = 'KramKit_OrderGrid::history';

    /**
     * @param Access $access
     * @param AuthorizationInterface $authorization
     */
    public function __construct(
        private readonly Access $access,
        private readonly AuthorizationInterface $authorization
    ) {
    }

    /**
     * Require the module switch and order view permissions when showing labels.
     *
     * @return bool
     */
    public function canView(): bool
    {
        return $this->access->isAllowed() && $this->authorization->isAllowed(self::VIEW);
    }

    /**
     * Require the additional write permission when editing labels.
     *
     * @return bool
     */
    public function canManage(): bool
    {
        return $this->canView() && $this->authorization->isAllowed(self::MANAGE);
    }

    /**
     * Require the additional audit permission when showing past changes.
     *
     * @return bool
     */
    public function canViewHistory(): bool
    {
        return $this->canView() && $this->authorization->isAllowed(self::HISTORY);
    }
}
