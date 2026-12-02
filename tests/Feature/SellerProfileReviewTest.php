<?php

namespace Tests\Feature;

use App\Models\Business;
use App\Models\Listing;
use App\Models\PartOrder;
use App\Models\User;
use App\Services\PartOrderService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\Support\MarketplaceFixtures;
use Tests\TestCase;

class SellerProfileReviewTest extends TestCase
{
    use MarketplaceFixtures, RefreshDatabase;

    private function purchase(Business $business, User $buyer, string $status = 'completed'): PartOrder
    {
        $offer = $this->offer($business);
        $service = app(PartOrderService::class);
        $order = $service->create($buyer, [
            'items' => [['listing_id' => $offer->id, 'quantity' => 1]],
            'fulfillment' => 'delivery', 'recipient_name' => 'Private Recipient',
            'contact_phone' => '+998909876543', 'delivery_address' => 'Private home address',
        ]);
        if ($status === 'cancelled') {
            return $service->transition($order, 'cancelled');
        }
        foreach (['confirmed', 'ready', 'completed'] as $next) {
            if ($order->status === $status) {
                break;
            }
            $order = $service->transition($order, $next);
        }

        return $order;
    }

    private function review(Business $business, PartOrder $order, int $rating = 5)
    {
        return $this->postJson('/api/v1/me/sellers/business/'.$business->id.'/reviews', [
            'order_id' => $order->id, 'rating' => $rating, 'comment' => 'The part matched the description.',
        ]);
    }

    public function test_public_shop_profile_exposes_only_published_shop_listings_and_public_branches(): void
    {
        $owner = User::factory()->create(['phone' => '+998901111111']);
        $shop = $this->company($owner);
        $shop->update(['address' => 'Public shop street 5', 'phone' => '+998902222222']);
        $shop->branches()->create(['name' => 'Public branch', 'city' => 'Buxoro', 'address' => 'Public branch street 1', 'phone' => '+998903333333', 'is_active' => true]);
        $shop->branches()->create(['name' => 'Hidden branch', 'city' => 'Buxoro', 'address' => 'Hidden address', 'is_active' => false]);
        $visible = $this->offer($shop);
        $hidden = $this->offer($shop);
        $hidden->forceFill(['status' => 'draft'])->save();
        Listing::factory()->published()->create(['user_id' => $owner->id]);
        $this->offer($this->company($owner));

        $this->getJson('/api/v1/sellers/business/'.$shop->id)->assertOk()
            ->assertJsonPath('data.type', 'shop')->assertJsonPath('data.kind', 'business')
            ->assertJsonPath('data.address', 'Public shop street 5')->assertJsonPath('data.phone', '+998902222222')
            ->assertJsonCount(1, 'data.branches')->assertJsonPath('data.branches.0.name', 'Public branch')
            ->assertJsonPath('data.listing_count', 1)->assertJsonPath('data.review_count', 0)->assertJsonPath('data.rating_average', null)
            ->assertJsonMissingPath('data.email')->assertJsonMissingPath('data.user_id')->assertJsonMissingPath('data.moderation_reason');
        $this->getJson('/api/v1/sellers/business/'.$shop->id.'/listings')->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.id', $visible->id);
        $this->getJson('/api/v1/sellers/business/'.$shop->id.'/listings?exclude_listing_id='.$visible->id)->assertOk()->assertJsonCount(0, 'data');
    }

    public function test_private_profile_is_separate_from_owned_shops_and_never_exposes_private_contacts(): void
    {
        $owner = User::factory()->create(['name' => 'Private seller', 'city' => 'Private account city', 'phone' => '+998901111111']);
        $listing = Listing::factory()->published()->create(['user_id' => $owner->id, 'city' => 'Public listing city']);
        Listing::factory()->create(['user_id' => $owner->id]);
        $this->offer($this->company($owner));

        $this->getJson('/api/v1/sellers/private/'.$owner->id)->assertOk()
            ->assertJsonPath('data.kind', 'private')->assertJsonPath('data.type', 'private')
            ->assertJsonPath('data.city', 'Public listing city')->assertJsonPath('data.address', null)->assertJsonPath('data.phone', null)
            ->assertJsonPath('data.can_receive_reviews', false)->assertJsonPath('data.listing_count', 1)
            ->assertJsonPath('data.rating_average', null)->assertJsonMissingPath('data.email');
        $this->getJson('/api/v1/sellers/private/'.$owner->id.'/listings')->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.id', $listing->id);
        $this->getJson('/api/v1/sellers/private/'.$owner->id.'/reviews')->assertOk()->assertJsonCount(0, 'data')->assertJsonPath('summary.review_count', 0);
        Sanctum::actingAs(User::factory()->create());
        $this->getJson('/api/v1/me/sellers/private/'.$owner->id.'/review-eligibility')->assertOk()->assertJsonPath('data.reason', 'private_seller')->assertJsonPath('data.can_review', false);
        $this->postJson('/api/v1/me/sellers/private/'.$owner->id.'/reviews', ['order_id' => 1, 'rating' => 5, 'comment' => 'A car conversation is not a verified purchase.'])->assertUnprocessable();
    }

    public function test_hidden_shops_and_nonpublic_user_profiles_are_not_exposed(): void
    {
        $shop = $this->company();
        $this->offer($shop);
        $shop->forceFill(['status' => 'pending'])->save();
        foreach (['', '/listings', '/reviews'] as $suffix) {
            $this->getJson('/api/v1/sellers/business/'.$shop->id.$suffix)->assertNotFound();
        }
        $owner = User::factory()->create();
        Listing::factory()->create(['user_id' => $owner->id]);
        $this->getJson('/api/v1/sellers/private/'.$owner->id)->assertNotFound();
        $shop->forceFill(['status' => 'active'])->save();
        $shop->delete();
        $this->getJson('/api/v1/sellers/business/'.$shop->id)->assertNotFound();
    }

    public function test_actual_completed_purchase_can_be_reviewed_after_listing_is_removed(): void
    {
        $shop = $this->company();
        $buyer = User::factory()->create(['name' => 'Ali Karimov', 'email' => 'private-buyer@example.test']);
        $order = $this->purchase($shop, $buyer);
        Listing::findOrFail($order->items->first()->listing_id)->delete();
        Sanctum::actingAs($buyer);
        $this->getJson('/api/v1/me/sellers/business/'.$shop->id.'/review-eligibility')->assertOk()
            ->assertJsonPath('data.can_review', true)->assertJsonPath('data.orders.0.id', $order->id)
            ->assertJsonMissingPath('data.orders.0.delivery_address')->assertJsonMissingPath('data.orders.0.contact_phone');
        $this->review($shop, $order)->assertCreated()->assertJsonPath('data.author_name', 'Ali K.')
            ->assertJsonPath('data.verified_purchase', true)->assertJsonMissingPath('data.order_id')->assertJsonMissingPath('data.buyer_id');
        $this->getJson('/api/v1/sellers/business/'.$shop->id)->assertOk()->assertJsonPath('data.listing_count', 0)->assertJsonPath('data.review_count', 1)->assertJsonPath('data.rating_average', 5);
        $this->getJson('/api/v1/sellers/business/'.$shop->id.'/reviews')->assertOk()->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.author_name', 'Ali K.')->assertJsonMissingPath('data.0.part_order_id')->assertJsonMissingPath('data.0.contact_phone');
    }

    public function test_review_requires_authenticated_order_owner_and_matching_shop(): void
    {
        $shop = $this->company();
        $buyer = User::factory()->create();
        $order = $this->purchase($shop, $buyer);
        $this->review($shop, $order)->assertUnauthorized();
        $this->getJson('/api/v1/me/sellers/business/'.$shop->id.'/review-eligibility')->assertUnauthorized();
        Sanctum::actingAs(User::factory()->create());
        $this->review($shop, $order)->assertForbidden();
        $this->getJson('/api/v1/me/sellers/business/'.$shop->id.'/review-eligibility')->assertOk()->assertJsonCount(0, 'data.orders');
        Sanctum::actingAs($buyer);
        $this->review($this->company(), $order)->assertUnprocessable();
        $this->assertDatabaseCount('seller_reviews', 0);
    }

    public function test_pending_cancelled_and_unfinished_orders_do_not_qualify_for_reviews(): void
    {
        $shop = $this->company();
        $buyer = User::factory()->create();
        Sanctum::actingAs($buyer);
        foreach (['pending', 'confirmed', 'ready', 'cancelled'] as $status) {
            $this->review($shop, $this->purchase($shop, $buyer, $status))->assertUnprocessable();
        }
        $this->getJson('/api/v1/me/sellers/business/'.$shop->id.'/review-eligibility')->assertOk()
            ->assertJsonPath('data.can_review', false)->assertJsonPath('data.reason', 'verified_purchase_required');
        $this->assertDatabaseCount('seller_reviews', 0);
    }

    public function test_shop_owner_or_staff_cannot_review_even_a_previously_completed_purchase(): void
    {
        $shop = $this->company();
        $buyer = User::factory()->create();
        $order = $this->purchase($shop, $buyer);
        $shop->members()->create(['user_id' => $buyer->id, 'permissions' => []]);
        Sanctum::actingAs($buyer);
        $this->review($shop, $order)->assertForbidden();
        $this->getJson('/api/v1/me/sellers/business/'.$shop->id.'/review-eligibility')->assertOk()->assertJsonPath('data.reason', 'own_shop');
        $shop->members()->delete();
        $shop->forceFill(['user_id' => $buyer->id])->save();
        $this->review($shop, $order)->assertForbidden();
        $this->assertDatabaseCount('seller_reviews', 0);
    }

    public function test_one_review_per_completed_order_and_public_ratings_are_real_paginated_aggregates(): void
    {
        $shop = $this->company();
        $buyer = User::factory()->create();
        Sanctum::actingAs($buyer);
        $first = $this->purchase($shop, $buyer);
        $firstReview = $this->review($shop, $first, 3)->assertCreated()->json('data.id');
        $this->review($shop, $first, 5)->assertConflict();
        $this->getJson('/api/v1/me/sellers/business/'.$shop->id.'/review-eligibility')->assertOk()->assertJsonPath('data.reason', 'already_reviewed');
        $second = $this->purchase($shop, $buyer);
        $secondReview = $this->review($shop, $second, 5)->assertCreated()->json('data.id');
        $other = $this->company();
        $this->review($other, $this->purchase($other, $buyer), 1)->assertCreated();

        $this->getJson('/api/v1/sellers/business/'.$shop->id.'/reviews?per_page=1')->assertOk()
            ->assertJsonPath('meta.total', 2)->assertJsonPath('data.0.id', $secondReview)
            ->assertJsonPath('summary.review_count', 2)->assertJsonPath('summary.rating_average', 4);
        $this->getJson('/api/v1/sellers/business/'.$shop->id.'/reviews?per_page=1&page=2')->assertOk()->assertJsonPath('data.0.id', $firstReview);
        $this->getJson('/api/v1/sellers/business/'.$shop->id)->assertOk()->assertJsonPath('data.review_count', 2)->assertJsonPath('data.rating_average', 4);
    }

    public function test_review_validation_rejects_invalid_ratings_and_empty_or_oversized_text(): void
    {
        $shop = $this->company();
        $buyer = User::factory()->create();
        $order = $this->purchase($shop, $buyer);
        Sanctum::actingAs($buyer);
        foreach ([['rating' => 0, 'comment' => 'Valid comment'], ['rating' => 6, 'comment' => 'Valid comment'], ['rating' => 4.5, 'comment' => 'Valid comment'], ['rating' => 5, 'comment' => '   '], ['rating' => 5, 'comment' => str_repeat('x', 2001)]] as $data) {
            $this->postJson('/api/v1/me/sellers/business/'.$shop->id.'/reviews', ['order_id' => $order->id] + $data)->assertUnprocessable();
        }
        $this->getJson('/api/v1/sellers/business/'.$shop->id.'/reviews?per_page=100')->assertUnprocessable();
        $this->assertDatabaseCount('seller_reviews', 0);
    }
}
