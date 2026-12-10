<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('work_orders', function (Blueprint $table) {
            $table->id();
            $table->string('ticket_code')->unique(); // Contoh: RND-2026-001 atau ORD-2026-001
            $table->enum('type', ['rnd', 'order'])->default('rnd'); // rnd = Purwarupa/Sampel, order = Produksi
            $table->string('client_name'); // Nama Klien / Instansi
            $table->string('product_name'); // Nama Produk (misal: Plakat Akrilik & Kayu Jati)
            $table->string('material')->nullable(); // Material utama (Akrilik, Kuningan, Resin, Kayu)
            $table->unsignedInteger('quantity')->default(1);
            $table->enum('status', [
                'draft',            // Baru diajukan
                'prototyping',      // Proses desain / pembuatan sampel R&D
                'approval',         // Menunggu persetujuan klien
                'production',       // Sedang diproduksi massal
                'qc',               // Quality Control
                'completed',        // Selesai / Terkirim
                'cancelled',        // Dibatalkan
            ])->default('draft');
            $table->date('deadline')->nullable();
            $table->text('notes')->nullable(); // Catatan spesifikasi / revisi
            $table->foreignId('user_id')->constrained()->cascadeOnDelete(); // PIC yang membuat
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('work_orders');
    }
};