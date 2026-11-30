<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('CollectionTarget', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->foreignUuid('tenantId')->constrained('Tenant')->cascadeOnDelete();
            $table->date('effectiveDate');
            $table->decimal('target', 5, 2);
            $table->string('roundingPreference', 5)->default('floor');
            $table->timestampTz('createdAt')->useCurrent();
            $table->timestampTz('updatedAt')->useCurrent()->useCurrentOnUpdate();

            $table->unique(['tenantId', 'effectiveDate']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('CollectionTarget');
    }
};
