<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * The machines where the product is made. Each batch of box labels says on
     * which machine its boxes were produced, so a box read by its QR token
     * also tells its machine. A machine in use is never deleted, only
     * deactivated, so the batches keep it.
     */
    public function up(): void
    {
        Schema::create('machines', function (Blueprint $table) {
            $table->id();
            $table->string('name', 60);
            $table->boolean('active')->default(true);
            $table->unsignedInteger('sort_order')->default(0);
            $table->timestampsTz();
        });

        DB::statement('CREATE UNIQUE INDEX machines_name_unique ON machines (lower(name))');
        DB::statement("ALTER TABLE machines ADD CONSTRAINT machines_name_not_blank CHECK (btrim(name) <> '')");

        // The list the plant gave. More are added from Administración → Máquinas.
        $now = now();
        foreach (['Raumak', 'Kilo', 'FL 1', 'FL 2', 'Tepack Dulces', 'FL 3'] as $i => $name) {
            DB::table('machines')->insert(['name' => $name, 'active' => true, 'sort_order' => ($i + 1) * 10, 'created_at' => $now, 'updated_at' => $now]);
        }

        // Batches are append-only: the machine is set when the batch is generated and never changes.
        // Batches generated before this change have none.
        Schema::table('box_label_batches', function (Blueprint $table) {
            $table->foreignId('machine_id')->nullable()->constrained('machines')->restrictOnDelete();
            $table->index(['machine_id', 'generated_at']);
        });
    }

    public function down(): void
    {
        Schema::table('box_label_batches', function (Blueprint $table) {
            $table->dropIndex(['machine_id', 'generated_at']);
            $table->dropConstrainedForeignId('machine_id');
        });
        Schema::dropIfExists('machines');
    }
};
