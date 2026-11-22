<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::table('ExpenseDebt', function (Blueprint $table) {
            $table->dropColumn('isPublic');
        });
    }

    public function down(): void
    {
        Schema::table('ExpenseDebt', function (Blueprint $table) {
            $table->boolean('isPublic')->default(true)->after('details');
        });
    }
};
