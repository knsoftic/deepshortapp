<?php

namespace App\Http\Controllers\Chat;

use App\Http\Controllers\Controller;
use App\Models\ChatMessage;
use App\Services\Push\AdminAlerts;
use App\Support\Phone;
use App\Support\Settings;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Illuminate\View\View;

/** The user's side of live chat: one conversation with the support team. */
class ChatController extends Controller
{
    public function show(Request $request): View
    {
        abort_unless(Settings::enabled('contact.chat'), 404);

        return view('pages.chat', [
            'messages' => $this->load($request, 0),
        ]);
    }

    public function messages(Request $request): JsonResponse
    {
        abort_unless(Settings::enabled('contact.chat'), 404);

        return response()->json(['messages' => $this->load($request, (int) $request->query('after', 0))]);
    }

    public function store(Request $request): JsonResponse
    {
        abort_unless(Settings::enabled('contact.chat'), 404);
        $data = $request->validate(['body' => ['required', 'string', 'max:1000']]);
        $body = trim(preg_replace("/\n{3,}/", "\n\n", str_replace("\r\n", "\n", $data['body'])));
        abort_if($body === '', 422);

        $user = $request->user();
        $message = ChatMessage::create(['user_id' => $user->id, 'body' => $body]);

        // One phone alert per burst of messages, not one per line
        $recent = ChatMessage::where('user_id', $user->id)->where('from_admin', false)->whereNull('read_at')
            ->where('id', '<', $message->id)->where('created_at', '>=', now()->subMinutes(2))->exists();
        if (! $recent) {
            AdminAlerts::send('chat', 'Message from '.$user->name, Str::limit($body, 140).' · '.Phone::display($user->whatsapp), route('admin.chat.show', $user, false));
        }

        return response()->json(['message' => $message->toChat()], 201);
    }

    private function load(Request $request, int $after): array
    {
        $user = $request->user();
        $query = ChatMessage::where('user_id', $user->id)->where('id', '>', $after)->orderBy('id');
        $messages = $after > 0 ? $query->limit(100)->get() : $query->get()->slice(-60)->values();

        ChatMessage::where('user_id', $user->id)->where('from_admin', true)->whereNull('read_at')->update(['read_at' => now()]);

        return $messages->map->toChat()->all();
    }
}
