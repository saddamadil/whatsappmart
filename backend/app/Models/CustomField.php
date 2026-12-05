<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class CustomField extends Model
{
    protected $fillable = ['field_key', 'field_label', 'field_type', 'options_json'];

    protected function casts(): array
    {
        return ['options_json' => 'array'];
    }
}
