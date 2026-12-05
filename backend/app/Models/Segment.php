<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class Segment extends Model
{
    protected $fillable = ['name', 'description', 'definition_json', 'last_count', 'last_counted_at', 'created_by'];

    protected function casts(): array
    {
        return ['definition_json' => 'array', 'last_counted_at' => 'datetime'];
    }
}
