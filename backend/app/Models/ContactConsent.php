<?php

namespace App\Models;

use App\Enums\ConsentStatus;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** Append-only consent history. Rows are never updated except to set revoked_at. */
class ContactConsent extends Model
{
    protected $fillable = [
        'contact_id', 'consent_status', 'consent_source', 'consent_text',
        'evidence_reference', 'recorded_by', 'captured_at', 'revoked_at',
    ];

    protected function casts(): array
    {
        return [
            'consent_status' => ConsentStatus::class,
            'captured_at' => 'datetime',
            'revoked_at' => 'datetime',
        ];
    }

    public function contact(): BelongsTo
    {
        return $this->belongsTo(Contact::class);
    }
}
