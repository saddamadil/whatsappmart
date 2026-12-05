<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Load test on 1,000,000 messages: dashboard and report totals scanned the table. This index holds
 * every column those totals read, so MySQL answers from the index alone. It replaces the narrower
 * (direction, created_at) index from Phase 5.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('messages', function (Blueprint $table) {
            $table->index(['direction', 'transport', 'created_at', 'purpose', 'status', 'delivered_at', 'read_at'], 'messages_report_covering');
            $table->dropIndex(['direction', 'created_at']);
        });
    }

    public function down(): void
    {
        Schema::table('messages', function (Blueprint $table) {
            $table->index(['direction', 'created_at']);
            $table->dropIndex('messages_report_covering');
        });
    }
};
