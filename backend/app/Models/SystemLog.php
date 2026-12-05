<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class SystemLog extends Model
{
    public const UPDATED_AT = null;

    protected $fillable = ['level', 'event', 'context_json'];

    protected function casts(): array
    {
        return ['context_json' => 'array'];
    }
}
