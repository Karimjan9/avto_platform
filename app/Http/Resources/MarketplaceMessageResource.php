<?php

namespace App\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class MarketplaceMessageResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'conversation_id' => $this->conversation_id,
            'sender_id' => $this->sender_id,
            'type' => $this->type,
            'text' => $this->text,
            'listing' => $this->listing_snapshot,
            'photo_url' => $this->type === 'photo' ? route('api.v1.me.conversations.messages.photo', ['conversation' => $this->conversation_id, 'message' => $this->id], false) : null,
            'photo_mime' => $this->photo_mime,
            'photo_bytes' => $this->photo_bytes,
            'client_request_id' => $this->client_request_id,
            'created_at' => $this->created_at->toIso8601String(),
        ];
    }
}
