<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\ChatMessage;
use App\Models\User;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\View\View;

/** Admins read and answer every user's conversation. */
class ChatController extends Controller
{
    public function index(): View
    {
        $threads = ChatMessage::query()
            ->select('user_id', DB::raw('max(id) as last_id'), DB::raw('sum(case when from_admin = 0 and read_at is null then 1 else 0 end) as unread'))
            ->groupBy('user_id')
            ->orderByDesc('last_id')
            ->paginate(30);

        $last = ChatMessage::whereIn('id', $threads->pluck('last_id'))->get()->keyBy('id');
        $users = User::whereIn('id', $threads->pluck('user_id'))->get()->keyBy('id');

        return view('admin.chat.index', compact('threads', 'last', 'users'));
    }

    public function show(User $user): View
    {
        return view('admin.chat.show', [
            'person' => $user,
            'subscription' => $user->activeSubscription(),
            'messages' => $this->load($user, 0),
        ]);
    }

    public function messages(Request $request, User $user): JsonResponse
    {
        return response()->json(['messages' => $this->load($user, (int) $request->query('after', 0))]);
    }

    public function store(Request $request, User $user): JsonResponse
    {
        $data = $request->validate(['body' => ['required', 'string', 'max:2000']]);
        $body = trim(str_replace("\r\n", "\n", $data['body']));
        abort_if($body === '', 422);

        $message = ChatMessage::create(['user_id' => $user->id, 'from_admin' => true, 'admin_id' => $request->user()->id, 'body' => $body]);

        return response()->json(['message' => $message->load('admin')->toChat(true)], 201);
    }

    private function load(User $user, int $after): array
    {
        $query = ChatMessage::with('admin')->where('user_id', $user->id)->where('id', '>', $after)->orderBy('id');
        $messages = $after > 0 ? $query->limit(100)->get() : $query->get()->slice(-100)->values();

        ChatMessage::where('user_id', $user->id)->where('from_admin', false)->whereNull('read_at')->update(['read_at' => now()]);

        return $messages->map(fn ($m) => $m->toChat(true))->all();
    }
}
