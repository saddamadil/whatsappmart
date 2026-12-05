<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class CampaignSegment extends Model
{
    protected $fillable = ['campaign_id', 'segment_id', 'segment_definition_json'];

    protected function casts(): array
    {
        return ['segment_definition_json' => 'array'];
    }
}
