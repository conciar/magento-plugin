<?php
declare(strict_types=1);

namespace Conciar\Connect\Cron;

use Conciar\Connect\Model\Sync;

/**
 * Runs every minute.
 */
class Products
{
    /**
     * @param Sync $sync
     */
    public function __construct(private readonly Sync $sync)
    {
    }

    /**
     * Do what is waiting.
     */
    public function execute(): void
    {
        $this->sync->products(50);
    }
}
