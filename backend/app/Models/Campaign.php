<?php

namespace App\Models;

use App\Enums\CampaignStatus;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class Campaign extends Model
{
    protected $guarded = ['id', 'launch_idempotency_key'];

    protected function casts(): array
    {
        return [
            'status' => CampaignStatus::class,
            'audience_json' => 'array',
            'variable_mapping_json' => 'array',
            'media_json' => 'array',
            'validation_json' => 'array',
            'validated_at' => 'datetime',
            'report_json' => 'array',
            'report_generated_at' => 'datetime',
            'is_mock' => 'boolean',
            'scheduled_at' => 'datetime',
            'audience_snapshot_at' => 'datetime',
            'started_at' => 'datetime',
            'paused_at' => 'datetime',
            'completed_at' => 'datetime',
            'cancelled_at' => 'datetime',
        ];
    }

    public function template(): BelongsTo
    {
        return $this->belongsTo(WhatsAppTemplate::class, 'template_id');
    }

    public function account(): BelongsTo
    {
        return $this->belongsTo(WhatsAppAccount::class, 'whatsapp_account_id');
    }

    public function segments(): HasMany
    {
        return $this->hasMany(CampaignSegment::class);
    }

    public function recipients(): HasMany
    {
        return $this->hasMany(CampaignRecipient::class);
    }

    public function batches(): HasMany
    {
        return $this->hasMany(CampaignBatch::class);
    }

    public function messages(): HasMany
    {
        return $this->hasMany(Message::class);
    }
}
