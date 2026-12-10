<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Tabel Utama Pengajuan / Pagu Anggaran
        Schema::create('budgets', function (Blueprint $table) {$table->id();
            $table->string('code')->unique(); // Contoh: ANG-2026-001$table->enum('type', ['anggaran', 'pembelian_langsung']); // Pembeda jenis
            $table->string('title'); // Keperluan utama / Nama pengajuan$table->foreignId('peminta_id')->constrained('tb_karyawan')->cascadeOnDelete();
            $table->foreignId('work_order_id')->nullable()->constrained('work_orders')->nullOnDelete();$table->unsignedBigInteger('limit_amount')->default(0); // Plafon batas anggaran (khusus tipe 'anggaran')
            $table->text('notes')->nullable(); // Catatan umum$table->enum('status', ['pending', 'approved', 'completed'])->default('approved');
            $table->foreignId('user_id')->nullable()->constrained('users')->nullOnDelete();$table->timestamps();
        });

        // Tabel Rincian Item ("Buat apa aja" & nominal terpakainya)
        Schema::create('budget_items', function (Blueprint $table) {$table->id();
            $table->foreignId('budget_id')->constrained('budgets')->cascadeOnDelete();$table->string('item_name'); // Buat apa (misal: Beli filament PLA, Baut M3)
            $table->unsignedBigInteger('amount')->default(0); // Nominal terpakai$table->string('note')->nullable(); // Catatan per item (toko/keterangan)
            $table->date('spent_at')->nullable();$table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('budget_items');
        Schema::dropIfExists('budgets');
    }
};