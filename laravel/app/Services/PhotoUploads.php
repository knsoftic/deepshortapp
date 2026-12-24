<?php

namespace App\Services;

use App\Models\User;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * Photos users put into photo slots. Every upload is decoded and re-encoded with GD,
 * so only clean pixels are kept (no scripts, no metadata). Files expire after a day.
 */
class PhotoUploads
{
    private const MAX_SIDE = 2400;

    public static function store(User $user, UploadedFile $file): string
    {
        $data = (string) file_get_contents($file->getRealPath());
        $info = @getimagesizefromstring($data);
        $image = $info ? @imagecreatefromstring($data) : false;

        if (! $image || ! in_array($info[2], [IMAGETYPE_JPEG, IMAGETYPE_PNG, IMAGETYPE_WEBP, IMAGETYPE_GIF], true)) {
            throw ValidationException::withMessages(['photo' => 'Please choose a JPG, PNG or WEBP photo.']);
        }

        $image = self::orient($image, $data, $info[2]);
        $w = imagesx($image);
        $h = imagesy($image);

        if (max($w, $h) > self::MAX_SIDE) {
            $scale = self::MAX_SIDE / max($w, $h);
            $image = imagescale($image, max(1, (int) round($w * $scale)), max(1, (int) round($h * $scale)), IMG_BICUBIC);
        }

        $token = Str::random(40);
        $alpha = $info[2] !== IMAGETYPE_JPEG;
        imagesavealpha($image, $alpha);

        ob_start();
        $alpha ? imagepng($image, null, 6) : imagejpeg($image, null, 92);
        Storage::disk('local')->put(self::relative($user, $token), (string) ob_get_clean());

        return $token;
    }

    public static function path(User $user, mixed $token): ?string
    {
        if (! is_string($token) || ! preg_match('/^[A-Za-z0-9]{40}$/', $token)) {
            return null;
        }

        $path = Storage::disk('local')->path(self::relative($user, $token));

        return is_file($path) ? $path : null;
    }

    /** Delete uploads older than a day. */
    public static function prune(): int
    {
        $disk = Storage::disk('local');
        $deleted = 0;

        foreach ($disk->allFiles('uploads') as $file) {
            if ($disk->lastModified($file) < now()->subDay()->getTimestamp()) {
                $disk->delete($file);
                $deleted++;
            }
        }

        return $deleted;
    }

    private static function relative(User $user, string $token): string
    {
        return "uploads/{$user->id}/{$token}.img";
    }

    /** Phone photos are often stored sideways with an EXIF rotation flag. */
    private static function orient(\GdImage $image, string $data, int $type): \GdImage
    {
        if ($type !== IMAGETYPE_JPEG || ! function_exists('exif_read_data')) {
            return $image;
        }

        $exif = @exif_read_data('data://image/jpeg;base64,'.base64_encode($data));

        return match ((int) ($exif['Orientation'] ?? 1)) {
            3 => imagerotate($image, 180, 0),
            6 => imagerotate($image, -90, 0),
            8 => imagerotate($image, 90, 0),
            default => $image,
        };
    }
}
