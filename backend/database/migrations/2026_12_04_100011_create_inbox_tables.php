<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('conversations', function (Blueprint $table) {
            $table->id();
            $table->foreignId('contact_id')->constrained('contacts')->restrictOnDelete();
            $table->foreignId('whatsapp_account_id')->constrained('whatsapp_accounts')->restrictOnDelete();
            $table->string('status', 20)->default('open')->comment('open|closed');
            $table->unsignedInteger('unread_count')->default(0);
            $table->timestamp('last_inbound_at')->nullable()->comment('Start of the 24-hour customer service window');
            $table->timestamp('last_message_at')->nullable();
            $table->timestamps();

            $table->unique(['contact_id', 'whatsapp_account_id']);
            $table->index(['status', 'last_message_at']);
        });

        Schema::create('conversation_messages', function (Blueprint $table) {
            $table->id();
            $table->foreignId('conversation_id')->constrained('conversations')->cascadeOnDelete();
            $table->string('direction', 10)->comment('inbound|outbound');
            $table->string('message_type', 20);
            $table->text('content')->nullable();
            $table->json('media_json')->nullable();
            $table->string('whatsapp_message_id', 128)->nullable()->unique();
            $table->string('status', 20)->nullable();
            $table->timestamp('sent_at')->nullable();
            $table->timestamp('created_at')->useCurrent();

            $table->index(['conversation_id', 'created_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('conversation_messages');
        Schema::dropIfExists('conversations');
    }
};
