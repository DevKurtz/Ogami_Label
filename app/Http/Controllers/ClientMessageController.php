<?php

namespace App\Http\Controllers;

use App\Models\User;
use App\Services\AdminPaymentPush;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class ClientMessageController extends Controller
{
    public function clientIndex(Request $request): JsonResponse
    {
        return response()->json(['messages' => $this->messages($request->user()->id)]);
    }

    public function clientStore(Request $request, AdminPaymentPush $push): JsonResponse
    {
        $data = $request->validate(['body' => ['required', 'string', 'max:2000']]);
        $this->store($request->user()->id, false, trim($data['body']));
        $push->notifyNewMessage();
        return $this->clientIndex($request);
    }

    public function adminIndex(Request $request): JsonResponse
    {
        abort_unless($request->user()->is_admin, 403);
        $clients = DB::table('client_messages')->join('users', 'users.id', '=', 'client_messages.client_id')
            ->select('users.id', 'users.name')->selectRaw('MAX(client_messages.id) as latest_id')
            ->groupBy('users.id', 'users.name')->orderByDesc('latest_id')->limit(100)->get();
        return response()->json(['clients' => $clients]);
    }

    public function adminThread(Request $request, User $client): JsonResponse
    {
        abort_unless($request->user()->is_admin, 403);
        return response()->json(['messages' => $this->messages($client->id)]);
    }

    public function adminStore(Request $request, User $client): JsonResponse
    {
        abort_unless($request->user()->is_admin, 403);
        $data = $request->validate(['body' => ['required', 'string', 'max:2000']]);
        $this->store($client->id, true, trim($data['body']));
        return $this->adminThread($request, $client);
    }

    private function messages(int $clientId)
    {
        return DB::table('client_messages')->where('client_id', $clientId)
            ->orderByDesc('id')->limit(100)->get(['id', 'from_admin', 'body', 'created_at'])->reverse()->values();
    }

    private function store(int $clientId, bool $fromAdmin, string $body): void
    {
        abort_if($body === '', 422, 'Message cannot be empty.');
        DB::table('client_messages')->insert([
            'client_id' => $clientId, 'from_admin' => $fromAdmin, 'body' => $body,
            'created_at' => now(), 'updated_at' => now(),
        ]);
    }
}
