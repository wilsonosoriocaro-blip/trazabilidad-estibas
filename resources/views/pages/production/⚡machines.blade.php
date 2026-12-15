<?php

use App\Domain\Machines\MachineOrderTotals;
use App\Domain\Machines\MachineProduction;
use App\Domain\Machines\MachineTotals;
use App\Enums\Permission;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Auth;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Title;
use Livewire\Attributes\Url;
use Livewire\Component;

new #[Title('Producción por máquina')] class extends Component {
    public function boot(): void
    {
        abort_unless(Auth::user()?->can(Permission::PalletsView->value), 403);
    }

    #[Url(as: 'desde')]
    public string $from = '';

    #[Url(as: 'hasta')]
    public string $to = '';

    public function mount(): void
    {
        $this->from = $this->validDate($this->from) ?? today()->subDays(6)->toDateString();
        $this->to = $this->validDate($this->to) ?? today()->toDateString();
    }

    public function updated(): void
    {
        unset($this->summary, $this->detail);
    }

    private function validDate(string $value): ?string
    {
        return preg_match('/^\d{4}-\d{2}-\d{2}$/', $value) === 1 && strtotime($value) !== false ? $value : null;
    }

    /**
     * @return array{0: CarbonImmutable, 1: CarbonImmutable}
     */
    private function period(): array
    {
        $from = CarbonImmutable::parse($this->validDate($this->from) ?? today()->toDateString());
        $to = CarbonImmutable::parse($this->validDate($this->to) ?? today()->toDateString());

        return $from->greaterThan($to) ? [$to, $from] : [$from, $to];
    }

    /**
     * @return Collection<int, MachineTotals>
     */
    #[Computed]
    public function summary(): Collection
    {
        return app(MachineProduction::class)->byMachine(...$this->period());
    }

    /**
     * @return Collection<int, MachineOrderTotals>
     */
    #[Computed]
    public function detail(): Collection
    {
        return app(MachineProduction::class)->byMachineAndOrder(...$this->period());
    }

    /** Units with thousands dots and, only when there are, up to two decimals. */
    public function units(string $value): string
    {
        $number = round((float) $value, 2);

        return number_format($number, floor($number) == $number ? 0 : 2, ',', '.');
    }
}; ?>

<section class="flex w-full flex-col gap-6">
    <div>
        <flux:heading size="xl" level="1">Producción por máquina</flux:heading>
        <flux:subheading>Etiquetas generadas y cajas contadas en estibas, según la máquina escogida al generar las etiquetas</flux:subheading>
    </div>

    <div class="grid max-w-xl grid-cols-2 gap-3">
        <flux:input wire:model.live="from" type="date" label="Desde" />
        <flux:input wire:model.live="to" type="date" label="Hasta" />
    </div>

    @php($rows = $this->summary)
    <div wire:loading.class="opacity-60" wire:target="from, to" class="flex flex-col gap-6 transition-opacity">
        <div class="overflow-x-auto">
            <flux:table class="min-w-[36rem]">
                <flux:table.columns>
                    <flux:table.column>Máquina</flux:table.column>
                    <flux:table.column align="end">Tandas</flux:table.column>
                    <flux:table.column align="end">Etiquetas generadas</flux:table.column>
                    <flux:table.column align="end">Cajas contadas</flux:table.column>
                    <flux:table.column align="end">Unidades</flux:table.column>
                    <flux:table.column align="end">Cajas anuladas</flux:table.column>
                </flux:table.columns>
                <flux:table.rows>
                    @foreach ($rows as $row)
                        <flux:table.row :key="'m-'.($row->machine_id ?? 'none')" data-machine-row="{{ $row->machine }}">
                            <flux:table.cell class="font-medium whitespace-nowrap text-zinc-800 dark:text-white">{{ $row->machine }}</flux:table.cell>
                            <flux:table.cell align="end" class="tabular-nums">{{ number_format($row->batches, 0, ',', '.') }}</flux:table.cell>
                            <flux:table.cell align="end" class="tabular-nums">{{ number_format($row->labeled, 0, ',', '.') }}</flux:table.cell>
                            <flux:table.cell align="end" class="tabular-nums font-semibold" data-counted>{{ number_format($row->counted, 0, ',', '.') }}</flux:table.cell>
                            <flux:table.cell align="end" class="tabular-nums">{{ $this->units($row->units) }}</flux:table.cell>
                            <flux:table.cell align="end" class="tabular-nums">{{ number_format($row->voided, 0, ',', '.') }}</flux:table.cell>
                        </flux:table.row>
                    @endforeach
                    <flux:table.row>
                        <flux:table.cell class="font-semibold">Total</flux:table.cell>
                        <flux:table.cell align="end" class="tabular-nums font-semibold">{{ number_format($rows->sum('batches'), 0, ',', '.') }}</flux:table.cell>
                        <flux:table.cell align="end" class="tabular-nums font-semibold">{{ number_format($rows->sum('labeled'), 0, ',', '.') }}</flux:table.cell>
                        <flux:table.cell align="end" class="tabular-nums font-semibold" data-total-counted>{{ number_format($rows->sum('counted'), 0, ',', '.') }}</flux:table.cell>
                        <flux:table.cell align="end" class="tabular-nums font-semibold">{{ $this->units((string) $rows->sum(fn ($r) => (float) $r->units)) }}</flux:table.cell>
                        <flux:table.cell align="end" class="tabular-nums font-semibold">{{ number_format($rows->sum('voided'), 0, ',', '.') }}</flux:table.cell>
                    </flux:table.row>
                </flux:table.rows>
            </flux:table>
        </div>

        <div>
            <flux:heading size="lg" level="2" class="mb-3">Cajas contadas por máquina y OF</flux:heading>
            <div class="overflow-x-auto">
                <flux:table class="min-w-[36rem]">
                    <flux:table.columns>
                        <flux:table.column>Máquina</flux:table.column>
                        <flux:table.column>OF</flux:table.column>
                        <flux:table.column>Producto</flux:table.column>
                        <flux:table.column align="end">Cajas</flux:table.column>
                        <flux:table.column align="end">Unidades</flux:table.column>
                    </flux:table.columns>
                    <flux:table.rows>
                        @forelse ($this->detail as $i => $row)
                            <flux:table.row :key="'d-'.$i">
                                <flux:table.cell class="whitespace-nowrap">{{ $row->machine }}</flux:table.cell>
                                <flux:table.cell class="font-mono">{{ $row->order_ref }}</flux:table.cell>
                                <flux:table.cell class="min-w-44"><span class="font-mono text-xs">{{ $row->item_code }}</span> {{ $row->item_description }}</flux:table.cell>
                                <flux:table.cell align="end" class="tabular-nums font-semibold">{{ number_format($row->counted, 0, ',', '.') }}</flux:table.cell>
                                <flux:table.cell align="end" class="tabular-nums">{{ $this->units($row->units) }}</flux:table.cell>
                            </flux:table.row>
                        @empty
                            <flux:table.row>
                                <flux:table.cell colspan="5" class="text-zinc-500">No se contaron cajas en estas fechas.</flux:table.cell>
                            </flux:table.row>
                        @endforelse
                    </flux:table.rows>
                </flux:table>
            </div>
        </div>
    </div>

    <flux:text class="text-sm">Las etiquetas generadas se cuentan por la fecha en que se generó la tanda; las cajas contadas, por la fecha en que se leyeron en la estiba. Las cajas anuladas no suman. Las tandas generadas antes de existir el maestro de máquinas salen como «Sin máquina».</flux:text>
</section>
