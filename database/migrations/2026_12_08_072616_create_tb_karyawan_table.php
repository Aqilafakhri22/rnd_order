<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        Schema::create('tb_karyawan', function (Blueprint $table) {
            $table->id();
            $table->string('name', 255);
            $table->string('inisial', 9);
            $table->unsignedBigInteger('user_id')->nullable();
            $table->enum('role', [
                'cro',
                'desainer',
                'none',
                'ppic-hpp',
                'ppic',
                'pengiriman',
                'rnd',
            ])->nullable()->default('cro');
            $table->string('departemen', 255)->nullable();
            $table->string('status', 255)->nullable();
            $table->timestamps();

            $table->index('user_id', 'tb_karyawan_user_id_foreign');

            if (Schema::hasTable('users')) {
                $table->foreign('user_id')
                    ->references('id')
                    ->on('users')
                    ->nullOnDelete();
            }
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('tb_karyawan');
    }
};