<?php

namespace App\Providers;

use App\Http\Middleware\AuthenticateDevice;
use App\Integrations\Sap\Contracts\SapGateway;
use App\Integrations\Sap\Fake\FakeSapGateway;
use App\Integrations\Sap\ServiceLayer\ServiceLayerClient;
use App\Integrations\Sap\ServiceLayer\ServiceLayerGateway;
use App\Models\BoxConversionFactor;
use App\Models\BoxLabelBatch;
use App\Models\BoxVoid;
use App\Models\BoxVoidReason;
use App\Models\Device;
use App\Models\DiscrepancyCase;
use App\Models\InventoryTransfer;
use App\Models\Item;
use App\Models\Machine;
use App\Models\Pallet;
use App\Models\PalletAudit;
use App\Models\PalletCloseReason;
use App\Models\PalletScanEvent;
use App\Models\PalletStandard;
use App\Models\ProductionOrder;
use App\Models\ProductionReceipt;
use App\Models\User;
use App\Support\Correlation\CorrelationId;
use App\Support\Database\PostgresConnection;
use Carbon\CarbonImmutable;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Database\Connection;
use Illuminate\Database\Eloquent\Relations\Relation;
use Illuminate\Database\Schema\Builder as SchemaBuilder;
use Illuminate\Foundation\DevCommands;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Date;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\ServiceProvider;
use Illuminate\Validation\Rules\Password;
use LogicException;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        $this->app->scoped(CorrelationId::class);

        // Laravel's default is timestamp(0): whole seconds, rounded. Scan events need their order within a second.
        SchemaBuilder::defaultTimePrecision(6);

        Connection::resolverFor('pgsql', fn ($pdo, string $database, string $prefix, array $config) => new PostgresConnection($pdo, $database, $prefix, $config));

        $this->app->singleton(SapGateway::class, function ($app): SapGateway {
            $driver = config()->string('sap.driver');

            if ($driver === 'fake') {
                if ($app->isProduction()) {
                    throw new LogicException('El simulador de SAP no se puede usar en producción.');
                }

                return new FakeSapGateway;
            }

            if ($driver === 'service_layer') {
                $sl = config()->array('sap.service_layer');

                return new ServiceLayerGateway(
                    new ServiceLayerClient(
                        (string) ($sl['base_url'] ?? ''),
                        (string) ($sl['company_db'] ?? ''),
                        (string) ($sl['username'] ?? ''),
                        (string) ($sl['password'] ?? ''),
                        (bool) ($sl['verify_tls'] ?? true),
                        (int) ($sl['timeout_seconds'] ?? 30),
                    ),
                    [
                        'correlation_field' => config()->string('sap.receipt.correlation_field'),
                        'costing_code' => config('sap.receipt.costing_code'),
                        'costing_code2' => config('sap.receipt.costing_code2'),
                        'costing_code3' => config('sap.receipt.costing_code3'),
                    ],
                    config()->string('sap.order_item_prefix'),
                    [
                        'card_code' => config('sap.transfer.card_code'),
                        'distribution_rule' => config('sap.transfer.distribution_rule'),
                        'distribution_rule2' => config('sap.transfer.distribution_rule2'),
                        'distribution_rule3' => config('sap.transfer.distribution_rule3'),
                    ],
                );
            }

            throw new LogicException("Conector SAP desconocido: [{$driver}]. Usa fake o service_layer.");
        });
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        $this->configureDefaults();

        // `composer dev`: the SAP jobs live on their own queue.
        DevCommands::artisan('queue:listen --queue=sap,default --tries=1 --timeout=0', 'queue');

        // Per device: a line reads a box every few seconds; this leaves room for bursts and retries.
        RateLimiter::for('scan-events', function (Request $request): Limit {
            $device = $request->attributes->get(AuthenticateDevice::ATTRIBUTE);

            return Limit::perMinute(config()->integer('traceability.scan_rate_per_minute'))
                ->by($device instanceof Device ? 'device:'.$device->id : 'ip:'.$request->ip());
        });

        // Short, stable aliases for polymorphic columns (trace_events, audit_logs).
        Relation::enforceMorphMap([
            'user' => User::class,
            'device' => Device::class,
            'item' => Item::class,
            'production_order' => ProductionOrder::class,
            'pallet_standard' => PalletStandard::class,
            'box_conversion_factor' => BoxConversionFactor::class,
            'pallet' => Pallet::class,
            'pallet_scan_event' => PalletScanEvent::class,
            'pallet_audit' => PalletAudit::class,
            'discrepancy_case' => DiscrepancyCase::class,
            'production_receipt' => ProductionReceipt::class,
            'inventory_transfer' => InventoryTransfer::class,
            'box_label_batch' => BoxLabelBatch::class,
            'pallet_close_reason' => PalletCloseReason::class,
            'box_void_reason' => BoxVoidReason::class,
            'box_void' => BoxVoid::class,
            'machine' => Machine::class,
        ]);
    }

    /**
     * Configure default behaviors for production-ready applications.
     */
    protected function configureDefaults(): void
    {
        Date::use(CarbonImmutable::class);

        DB::prohibitDestructiveCommands(
            app()->isProduction(),
        );

        Password::defaults(fn (): ?Password => app()->isProduction()
            ? Password::min(12)
                ->mixedCase()
                ->letters()
                ->numbers()
                ->symbols()
                ->uncompromised()
            : null,
        );
    }
}
