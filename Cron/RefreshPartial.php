<?php

declare(strict_types=1);

namespace KramKit\OrderGrid\Cron;

use KramKit\OrderGrid\Model\Partial\Manager;

class RefreshPartial
{
    /**
     * @param Manager $manager Index manager.
     */
    public function __construct(private readonly Manager $manager)
    {
    }

    /**
     * Run one bounded background tick.
     *
     * @return void
     */
    public function execute(): void
    {
        $this->manager->tick();
    }
}
