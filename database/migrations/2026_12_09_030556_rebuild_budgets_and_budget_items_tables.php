<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::dropIfExists('budget_items');
        Schema::dropIfExists('budgets');

        Schema::create('budgets', function (Blueprint $table) {
            $table->id();
            $table->string('code')->unique();
            $table->enum('type', ['anggaran', 'pembelian_langsung'])->default('anggaran');
            $table->string('title');
            $table->foreignId('peminta_id')->constrained('tb_karyawan')->cascadeOnDelete();
            $table->foreignId('work_order_id')->nullable()->constrained('work_orders')->nullOnDelete();
            $table->unsignedBigInteger('limit_amount')->default(0);
            $table->text('notes')->nullable();
            $table->enum('status', ['pending', 'approved', 'completed'])->default('approved');
            $table->foreignId('user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
        });

        Schema::create('budget_items', function (Blueprint $table) {
            $table->id();
            $table->foreignId('budget_id')->constrained('budgets')->cascadeOnDelete();
            $table->string('item_name');
            $table->unsignedBigInteger('amount')->default(0);
            $table->string('note')->nullable();
            $table->date('spent_at')->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('budget_items');
        Schema::dropIfExists('budgets');
    }
};