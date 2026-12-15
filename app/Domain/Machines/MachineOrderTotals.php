<?php

namespace App\Domain\Machines;

/** Boxes counted for one order on one machine, in the production report. */
final readonly class MachineOrderTotals
{
    public function __construct(
        public string $machine,
        public string $order_ref,
        public string $item_code,
        public string $item_description,
        public int $counted,
        public string $units,
    ) {}
}
