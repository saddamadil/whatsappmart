<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Append-only history: a new row is written for every consent change; rows are never overwritten.
        Schema::create('contact_consents', function (Blueprint $table) {
            $table->id();
            $table->foreignId('contact_id')->constrained('contacts')->cascadeOnDelete();
            $table->string('consent_status', 20)->comment('opted_in|opted_out');
            $table->string('consent_source', 60)->comment('web_form|whatsapp_keyword|manual|import_evidence|...');
            $table->text('consent_text')->nullable()->comment('Exact wording the contact agreed to');
            $table->string('evidence_reference', 255)->nullable()->comment('Form submission id, message id, file name');
            $table->foreignId('recorded_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('captured_at');
            $table->timestamp('revoked_at')->nullable();
            $table->timestamps();

            $table->index(['contact_id', 'captured_at']);
            $table->index('consent_status');
        });

        Schema::create('suppression_list', function (Blueprint $table) {
            $table->id();
            $table->string('phone_e164', 20)->unique();
            $table->string('reason', 120)->comment('opt_out|bounced|complaint|manual|invalid');
            $table->string('source', 60)->nullable();
            $table->timestamp('suppressed_at')->useCurrent();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('suppression_list');
        Schema::dropIfExists('contact_consents');
    }
};
