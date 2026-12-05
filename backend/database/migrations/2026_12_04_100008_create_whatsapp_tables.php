<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('whatsapp_accounts', function (Blueprint $table) {
            $table->id();
            $table->string('waba_id', 40);
            $table->string('phone_number_id', 40)->unique();
            $table->string('business_portfolio_id', 40)->nullable();
            $table->string('display_phone', 32)->nullable();
            $table->string('verified_name')->nullable();
            $table->string('business_name')->nullable();
            $table->string('connection_status', 20)->default('pending')->comment('pending|connected|disconnected|error');
            $table->string('health_status', 20)->default('unknown')->comment('unknown|available|limited|blocked');
            $table->string('quality_rating', 20)->nullable()->comment('GREEN|YELLOW|RED|UNKNOWN');
            $table->string('messaging_limit', 20)->nullable()->comment('Live portfolio tier from Meta: 250|2000|10000|100000|UNLIMITED');
            $table->unsignedSmallInteger('throughput_mps')->default(20)->comment('Configured send ceiling, messages per second');
            $table->boolean('is_coexistence')->default(false);
            $table->json('health_json')->nullable()->comment('Last raw health payload');
            $table->timestamp('last_health_check_at')->nullable();
            $table->timestamps();

            $table->index('waba_id');
        });

        Schema::create('whatsapp_credentials', function (Blueprint $table) {
            $table->id();
            $table->foreignId('whatsapp_account_id')->unique()->constrained('whatsapp_accounts')->cascadeOnDelete();
            $table->text('encrypted_access_token')->comment('Encrypted with APP_KEY; never returned by the API');
            $table->timestamp('token_expires_at')->nullable()->comment('Null for non-expiring system user tokens');
            $table->timestamps();
        });

        Schema::create('whatsapp_templates', function (Blueprint $table) {
            $table->id();
            $table->foreignId('whatsapp_account_id')->constrained('whatsapp_accounts')->restrictOnDelete();
            $table->string('meta_template_id', 40);
            $table->string('name', 512);
            $table->string('language', 15);
            $table->string('category', 30)->comment('MARKETING|UTILITY|AUTHENTICATION');
            $table->string('status', 30)->comment('APPROVED|PENDING|REJECTED|PAUSED|DISABLED|...');
            $table->json('components_json');
            $table->string('quality_status', 20)->nullable();
            $table->string('rejected_reason')->nullable();
            $table->timestamp('last_synced_at')->nullable();
            $table->timestamps();

            $table->unique(['whatsapp_account_id', 'meta_template_id']);
            $table->index(['status', 'category']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('whatsapp_templates');
        Schema::dropIfExists('whatsapp_credentials');
        Schema::dropIfExists('whatsapp_accounts');
    }
};
