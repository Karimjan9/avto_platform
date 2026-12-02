<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;

class MarketplaceConversation extends Model
{
    protected $guarded = ['id'];

    protected function casts(): array
    {
        return ['listing_snapshot' => 'array', 'last_message_at' => 'datetime', 'buyer_last_read_message_id' => 'integer', 'seller_last_read_message_id' => 'integer'];
    }

    public function buyer(): BelongsTo
    {
        return $this->belongsTo(User::class, 'buyer_id');
    }

    public function seller(): BelongsTo
    {
        return $this->belongsTo(User::class, 'seller_id');
    }

    public function messages(): HasMany
    {
        return $this->hasMany(MarketplaceMessage::class, 'conversation_id');
    }

    public function latestMessage(): HasOne
    {
        return $this->hasOne(MarketplaceMessage::class, 'conversation_id')->latestOfMany();
    }

    public function scopeForParticipant(Builder $query, int $userId): Builder
    {
        return $query->where(fn (Builder $participants) => $participants->where('buyer_id', $userId)->orWhere('seller_id', $userId));
    }

    public function authorizeParticipant(int $userId): void
    {
        abort_unless($this->buyer_id === $userId || $this->seller_id === $userId, 403);
    }

    public function readColumn(int $userId): string
    {
        $this->authorizeParticipant($userId);

        return $this->buyer_id === $userId ? 'buyer_last_read_message_id' : 'seller_last_read_message_id';
    }
}
