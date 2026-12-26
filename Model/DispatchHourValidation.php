<?php

declare(strict_types=1);

namespace KramKit\OrderGrid\Model;

trait DispatchHourValidation
{
    /**
     * Read a bounded whole-hour target from Admin or deployed configuration.
     *
     * @param mixed $value
     * @return int|null
     */
    private function parseHours(mixed $value): ?int
    {
        if (!is_int($value) && !is_string($value)) {
            return null;
        }

        $hours = (string) $value;
        return preg_match('/^[1-9][0-9]{0,3}$/D', $hours) && (int) $hours <= 8760 ? (int) $hours : null;
    }
}
