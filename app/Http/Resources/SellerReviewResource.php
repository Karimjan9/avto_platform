<?php

namespace App\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;
use Illuminate\Support\Str;

class SellerReviewResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        $parts = preg_split('/\s+/u', trim($this->buyer->name), -1, PREG_SPLIT_NO_EMPTY);
        $name = Str::limit($parts[0] ?? '', 60, '');
        if (count($parts) > 1) {
            $name .= ' '.mb_substr(end($parts), 0, 1).'.';
        }

        return [
            'id' => $this->id,
            'rating' => $this->rating,
            'comment' => $this->comment,
            'author_name' => $name,
            'verified_purchase' => true,
            'created_at' => $this->created_at->toIso8601String(),
        ];
    }
}
