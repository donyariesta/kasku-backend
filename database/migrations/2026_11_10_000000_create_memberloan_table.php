<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('MemberLoan', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('tenantId')->constrained('Tenant')->restrictOnDelete();
            $table->foreignUuid('debtorMemberId')->constrained('Member')->restrictOnDelete();
            $table->foreignUuid('approverMemberId')->constrained('Member')->restrictOnDelete();
            $table->foreignUuid('fundsAccountId')->constrained('FundsAccount')->restrictOnDelete();
            $table->decimal('amount', 15, 2);
            $table->date('loanDate');
            $table->boolean('isPublic')->default(false);
            $table->uuid('createdBy')->nullable();
            $table->text('notes')->nullable();
            $table->timestampTz('createdAt')->useCurrent();
            $table->timestampTz('updatedAt')->nullable();

            $table->index(['tenantId', 'debtorMemberId']);
        });

        Schema::table('Payment', function (Blueprint $table) {
            $table->uuid('loanId')->nullable()->index();
            $table->foreign('loanId')->references('id')->on('MemberLoan')->restrictOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('Payment', function (Blueprint $table) {
            $table->dropForeign(['loanId']);
            $table->dropIndex(['loanId']);
            $table->dropColumn('loanId');
        });

        Schema::dropIfExists('MemberLoan');
    }
};
