<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('custom_fields', function (Blueprint $table) {
            $table->id();
            $table->string('field_key', 64)->unique()->comment('snake_case key used in templates and segments');
            $table->string('field_label', 120);
            $table->string('field_type', 20)->default('text')->comment('text|number|date|boolean|select');
            $table->json('options_json')->nullable()->comment('Allowed values for select fields');
            $table->timestamps();
        });

        Schema::create('contact_custom_values', function (Blueprint $table) {
            $table->id();
            $table->foreignId('contact_id')->constrained('contacts')->cascadeOnDelete();
            $table->foreignId('custom_field_id')->constrained('custom_fields')->cascadeOnDelete();
            $table->text('value')->nullable();
            $table->timestamps();

            $table->unique(['contact_id', 'custom_field_id']);
            $table->index('custom_field_id');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('contact_custom_values');
        Schema::dropIfExists('custom_fields');
    }
};
