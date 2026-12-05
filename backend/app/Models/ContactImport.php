<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class ContactImport extends Model
{
    protected $guarded = ['id'];

    protected function casts(): array
    {
        return [
            'mapping_json' => 'array',
            'options_json' => 'array',
            'started_at' => 'datetime',
            'completed_at' => 'datetime',
        ];
    }
}
