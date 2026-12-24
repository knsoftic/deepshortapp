<?php

namespace App\Services;

use App\Models\ChatMessage;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpFoundation\BinaryFileResponse;

/**
 * Pictures and voice notes sent in live chat.
 *
 * Safety rules (nothing a person uploads is ever run or shown as-is):
 *  - Files go to private storage (storage/app/private/chat), outside the web root, under a
 *    random name and an extension we choose. They are only sent through the chat routes.
 *  - Pictures: the real type is read from the bytes (JPG, PNG, WEBP or GIF only), the size is
 *    checked before decoding, and the picture is redrawn as a brand-new JPEG. Anything hidden
 *    inside the original (scripts, PHP, metadata, location) is thrown away.
 *  - Voice: only WebM, Ogg or MP4 audio, recognised by their first bytes; anything holding
 *    PHP or HTML tags is refused. Max 3 MB / 2 minutes.
 */
class ChatFiles
{
    public const IMAGE_MAX_KB = 10240;
    public const VOICE_MAX_KB = 3072;
    public const VOICE_MAX_SECONDS = 120;
    private const IMAGE_MAX_SIDE = 1600;
    private const IMAGE_MAX_PIXELS = 50_000_000;

    /** @return array{file_path: string, file_mime: string, file_size: int, width: int, height: int} */
    public static function storeImage(int $userId, UploadedFile $file): array
    {
        $data = (string) file_get_contents($file->getRealPath());
        $info = @getimagesizefromstring($data);

        if (! $info || ! in_array($info[2], [IMAGETYPE_JPEG, IMAGETYPE_PNG, IMAGETYPE_WEBP, IMAGETYPE_GIF], true)) {
            throw ValidationException::withMessages(['image' => 'Send a picture (JPG, PNG or WEBP).']);
        }
        if ($info[0] < 1 || $info[1] < 1 || $info[0] * $info[1] > self::IMAGE_MAX_PIXELS) {
            throw ValidationException::withMessages(['image' => 'This picture is too large. Send a smaller one.']);
        }

        $image = @imagecreatefromstring($data);
        if (! $image) {
            throw ValidationException::withMessages(['image' => 'This picture could not be read. Try another one.']);
        }
        $image = PhotoUploads::orient($image, $data, $info[2]);

        $w = imagesx($image);
        $h = imagesy($image);
        $scale = min(1, self::IMAGE_MAX_SIDE / max($w, $h));
        $out = imagecreatetruecolor(max(1, (int) round($w * $scale)), max(1, (int) round($h * $scale)));
        imagefill($out, 0, 0, imagecolorallocate($out, 255, 255, 255));
        imagecopyresampled($out, $image, 0, 0, 0, 0, imagesx($out), imagesy($out), $w, $h);

        ob_start();
        imagejpeg($out, null, 84);
        $bytes = (string) ob_get_clean();

        $path = self::path($userId, 'jpg');
        Storage::disk('local')->put($path, $bytes);

        return ['file_path' => $path, 'file_mime' => 'image/jpeg', 'file_size' => strlen($bytes), 'width' => imagesx($out), 'height' => imagesy($out)];
    }

    /** @return array{file_path: string, file_mime: string, file_size: int, duration: int} */
    public static function storeVoice(int $userId, UploadedFile $file, mixed $seconds): array
    {
        $data = (string) file_get_contents($file->getRealPath());
        [$ext, $mime] = self::audioType($data) ?? [null, null];

        if ($ext === null || strlen($data) < 200) {
            throw ValidationException::withMessages(['voice' => 'This voice note could not be read. Record it again.']);
        }
        if (strlen($data) > self::VOICE_MAX_KB * 1024) {
            throw ValidationException::withMessages(['voice' => 'Voice notes can be up to 2 minutes.']);
        }
        if (preg_match('/<\?php|<script|<html/i', $data)) {
            throw ValidationException::withMessages(['voice' => 'This file is not allowed.']);
        }

        $path = self::path($userId, $ext);
        Storage::disk('local')->put($path, $data);

        return ['file_path' => $path, 'file_mime' => $mime, 'file_size' => strlen($data), 'duration' => max(1, min(self::VOICE_MAX_SECONDS, (int) $seconds))];
    }

    /**
     * Reads one chat message from a request: text, or one picture (with an optional caption),
     * or one voice note. Documents and other files are never accepted.
     * Returns the columns for ChatMessage::create().
     */
    public static function fromRequest(Request $request, int $conversationUserId, int $maxBody): array
    {
        $request->validate([
            'body' => ['nullable', 'string', 'max:'.$maxBody],
            'image' => ['nullable', 'file', 'max:'.self::IMAGE_MAX_KB],
            'voice' => ['nullable', 'file', 'max:'.self::VOICE_MAX_KB],
            'duration' => ['nullable', 'integer', 'min:0', 'max:600'],
        ], [
            'image.max' => 'Pictures can be up to 10 MB.',
            'voice.max' => 'Voice notes can be up to 2 minutes.',
        ]);

        $body = trim(preg_replace("/\n{3,}/", "\n\n", str_replace("\r\n", "\n", (string) $request->input('body'))));
        $image = $request->file('image');
        $voice = $request->file('voice');

        if ($image && $voice) {
            throw ValidationException::withMessages(['image' => 'Send one picture or one voice note at a time.']);
        }
        if ($image) {
            return ['kind' => 'image', 'body' => $body] + self::storeImage($conversationUserId, $image);
        }
        if ($voice) {
            return ['kind' => 'voice', 'body' => ''] + self::storeVoice($conversationUserId, $voice, $request->input('duration'));
        }
        if ($body === '') {
            throw ValidationException::withMessages(['body' => 'Write a message.']);
        }

        return ['kind' => 'text', 'body' => $body];
    }

    /** Sends a stored chat file with a fixed type, so a browser can only show it as a picture or play it as audio. */
    public static function response(Request $request, ChatMessage $message): BinaryFileResponse
    {
        $path = $message->file_path ? Storage::disk('local')->path($message->file_path) : null;
        abort_unless($path && is_file($path) && in_array($message->kind, ['image', 'voice'], true), 404);
        $request->attributes->set('ds_cacheable', true);

        $name = $message->kind === 'image' ? 'photo.jpg' : 'voice.'.pathinfo($path, PATHINFO_EXTENSION);

        return response()->file($path, [
            'Content-Type' => $message->file_mime ?: 'application/octet-stream',
            'Content-Disposition' => 'inline; filename="'.$name.'"',
            'Cache-Control' => 'private, max-age=86400',
            'X-Content-Type-Options' => 'nosniff',
        ]);
    }

    /** Recognise audio by its first bytes, never by the name or what the browser says. */
    public static function audioType(string $data): ?array
    {
        return match (true) {
            str_starts_with($data, "\x1A\x45\xDF\xA3") => ['webm', 'audio/webm'],
            str_starts_with($data, 'OggS') => ['ogg', 'audio/ogg'],
            substr($data, 4, 4) === 'ftyp' => ['m4a', 'audio/mp4'],
            default => null,
        };
    }

    public static function delete(ChatMessage $message): void
    {
        if ($message->file_path) {
            Storage::disk('local')->delete($message->file_path);
        }
    }

    /**
     * Delete messages older than the "keep chats" setting, with their files.
     * Returns how many messages were removed.
     */
    public static function prune(int $days, bool $everything = false): int
    {
        if ($days < 1 && ! $everything) {
            return 0;
        }

        $removed = 0;
        ChatMessage::query()
            ->when(! $everything, fn ($q) => $q->where('created_at', '<', now()->subDays($days)))
            ->orderBy('id')
            ->chunkById(500, function ($messages) use (&$removed) {
                foreach ($messages as $message) {
                    self::delete($message);
                }
                $removed += ChatMessage::whereIn('id', $messages->pluck('id'))->delete();
            });

        return $removed;
    }

    private static function path(int $userId, string $ext): string
    {
        return "chat/{$userId}/".Str::random(40).".{$ext}";
    }
}
