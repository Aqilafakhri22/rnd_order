<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('work_orders', function (Blueprint $table) {
            $table->foreignId('peminta_id')->nullable()->after('type')->constrained('tb_karyawan')->nullOnDelete();
            $table->foreignId('pic_id')->nullable()->after('peminta_id')->constrained('tb_karyawan')->nullOnDelete();

            $table->string('client_name')->nullable()->change();
            $table->dropColumn(['material', 'deadline']);
        });
    }

    public function down(): void
    {
        Schema::table('work_orders', function (Blueprint $table) {
            $table->dropConstrainedForeignId('peminta_id');
            $table->dropConstrainedForeignId('pic_id');
            $table->string('material')->nullable();
            $table->date('deadline')->nullable();
        });
    }
};