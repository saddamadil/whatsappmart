<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('contacts', function (Blueprint $table) {
            $table->id();
            $table->string('phone_e164', 20)->unique()->comment('Normalized E.164, e.g. +14155550123');
            $table->string('name')->nullable();
            $table->string('email')->nullable()->index();
            $table->string('company')->nullable()->index();
            $table->string('industry', 120)->nullable()->index();
            $table->string('product_interest', 190)->nullable()->index();
            $table->string('city', 120)->nullable();
            $table->string('state', 120)->nullable();
            $table->char('country', 2)->nullable()->comment('ISO-3166 alpha-2');
            $table->string('source', 60)->nullable()->index();
            $table->string('status', 20)->default('active')->comment('active|invalid|archived');
            $table->string('consent_status', 20)->default('unknown')->comment('Denormalized from contact_consents: unknown|opted_in|opted_out');
            $table->timestamp('last_interaction_at')->nullable()->index();
            $table->timestamps();

            $table->index(['status', 'consent_status']);
            $table->index(['country', 'state', 'city']);
            $table->index('created_at');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('contacts');
    }
};
