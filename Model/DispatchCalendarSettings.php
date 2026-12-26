<?php

declare(strict_types=1);

namespace KramKit\OrderGrid\Model;

trait DispatchCalendarSettings
{
    /**
     * Accept the stored values of a Magento Yes/No field.
     *
     * @param mixed $value
     * @return bool|null
     */
    private function parseCalendarEnabled(mixed $value): ?bool
    {
        return match ($value) {
            '1', 1 => true,
            '0', 0 => false,
            default => null,
        };
    }

    /**
     * Parse a store-local 24-hour time at minute precision.
     *
     * @param mixed $value
     * @return string|null
     */
    private function parseCalendarTime(mixed $value): ?string
    {
        return is_string($value) && preg_match('/\A(?:[01][0-9]|2[0-3]):[0-5][0-9]\z/', $value) ? $value : null;
    }

    /**
     * Parse the Admin multiselect or its stored comma-separated ISO weekdays.
     *
     * @param mixed $value
     * @return int[]|null
     */
    private function parseWeekdays(mixed $value): ?array
    {
        $days = is_string($value) ? explode(',', $value) : $value;
        if (!is_array($days) || !$days || count($days) > 7) {
            return null;
        }

        foreach ($days as $day) {
            if ((!is_string($day) && !is_int($day)) || !preg_match('/\A[1-7]\z/', (string) $day)) {
                return null;
            }
        }

        return array_unique(array_map('intval', $days));
    }

    /**
     * Parse one-time store-local holiday dates.
     *
     * @param mixed $value
     * @return string[]|null
     */
    private function parseHolidays(mixed $value): ?array
    {
        $value ??= '';
        if (!is_string($value) || strlen($value) > 8192) {
            return null;
        }
        $dates = preg_split('/[\s,]+/', $value, -1, PREG_SPLIT_NO_EMPTY);
        if (count($dates) > DispatchCalendarConfig::MAX_HOLIDAYS) {
            return null;
        }

        foreach ($dates as $date) {
            if (!preg_match('/\A([0-9]{4})-([0-9]{2})-([0-9]{2})\z/', $date, $parts)
                || !checkdate((int) $parts[2], (int) $parts[3], (int) $parts[1])
            ) {
                return null;
            }
        }

        return array_unique($dates);
    }
}
