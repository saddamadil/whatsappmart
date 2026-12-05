<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('messages', function (Blueprint $table) {
            $table->id();
            $table->foreignId('campaign_id')->nullable()->constrained('campaigns')->nullOnDelete();
            $table->foreignId('contact_id')->constrained('contacts')->restrictOnDelete();
            $table->foreignId('whatsapp_account_id')->nullable()->constrained('whatsapp_accounts')->nullOnDelete();
            $table->string('whatsapp_message_id', 128)->nullable()->unique();
            $table->string('message_type', 20)->comment('template|text|image|document|video|audio|interactive|...');
            $table->string('direction', 10)->comment('outbound|inbound');
            $table->string('status', 20)->default('pending')->comment('pending|accepted|sent|delivered|read|failed');
            $table->string('pricing_category', 30)->nullable();
            $table->boolean('billable')->nullable();
            $table->timestamp('sent_at')->nullable();
            $table->timestamp('delivered_at')->nullable();
            $table->timestamp('read_at')->nullable();
            $table->timestamp('failed_at')->nullable();
            $table->string('error_code', 20)->nullable();
            $table->text('error_message')->nullable();
            $table->timestamps();

            $table->index(['campaign_id', 'status']);
            $table->index(['contact_id', 'created_at']);
        });

        Schema::table('campaign_recipients', function (Blueprint $table) {
            $table->foreign('message_id')->references('id')->on('messages')->nullOnDelete();
        });

        Schema::create('message_events', function (Blueprint $table) {
            $table->id();
            $table->foreignId('message_id')->constrained('messages')->cascadeOnDelete();
            $table->string('event_type', 20);
            $table->timestamp('event_timestamp');
            $table->json('payload_json')->nullable();
            $table->timestamp('created_at')->useCurrent();

            $table->unique(['message_id', 'event_type', 'event_timestamp'], 'message_events_dedupe');
        });

        Schema::create('whatsapp_webhook_events', function (Blueprint $table) {
            $table->id();
            $table->char('event_hash', 64)->unique()->comment('sha256 of the raw body: Meta retries are stored once');
            $table->string('event_type', 40)->nullable();
            $table->json('payload_json');
            $table->string('processing_status', 20)->default('pending')->comment('pending|processing|processed|failed|ignored');
            $table->unsignedTinyInteger('attempts')->default(0);
            $table->text('error_message')->nullable();
            $table->timestamp('processed_at')->nullable();
            $table->timestamp('created_at')->useCurrent();

            $table->index(['processing_status', 'created_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('whatsapp_webhook_events');
        Schema::dropIfExists('message_events');
        Schema::table('campaign_recipients', function (Blueprint $table) {
            $table->dropForeign(['message_id']);
        });
        Schema::dropIfExists('messages');
    }
};
