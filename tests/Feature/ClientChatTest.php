<?php

namespace Tests\Feature;

use App\Models\User;
use App\Services\AdminPaymentPush;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class ClientChatTest extends TestCase
{
    use RefreshDatabase;

    public function test_client_message_notifies_admin_and_admin_can_reply(): void
    {
        $client = User::factory()->create();
        $other = User::factory()->create();
        $admin = User::factory()->create(['is_admin' => true]);
        $this->mock(AdminPaymentPush::class)->shouldReceive('notifyNewMessage')->once();

        $this->actingAs($client)->postJson('/api/client-messages', ['body' => 'Hello'])
            ->assertOk()->assertJsonPath('messages.0.body', 'Hello');
        $this->getJson('/admin-mobile/chats')->assertForbidden();
        $this->postJson('/admin-mobile/chats/'.$other->id, ['body' => 'Reply'])->assertForbidden();
        $this->actingAs($other)->getJson('/api/client-messages')->assertJsonCount(0, 'messages');

        $this->actingAs($admin)->getJson('/admin-mobile/chats')
            ->assertOk()->assertJsonPath('clients.0.id', $client->id);
        $this->postJson('/admin-mobile/chats/'.$client->id, ['body' => 'Received'])
            ->assertOk()->assertJsonPath('messages.1.body', 'Received');
        $this->actingAs($client)->getJson('/api/client-messages')
            ->assertOk()->assertJsonCount(2, 'messages');
    }

    public function test_private_chat_channel_auth_is_isolated(): void
    {
        config([
            'services.pusher.app_id' => '123456',
            'services.pusher.key' => 'test-key',
            'services.pusher.secret' => 'test-secret',
            'services.pusher.cluster' => 'ap1',
        ]);
        $client = User::factory()->create();
        $other = User::factory()->create();
        $admin = User::factory()->create(['is_admin' => true]);

        $this->actingAs($client)->postJson('/api/client-messages/auth', [
            'socket_id' => '123.456',
            'channel_name' => 'private-chat.'.$client->id,
        ])->assertOk()->assertJsonStructure(['auth']);

        $this->postJson('/api/client-messages/auth', [
            'socket_id' => '123.456',
            'channel_name' => 'private-chat.'.$other->id,
        ])->assertForbidden();

        $this->postJson('/admin-mobile/chats/auth', [
            'socket_id' => '123.456',
            'channel_name' => 'private-admin-chats',
        ])->assertForbidden();

        $this->actingAs($admin)->postJson('/admin-mobile/chats/auth', [
            'socket_id' => '123.456',
            'channel_name' => 'private-admin-chats',
        ])->assertOk()->assertJsonStructure(['auth']);
    }
}
