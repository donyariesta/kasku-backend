<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('Partner', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('tenantId')->constrained('Tenant')->restrictOnDelete();
            $table->string('name');
            $table->text('address')->nullable();
            $table->timestampTz('createdAt')->useCurrent();
            $table->timestampTz('updatedAt')->nullable();

            $table->unique(['tenantId', 'name']);
        });

        Schema::create('ExpenseDebt', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('tenantId')->constrained('Tenant')->restrictOnDelete();
            $table->foreignUuid('partnerId')->constrained('Partner')->restrictOnDelete();
            $table->foreignUuid('memberId')->constrained('Member')->restrictOnDelete();
            $table->string('name');
            $table->decimal('amount', 15, 2);
            $table->date('date');
            $table->text('details')->nullable();
            $table->uuid('createdBy')->nullable();
            $table->timestampTz('createdAt')->useCurrent();
            $table->timestampTz('updatedAt')->nullable();

            $table->index(['tenantId', 'date']);
            $table->index(['tenantId', 'partnerId']);
        });

        Schema::table('Expense', function (Blueprint $table) {
            $table->uuid('expenseDebtId')->nullable()->index();
            $table->foreign('expenseDebtId')->references('id')->on('ExpenseDebt')->restrictOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('Expense', function (Blueprint $table) {
            $table->dropForeign(['expenseDebtId']);
            $table->dropIndex(['expenseDebtId']);
            $table->dropColumn('expenseDebtId');
        });

        Schema::dropIfExists('ExpenseDebt');
        Schema::dropIfExists('Partner');
    }
};
