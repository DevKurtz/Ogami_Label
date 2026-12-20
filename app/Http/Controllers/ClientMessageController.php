<?php

namespace App\Http\Controllers;

use App\Models\User;
use App\Services\AdminPaymentPush;
use App\Services\ChatBroadcaster;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class ClientMessageController extends Controller
{
    public function clientIndex(Request $request, ChatBroadcaster $broadcaster): JsonResponse
    {
        return response()->json([
            'messages' => $this->messages($request->user()->id),
            'channel' => 'private-chat.'.$request->user()->id,
            'realtime' => $broadcaster->publicConfig(),
        ]);
    }

    public function clientAuth(Request $request, ChatBroadcaster $broadcaster): JsonResponse
    {
        abort_unless($broadcaster->isConfigured(), 503, 'Realtime chat is not configured.');
        $data = $request->validate([
            'socket_id' => ['required', 'string', 'max:120'],
            'channel_name' => ['required', 'string', 'max:160'],
        ]);
        $allowed = 'private-chat.'.$request->user()->id;
        abort_unless(hash_equals($allowed, $data['channel_name']), 403, 'Unauthorized channel.');

        return response()->json($broadcaster->authPrivateChannel($data['socket_id'], $data['channel_name']));
    }

    public function clientStore(Request $request, AdminPaymentPush $push, ChatBroadcaster $broadcaster): JsonResponse
    {
        $data = $request->validate(['body' => ['required', 'string', 'max:2000']]);
        $message = $this->store($request->user()->id, false, trim($data['body']));
        $broadcaster->broadcastMessage($request->user()->id, $message);
        $push->notifyNewMessage();
        return $this->clientIndex($request, $broadcaster);
    }

    public function adminIndex(Request $request, ChatBroadcaster $broadcaster): JsonResponse
    {
        abort_unless($request->user()->is_admin, 403);
        $clients = DB::table('client_messages')->join('users', 'users.id', '=', 'client_messages.client_id')
            ->select('users.id', 'users.name')->selectRaw('MAX(client_messages.id) as latest_id')
            ->groupBy('users.id', 'users.name')->orderByDesc('latest_id')->limit(100)->get();
        return response()->json([
            'clients' => $clients,
            'channel' => 'private-admin-chats',
            'realtime' => $broadcaster->publicConfig(),
        ]);
    }

    public function adminAuth(Request $request, ChatBroadcaster $broadcaster): JsonResponse
    {
        abort_unless($request->user()->is_admin, 403);
        abort_unless($broadcaster->isConfigured(), 503, 'Realtime chat is not configured.');
        $data = $request->validate([
            'socket_id' => ['required', 'string', 'max:120'],
            'channel_name' => ['required', 'string', 'max:160'],
        ]);
        $allowed = $data['channel_name'] === 'private-admin-chats'
            || (bool) preg_match('/^private-chat\.\d+$/', $data['channel_name']);
        abort_unless($allowed, 403, 'Unauthorized channel.');

        return response()->json($broadcaster->authPrivateChannel($data['socket_id'], $data['channel_name']));
    }

    public function adminThread(Request $request, User $client): JsonResponse
    {
        abort_unless($request->user()->is_admin, 403);
        return response()->json(['messages' => $this->messages($client->id)]);
    }

    public function adminStore(Request $request, User $client, ChatBroadcaster $broadcaster): JsonResponse
    {
        abort_unless($request->user()->is_admin, 403);
        $data = $request->validate(['body' => ['required', 'string', 'max:2000']]);
        $message = $this->store($client->id, true, trim($data['body']));
        $broadcaster->broadcastMessage($client->id, $message);
        return $this->adminThread($request, $client);
    }

    private function messages(int $clientId)
    {
        return DB::table('client_messages')->where('client_id', $clientId)
            ->orderByDesc('id')->limit(100)->get(['id', 'from_admin', 'body', 'created_at'])->reverse()->values();
    }

    private function store(int $clientId, bool $fromAdmin, string $body): array
    {
        abort_if($body === '', 422, 'Message cannot be empty.');
        $now = now();
        $id = DB::table('client_messages')->insertGetId([
            'client_id' => $clientId, 'from_admin' => DB::raw($fromAdmin ? 'true' : 'false'), 'body' => $body,
            'created_at' => $now, 'updated_at' => $now,
        ]);

        return [
            'id' => (int) $id,
            'from_admin' => $fromAdmin,
            'body' => $body,
            'created_at' => $now->toIso8601String(),
        ];
    }
}
