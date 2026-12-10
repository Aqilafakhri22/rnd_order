<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('work_orders', function (Blueprint $table) {
            $table->unsignedBigInteger('estimated_budget')->default(0)->after('notes');
            $table->unsignedBigInteger('actual_cost')->default(0)->after('estimated_budget');
        });
    }

    public function down(): void
    {
        Schema::table('work_orders', function (Blueprint $table) {
            $table->dropColumn(['estimated_budget', 'actual_cost']);
        });
    }
};