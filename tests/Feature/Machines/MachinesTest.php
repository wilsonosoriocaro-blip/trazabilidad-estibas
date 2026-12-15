<?php

namespace Tests\Feature\Machines;

use App\Actions\Machines\ManageMachines;
use App\Domain\BoxLabels\Actions\ConsultProductionOrder;
use App\Domain\BoxLabels\Actions\GenerateBoxLabels;
use App\Domain\BoxLabels\BoxQr;
use App\Domain\BoxLabels\Exceptions\BoxLabelRuleViolation;
use App\Domain\Machines\MachineProduction;
use App\Domain\Orders\Actions\SyncReleasedOrders;
use App\Domain\Pallets\Actions\RegisterManualBoxScan;
use App\Domain\Pallets\Actions\VoidBox;
use App\Domain\Shared\Origin;
use App\Domain\Shared\TraceContext;
use App\Domain\Shared\TraceEventType;
use App\Enums\Role;
use App\Models\AuditLog;
use App\Models\BoxConversionFactor;
use App\Models\BoxLabel;
use App\Models\BoxLabelBatch;
use App\Models\BoxVoidReason;
use App\Models\Item;
use App\Models\Machine;
use App\Models\ProductionOrder;
use App\Models\TraceEvent;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Livewire\Livewire;
use Tests\Concerns\CreatesUsers;
use Tests\TestCase;

/**
 * The machines where the product is made: a list kept in Administración,
 * asked for when box labels are generated and kept on the batch, so each
 * box read by its QR token tells its machine; and the report of what each
 * machine produced.
 */
class MachinesTest extends TestCase
{
    use CreatesUsers, RefreshDatabase;

    private User $operator;

    private User $supervisor;

    private ProductionOrder $order;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seedRoles();
        $this->operator = $this->userWithRole(Role::ProductionOperator);
        $this->supervisor = $this->userWithRole(Role::ProductionSupervisor);
        config(['traceability.test_pallet_boxes' => 3, 'traceability.decisions.scan_ingestion_enabled' => false]);
        $this->travelTo(CarbonImmutable::parse('2026-10-20 10:00'));

        app(SyncReleasedOrders::class)->handle(null, $this->ctx());
        $this->order = app(ConsultProductionOrder::class)->handle($this->operator, '33128');
        BoxConversionFactor::factory()->create(['item_id' => $this->order->item_id, 'units_per_box' => '24']);
        Item::query()->whereKey($this->order->item_id)->update(['shelf_life_days' => 365]);
    }

    private function ctx(?User $user = null): TraceContext
    {
        return TraceContext::forUser($user ?? $this->operator, Origin::Web, (string) Str::uuid());
    }

    private function machine(string $name): Machine
    {
        return Machine::query()->where('name', $name)->sole();
    }

    private function batch(int $labels, ?string $machine): BoxLabelBatch
    {
        return app(GenerateBoxLabels::class)->handle($this->operator, $this->order->id, $labels, CarbonImmutable::parse('2026-10-20'), null, $this->ctx(),
            machineId: $machine === null ? null : $this->machine($machine)->id);
    }

    private function read(BoxLabelBatch $batch, int $sequence): string
    {
        $this->travel(2)->seconds();
        // The numbering of the lot goes on across batches: $sequence is the place inside this batch.
        $qr = BoxQr::payload((string) BoxLabel::query()->where('box_label_batch_id', $batch->id)->orderBy('sequence')->skip($sequence - 1)->value('qr_token'));
        app(RegisterManualBoxScan::class)->handle($this->operator, $qr, $this->ctx());

        return $qr;
    }

    public function test_the_plant_machines_come_in_their_order(): void
    {
        $this->assertSame(['Raumak', 'Kilo', 'FL 1', 'FL 2', 'Tepack Dulces', 'FL 3'], Machine::query()->ordered()->pluck('name')->all());
        $this->assertTrue(Machine::query()->where('active', false)->doesntExist());
    }

    public function test_the_supervisor_keeps_the_list_and_a_machine_is_deactivated_never_deleted(): void
    {
        Livewire::actingAs($this->supervisor)->test('pages::admin.machines')
            ->assertSee('Tepack Dulces')
            ->call('create')->set('form.name', '  FL   4 ')->set('form.sort_order', 70)->call('save')->assertHasNoErrors()
            ->call('create')->set('form.name', 'fl 4')->call('save')->assertHasErrors(['form.name']);
        $fl4 = $this->machine('FL 4');

        Livewire::actingAs($this->supervisor)->test('pages::admin.machines')
            ->call('edit', $fl4->id)->set('form.name', 'FL 4 Nueva')->call('save')->assertHasNoErrors()
            ->call('toggleActive', $fl4->id)
            ->assertSee('Inactiva');

        $this->assertFalse($fl4->refresh()->active);
        $this->assertSame('FL 4 Nueva', $fl4->name);
        $this->assertSame(['machine.created', 'machine.updated', 'machine.deactivated'], AuditLog::query()->where('action', 'like', 'machine.%')->orderBy('id')->pluck('action')->all());

        // Only who keeps the lists: the operator cannot.
        $this->actingAs($this->operator)->get(route('admin.machines'))->assertForbidden();
        $this->expectException(AuthorizationException::class);
        app(ManageMachines::class)->create($this->operator, ['name' => 'Otra', 'sort_order' => 1]);
    }

    public function test_labels_ask_for_an_active_machine_and_the_batch_keeps_it(): void
    {
        $page = Livewire::actingAs($this->operator)->test('pages::box-labels.index')
            ->set('docNum', '33128')->call('consult')
            ->assertSee('Máquina')->assertSee('FL 2')
            ->set('labels', 2)->call('generate')
            ->assertHasErrors(['machineId' => 'required']);
        $this->assertSame(0, BoxLabelBatch::query()->count());

        $page->set('machineId', $this->machine('FL 2')->id)->call('generate')->assertHasNoErrors()
            ->assertSeeInOrder(['data-batch-machine', 'FL 2'], escape: false);
        $batch = BoxLabelBatch::query()->sole();
        $this->assertSame('FL 2', $batch->machine?->name);
        $context = TraceEvent::query()->where('event', TraceEventType::BoxLabelsGenerated->value)->latest('id')->value('context');
        $this->assertSame('FL 2', $context['machine'] ?? null);

        // The label and its QR do not change: the QR still carries only the box token.
        $this->assertStringNotContainsString('FL 2', $batch->qr_payload);
        $this->assertStringNotContainsString('FL 2', $batch->zpl);

        // An inactive machine is not offered nor taken.
        $kilo = $this->machine('Kilo');
        $kilo->forceFill(['active' => false])->save();
        $page->set('docNum', '33128')->call('consult')->assertSet('machineId', null)
            ->assertDontSee('Kilo')
            ->set('machineId', $kilo->id)->set('labels', 1)->call('generate')->assertHasErrors(['machineId']);
        $this->expectException(BoxLabelRuleViolation::class);
        $this->batch(1, 'Kilo');
    }

    public function test_the_report_shows_what_each_machine_labeled_and_counted(): void
    {
        $old = $this->batch(2, null);
        $fl1 = $this->batch(4, 'FL 1');
        $kilo = $this->batch(3, 'Kilo');
        foreach ([1, 2, 3, 4] as $n) {
            $this->read($fl1, $n);
        }
        $voided = $this->read($kilo, 1);
        $this->read($kilo, 2);
        $this->read($old, 1);
        $reason = BoxVoidReason::query()->create(['name' => 'Caja averiada']);
        app(VoidBox::class)->handle($this->operator, $voided, $reason->id, null, $this->ctx());

        $rows = app(MachineProduction::class)->byMachine(CarbonImmutable::parse('2026-10-20'), CarbonImmutable::parse('2026-10-20'))->keyBy('machine');
        $this->assertSame([1, 4, 4, 0, '96'], [$rows['FL 1']->batches, $rows['FL 1']->labeled, $rows['FL 1']->counted, $rows['FL 1']->voided, rtrim(rtrim($rows['FL 1']->units, '0'), '.')]);
        $this->assertSame([3, 1, 1], [$rows['Kilo']->labeled, $rows['Kilo']->counted, $rows['Kilo']->voided]);
        $this->assertSame([2, 1], [$rows['Sin máquina']->labeled, $rows['Sin máquina']->counted]);
        $this->assertSame(0, $rows['Raumak']->counted, 'Las máquinas activas salen aunque no hayan producido');

        $detail = app(MachineProduction::class)->byMachineAndOrder(CarbonImmutable::parse('2026-10-20'), CarbonImmutable::parse('2026-10-20'));
        $this->assertSame([['Kilo', '33128', 1], ['FL 1', '33128', 4], ['Sin máquina', '33128', 1]], $detail->map(fn ($r) => [$r->machine, $r->order_ref, $r->counted])->all());

        // Another day has nothing.
        $this->assertSame(0, app(MachineProduction::class)->byMachine(CarbonImmutable::parse('2026-10-21'), CarbonImmutable::parse('2026-10-22'))->sum('counted'));

        Livewire::actingAs($this->supervisor)->test('pages::production.machines')
            ->set('from', '2026-10-20')->set('to', '2026-10-20')
            ->assertSee('Producción por máquina')
            ->assertSeeInOrder(['data-total-counted', '6'], escape: false)
            ->assertSee('Sin máquina');

        // Logistics counts blind: it does not see box counts.
        $this->actingAs($this->userWithRole(Role::LogisticsOperator))->get(route('production.machines'))->assertForbidden();
        $this->actingAs($this->supervisor)->get(route('production.machines'))->assertOk();
    }
}
