<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;

class WhatsAppAccount extends Model
{
    protected $table = 'whatsapp_accounts';

    protected $guarded = ['id'];

    protected function casts(): array
    {
        return [
            'is_coexistence' => 'boolean',
            'health_json' => 'array',
            'last_health_check_at' => 'datetime',
            'webhooks_subscribed_at' => 'datetime',
            'templates_synced_at' => 'datetime',
            'throughput_mps' => 'integer',
        ];
    }

    public function credential(): HasOne
    {
        return $this->hasOne(WhatsAppCredential::class, 'whatsapp_account_id');
    }

    public function templates(): HasMany
    {
        return $this->hasMany(WhatsAppTemplate::class, 'whatsapp_account_id');
    }

    /** Unique recipients allowed per rolling 24 hours; null = unlimited, 0 = unknown (sending blocked until synced). */
    public function dailyRecipientLimit(): ?int
    {
        return match ($this->messaging_limit) {
            'UNLIMITED' => null,
            null, '' => 0,
            default => (int) preg_replace('/\D/', '', (string) $this->messaging_limit),
        };
    }
}
