<?php

declare(strict_types=1);

namespace KramKit\OrderGrid\Model;

use DateTimeImmutable;
use DateTimeZone;

class DispatchCalendar
{
    private const TRANSITION_WINDOW = 172800;

    /**
     * @param DateTimeZone $timezone
     * @param string $cutoff
     * @param string $shipBy
     * @param int[] $weekdays
     * @param string[] $holidays
     */
    public function __construct(
        private readonly DateTimeZone $timezone,
        private readonly string $cutoff,
        private readonly string $shipBy,
        private readonly array $weekdays,
        private readonly array $holidays
    ) {
    }

    /**
     * Use the first working date whose order cutoff has not passed.
     *
     * @param DateTimeImmutable $createdAt UTC creation time
     * @return DateTimeImmutable
     */
    public function deadline(DateTimeImmutable $createdAt): DateTimeImmutable
    {
        // Start before any candidate cutoff, including a repeated local calendar date.
        $day = $createdAt->setTime(0, 0)->modify('-2 days');
        while (!$this->isWorkingDay($day) || $this->instant($day, $this->cutoff) < $createdAt) {
            $day = $day->modify('+1 day');
        }

        return $this->instant($day, $this->shipBy);
    }

    /**
     * Use the cutoff of the last working date with a deadline at or before the reference time.
     *
     * @param DateTimeImmutable $asOf UTC reference time
     * @return DateTimeImmutable
     */
    public function threshold(DateTimeImmutable $asOf): DateTimeImmutable
    {
        $day = $asOf->setTime(0, 0)->modify('+2 days');
        while (!$this->isWorkingDay($day) || $this->instant($day, $this->shipBy) > $asOf) {
            $day = $day->modify('-1 day');
        }

        return $this->instant($day, $this->cutoff);
    }

    /**
     * Describe the local times used for this store.
     *
     * @return string
     */
    public function label(): string
    {
        return (string) __(
            'Business days, cutoff %1, ship by %2 (%3)',
            $this->cutoff,
            $this->shipBy,
            $this->timezone->getName()
        );
    }

    /**
     * Calendar dates are represented at UTC midnight to make day arithmetic timezone independent.
     *
     * @param DateTimeImmutable $day
     * @return bool
     */
    private function isWorkingDay(DateTimeImmutable $day): bool
    {
        return in_array((int) $day->format('N'), $this->weekdays, true)
            && !in_array($day->format('Y-m-d'), $this->holidays, true)
            && $this->instant($day, '00:00') < $this->instant($day->modify('+1 day'), '00:00');
    }

    /**
     * Resolve a wall time with the last occurrence in an overlap and the transition instant in a gap.
     *
     * @param DateTimeImmutable $day
     * @param string $time
     * @return DateTimeImmutable
     */
    private function instant(DateTimeImmutable $day, string $time): DateTimeImmutable
    {
        [$hour, $minute] = explode(':', $time);
        $wall = $day->setTime((int) $hour, (int) $minute)->getTimestamp();
        $transitions = $this->timezone->getTransitions(
            $wall - self::TRANSITION_WINDOW,
            $wall + self::TRANSITION_WINDOW
        );
        if (!$transitions) {
            return $day->setTimestamp($wall - $this->timezone->getOffset($day));
        }
        $utc = $wall - $transitions[0]['offset'];

        foreach (array_slice($transitions, 1) as $transition) {
            $candidate = $wall - $transition['offset'];
            if ($candidate >= $transition['ts']) {
                $utc = $candidate;
            } elseif ($utc >= $transition['ts']) {
                $utc = $transition['ts'];
            }
        }

        return $day->setTimestamp($utc);
    }
}
