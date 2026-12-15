<?php

namespace App\Actions\Machines;

use App\Enums\Permission;
use App\Models\Machine;
use App\Models\User;
use App\Services\AuditLogger;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;

/**
 * Maintains the list of machines asked for when box labels are generated.
 * Machines are deactivated, never deleted: the batches that named one keep it.
 */
class ManageMachines
{
    public function __construct(private readonly AuditLogger $audit) {}

    /**
     * @param  array{name: string, sort_order: int}  $data
     */
    public function create(User $actor, array $data): Machine
    {
        Gate::forUser($actor)->authorize(Permission::MachinesManage->value);
        $name = $this->uniqueName($data['name']);

        return DB::transaction(function () use ($actor, $name, $data): Machine {
            $machine = Machine::query()->create(['name' => $name, 'sort_order' => $data['sort_order'], 'active' => true]);
            $this->audit->record('machine.created', $machine, $machine->name, null, ['name' => $machine->name, 'sort_order' => $machine->sort_order], $actor);

            return $machine;
        });
    }

    /**
     * @param  array{name: string, sort_order: int}  $data
     */
    public function update(User $actor, Machine $machine, array $data): void
    {
        Gate::forUser($actor)->authorize(Permission::MachinesManage->value);
        $machine->fill(['name' => $this->uniqueName($data['name'], $machine->id), 'sort_order' => $data['sort_order']]);

        if (! $machine->isDirty()) {
            return;
        }

        DB::transaction(function () use ($actor, $machine): void {
            $old = array_intersect_key($machine->getOriginal(), $machine->getDirty());
            $new = $machine->getDirty();
            $machine->save();
            $this->audit->record('machine.updated', $machine, $machine->name, $old, $new, $actor);
        });
    }

    public function setActive(User $actor, Machine $machine, bool $active): void
    {
        Gate::forUser($actor)->authorize(Permission::MachinesManage->value);

        if ($machine->active === $active) {
            return;
        }

        DB::transaction(function () use ($actor, $machine, $active): void {
            $machine->forceFill(['active' => $active])->save();
            $this->audit->record($active ? 'machine.activated' : 'machine.deactivated', $machine, $machine->name, ['active' => ! $active], ['active' => $active], $actor);
        });
    }

    private function uniqueName(string $name, ?int $ignoreId = null): string
    {
        $name = trim(preg_replace('/\s+/u', ' ', $name) ?? $name);

        $taken = Machine::query()
            ->whereRaw('lower(name) = lower(?)', [$name])
            ->when($ignoreId !== null, fn ($q) => $q->whereKeyNot($ignoreId))
            ->exists();

        if ($taken) {
            throw ValidationException::withMessages(['form.name' => 'Ya existe una máquina con ese nombre.']);
        }

        return $name;
    }
}
