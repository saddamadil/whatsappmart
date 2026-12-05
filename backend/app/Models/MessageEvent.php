<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class MessageEvent extends Model
{
    public const UPDATED_AT = null;

    protected $fillable = ['message_id', 'event_type', 'event_timestamp', 'payload_json'];

    protected function casts(): array
    {
        return ['event_timestamp' => 'datetime', 'payload_json' => 'array'];
    }
}
