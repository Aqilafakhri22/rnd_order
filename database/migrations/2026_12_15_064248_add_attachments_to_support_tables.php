<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('support_tickets') && ! Schema::hasColumn('support_tickets', 'attachments')) {
            Schema::table('support_tickets', function (Blueprint $table) {
                $table->json('attachments')->nullable()->after('message');
            });
        }

        if (Schema::hasTable('support_ticket_replies') && ! Schema::hasColumn('support_ticket_replies', 'attachments')) {
            Schema::table('support_ticket_replies', function (Blueprint $table) {
                $table->json('attachments')->nullable();
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasTable('support_tickets') && Schema::hasColumn('support_tickets', 'attachments')) {
            Schema::table('support_tickets', fn (Blueprint $table) => $table->dropColumn('attachments'));
        }
        if (Schema::hasTable('support_ticket_replies') && Schema::hasColumn('support_ticket_replies', 'attachments')) {
            Schema::table('support_ticket_replies', fn (Blueprint $table) => $table->dropColumn('attachments'));
        }
    }
};