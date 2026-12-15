<?php

use App\Actions\Machines\ManageMachines;
use App\Enums\Permission;
use App\Models\Machine;
use Flux\Flux;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Locked;
use Livewire\Attributes\Title;
use Livewire\Component;

new #[Title('Máquinas')] class extends Component {
    public function boot(): void
    {
        abort_unless(Auth::user()?->can(Permission::MachinesManage->value), 403);
    }

    #[Locked]
    public ?int $editingId = null;

    /** @var array{name: string, sort_order: int|string} */
    public array $form = ['name' => '', 'sort_order' => 0];

    public function create(): void
    {
        $this->reset('editingId');
        $this->form = ['name' => '', 'sort_order' => ((int) Machine::query()->max('sort_order')) + 10];
        $this->resetValidation();
        Flux::modal('machine-form')->show();
    }

    public function edit(int $machineId): void
    {
        $machine = Machine::query()->findOrFail($machineId);
        $this->editingId = $machine->id;
        $this->form = ['name' => $machine->name, 'sort_order' => $machine->sort_order];
        $this->resetValidation();
        Flux::modal('machine-form')->show();
    }

    public function save(ManageMachines $machines): void
    {
        $data = $this->validate([
            'form.name' => ['required', 'string', 'max:60'],
            'form.sort_order' => ['required', 'integer', 'min:0', 'max:9999'],
        ], attributes: ['form.name' => 'nombre', 'form.sort_order' => 'orden'])['form'];
        $data = ['name' => (string) $data['name'], 'sort_order' => (int) $data['sort_order']];

        if ($this->editingId === null) {
            $machines->create(Auth::user(), $data);
            Flux::toast(variant: 'success', text: 'Máquina creada.');
        } else {
            $machines->update(Auth::user(), Machine::query()->findOrFail($this->editingId), $data);
            Flux::toast(variant: 'success', text: 'Máquina actualizada.');
        }

        Flux::modal('machine-form')->close();
        unset($this->machines);
    }

    public function toggleActive(int $machineId, ManageMachines $machines): void
    {
        $machine = Machine::query()->findOrFail($machineId);
        $machines->setActive(Auth::user(), $machine, ! $machine->active);

        Flux::toast(variant: 'success', text: $machine->active ? "«{$machine->name}» reactivada." : "«{$machine->name}» desactivada.");
        unset($this->machines);
    }

    /**
     * @return Collection<int, Machine>
     */
    #[Computed]
    public function machines(): Collection
    {
        return Machine::query()
            ->ordered()
            ->addSelect(['batches' => DB::table('box_label_batches')->selectRaw('count(*)')->whereColumn('box_label_batches.machine_id', 'machines.id')])
            ->get();
    }
}; ?>

<section class="flex w-full flex-col gap-6">
    <div class="flex flex-wrap items-end justify-between gap-4">
        <div>
            <flux:heading size="xl" level="1">Máquinas</flux:heading>
            <flux:subheading>Dónde se produce. Se escoge al generar las etiquetas de caja</flux:subheading>
        </div>
        <flux:button variant="primary" icon="plus" wire:click="create">Nueva máquina</flux:button>
    </div>

    @if ($this->machines->where('active', true)->isEmpty())
        <flux:callout variant="warning" icon="exclamation-triangle">No hay máquinas activas: no se pueden generar etiquetas de caja hasta activar o crear una.</flux:callout>
    @endif

    <flux:table>
        <flux:table.columns>
            <flux:table.column>Orden</flux:table.column>
            <flux:table.column>Máquina</flux:table.column>
            <flux:table.column>Tandas de etiquetas</flux:table.column>
            <flux:table.column>Estado</flux:table.column>
            <flux:table.column><span class="sr-only">Acciones</span></flux:table.column>
        </flux:table.columns>
        <flux:table.rows>
            @forelse ($this->machines as $machine)
                <flux:table.row :key="$machine->id" data-machine="{{ $machine->name }}">
                    <flux:table.cell class="tabular-nums">{{ $machine->sort_order }}</flux:table.cell>
                    <flux:table.cell class="font-medium text-zinc-800 dark:text-white">{{ $machine->name }}</flux:table.cell>
                    <flux:table.cell class="tabular-nums">{{ number_format((int) $machine->getAttribute('batches'), 0, ',', '.') }}</flux:table.cell>
                    <flux:table.cell>
                        @if ($machine->active)
                            <flux:badge size="sm" color="green" icon="check-circle">Activa</flux:badge>
                        @else
                            <flux:badge size="sm" icon="no-symbol">Inactiva</flux:badge>
                        @endif
                    </flux:table.cell>
                    <flux:table.cell align="end">
                        <div class="flex justify-end gap-1">
                            <flux:button size="sm" variant="ghost" icon="pencil-square" wire:click="edit({{ $machine->id }})" aria-label="Editar {{ $machine->name }}" />
                            @if ($machine->active)
                                <flux:button size="sm" variant="ghost" icon="no-symbol" wire:click="toggleActive({{ $machine->id }})"
                                    wire:confirm="¿Desactivar «{{ $machine->name }}»? Ya no se podrá escoger al generar etiquetas. Las tandas que ya la tienen la conservan."
                                    aria-label="Desactivar {{ $machine->name }}" />
                            @else
                                <flux:button size="sm" variant="ghost" icon="arrow-uturn-left" wire:click="toggleActive({{ $machine->id }})" aria-label="Reactivar {{ $machine->name }}" />
                            @endif
                        </div>
                    </flux:table.cell>
                </flux:table.row>
            @empty
                <flux:table.row>
                    <flux:table.cell colspan="5" class="text-zinc-500">Todavía no hay máquinas. Crea la primera con «Nueva máquina».</flux:table.cell>
                </flux:table.row>
            @endforelse
        </flux:table.rows>
    </flux:table>

    <flux:text class="text-sm">Las máquinas no se borran: se desactivan, así las tandas que ya se generaron conservan la suya. El orden define cómo aparecen en la lista de etiquetas de caja.</flux:text>

    <flux:modal name="machine-form" class="w-full max-w-md">
        <form wire:submit="save" class="flex flex-col gap-4">
            <flux:heading size="lg">{{ $editingId ? 'Editar máquina' : 'Nueva máquina' }}</flux:heading>
            <flux:input wire:model="form.name" label="Nombre" maxlength="60" required />
            <flux:input wire:model="form.sort_order" type="number" min="0" max="9999" label="Orden" description="Los números menores aparecen primero." required />
            @if ($editingId)
                <flux:text class="text-sm">Si cambias el nombre, las tandas y el reporte que ya tienen esta máquina mostrarán el nombre nuevo.</flux:text>
            @endif
            <div class="flex justify-end gap-2">
                <flux:modal.close><flux:button variant="ghost">Cancelar</flux:button></flux:modal.close>
                <flux:button type="submit" variant="primary">Guardar</flux:button>
            </div>
        </form>
    </flux:modal>
</section>
