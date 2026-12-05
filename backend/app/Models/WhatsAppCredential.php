<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class WhatsAppCredential extends Model
{
    protected $table = 'whatsapp_credentials';

    protected $fillable = ['whatsapp_account_id', 'encrypted_access_token', 'token_expires_at', 'scopes_json', 'validated_at'];

    /** Never serialize the token, even by accident. */
    protected $hidden = ['encrypted_access_token'];

    protected function casts(): array
    {
        return [
            'encrypted_access_token' => 'encrypted',
            'token_expires_at' => 'datetime',
            'scopes_json' => 'array',
            'validated_at' => 'datetime',
        ];
    }

    public function account(): BelongsTo
    {
        return $this->belongsTo(WhatsAppAccount::class, 'whatsapp_account_id');
    }
}
