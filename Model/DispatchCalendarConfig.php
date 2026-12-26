<?php

declare(strict_types=1);

namespace KramKit\OrderGrid\Model;

use Magento\Framework\App\Cache\TypeListInterface;
use Magento\Framework\App\Config\ScopeConfigInterface;
use Magento\Framework\App\Config\Value;
use Magento\Framework\Data\Collection\AbstractDb;
use Magento\Framework\Exception\LocalizedException;
use Magento\Framework\Model\Context;
use Magento\Framework\Model\ResourceModel\AbstractResource;
use Magento\Framework\Registry;
use Magento\Store\Model\ScopeInterface;
use Magento\Store\Model\StoreManagerInterface;

class DispatchCalendarConfig extends Value
{
    use DispatchCalendarSettings;

    public const PATH = 'kramkit_ordergrid/general/';
    public const ENABLED = 'dispatch_business_days';
    public const CUTOFF = 'dispatch_cutoff_time';
    public const SHIP_BY = 'dispatch_ship_by_time';
    public const WEEKDAYS = 'dispatch_weekdays';
    public const HOLIDAYS = 'dispatch_holidays';
    public const MAX_HOLIDAYS = 366;

    /**
     * @param Context $context
     * @param Registry $registry
     * @param ScopeConfigInterface $config
     * @param TypeListInterface $cacheTypeList
     * @param StoreManagerInterface $stores
     * @param AbstractResource|null $resource
     * @param AbstractDb|null $resourceCollection
     * @param array $data
     */
    public function __construct(
        Context $context,
        Registry $registry,
        ScopeConfigInterface $config,
        TypeListInterface $cacheTypeList,
        private readonly StoreManagerInterface $stores,
        ?AbstractResource $resource = null,
        ?AbstractDb $resourceCollection = null,
        array $data = []
    ) {
        parent::__construct($context, $registry, $config, $cacheTypeList, $resource, $resourceCollection, $data);
    }

    /**
     * Reject invalid calendar settings and normalize multi-value fields for storage.
     *
     * @return $this
     * @throws LocalizedException
     */
    public function beforeSave()
    {
        $field = $this->getData('field');
        $value = $this->getValue();
        if ($field === self::ENABLED && $this->parseCalendarEnabled($value) === null) {
            throw new LocalizedException(__('Choose Yes or No for the business calendar.'));
        }
        if ($field === self::CUTOFF || $field === self::SHIP_BY) {
            $this->validateTimes($field, $value);
        }
        if ($field === self::WEEKDAYS) {
            $days = $this->parseWeekdays($value);
            if ($days === null) {
                throw new LocalizedException(__('Select at least one working weekday.'));
            }
            $this->setValue(implode(',', $days));
        }
        if ($field === self::HOLIDAYS) {
            $dates = $this->parseHolidays($value);
            if ($dates === null) {
                throw new LocalizedException(
                    __('Enter up to %1 valid holiday dates in YYYY-MM-DD format.', self::MAX_HOLIDAYS)
                );
            }
            $this->setValue(implode("\n", $dates));
        }

        return parent::beforeSave();
    }

    /**
     * Validate the submitted time against its effective counterpart.
     *
     * @param string $field
     * @param mixed $value
     * @return void
     * @throws LocalizedException
     */
    private function validateTimes(string $field, mixed $value): void
    {
        $value = $this->parseCalendarTime($value);
        if ($value === null) {
            throw new LocalizedException(__('Enter a local time in 24-hour HH:MM format.'));
        }

        $cutoff = $field === self::CUTOFF
            ? $value : $this->parseCalendarTime($this->pendingValue(self::CUTOFF));
        $shipBy = $field === self::SHIP_BY
            ? $value : $this->parseCalendarTime($this->pendingValue(self::SHIP_BY));
        if ($cutoff !== null && $shipBy !== null && $cutoff > $shipBy) {
            throw new LocalizedException(__('The ship-by time must be at or after the order cutoff.'));
        }
    }

    /**
     * Resolve the counterpart from the form or its effective Magento configuration scope.
     *
     * @param string $field
     * @return mixed
     */
    private function pendingValue(string $field): mixed
    {
        $path = self::PATH . $field;
        $groups = $this->getData('groups');
        $proposed = $groups[$this->getData('group_id')]['fields'][$field] ?? null;
        $scope = $this->getScope() ?: ScopeConfigInterface::SCOPE_TYPE_DEFAULT;
        if ($proposed === null) {
            return $this->_config->getValue($path, $scope, $this->getData('scope_code'));
        }
        if (empty($proposed['inherit'])) {
            return $proposed['value'] ?? null;
        }
        if ($scope === ScopeInterface::SCOPE_STORES) {
            $websiteId = $this->stores->getStore((int) $this->getScopeId())->getWebsiteId();
            return $this->_config->getValue($path, ScopeInterface::SCOPE_WEBSITE, $websiteId);
        }

        return $this->_config->getValue($path);
    }
}
