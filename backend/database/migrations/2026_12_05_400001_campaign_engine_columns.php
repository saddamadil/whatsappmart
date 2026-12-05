<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('campaigns', function (Blueprint $table) {
            $table->string('pause_reason', 500)->nullable()->after('status')->comment('Why the engine paused the campaign by itself (token, template, limit)');
            $table->boolean('is_mock')->default(false)->after('pause_reason')->comment('Launched while WHATSAPP_HTTP_FAKE=true: nothing reached WhatsApp');
            $table->timestamp('validated_at')->nullable()->after('validation_json');
            $table->foreignId('launched_by')->nullable()->after('created_by')->constrained('users')->nullOnDelete();
        });

        Schema::table('campaign_recipients', function (Blueprint $table) {
            $table->json('values_json')->nullable()->after('message_id')->comment('Personalized values sent, for audit');
            $table->timestamp('submitted_at')->nullable()->after('values_json');
            $table->index(['campaign_id', 'batch_id']);
            $table->index(['status', 'updated_at']);
        });
    }

    public function down(): void
    {
        Schema::table('campaign_recipients', function (Blueprint $table) {
            $table->dropIndex(['campaign_id', 'batch_id']);
            $table->dropIndex(['status', 'updated_at']);
            $table->dropColumn(['values_json', 'submitted_at']);
        });
        Schema::table('campaigns', function (Blueprint $table) {
            $table->dropConstrainedForeignId('launched_by');
            $table->dropColumn(['pause_reason', 'is_mock', 'validated_at']);
        });
    }
};
