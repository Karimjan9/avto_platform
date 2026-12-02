<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Http\Resources\MarketplaceConversationResource;
use App\Http\Resources\MarketplaceMessageResource;
use App\Models\MarketplaceConversation;
use App\Models\MarketplaceMessage;
use App\Services\MarketplaceChatService;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;

class MarketplaceConversationController extends Controller
{
    public function index(Request $request)
    {
        $data = $request->validate(['page' => ['sometimes', 'integer', 'min:1'], 'per_page' => ['sometimes', 'integer', 'between:1,100']]);

        return MarketplaceConversationResource::collection($this->query($request->user()->id)->orderByDesc('last_message_at')->orderByDesc('id')->paginate($data['per_page'] ?? 30));
    }

    public function store(Request $request, MarketplaceChatService $service)
    {
        $data = $request->validate(['listing_id' => ['required', 'integer', 'min:1']]);
        $conversation = $service->start($request->user(), $data['listing_id']);

        return (new MarketplaceConversationResource($this->query($request->user()->id)->findOrFail($conversation->id)))
            ->response()->setStatusCode($conversation->wasRecentlyCreated ? 201 : 200);
    }

    public function show(Request $request, MarketplaceConversation $conversation)
    {
        $conversation->authorizeParticipant($request->user()->id);

        return new MarketplaceConversationResource($this->query($request->user()->id)->findOrFail($conversation->id));
    }

    public function messages(Request $request, MarketplaceConversation $conversation)
    {
        $conversation->authorizeParticipant($request->user()->id);
        $data = $request->validate([
            'limit' => ['sometimes', 'integer', 'between:1,100'],
            'after_id' => ['sometimes', 'integer', 'min:0', 'prohibits:before_id'],
            'before_id' => ['sometimes', 'integer', 'min:1', 'prohibits:after_id'],
        ]);
        $limit = $data['limit'] ?? 40;
        $query = $conversation->messages();
        if (isset($data['after_id'])) {
            $query->where('id', '>', $data['after_id'])->orderBy('id');
        } else {
            if (isset($data['before_id'])) {
                $query->where('id', '<', $data['before_id']);
            }
            $query->orderByDesc('id');
        }
        $rows = $query->limit($limit + 1)->get();
        $hasMore = $rows->count() > $limit;
        $rows = $rows->take($limit)->sortBy('id')->values();

        return response()->json([
            'data' => MarketplaceMessageResource::collection($rows),
            'meta' => ['has_more' => $hasMore, 'first_id' => $rows->first()?->id, 'last_id' => $rows->last()?->id],
            'conversation' => new MarketplaceConversationResource($this->query($request->user()->id)->findOrFail($conversation->id)),
        ]);
    }

    public function send(Request $request, MarketplaceConversation $conversation, MarketplaceChatService $service)
    {
        $conversation->authorizeParticipant($request->user()->id);
        $data = $request->validate([
            'type' => ['required', 'in:text,photo,listing'],
            'client_request_id' => ['required', 'uuid'],
            'text' => ['required_if:type,text', 'nullable', 'string', 'max:4000'],
            'photo' => ['required_if:type,photo', 'prohibited_unless:type,photo', 'file', 'image', 'mimes:jpg,jpeg,png,webp', 'max:8192'],
            'listing_id' => ['prohibited'],
        ]);
        $message = $service->send($conversation, $request->user(), $data, $request->file('photo'));

        return (new MarketplaceMessageResource($message))->response()->setStatusCode($message->wasRecentlyCreated ? 201 : 200);
    }

    public function read(Request $request, MarketplaceConversation $conversation, MarketplaceChatService $service)
    {
        $conversation->authorizeParticipant($request->user()->id);
        $data = $request->validate(['last_read_message_id' => ['required', 'integer', 'min:1']]);
        $service->markRead($conversation, $request->user(), $data['last_read_message_id']);

        return new MarketplaceConversationResource($this->query($request->user()->id)->findOrFail($conversation->id));
    }

    public function photo(Request $request, MarketplaceConversation $conversation, MarketplaceMessage $message)
    {
        $conversation->authorizeParticipant($request->user()->id);
        abort_unless($message->conversation_id === $conversation->id && $message->type === 'photo' && $message->photo_path, 404);
        abort_unless(Storage::disk('local')->exists($message->photo_path), 404);

        return Storage::disk('local')->response($message->photo_path, 'photo.'.$this->extension($message->photo_mime), [
            'Content-Type' => $message->photo_mime,
            'Cache-Control' => 'private, no-store',
            'X-Content-Type-Options' => 'nosniff',
            'Content-Security-Policy' => "default-src 'none'; sandbox",
        ]);
    }

    private function query(int $userId): Builder
    {
        return MarketplaceConversation::forParticipant($userId)->with(['buyer:id,name', 'seller:id,name', 'latestMessage'])
            ->withCount(['messages as unread_count' => fn (Builder $messages) => $messages->where('sender_id', '!=', $userId)
                ->whereRaw('marketplace_messages.id > COALESCE(CASE WHEN marketplace_conversations.buyer_id = ? THEN marketplace_conversations.buyer_last_read_message_id ELSE marketplace_conversations.seller_last_read_message_id END, 0)', [$userId])]);
    }

    private function extension(string $mime): string
    {
        return match ($mime) {
            'image/png' => 'png',
            'image/webp' => 'webp',
            default => 'jpg',
        };
    }
}
