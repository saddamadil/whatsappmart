<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class WebhookEvent extends Model
{
    public const UPDATED_AT = null;

    protected $table = 'whatsapp_webhook_events';

    protected $guarded = ['id'];

    protected function casts(): array
    {
        return ['payload_json' => 'array', 'processed_at' => 'datetime'];
    }
}
