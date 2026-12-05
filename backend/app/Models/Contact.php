<?php

namespace App\Models;

use App\Enums\ConsentStatus;
use App\Enums\ContactStatus;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;

class Contact extends Model
{
    use HasFactory;

    protected $fillable = [
        'phone_e164', 'name', 'email', 'company', 'industry', 'product_interest',
        'city', 'state', 'country', 'source', 'status', 'last_interaction_at',
    ];

    protected function casts(): array
    {
        return [
            'status' => ContactStatus::class,
            'consent_status' => ConsentStatus::class,
            'last_interaction_at' => 'datetime',
        ];
    }

    public function groups(): BelongsToMany
    {
        return $this->belongsToMany(ContactGroup::class, 'contact_group_members', 'contact_id', 'group_id')->withPivot('created_at');
    }

    public function tags(): BelongsToMany
    {
        return $this->belongsToMany(Tag::class, 'contact_tag_map');
    }

    public function customValues(): HasMany
    {
        return $this->hasMany(ContactCustomValue::class);
    }

    public function consents(): HasMany
    {
        return $this->hasMany(ContactConsent::class)->latest('captured_at');
    }

    public function latestConsent(): HasOne
    {
        return $this->hasOne(ContactConsent::class)->latestOfMany('captured_at');
    }

    public function messages(): HasMany
    {
        return $this->hasMany(Message::class);
    }
}
