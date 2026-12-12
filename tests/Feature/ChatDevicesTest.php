<?php

namespace Tests\Feature;

use App\Models\Listing;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Laravel\Sanctum\PersonalAccessToken;
use Tests\TestCase;

class ChatDevicesTest extends TestCase
{
    use RefreshDatabase;

    private function device(User $user): string
    {
        $this->app['auth']->forgetGuards();

        return $this->postJson('/api/v1/auth/login', [
            'email' => $user->email, 'password' => 'password', 'device_name' => 'Avto mobile',
        ])->assertOk()->json('token');
    }

    private function mobile(string $token): self
    {
        $this->app['auth']->forgetGuards();

        return $this->withToken($token);
    }

    public function test_three_clients_have_independent_sessions_and_one_durable_history(): void
    {
        $buyer = User::factory()->create();
        $listing = Listing::factory()->published()->create();
        $android = $this->device($buyer);
        $ios = $this->device($buyer);
        $peer = $this->device($listing->user);
        $url = '/api/v1/me/conversations';
        $thread = $this->mobile($android)->postJson($url, ['listing_id' => $listing->id])->assertCreated()->json('data.id');
        $path = "$url/$thread";
        $msg = ['client_request_id' => (string) Str::uuid(), 'type' => 'text', 'text' => 'Bir marta'];
        $id = $this->mobile($ios)->postJson("$path/messages", $msg)->assertCreated()->json('data.id');
        $this->mobile($android)->postJson("$path/messages", $msg)->assertOk()->assertJsonPath('data.id', $id);
        $this->mobile($peer)->patchJson("$path/read", ['last_read_message_id' => $id])->assertOk();
        foreach ([$android, $ios] as $token) {
            $this->mobile($token)->getJson("$path/messages?compact=1&after_id=$id")->assertOk()
                ->assertJsonPath('receipts.other_last_read_message_id', $id)->assertJsonCount(0, 'data');
            $this->mobile($token)->getJson("$url/stream?user=999")->assertOk()
                ->assertHeader('X-Accel-Redirect', '/_avto_chat/'.$buyer->id);
        }
        $this->mobile($android)->postJson('/api/v1/auth/logout')->assertNoContent();
        $this->assertNull(PersonalAccessToken::findToken($android));
        $this->mobile($android)->getJson("$url/stream")->assertUnauthorized();
        $this->mobile($ios)->getJson($path)->assertOk()->assertJsonPath('data.last_message.id', $id);
        $this->flushHeaders();
        $this->app['auth']->forgetGuards();
        $this->actingAs($buyer, 'web')->get('/kabinet/chat')->assertOk()->assertSee('data-inbox', false);
        $this->actingAs($buyer, 'web')->getJson("$path/messages")->assertOk()->assertJsonCount(2, 'data');
        $this->withHeader('X-Chat-Viewer', '99999')->getJson($url)->assertStatus(412);
    }

    public function test_send_order_is_stable_within_a_second_and_reconnect_can_drain_multiple_pages(): void
    {
        $this->freezeTime();
        $buyer = User::factory()->create();
        $token = $this->device($buyer);
        $url = '/api/v1/me/conversations';
        $ids = [];
        foreach (Listing::factory()->published()->count(2)->create() as $listing) {
            $ids[] = $this->mobile($token)->postJson($url, ['listing_id' => $listing->id])->assertCreated()->json('data.id');
        }
        $path = "$url/$ids[0]/messages";
        $expected = [];
        foreach (range(1, 4) as $i) {
            $expected[] = $this->postJson($path, ['client_request_id' => (string) Str::uuid(), 'type' => 'text', 'text' => "test $i"])
                ->assertCreated()->json('data.id');
        }
        $this->getJson($url)->assertJsonPath('data.0.id', $ids[0]);
        $page = $this->getJson($path.'?after_id='.$expected[0].'&limit=2&compact=1')
            ->assertJsonPath('meta.has_more', true)->json();
        $this->assertSame(array_slice($expected, 1, 2), array_column($page['data'], 'id'));
        $this->getJson($path.'?after_id='.$page['meta']['last_id'].'&compact=1')
            ->assertJsonPath('data.0.id', $expected[3])->assertJsonPath('meta.has_more', false);
    }
}
