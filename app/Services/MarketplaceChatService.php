<?php

namespace App\Services;

use App\Models\Listing;
use App\Models\MarketplaceConversation;
use App\Models\MarketplaceMessage;
use App\Models\User;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Throwable;

class MarketplaceChatService
{
    public function start(User $buyer, int $listingId): MarketplaceConversation
    {
        return DB::transaction(function () use ($buyer, $listingId) {
            // A stable buyer lock serializes starts, including the first request.
            User::whereKey($buyer->id)->lockForUpdate()->firstOrFail();
            $listing = Listing::published()->with('images')->whereKey($listingId)->lockForUpdate()->firstOrFail();
            abort_if($listing->user_id === $buyer->id, 422, 'You cannot start a conversation with yourself.');
            $conversation = MarketplaceConversation::firstOrCreate(
                ['listing_id' => $listing->id, 'buyer_id' => $buyer->id],
                ['seller_id' => $listing->user_id, 'listing_snapshot' => $this->snapshot($listing)],
            );
            // Never redirect a private conversation to a new listing owner.
            abort_if($conversation->seller_id !== $listing->user_id, 409, 'The listing seller has changed.');
            if ($conversation->wasRecentlyCreated) {
                $message = $conversation->messages()->create([
                    'sender_id' => $buyer->id,
                    'type' => 'listing',
                    'listing_snapshot' => $conversation->listing_snapshot,
                ]);
                $conversation->update(['last_message_at' => $message->created_at]);
                $this->notify($conversation, $message);
            }

            return $conversation;
        });
    }

    public function send(MarketplaceConversation $conversation, User $sender, array $data, ?UploadedFile $photo = null): MarketplaceMessage
    {
        $conversation->authorizeParticipant($sender->id);
        $hash = hash('sha256', json_encode([
            'type' => $data['type'],
            'text' => $data['text'] ?? null,
            'photo' => $photo ? hash_file('sha256', $photo->getRealPath()) : null,
        ], JSON_THROW_ON_ERROR));
        $storedPath = null;

        try {
            return DB::transaction(function () use ($conversation, $sender, $data, $photo, $hash, &$storedPath) {
                $thread = MarketplaceConversation::whereKey($conversation->id)->lockForUpdate()->firstOrFail();
                $thread->authorizeParticipant($sender->id);
                $previous = $thread->messages()->where('sender_id', $sender->id)->where('client_request_id', $data['client_request_id'])->first();
                if ($previous) {
                    abort_if($previous->request_hash !== $hash, 409, 'This request ID has already been used for another message.');

                    return $previous;
                }
                if ($photo) {
                    $storedPath = $photo->store('marketplace-chat/'.$thread->id, 'local');
                    abort_unless(is_string($storedPath) && $storedPath !== '', 503, 'The photo could not be saved. Please retry.');
                }
                $message = $thread->messages()->create([
                    'sender_id' => $sender->id,
                    'type' => $data['type'],
                    'text' => $data['text'] ?? null,
                    'listing_snapshot' => $data['type'] === 'listing' ? $thread->listing_snapshot : null,
                    'photo_path' => $storedPath,
                    'photo_mime' => $photo?->getMimeType(),
                    'photo_bytes' => $photo?->getSize(),
                    'client_request_id' => $data['client_request_id'],
                    'request_hash' => $hash,
                ]);
                $thread->update(['last_message_at' => $message->created_at]);
                $this->notify($thread, $message);

                return $message;
            });
        } catch (Throwable $exception) {
            if (is_string($storedPath) && $storedPath !== '') {
                Storage::disk('local')->delete($storedPath);
            }
            throw $exception;
        }
    }

    public function markRead(MarketplaceConversation $conversation, User $user, int $messageId): void
    {
        $conversation->authorizeParticipant($user->id);
        DB::transaction(function () use ($conversation, $user, $messageId) {
            $thread = MarketplaceConversation::whereKey($conversation->id)->lockForUpdate()->firstOrFail();
            $column = $thread->readColumn($user->id);
            abort_unless($thread->messages()->whereKey($messageId)->exists(), 422, 'The read cursor must belong to this conversation.');
            if ($messageId > ($thread->$column ?? 0)) {
                $thread->update([$column => $messageId]);
            }
        });
    }

    private function snapshot(Listing $listing): array
    {
        $cover = $listing->images->first();

        return [
            'id' => $listing->id, 'title' => $listing->title, 'section' => $listing->section->value,
            'price' => $listing->price, 'currency' => $listing->currency, 'city' => $listing->city,
            'image_url' => $cover ? Storage::disk('public')->url($cover->thumbnail_path ?: $cover->path) : null,
        ];
    }

    private function notify(MarketplaceConversation $conversation, MarketplaceMessage $message): void
    {
        $recipient = $message->sender_id === $conversation->buyer_id ? $conversation->seller_id : $conversation->buyer_id;
        // Do not include private message text or photo paths in push payloads.
        app(MarketplaceNotifier::class)->user($recipient, 'chat_message', 'New marketplace message', [
            'conversation_id' => $conversation->id, 'message_id' => $message->id, 'listing_id' => $conversation->listing_id,
        ], 'chat-message:'.$message->id);
    }
}
