<?php

namespace App\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class MarketplaceConversationResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        $userId = $request->user()->id;
        $isBuyer = $this->buyer_id === $userId;
        $readId = $isBuyer ? $this->buyer_last_read_message_id : $this->seller_last_read_message_id;
        $other = $isBuyer ? $this->seller : $this->buyer;

        return [
            'id' => $this->id,
            'listing' => $this->listing_snapshot,
            'buyer' => ['id' => $this->buyer->id, 'name' => $this->buyer->name],
            'seller' => ['id' => $this->seller->id, 'name' => $this->seller->name],
            'other_user' => ['id' => $other->id, 'name' => $other->name, 'avatar_url' => $other->avatar_url],
            'unread_count' => (int) $this->resource->getAttribute('unread_count'),
            'last_message' => new MarketplaceMessageResource($this->whenLoaded('latestMessage')),
            'last_message_at' => $this->last_message_at?->toIso8601String(),
            'last_read_message_id' => $readId,
            'other_last_read_message_id' => $isBuyer ? $this->seller_last_read_message_id : $this->buyer_last_read_message_id,
            'created_at' => $this->created_at->toIso8601String(),
        ];
    }
}
