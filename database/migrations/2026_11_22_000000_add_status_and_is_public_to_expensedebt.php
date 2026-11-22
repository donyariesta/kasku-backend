<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::table('Partner', function (Blueprint $table) {
            $table->string('status', 20)->default('active')->after('address');
        });

        Schema::table('ExpenseDebt', function (Blueprint $table) {
            $table->boolean('isPublic')->default(true)->after('details');
        });
    }

    public function down(): void
    {
        Schema::table('ExpenseDebt', function (Blueprint $table) {
            $table->dropColumn('isPublic');
        });

        Schema::table('Partner', function (Blueprint $table) {
            $table->dropColumn('status');
        });
    }
};
