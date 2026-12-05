<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('messages', function (Blueprint $table) {
            // Reports and message history filter by date, direction and status.
            $table->index(['direction', 'created_at']);
            $table->index(['status', 'created_at']);
        });

        Schema::table('campaigns', function (Blueprint $table) {
            $table->json('report_json')->nullable()->after('validation_json')->comment('Final figures recomputed from messages by GenerateCampaignReportJob');
            $table->timestamp('report_generated_at')->nullable()->after('report_json');
        });

        Schema::table('conversation_messages', function (Blueprint $table) {
            $table->foreignId('sent_by')->nullable()->after('status')->constrained('users')->nullOnDelete()->comment('Administrator who sent an outbound reply');
            $table->string('error_message', 1000)->nullable()->after('sent_by');
        });
    }

    public function down(): void
    {
        Schema::table('conversation_messages', function (Blueprint $table) {
            $table->dropConstrainedForeignId('sent_by');
            $table->dropColumn('error_message');
        });
        Schema::table('campaigns', function (Blueprint $table) {
            $table->dropColumn(['report_json', 'report_generated_at']);
        });
        Schema::table('messages', function (Blueprint $table) {
            $table->dropIndex(['direction', 'created_at']);
            $table->dropIndex(['status', 'created_at']);
        });
    }
};
