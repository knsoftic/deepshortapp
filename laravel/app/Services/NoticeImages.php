<?php

namespace App\Services;

use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use RuntimeException;

/**
 * Pictures on admin notifications. Every upload is decoded and redrawn by GD as a JPEG
 * (at most 1200 px), so nothing but plain pixels is kept, under a random name.
 * They are offers and news, so the address works without signing in (phones fetch it
 * for the notification), but the name cannot be guessed.
 */
class NoticeImages
{
    public const DIR = 'notice-images';

    private const MAX = 1200;

    public static function store(UploadedFile $file): string
    {
        $bytes = (string) file_get_contents($file->getRealPath());
        $info = @getimagesizefromstring($bytes);
        if (! $info || ! in_array($info[2], [IMAGETYPE_JPEG, IMAGETYPE_PNG, IMAGETYPE_WEBP, IMAGETYPE_GIF], true) || $info[0] < 64 || $info[1] < 64 || $info[0] * $info[1] > 40_000_000) {
            throw new RuntimeException('Use a JPG, PNG or WEBP picture of at least 64 × 64 pixels.');
        }
        $source = @imagecreatefromstring($bytes);
        if (! $source) {
            throw new RuntimeException('This picture could not be read.');
        }

        [$w, $h] = [imagesx($source), imagesy($source)];
        $scale = min(1, self::MAX / max($w, $h));
        [$nw, $nh] = [max(1, (int) round($w * $scale)), max(1, (int) round($h * $scale))];
        $canvas = imagecreatetruecolor($nw, $nh);
        imagefill($canvas, 0, 0, imagecolorallocate($canvas, 255, 255, 255)); // transparent parts become white
        imagecopyresampled($canvas, $source, 0, 0, 0, 0, $nw, $nh, $w, $h);

        ob_start();
        imagejpeg($canvas, null, 84);
        $jpeg = (string) ob_get_clean();

        $name = Str::random(32).'.jpg';
        Storage::disk('local')->put(self::DIR.'/'.$name, $jpeg);

        return $name;
    }

    public static function path(string $name): ?string
    {
        if (! preg_match('/^[A-Za-z0-9]{32}\.jpg$/', $name)) {
            return null;
        }
        $path = Storage::disk('local')->path(self::DIR.'/'.$name);

        return is_file($path) ? $path : null;
    }

    public static function delete(?string $name): void
    {
        if ($name && preg_match('/^[A-Za-z0-9]{32}\.jpg$/', $name)) {
            Storage::disk('local')->delete(self::DIR.'/'.$name);
        }
    }
}
