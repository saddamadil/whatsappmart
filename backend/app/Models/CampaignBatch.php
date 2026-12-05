<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class CampaignBatch extends Model
{
    protected $fillable = ['campaign_id', 'batch_number', 'recipient_count', 'processed_count', 'status'];
}
