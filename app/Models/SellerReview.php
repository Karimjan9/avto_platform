<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class SellerReview extends Model
{
    protected $fillable = ['part_order_id', 'business_id', 'buyer_id', 'rating', 'comment'];

    protected function casts(): array
    {
        return ['rating' => 'integer'];
    }

    public function order(): BelongsTo
    {
        return $this->belongsTo(PartOrder::class, 'part_order_id');
    }

    public function buyer(): BelongsTo
    {
        return $this->belongsTo(User::class, 'buyer_id');
    }

    public function scopeVerified(Builder $query): Builder
    {
        // The purchase is historical proof. Do not depend on current listing
        // visibility, ownership or stock when showing a completed buyer review.
        return $query->whereHas('order', fn (Builder $order) => $order->where('status', 'completed')
            ->whereColumn('part_orders.user_id', 'seller_reviews.buyer_id')
            ->whereColumn('part_orders.business_id', 'seller_reviews.business_id')->whereHas('items'));
    }
}
