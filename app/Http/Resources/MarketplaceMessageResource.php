<?php

namespace App\Http\Resources;

use App\Support\ChatAttachment;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class MarketplaceMessageResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        $attachment = in_array($this->type, ChatAttachment::TYPES, true);

        return [
            'id' => $this->id,
            'conversation_id' => $this->conversation_id,
            'sender_id' => $this->sender_id,
            'type' => $this->type,
            'text' => $this->text,
            'listing' => $this->listing_snapshot,
            'photo_url' => $this->type === 'photo' ? route('api.v1.me.conversations.messages.photo', ['conversation' => $this->conversation_id, 'message' => $this->id], false) : null,
            'photo_mime' => $attachment ? null : $this->photo_mime,
            'photo_bytes' => $attachment ? null : $this->photo_bytes,
            'attachment' => $attachment ? [
                'name' => $this->text,
                'bytes' => $this->photo_bytes,
                'url' => route('api.v1.me.conversations.messages.attachment', ['conversation' => $this->conversation_id, 'message' => $this->id], false),
            ] : null,
            'client_request_id' => $this->client_request_id,
            'created_at' => $this->created_at->toIso8601String(),
        ];
    }
}
