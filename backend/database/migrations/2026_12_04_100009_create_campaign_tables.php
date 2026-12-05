<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('campaigns', function (Blueprint $table) {
            $table->id();
            $table->string('name', 190);
            $table->text('description')->nullable();
            $table->foreignId('template_id')->nullable()->constrained('whatsapp_templates')->restrictOnDelete();
            $table->foreignId('whatsapp_account_id')->nullable()->constrained('whatsapp_accounts')->restrictOnDelete();
            $table->string('status', 25)->default('DRAFT')
                ->comment('DRAFT|VALIDATING|READY_FOR_REVIEW|APPROVED|QUEUED|SENDING|PAUSED|COMPLETED|PARTIALLY_COMPLETED|FAILED|CANCELLED');
            $table->json('audience_json')->nullable()->comment('Wizard step 1 selection: segment id, group ids, inline rules');
            $table->json('variable_mapping_json')->nullable()->comment('Template parameter -> contact field or static value');
            $table->json('media_json')->nullable()->comment('Header media for media templates');
            $table->json('validation_json')->nullable()->comment('Last validation summary shown at review');
            $table->string('launch_idempotency_key', 64)->nullable()->unique();
            $table->timestamp('scheduled_at')->nullable();
            $table->timestamp('audience_snapshot_at')->nullable();
            $table->timestamp('started_at')->nullable();
            $table->timestamp('paused_at')->nullable();
            $table->timestamp('completed_at')->nullable();
            $table->timestamp('cancelled_at')->nullable();
            $table->unsignedInteger('recipient_count')->default(0);
            $table->unsignedInteger('submitted_count')->default(0);
            $table->unsignedInteger('delivered_count')->default(0);
            $table->unsignedInteger('read_count')->default(0);
            $table->unsignedInteger('failed_count')->default(0);
            $table->unsignedInteger('skipped_count')->default(0);
            $table->unsignedInteger('reply_count')->default(0);
            $table->unsignedInteger('opt_out_count')->default(0);
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->index('status');
            $table->index('created_at');
        });

        Schema::create('campaign_segments', function (Blueprint $table) {
            $table->id();
            $table->foreignId('campaign_id')->constrained('campaigns')->cascadeOnDelete();
            $table->foreignId('segment_id')->nullable()->constrained('segments')->nullOnDelete();
            $table->json('segment_definition_json')->comment('Frozen copy of the rules used at launch');
            $table->timestamps();
        });

        Schema::create('campaign_batches', function (Blueprint $table) {
            $table->id();
            $table->foreignId('campaign_id')->constrained('campaigns')->cascadeOnDelete();
            $table->unsignedInteger('batch_number');
            $table->unsignedInteger('recipient_count')->default(0);
            $table->unsignedInteger('processed_count')->default(0);
            $table->string('status', 20)->default('pending')->comment('pending|dispatched|processing|completed|halted');
            $table->timestamps();

            $table->unique(['campaign_id', 'batch_number']);
        });

        Schema::create('campaign_recipients', function (Blueprint $table) {
            $table->id();
            $table->foreignId('campaign_id')->constrained('campaigns')->cascadeOnDelete();
            $table->foreignId('contact_id')->constrained('contacts')->restrictOnDelete();
            $table->foreignId('batch_id')->nullable()->constrained('campaign_batches')->nullOnDelete();
            $table->string('phone_e164', 20);
            $table->string('status', 20)->default('pending')
                ->comment('pending|skipped|queued|sending|submitted|delivered|read|failed|cancelled');
            $table->string('skip_reason', 40)->nullable()->comment('suppressed|no_consent|invalid|duplicate|us_marketing_pause|missing_variable');
            $table->unsignedTinyInteger('attempts')->default(0);
            $table->string('error_code', 20)->nullable();
            $table->text('error_message')->nullable();
            $table->unsignedBigInteger('message_id')->nullable()->comment('FK added after messages table exists');
            $table->timestamps();

            $table->unique(['campaign_id', 'contact_id']);
            $table->index(['campaign_id', 'status']);
            $table->index('contact_id');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('campaign_recipients');
        Schema::dropIfExists('campaign_batches');
        Schema::dropIfExists('campaign_segments');
        Schema::dropIfExists('campaigns');
    }
};
