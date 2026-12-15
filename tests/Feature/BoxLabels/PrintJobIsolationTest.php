<?php

namespace Tests\Feature\BoxLabels;

use App\Domain\BoxLabels\Actions\ConsultProductionOrder;
use App\Domain\Orders\Actions\SyncReleasedOrders;
use App\Domain\Shared\Origin;
use App\Domain\Shared\TraceContext;
use App\Enums\Role;
use App\Models\BoxConversionFactor;
use App\Models\BoxLabelBatch;
use App\Models\BoxLabelPrintJob;
use App\Models\Item;
use App\Models\Machine;
use App\Models\User;
use App\Services\ZebraPrintService;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;
use Tests\Concerns\CreatesUsers;
use Tests\TestCase;

/**
 * Labels of one order never come out while another order is on the screen:
 * the job being printed blocks looking up another order or printing another
 * batch, stays in sight with the monitor closed, and labels another job left
 * in the Zebra are not printed in front of a new one.
 */
class PrintJobIsolationTest extends TestCase
{
    use CreatesUsers, RefreshDatabase;

    /** @var list<string> Order refs found in each chunk sent to the Zebra. */
    public array $sent = [];

    public int $purges = 0;

    public int $inBuffer = 0;

    private User $operator;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seedRoles();
        $this->operator = $this->userWithRole(Role::ProductionOperator);
        $this->travelTo(CarbonImmutable::parse('2026-10-20 10:00'));
        $ctx = TraceContext::forUser($this->operator, Origin::Web, (string) Str::uuid());
        app(SyncReleasedOrders::class)->handle(null, $ctx);
        foreach (['33128', '33131'] as $doc) {
            $order = app(ConsultProductionOrder::class)->handle($this->operator, $doc);
            BoxConversionFactor::factory()->create(['item_id' => $order->item_id, 'units_per_box' => '24']);
            Item::query()->whereKey($order->item_id)->update(['shelf_life_days' => 365]);
        }

        $test = $this;
        $this->app->instance(ZebraPrintService::class, new class($test) extends ZebraPrintService
        {
            public function __construct(private readonly PrintJobIsolationTest $test) {}

            public function printChunk(string $ip, int $port, string $chunkZpl, int $expectedLabels, bool $skipPreCheck = false): array
            {
                preg_match_all('/3312[0-9]|3313[0-9]/', $chunkZpl, $m);
                $this->test->sent[] = implode(',', array_unique($m[0]));

                return ['success' => true, 'status' => 'CHUNK_COMPLETED', 'message' => 'ok', 'printed_count' => $expectedLabels, 'sent_count' => $expectedLabels, 'remaining_in_chunk' => 0];
            }

            public function getPrinterStatus(string $ip, int $port = 9100, float $timeout = 1.0, bool $fast = false): array
            {
                return ['online' => true, 'status_label' => 'Lista', 'formats_in_buffer' => $this->test->inBuffer, 'labels_remaining' => 0, 'is_printing' => true];
            }

            public function queryOdometer(string $ip, int $port = 9100, float $timeout = 1.5, int $attempts = 2): ?int
            {
                return null;
            }

            public function cancelAllInReceiveBuffer(string $ip, int $port = 9100): bool
            {
                $this->test->purges++;
                $this->test->inBuffer = 0;

                return true;
            }

            public function unpausePrinter(string $ip, int $port = 9100): bool
            {
                return true;
            }

            public function pausePrinter(string $ip, int $port = 9100): bool
            {
                return true;
            }
        });
    }

    private function printing(string $docNum, int $labels = 5): Testable
    {
        $page = Livewire::actingAs($this->operator)->test('pages::box-labels.index')
            ->set('docNum', $docNum)->call('consult')->set('labels', $labels)->set('machineId', Machine::query()->value('id'))->call('generate')
            ->call('printBatchDirect');
        $this->assertSame('printing', BoxLabelPrintJob::query()->latest('id')->value('status'));

        return $page;
    }

    public function test_another_order_cannot_be_looked_up_while_one_is_printing(): void
    {
        $page = $this->printing('33128');

        $page->set('docNum', '33131')->call('consult')
            ->assertHasErrors('docNum')
            ->assertSee('Hay una impresión en curso de la OF 33128')
            ->assertSee('Imprimiendo OF');

        // The screen still shows the order being printed, and only its labels go out.
        $page->call('processActivePrintJob')->call('processActivePrintJob');
        $this->assertSame(['33128'], array_values(array_unique($this->sent)));
        $this->assertSame('33128', $page->instance()->order?->ref);
    }

    public function test_another_batch_cannot_be_printed_while_one_is_printing(): void
    {
        $page = $this->printing('33128');
        $first = BoxLabelBatch::query()->sole();
        $page->set('labels', 2)->set('machineId', Machine::query()->value('id'))->call('generate');
        $second = BoxLabelBatch::query()->whereKeyNot($first->id)->sole();

        $page->call('printBatchDirect', $second->id);

        $this->assertSame(0, BoxLabelPrintJob::query()->where('box_label_batch_id', $second->id)->count());
        $this->assertSame($first->id, BoxLabelPrintJob::query()->find($page->get('activeJobId'))?->box_label_batch_id);
    }

    public function test_once_paused_or_cancelled_another_order_prints_alone(): void
    {
        $page = $this->printing('33128');
        $page->call('pausePrintJob');

        $this->sent = [];
        $page->set('docNum', '33131')->call('consult')->assertHasNoErrors()
            ->set('labels', 3)->set('machineId', Machine::query()->value('id'))->call('generate')->call('printBatchDirect')
            ->call('processActivePrintJob');
        $this->assertSame(['33131'], array_values(array_unique($this->sent)));

        $purges = $this->purges;
        $page->call('cancelPrintJob');
        $this->assertSame($purges + 1, $this->purges, 'Cancelar descarta en la Zebra lo que ya se le envió');
        $page->assertDontSee('Imprimiendo OF');
    }

    public function test_labels_left_in_the_zebra_are_not_printed_in_front_of_a_new_job(): void
    {
        $this->inBuffer = 2;

        $page = Livewire::actingAs($this->operator)->test('pages::box-labels.index')
            ->set('docNum', '33131')->call('consult')->set('labels', 3)->set('machineId', Machine::query()->value('id'))->call('generate')
            ->call('printBatchDirect')
            ->assertSet('zebraPendingLabels', 2)
            ->assertSee('La Zebra tiene 2 etiqueta(s) pendientes de un trabajo anterior');
        $this->assertSame(0, BoxLabelPrintJob::query()->count());
        $this->assertSame([], $this->sent);
        $this->assertSame(0, $this->purges, 'No se descarta nada sin que la persona lo pida');

        $page->call('discardZebraPending')->assertSet('zebraPendingLabels', null)
            ->call('printBatchDirect');
        $this->assertSame(1, $this->purges);
        $this->assertSame(['33131'], array_values(array_unique($this->sent)));
    }

    public function test_the_monitor_and_the_banner_name_the_order_by_its_number(): void
    {
        $page = $this->printing('33131');
        $job = BoxLabelPrintJob::query()->sole();

        $page->assertSee('Imprimiendo OF')
            ->assertSeeHtml('<strong class="font-mono">33131</strong>')
            ->assertDontSee('Orden #'.$job->production_order_id);
    }
}
