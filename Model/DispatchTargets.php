<?php

declare(strict_types=1);

namespace KramKit\OrderGrid\Model;

use DateTimeImmutable;
use DateTimeZone;
use InvalidArgumentException;
use Magento\Framework\App\Config\ScopeConfigInterface;
use Magento\Store\Model\ScopeInterface;
use Magento\Store\Model\StoreManagerInterface;

class DispatchTargets
{
    use DispatchHourValidation;
    use DispatchCalendarSettings;

    private const DEFAULT_HOURS = 24;
    private const DATE_FORMAT = 'Y-m-d H:i:s';
    private const TIMEZONE_PATH = 'general/locale/timezone';
    private const HOURS_PATH = 'kramkit_ordergrid/general/dispatch_hours';

    /** @var array<int, true>|null */
    private ?array $storeIds = null;

    /** @var array<int, DispatchCalendar|null> */
    private array $calendars = [];

    /** @var array<int, int> */
    private array $elapsedHours = [];

    /** @var array<int, string> */
    private array $labels = [];

    /**
     * @param ScopeConfigInterface $config
     * @param StoreManagerInterface $stores
     */
    public function __construct(
        private readonly ScopeConfigInterface $config,
        private readonly StoreManagerInterface $stores
    ) {
    }

    /**
     * Build a constant or a store-specific target from validated integer settings.
     *
     * @return string
     */
    public function hoursExpression(): string
    {
        return $this->storeExpression(fn (?int $id): string => (string) $this->hours($id));
    }

    /**
     * Build the inclusive UTC order creation threshold for a given deadline instant.
     *
     * @param string $asOf
     * @return string
     */
    public function thresholdExpression(string $asOf): string
    {
        $reference = $this->utc($asOf);

        return $this->storeExpression(function (?int $id) use ($reference): string {
            $calendar = $this->calendar($id);
            $latest = $calendar
                ? $calendar->threshold($reference)
                : $reference->modify('-' . $this->hours($id) . ' hours');

            return "'" . $latest->format(self::DATE_FORMAT) . "'";
        });
    }

    /**
     * Compute the UTC dispatch deadline for an order creation time.
     *
     * @param int|null $storeId
     * @param string $createdAt
     * @return string
     */
    public function deadline(?int $storeId, string $createdAt): string
    {
        $storeId = $this->effectiveStoreId($storeId);
        $created = $this->utc($createdAt);
        $calendar = $this->calendar($storeId);
        $due = $calendar ? $calendar->deadline($created) : $created->modify('+' . $this->hours($storeId) . ' hours');

        return $due->format(self::DATE_FORMAT);
    }

    /**
     * Describe the effective dispatch policy for the order's store.
     *
     * @param int|null $storeId
     * @return string
     */
    public function policyLabel(?int $storeId): string
    {
        $storeId = $this->effectiveStoreId($storeId);
        $key = $storeId ?? 0;
        if (isset($this->labels[$key])) {
            return $this->labels[$key];
        }

        $calendar = $this->calendar($storeId);
        if ($calendar) {
            return $this->labels[$key] = $calendar->label();
        }

        $hours = $this->hours($storeId);
        return $this->labels[$key] = $hours === 1
            ? (string) __('1 elapsed hour')
            : (string) __('%1 elapsed hours', $hours);
    }

    /**
     * Reuse the effective calendar or its elapsed fallback throughout the request.
     *
     * @param int|null $storeId
     * @return DispatchCalendar|null
     */
    private function calendar(?int $storeId): ?DispatchCalendar
    {
        $key = $storeId ?? 0;
        if (!array_key_exists($key, $this->calendars)) {
            $this->calendars[$key] = $this->readCalendar($storeId);
        }

        return $this->calendars[$key];
    }

    /**
     * Read a validated effective calendar, with elapsed hours as the fallback policy.
     *
     * @param int|null $storeId
     * @return DispatchCalendar|null
     */
    private function readCalendar(?int $storeId): ?DispatchCalendar
    {
        $path = DispatchCalendarConfig::PATH;
        if ($this->parseCalendarEnabled($this->value($path . DispatchCalendarConfig::ENABLED, $storeId)) !== true) {
            return null;
        }

        $cutoff = $this->parseCalendarTime($this->value($path . DispatchCalendarConfig::CUTOFF, $storeId));
        $shipBy = $this->parseCalendarTime($this->value($path . DispatchCalendarConfig::SHIP_BY, $storeId));
        $weekdays = $this->parseWeekdays($this->value($path . DispatchCalendarConfig::WEEKDAYS, $storeId));
        $holidays = $this->parseHolidays($this->value($path . DispatchCalendarConfig::HOLIDAYS, $storeId));
        $timezone = $this->value(self::TIMEZONE_PATH, $storeId);
        if ($cutoff === null || $shipBy === null || $cutoff > $shipBy || $weekdays === null || $holidays === null
            || !in_array($timezone, DateTimeZone::listIdentifiers(DateTimeZone::ALL_WITH_BC), true)
        ) {
            return null;
        }

        return new DispatchCalendar(new DateTimeZone($timezone), $cutoff, $shipBy, $weekdays, $holidays);
    }

    /**
     * Read the configured elapsed target and recover safely from malformed deployed values.
     *
     * @param int|null $storeId
     * @return int
     */
    private function hours(?int $storeId): int
    {
        return $this->elapsedHours[$storeId ?? 0] ??= $this->parseHours($this->value(self::HOURS_PATH, $storeId))
            ?? ($storeId === null ? self::DEFAULT_HOURS : $this->hours(null));
    }

    /**
     * Use Magento's effective store configuration, including website inheritance.
     *
     * @param string $path
     * @param int|null $storeId
     * @return mixed
     */
    private function value(string $path, ?int $storeId): mixed
    {
        if ($storeId !== null) {
            return $this->config->getValue($path, ScopeInterface::SCOPE_STORE, $storeId)
                ?? $this->config->getValue($path);
        }

        return $this->config->getValue($path);
    }

    /**
     * List the store IDs that can have effective overrides.
     *
     * @return array<int, true>
     */
    private function storeIds(): array
    {
        if ($this->storeIds !== null) {
            return $this->storeIds;
        }

        $ids = [];
        foreach ($this->stores->getStores() as $store) {
            $id = (int) $store->getId();
            if ($id > 0) {
                $ids[$id] = true;
            }
        }

        return $this->storeIds = $ids;
    }

    /**
     * Use the default policy for the admin store and orders whose store was deleted.
     *
     * @param int|null $storeId
     * @return int|null
     */
    private function effectiveStoreId(?int $storeId): ?int
    {
        return $storeId !== null && isset($this->storeIds()[$storeId]) ? $storeId : null;
    }

    /**
     * Emit a safe SQL constant or a CASE for stores with different thresholds.
     *
     * @param callable $value
     * @return string
     */
    private function storeExpression(callable $value): string
    {
        $default = $value(null);
        $cases = [];
        foreach (array_keys($this->storeIds()) as $id) {
            $override = $value($id);
            if ($override !== $default) {
                $cases[] = "WHEN {$id} THEN {$override}";
            }
        }

        return $cases ? 'CASE main_table.store_id ' . implode(' ', $cases) . " ELSE {$default} END" : $default;
    }

    /**
     * Parse a Magento UTC database datetime without normalizing invalid input.
     *
     * @param string $value
     * @return DateTimeImmutable
     */
    private function utc(string $value): DateTimeImmutable
    {
        $date = DateTimeImmutable::createFromFormat('!' . self::DATE_FORMAT, $value, new DateTimeZone('UTC'));
        if (!$date || $date->format(self::DATE_FORMAT) !== $value) {
            throw new InvalidArgumentException('Dispatch times must use UTC Y-m-d H:i:s format.');
        }

        return $date;
    }
}
