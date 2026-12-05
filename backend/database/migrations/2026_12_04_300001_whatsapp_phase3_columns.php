<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Columns needed by the WhatsApp integration (phase 3). */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('whatsapp_accounts', function (Blueprint $table) {
            $table->string('number_status', 30)->nullable()->after('health_status')->comment('Meta phone number status, e.g. CONNECTED');
            $table->string('name_status', 30)->nullable()->after('number_status');
            $table->string('platform_type', 30)->nullable()->after('name_status');
            $table->string('throughput_level', 20)->nullable()->after('throughput_mps');
            $table->string('account_review_status', 30)->nullable()->after('throughput_level');
            $table->timestamp('webhooks_subscribed_at')->nullable()->after('account_review_status');
            $table->timestamp('templates_synced_at')->nullable()->after('webhooks_subscribed_at');
            $table->text('last_error')->nullable()->after('templates_synced_at');
        });

        Schema::table('whatsapp_credentials', function (Blueprint $table) {
            $table->json('scopes_json')->nullable()->after('token_expires_at');
            $table->timestamp('validated_at')->nullable()->after('scopes_json');
        });

        Schema::table('whatsapp_templates', function (Blueprint $table) {
            $table->string('parameter_format', 20)->nullable()->after('category')->comment('POSITIONAL|NAMED');
        });

        Schema::table('messages', function (Blueprint $table) {
            $table->foreignId('template_id')->nullable()->after('whatsapp_account_id')->constrained('whatsapp_templates')->nullOnDelete();
            $table->string('transport', 10)->default('live')->after('message_type')->comment('live|mock. Mock sends never reach WhatsApp and are excluded from reports.');
            $table->string('purpose', 20)->default('campaign')->after('transport')->comment('campaign|test|inbox');
        });

        Schema::table('campaign_recipients', function (Blueprint $table) {
            $table->timestamp('replied_at')->nullable()->after('error_message');
        });
    }

    public function down(): void
    {
        Schema::table('campaign_recipients', fn (Blueprint $t) => $t->dropColumn('replied_at'));
        Schema::table('messages', function (Blueprint $table) {
            $table->dropConstrainedForeignId('template_id');
            $table->dropColumn(['transport', 'purpose']);
        });
        Schema::table('whatsapp_templates', fn (Blueprint $t) => $t->dropColumn('parameter_format'));
        Schema::table('whatsapp_credentials', fn (Blueprint $t) => $t->dropColumn(['scopes_json', 'validated_at']));
        Schema::table('whatsapp_accounts', fn (Blueprint $t) => $t->dropColumn([
            'number_status', 'name_status', 'platform_type', 'throughput_level', 'account_review_status',
            'webhooks_subscribed_at', 'templates_synced_at', 'last_error',
        ]));
    }
};
