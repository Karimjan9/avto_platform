<?php

namespace App\Services;

use App\Models\Business;
use App\Models\Listing;
use App\Models\PartOrder;
use App\Models\SellerReview;
use App\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;

class SellerProfileService
{
    public function resolve(string $kind, int $id): Business|User
    {
        if ($kind === 'business') {
            return Business::active()->findOrFail($id);
        }
        abort_unless($kind === 'private', 404);
        $user = User::findOrFail($id);
        abort_unless($this->listings($user)->exists(), 404);

        return $user;
    }

    public function listings(Business|User $seller): Builder
    {
        $query = Listing::published();

        return $seller instanceof Business ? $query->where('business_id', $seller->id)
            : $query->where('user_id', $seller->id)->whereNull('business_id');
    }

    public function reviews(Business|User $seller): Builder
    {
        $query = SellerReview::verified();

        return $seller instanceof Business ? $query->where('business_id', $seller->id) : $query->whereRaw('1 = 0');
    }

    public function summary(Business|User $seller): array
    {
        $summary = $this->reviews($seller)->toBase()->selectRaw('COUNT(*) as review_count, AVG(rating) as rating_average')->first();

        return ['review_count' => (int) $summary->review_count, 'rating_average' => $summary->rating_average === null ? null : round((float) $summary->rating_average, 1)];
    }

    public function profile(Business|User $seller): array
    {
        $business = $seller instanceof Business;
        $publicListing = $business ? null : $this->listings($seller)->latest('published_at')->latest('id')->first();

        return [
            'id' => $seller->id,
            'kind' => $business ? 'business' : 'private',
            'type' => $business ? 'shop' : 'private',
            'business_type' => $business ? $seller->type->value : null,
            'name' => $seller->name,
            'description' => $business ? ($seller->description ?? '') : '',
            // A private person's city comes only from their public listing.
            'city' => $business ? $seller->city : ($publicListing?->city ?? ''),
            'address' => $business ? $seller->address : null,
            'phone' => $business ? $seller->phone : null,
            'branches' => $business ? $seller->branches->where('is_active', true)->map(fn ($branch) => $branch->only(['id', 'name', 'city', 'address', 'phone']))->values()->all() : [],
            'listing_count' => $this->listings($seller)->count(),
            ...$this->summary($seller),
            'can_receive_reviews' => $business,
        ];
    }

    public function eligibility(Business|User $seller, User $buyer): array
    {
        if (! $seller instanceof Business) {
            return ['can_review' => false, 'reason' => 'private_seller', 'orders' => []];
        }
        if ($this->affiliated($seller, $buyer)) {
            return ['can_review' => false, 'reason' => 'own_shop', 'orders' => []];
        }
        $completed = PartOrder::where('user_id', $buyer->id)->where('business_id', $seller->id)->where('status', 'completed')->whereHas('items');
        $orders = (clone $completed)->whereNotExists(fn ($review) => $review->selectRaw('1')->from('seller_reviews')->whereColumn('seller_reviews.part_order_id', 'part_orders.id'))
            ->with('items')->latest('id')->limit(30)->get();

        return [
            'can_review' => $orders->isNotEmpty(),
            'reason' => $orders->isNotEmpty() ? null : ($completed->exists() ? 'already_reviewed' : 'verified_purchase_required'),
            'orders' => $orders->map(fn ($order) => [
                'id' => $order->id,
                'created_at' => $order->created_at->toIso8601String(),
                'titles' => $order->items->map(fn ($item) => (string) ($item->snapshot['title'] ?? ''))->values()->all(),
            ])->all(),
        ];
    }

    public function createReview(Business|User $seller, User $buyer, array $data): SellerReview
    {
        abort_unless($seller instanceof Business, 422, 'Verified reviews require a completed marketplace purchase.');

        try {
            return DB::transaction(function () use ($seller, $buyer, $data) {
                $business = Business::active()->whereKey($seller->id)->lockForUpdate()->firstOrFail();
                abort_if($this->affiliated($business, $buyer), 403, 'A shop owner or member cannot review their shop.');
                $order = PartOrder::whereKey($data['order_id'])->lockForUpdate()->firstOrFail();
                abort_unless($order->user_id === $buyer->id, 403);
                abort_unless($order->business_id === $business->id, 422, 'This purchase belongs to another shop.');
                abort_unless($order->status === 'completed' && $order->items()->exists(), 422, 'Only completed purchases can be reviewed.');
                abort_if(SellerReview::where('part_order_id', $order->id)->exists(), 409, 'This purchase has already been reviewed.');

                return SellerReview::create([
                    'part_order_id' => $order->id,
                    'business_id' => $business->id,
                    'buyer_id' => $buyer->id,
                    'rating' => $data['rating'],
                    'comment' => $data['comment'],
                ])->load('buyer:id,name');
            });
        } catch (UniqueConstraintViolationException) {
            abort(409, 'This purchase has already been reviewed.');
        }
    }

    private function affiliated(Business $business, User $buyer): bool
    {
        return $business->user_id === $buyer->id || $business->members()->where('user_id', $buyer->id)->exists();
    }
}
