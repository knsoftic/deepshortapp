<?php

namespace App\Http\Controllers\Chat;

use App\Http\Controllers\Controller;
use App\Models\ChatMessage;
use App\Services\ChatFiles;
use App\Services\Push\AdminAlerts;
use App\Support\Phone;
use App\Support\Settings;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Illuminate\View\View;
use Symfony\Component\HttpFoundation\BinaryFileResponse;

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
        $user = $request->user();

        // Pictures and voice notes take disk space: at most 60 a day per person
        if (($request->hasFile('image') || $request->hasFile('voice'))
            && ChatMessage::where('user_id', $user->id)->where('from_admin', false)->where('kind', '!=', 'text')->where('created_at', '>=', now()->subDay())->count() >= 60) {
            return response()->json(['message' => 'You sent many pictures and voice notes today. Try again tomorrow or write a message.'], 429);
        }

        $message = ChatMessage::create(['user_id' => $user->id] + ChatFiles::fromRequest($request, $user->id, 1000));

        // One phone alert per burst of messages, not one per line
        $recent = ChatMessage::where('user_id', $user->id)->where('from_admin', false)->whereNull('read_at')
            ->where('id', '<', $message->id)->where('created_at', '>=', now()->subMinutes(2))->exists();
        if (! $recent) {
            AdminAlerts::send('chat', 'Message from '.$user->name, Str::limit($message->preview(), 140).' · '.Phone::display($user->whatsapp), route('admin.chat.show', $user, false));
        }

        return response()->json(['message' => $message->toChat()], 201);
    }

    /** A picture or voice note from the user's own conversation only. */
    public function file(Request $request, ChatMessage $message): BinaryFileResponse
    {
        abort_unless($message->user_id === $request->user()->id, 404);

        return ChatFiles::response($request, $message);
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
