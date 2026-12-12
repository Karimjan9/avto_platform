<?php

namespace Tests\Feature;

use App\Models\Listing;
use App\Models\MarketplaceConversation;
use App\Models\MarketplaceMessage;
use App\Models\User;
use App\Services\MarketplaceNotifier;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class MarketplaceChatTest extends TestCase
{
    use RefreshDatabase;

    private function start(?Listing $listing = null, ?User $buyer = null): array
    {
        $listing ??= Listing::factory()->published()->create();
        $buyer ??= User::factory()->create();
        Sanctum::actingAs($buyer);
        $id = $this->postJson('/api/v1/me/conversations', ['listing_id' => $listing->id])->assertCreated()->json('data.id');

        return [$id, $listing, $buyer];
    }

    private function message(int $conversation, string $text, ?string $requestId = null)
    {
        return $this->postJson('/api/v1/me/conversations/'.$conversation.'/messages', ['type' => 'text', 'text' => $text, 'client_request_id' => $requestId ?? (string) Str::uuid()]);
    }

    public function test_start_resolves_seller_is_idempotent_and_sends_real_product_card(): void
    {
        $listing = Listing::factory()->published()->create(['title' => 'Chevrolet Cobalt']);
        $buyer = User::factory()->create();
        Sanctum::actingAs($buyer);
        $thread = $this->postJson('/api/v1/me/conversations', ['listing_id' => $listing->id, 'seller_id' => $buyer->id])
            ->assertCreated()->assertJsonPath('data.seller.id', $listing->user_id)->assertJsonPath('data.other_user.id', $listing->user_id)
            ->assertJsonPath('data.listing.title', 'Chevrolet Cobalt')->assertJsonPath('data.last_message.type', 'listing')->json('data.id');
        $this->postJson('/api/v1/me/conversations', ['listing_id' => $listing->id])->assertOk()->assertJsonPath('data.id', $thread);
        $this->assertDatabaseCount('marketplace_conversations', 1);
        $this->assertDatabaseCount('marketplace_messages', 1);
        $this->assertDatabaseCount('marketplace_notifications', 1);
        Sanctum::actingAs($listing->user);
        $this->getJson('/api/v1/me/conversations')->assertOk()->assertJsonPath('data.0.unread_count', 1)->assertJsonPath('data.0.other_user.id', $buyer->id);
        $this->message($thread, 'Available today')->assertCreated()->assertJsonPath('data.sender_id', $listing->user_id);
    }

    public function test_start_requires_login_public_listing_and_other_owner(): void
    {
        $listing = Listing::factory()->published()->create();
        $this->getJson('/api/v1/me/conversations')->assertUnauthorized();
        $this->postJson('/api/v1/me/conversations', ['listing_id' => $listing->id])->assertUnauthorized();
        Sanctum::actingAs($listing->user);
        $this->postJson('/api/v1/me/conversations', ['listing_id' => $listing->id])->assertUnprocessable();
        Sanctum::actingAs(User::factory()->create());
        $private = Listing::factory()->create();
        $this->postJson('/api/v1/me/conversations', ['listing_id' => $private->id])->assertNotFound();
        $listing->marketplaceSection()->update(['is_active' => false]);
        $this->postJson('/api/v1/me/conversations', ['listing_id' => $listing->id])->assertNotFound();
    }

    public function test_all_conversation_routes_reject_nonparticipants_even_admins(): void
    {
        [$id] = $this->start();
        $message = MarketplaceMessage::firstOrFail();
        Sanctum::actingAs(User::factory()->create(['is_admin' => true]));
        $this->getJson('/api/v1/me/conversations')->assertOk()->assertJsonCount(0, 'data');
        $this->getJson('/api/v1/me/conversations/'.$id)->assertForbidden();
        $this->getJson('/api/v1/me/conversations/'.$id.'/messages')->assertForbidden();
        $this->message($id, 'Intruder')->assertForbidden();
        $this->patchJson('/api/v1/me/conversations/'.$id.'/read', ['last_read_message_id' => $message->id])->assertForbidden();
        $this->getJson('/api/v1/me/conversations/'.$id.'/messages/'.$message->id.'/photo')->assertForbidden();
    }

    public function test_existing_thread_survives_unpublishing_and_owner_changes_do_not_leak_it(): void
    {
        [$id, $listing, $buyer] = $this->start();
        $seller = $listing->user;
        $listing->forceFill(['status' => 'draft'])->save();
        $this->postJson('/api/v1/me/conversations', ['listing_id' => $listing->id])->assertNotFound();
        $this->getJson('/api/v1/me/conversations/'.$id.'/messages')->assertOk();
        $this->message($id, 'Follow up')->assertCreated();
        $newOwner = User::factory()->create();
        $listing->forceFill(['status' => 'published', 'user_id' => $newOwner->id])->save();
        $this->postJson('/api/v1/me/conversations', ['listing_id' => $listing->id])->assertConflict();
        Sanctum::actingAs($newOwner);
        $this->getJson('/api/v1/me/conversations/'.$id)->assertForbidden();
        Sanctum::actingAs($seller);
        $this->message($id, 'Original seller still responds')->assertCreated();
        $listing->delete();
        Sanctum::actingAs($buyer);
        $this->getJson('/api/v1/me/conversations/'.$id)->assertOk()->assertJsonPath('data.seller.id', $seller->id);
    }

    public function test_messages_are_idempotent_per_sender_and_conflicting_payload_is_rejected(): void
    {
        [$id, $listing] = $this->start();
        $key = (string) Str::uuid();
        $messageId = $this->message($id, 'Is this available?', $key)->assertCreated()->json('data.id');
        $this->message($id, 'Is this available?', $key)->assertOk()->assertJsonPath('data.id', $messageId);
        $this->message($id, 'Changed message', $key)->assertConflict();
        $this->assertDatabaseCount('marketplace_messages', 2);
        $this->assertDatabaseCount('marketplace_notifications', 2);
        Sanctum::actingAs($listing->user);
        $this->message($id, 'Yes', $key)->assertCreated();
        $this->assertDatabaseCount('marketplace_messages', 3);
    }

    public function test_read_cursor_only_advances_to_requested_message_and_keeps_new_arrivals_unread(): void
    {
        [$id, $listing, $buyer] = $this->start();
        Sanctum::actingAs($listing->user);
        $first = $this->message($id, 'One')->assertCreated()->json('data.id');
        $second = $this->message($id, 'Two')->assertCreated()->json('data.id');
        Sanctum::actingAs($buyer);
        $this->getJson('/api/v1/me/conversations/'.$id)->assertOk()->assertJsonPath('data.unread_count', 2);
        $this->patchJson('/api/v1/me/conversations/'.$id.'/read', ['last_read_message_id' => $first])->assertOk()->assertJsonPath('data.unread_count', 1);
        $initial = MarketplaceMessage::where('conversation_id', $id)->oldest('id')->first()->id;
        $this->patchJson('/api/v1/me/conversations/'.$id.'/read', ['last_read_message_id' => $initial])->assertOk()->assertJsonPath('data.last_read_message_id', $first);
        $this->patchJson('/api/v1/me/conversations/'.$id.'/read', ['last_read_message_id' => $second + 100])->assertUnprocessable();
        $this->patchJson('/api/v1/me/conversations/'.$id.'/read', ['last_read_message_id' => $second])->assertOk()->assertJsonPath('data.unread_count', 0);
        Sanctum::actingAs($listing->user);
        $this->getJson('/api/v1/me/conversations/'.$id)->assertOk()->assertJsonPath('data.other_last_read_message_id', $second);
    }

    public function test_message_pagination_is_chronological_nonoverlapping_and_incremental(): void
    {
        [$id] = $this->start();
        $ids = [MarketplaceMessage::firstOrFail()->id];
        foreach (range(1, 5) as $number) {
            $ids[] = $this->message($id, 'Message '.$number)->assertCreated()->json('data.id');
        }
        $latest = $this->getJson('/api/v1/me/conversations/'.$id.'/messages?limit=2')->assertOk()->assertJsonPath('meta.has_more', true)->json('data');
        $this->assertSame(array_slice($ids, -2), array_column($latest, 'id'));
        $previous = $this->getJson('/api/v1/me/conversations/'.$id.'/messages?limit=2&before_id='.$latest[0]['id'])->assertOk()->assertJsonPath('meta.has_more', true)->json('data');
        $this->assertSame(array_slice($ids, 2, 2), array_column($previous, 'id'));
        $incremental = $this->getJson('/api/v1/me/conversations/'.$id.'/messages?limit=2&after_id='.$ids[0])->assertOk()->assertJsonPath('meta.has_more', true)->json('data');
        $this->assertSame(array_slice($ids, 1, 2), array_column($incremental, 'id'));
        $this->getJson('/api/v1/me/conversations/'.$id.'/messages?after_id='.end($ids))->assertOk()->assertJsonCount(0, 'data')->assertJsonPath('meta.has_more', false);
        $this->getJson('/api/v1/me/conversations/'.$id.'/messages?before_id=10&after_id=0')->assertUnprocessable();
    }

    public function test_photo_is_private_authorized_and_upload_retries_do_not_duplicate_files(): void
    {
        Storage::fake('local');
        Storage::fake('public');
        [$id, $listing, $buyer] = $this->start();
        $photo = UploadedFile::fake()->image('part.png', 30, 30);
        $key = (string) Str::uuid();
        $data = ['type' => 'photo', 'photo' => $photo, 'text' => 'This part', 'client_request_id' => $key];
        $response = $this->post('/api/v1/me/conversations/'.$id.'/messages', $data, ['Accept' => 'application/json'])->assertCreated()->assertJsonMissingPath('data.photo_path');
        $message = MarketplaceMessage::findOrFail($response->json('data.id'));
        $url = $response->json('data.photo_url');
        Storage::disk('local')->assertExists($message->photo_path);
        $this->assertCount(0, Storage::disk('public')->allFiles());
        $this->post('/api/v1/me/conversations/'.$id.'/messages', $data, ['Accept' => 'application/json'])->assertOk()->assertJsonPath('data.id', $message->id);
        $this->assertCount(1, Storage::disk('local')->allFiles());
        $this->get($url)->assertOk()->assertHeader('Content-Type', 'image/png')->assertHeader('X-Content-Type-Options', 'nosniff');
        Sanctum::actingAs($listing->user);
        $this->get($url)->assertOk();
        Sanctum::actingAs(User::factory()->create());
        $this->getJson($url)->assertForbidden();
        [$otherId] = $this->start(buyer: $buyer);
        $this->getJson('/api/v1/me/conversations/'.$otherId.'/messages/'.$message->id.'/photo')->assertNotFound();
        $this->patchJson('/api/v1/me/conversations/'.$otherId.'/read', ['last_read_message_id' => $message->id])->assertUnprocessable();
    }

    public function test_conversation_provides_the_other_participants_avatar_when_set(): void
    {
        $buyer = User::factory()->create(['avatar_url' => '/storage/buyer.jpg']);
        [$id, $listing] = $this->start(buyer: $buyer);
        Sanctum::actingAs($listing->user);
        $this->getJson('/api/v1/me/conversations/'.$id)
            ->assertOk()->assertJsonPath('data.other_user.avatar_url', '/storage/buyer.jpg')
            ->assertJsonMissingPath('data.other_user.email');
    }

    public function test_chat_files_are_private_downloads_with_idempotent_retries(): void
    {
        Storage::fake('local');
        [$id, $listing, $buyer] = $this->start();
        $path = "/api/v1/me/conversations/$id/messages";
        foreach ([
            ['file', 'Narxlar.txt', 'price list'],
            ['audio', 'sound.wav', 'RIFF'.pack('V', 40).'WAVEfmt '.pack('VvvVVvv', 16, 1, 1, 8000, 16000, 2, 16).'data'.pack('VV', 4, 0)],
            ['video', 'car.mp4', pack('N', 24).'ftypisom'.pack('N', 512).'isommp42'],
        ] as [$type, $name, $body]) {
            Sanctum::actingAs($buyer);
            $data = [
                'type' => $type, 'client_request_id' => (string) Str::uuid(),
                'attachment' => UploadedFile::fake()->createWithContent($name, $body),
            ];
            $response = $this->post($path, $data, ['Accept' => 'application/json'])->assertCreated()
                ->assertJsonPath('data.attachment.name', $name)
                ->assertJsonPath('data.attachment.bytes', strlen($body))
                ->assertJsonMissingPath('data.photo_path');
            $this->post($path, $data, ['Accept' => 'application/json'])->assertOk()
                ->assertJsonPath('data.id', $response->json('data.id'));
            $url = $response->json('data.attachment.url');
            Sanctum::actingAs($listing->user);
            $download = $this->get($url)->assertOk()->assertDownload($name)
                ->assertHeader('Content-Type', 'application/octet-stream');
            $this->assertSame($body, $download->streamedContent());
            $this->getJson(str_replace('/attachment', '/photo', $url))->assertNotFound();
            Sanctum::actingAs(User::factory()->create());
            $this->getJson($url)->assertForbidden();
        }
        $this->assertCount(3, Storage::disk('local')->allFiles());
    }

    public function test_chat_attachment_rejects_bad_types_and_size(): void
    {
        Storage::fake('local');
        [$id] = $this->start();
        foreach ([
            UploadedFile::fake()->createWithContent('not-a-pdf.pdf', 'plain text'),
            UploadedFile::fake()->createWithContent('script.php', 'plain text'),
            UploadedFile::fake()->create('big.txt', 8193, 'text/plain'),
        ] as $file) {
            $this->post("/api/v1/me/conversations/$id/messages", [
                'type' => 'file', 'client_request_id' => (string) Str::uuid(), 'attachment' => $file,
            ], ['Accept' => 'application/json'])->assertUnprocessable();
        }
        $this->assertEmpty(Storage::disk('local')->allFiles());
    }

    public function test_bad_photo_and_forged_listing_card_are_rejected(): void
    {
        Storage::fake('local');
        [$id] = $this->start();
        $base = ['type' => 'photo', 'client_request_id' => (string) Str::uuid()];
        foreach ([UploadedFile::fake()->create('script.svg', 1, 'image/svg+xml'), UploadedFile::fake()->image('huge.png')->size(8193), UploadedFile::fake()->image('animation.gif')] as $photo) {
            $this->post('/api/v1/me/conversations/'.$id.'/messages', $base + ['photo' => $photo], ['Accept' => 'application/json'])->assertUnprocessable();
        }
        $this->assertCount(0, Storage::disk('local')->allFiles());
        $this->postJson('/api/v1/me/conversations/'.$id.'/messages', ['type' => 'listing', 'listing_id' => 999, 'client_request_id' => (string) Str::uuid()])->assertUnprocessable();
        $this->postJson('/api/v1/me/conversations/'.$id.'/messages', ['type' => 'listing', 'client_request_id' => (string) Str::uuid()])->assertCreated()->assertJsonPath('data.listing.id', MarketplaceConversation::find($id)->listing_id);
        $this->message($id, '   ')->assertUnprocessable();
        $this->message($id, str_repeat('a', 4001))->assertUnprocessable();
    }

    public function test_failed_transaction_removes_new_photo_and_message(): void
    {
        Storage::fake('local');
        [$id] = $this->start();
        $this->mock(MarketplaceNotifier::class)->shouldReceive('user')->once()->andThrow(new \RuntimeException('Notification failed'));
        $this->post('/api/v1/me/conversations/'.$id.'/messages', ['type' => 'photo', 'photo' => UploadedFile::fake()->image('part.jpg'), 'client_request_id' => (string) Str::uuid()], ['Accept' => 'application/json'])->assertStatus(500);
        $this->assertCount(0, Storage::disk('local')->allFiles());
        $this->assertDatabaseCount('marketplace_messages', 1);
    }

    public function test_inbox_is_paginated_and_isolated_to_each_participant(): void
    {
        $buyer = User::factory()->create();
        [$first] = $this->start(buyer: $buyer);
        [$second] = $this->start(buyer: $buyer);
        $this->start();
        Sanctum::actingAs($buyer);
        $this->getJson('/api/v1/me/conversations?per_page=1')->assertOk()->assertJsonPath('meta.total', 2)->assertJsonPath('data.0.id', $second);
        $this->getJson('/api/v1/me/conversations?per_page=1&page=2')->assertOk()->assertJsonPath('data.0.id', $first);
    }
}
