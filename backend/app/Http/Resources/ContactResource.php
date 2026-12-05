<?php

namespace App\Http\Resources;

use App\Models\Contact;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/** @mixin Contact */
class ContactResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'phone' => $this->phone_e164,
            'name' => $this->name,
            'email' => $this->email,
            'company' => $this->company,
            'industry' => $this->industry,
            'product_interest' => $this->product_interest,
            'city' => $this->city,
            'state' => $this->state,
            'country' => $this->country,
            'source' => $this->source,
            'status' => $this->status?->value,
            'consent_status' => $this->consent_status?->value,
            'suppressed' => (bool) ($this->is_suppressed ?? false),
            'last_interaction_at' => $this->last_interaction_at?->toIso8601String(),
            'created_at' => $this->created_at?->toIso8601String(),
            'updated_at' => $this->updated_at?->toIso8601String(),
            'groups' => $this->whenLoaded('groups', fn () => $this->groups->map(fn ($g) => ['id' => $g->id, 'name' => $g->name])->values()),
            'tags' => $this->whenLoaded('tags', fn () => $this->tags->map(fn ($t) => ['id' => $t->id, 'name' => $t->name, 'color' => $t->color])->values()),
        ];
    }
}
