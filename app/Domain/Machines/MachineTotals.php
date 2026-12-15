<?php

namespace App\Domain\Machines;

/** One machine in the production report. A null id is the batches without machine. */
final readonly class MachineTotals
{
    public function __construct(
        public ?int $machine_id,
        public string $machine,
        public int $batches,
        public int $labeled,
        public int $counted,
        public int $voided,
        public string $units,
    ) {}
}
