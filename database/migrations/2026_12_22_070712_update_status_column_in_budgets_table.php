<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Ubah menjadi VARCHAR(30) agar fleksibel menampung pending, approved, rejected
        DB::statement("ALTER TABLE budgets MODIFY COLUMN status VARCHAR(30) NOT NULL DEFAULT 'approved'");
    }

    public function down(): void
    {
        // Opsional: kembalikan jika di-rollback
        DB::statement("ALTER TABLE budgets MODIFY COLUMN status VARCHAR(30) NOT NULL DEFAULT 'approved'");
    }
};