<?php

namespace App\Services;

use App\Models\Asset;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * Checks and stores library files (images, fonts, videos). Used by admin uploads and by
 * template imports, so every file goes through the same checks. The file type is read
 * from its content, never from its name.
 */
class AssetFiles
{
    public const IMAGE_TYPES = ['image/png' => 'png', 'image/jpeg' => 'jpg', 'image/webp' => 'webp', 'image/gif' => 'gif'];

    public const VIDEO_TYPES = ['video/mp4' => 'mp4', 'video/webm' => 'webm', 'video/quicktime' => 'mov'];

    public const MAX_BYTES = 40 * 1024 * 1024;

    public const MAX_IMAGE_SIDE = 8000;

    /**
     * @param  string  $file  a local temporary file
     * @param  string  $original  original file name (for messages and the default label)
     */
    public static function store(string $file, string $original, ?string $label = null): Asset
    {
        $size = (int) @filesize($file);
        if ($size <= 0 || $size > self::MAX_BYTES) {
            self::fail($original, 'file is empty or larger than 40 MB.');
        }

        $mime = (string) (new \finfo(FILEINFO_MIME_TYPE))->file($file);
        $head = (string) file_get_contents($file, false, null, 0, 4);
        $width = $height = null;

        if (isset(self::IMAGE_TYPES[$mime])) {
            $info = @getimagesize($file);
            if (! $info || $info[0] > self::MAX_IMAGE_SIDE || $info[1] > self::MAX_IMAGE_SIDE) {
                self::fail($original, 'not a valid image (max 8000×8000).');
            }
            [$kind, $ext, $width, $height] = ['image', self::IMAGE_TYPES[$mime], $info[0], $info[1]];
        } elseif (in_array($head, ["\x00\x01\x00\x00", 'OTTO', 'true'], true)) {
            if (@imagettfbbox(12, 0, $file, 'Ab') === false) {
                self::fail($original, 'this font cannot be read.');
            }
            [$kind, $ext, $mime] = ['font', $head === 'OTTO' ? 'otf' : 'ttf', $head === 'OTTO' ? 'font/otf' : 'font/ttf'];
        } elseif (isset(self::VIDEO_TYPES[$mime])) {
            [$kind, $ext] = ['video', self::VIDEO_TYPES[$mime]];
        } else {
            self::fail($original, 'use PNG, JPG, WEBP, GIF, TTF, OTF, MP4 or WEBM.');
        }

        $path = "assets/{$kind}s/".Str::random(40).".{$ext}";
        $stream = fopen($file, 'rb');
        Storage::disk('local')->put($path, $stream);
        is_resource($stream) && fclose($stream);

        $label = trim(strip_tags((string) ($label ?: pathinfo($original, PATHINFO_FILENAME))));

        return Asset::create([
            'kind' => $kind,
            'name' => mb_substr($label ?: ucfirst($kind), 0, 120),
            'path' => $path,
            'mime' => $mime,
            'width' => $width,
            'height' => $height,
            'size' => $size,
        ]);
    }

    private static function fail(string $original, string $message): never
    {
        throw ValidationException::withMessages(['files' => mb_substr($original, 0, 80).": {$message}"]);
    }
}
