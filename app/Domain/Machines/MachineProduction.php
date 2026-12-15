<?php

namespace App\Domain\Machines;

use App\Domain\Pallets\Enums\ScanEventStatus;
use Carbon\CarbonImmutable;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * What each machine produced between two days (both included, in the app's
 * time zone). The machine comes from the batch of box labels: each box
 * label belongs to one batch, and the batch names the machine.
 *
 * - Labeled: labels generated in the period (by when the batch was generated).
 * - Counted: boxes read into a pallet in the period (by when the box was
 *   read), voided boxes left out. Units = counted boxes × units per box.
 *
 * Batches generated before machines existed show as "Sin máquina".
 */
final class MachineProduction
{
    /**
     * @return Collection<int, MachineTotals>
     */
    public function byMachine(CarbonImmutable $from, CarbonImmutable $to): Collection
    {
        [$start, $end] = $this->range($from, $to);

        $labeled = DB::table('box_label_batches as b')
            ->whereBetween('b.generated_at', [$start, $end])
            ->groupBy('b.machine_id')
            ->selectRaw('b.machine_id, count(*) as batches, sum(b.labels) as labeled')
            ->get()->keyBy(fn ($r) => (string) $r->machine_id);

        $counted = $this->reads($start, $end)
            ->groupBy('b.machine_id')
            ->selectRaw('b.machine_id')
            ->selectRaw('count(*) filter (where v.id is null) as counted')
            ->selectRaw('count(v.id) as voided')
            ->selectRaw('coalesce(sum(b.units_per_box) filter (where v.id is null), 0) as units')
            ->get()->keyBy(fn ($r) => (string) $r->machine_id);

        $machines = DB::table('machines')->orderBy('sort_order')->orderBy('name')->get(['id', 'name', 'active']);

        $rows = $machines
            ->filter(fn ($m) => $m->active || $labeled->has((string) $m->id) || $counted->has((string) $m->id))
            ->map(fn ($m) => $this->row($m->id, $m->name, $labeled->get((string) $m->id), $counted->get((string) $m->id)))
            ->values();

        if ($labeled->has('') || $counted->has('')) {
            $rows->push($this->row(null, 'Sin máquina', $labeled->get(''), $counted->get('')));
        }

        return $rows;
    }

    /**
     * Counted boxes by machine and order, for the detail table.
     *
     * @return Collection<int, MachineOrderTotals>
     */
    public function byMachineAndOrder(CarbonImmutable $from, CarbonImmutable $to): Collection
    {
        [$start, $end] = $this->range($from, $to);

        return $this->reads($start, $end)
            ->leftJoin('machines as m', 'm.id', '=', 'b.machine_id')
            ->whereNull('v.id')
            ->groupBy('m.name', 'm.sort_order', 'b.production_order_ref', 'b.item_code', 'b.item_description')
            ->orderByRaw('m.sort_order nulls last, m.name, b.production_order_ref')
            ->selectRaw("coalesce(m.name, 'Sin máquina') as machine, b.production_order_ref as order_ref, b.item_code, b.item_description")
            ->selectRaw('count(*) as counted, coalesce(sum(b.units_per_box), 0) as units')
            ->get()
            ->map(fn ($r): MachineOrderTotals => new MachineOrderTotals(
                (string) $r->machine,
                (string) $r->order_ref,
                (string) $r->item_code,
                (string) $r->item_description,
                (int) $r->counted,
                (string) $r->units,
            ));
    }

    private function reads(CarbonImmutable $start, CarbonImmutable $end): Builder
    {
        return DB::table('pallet_scan_events as e')
            ->join('box_labels as bl', 'bl.id', '=', 'e.box_label_id')
            ->join('box_label_batches as b', 'b.id', '=', 'bl.box_label_batch_id')
            ->leftJoin('box_voids as v', 'v.pallet_scan_event_id', '=', 'e.id')
            ->where('e.processing_status', ScanEventStatus::Accepted->value)
            ->whereBetween('e.event_occurred_at', [$start, $end]);
    }

    private function row(?int $id, string $name, ?object $labeled, ?object $counted): MachineTotals
    {
        return new MachineTotals(
            $id,
            $name,
            (int) ($labeled->batches ?? 0),
            (int) ($labeled->labeled ?? 0),
            (int) ($counted->counted ?? 0),
            (int) ($counted->voided ?? 0),
            (string) ($counted->units ?? '0'),
        );
    }

    /**
     * @return array{0: CarbonImmutable, 1: CarbonImmutable}
     */
    private function range(CarbonImmutable $from, CarbonImmutable $to): array
    {
        $tz = (string) config('app.timezone');

        return [
            CarbonImmutable::parse($from->toDateString(), $tz)->startOfDay(),
            CarbonImmutable::parse($to->toDateString(), $tz)->endOfDay(),
        ];
    }
}
