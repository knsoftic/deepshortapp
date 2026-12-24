<?php

namespace App\Http\Controllers\Admin;

use App\Services\Push\Notices;
use App\Http\Controllers\Controller;
use App\Models\ChatMessage;
use App\Models\User;
use App\Services\ChatFiles;
use App\Support\Settings;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\View\View;
use Symfony\Component\HttpFoundation\BinaryFileResponse;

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

        $keep = (int) Settings::get('contact.chat_keep');
        $total = ChatMessage::count();

        return view('admin.chat.index', compact('threads', 'last', 'users', 'keep', 'total'));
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
        $message = ChatMessage::create(['user_id' => $user->id, 'from_admin' => true, 'admin_id' => $request->user()->id]
            + ChatFiles::fromRequest($request, $user->id, 2000));

        Notices::toUser($user, 'chat', (Settings::get('brand.name') ?: 'Deep Shot').' support', $message->preview(), route('chat', [], false));

        return response()->json(['message' => $message->load('admin')->toChat(true)], 201);
    }

    public function file(Request $request, ChatMessage $message): BinaryFileResponse
    {
        return ChatFiles::response($request, $message);
    }

    /** Admin clears old chats by hand: older than a week, a month, three months, or everything. */
    public function clear(Request $request): RedirectResponse
    {
        $older = $request->validate(['older' => ['required', 'in:7,30,90,all']])['older'];
        $removed = $older === 'all' ? ChatFiles::prune(0, true) : ChatFiles::prune((int) $older);

        return back()->with('status', $removed === 0 ? 'Nothing to clear.' : "Deleted {$removed} ".str('message')->plural($removed).' with their pictures and voice notes.');
    }

    private function load(User $user, int $after): array
    {
        $query = ChatMessage::with('admin')->where('user_id', $user->id)->where('id', '>', $after)->orderBy('id');
        $messages = $after > 0 ? $query->limit(100)->get() : $query->get()->slice(-100)->values();

        ChatMessage::where('user_id', $user->id)->where('from_admin', false)->whereNull('read_at')->update(['read_at' => now()]);

        return $messages->map(fn ($m) => $m->toChat(true))->all();
    }
}
