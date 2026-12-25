<?php

namespace App\Services;

use App\Models\Category;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * Pictures and logos of categories. Every upload is decoded and redrawn with GD into a clean
 * PNG (no scripts, no metadata, no SVG), at most 512 px, and kept in private storage.
 * Users get it through a route, never straight from the storage folder.
 */
class CategoryImages
{
    private const DIR = 'category-images';

    private const MAX_SIDE = 512;

    /** @return string the stored file name */
    public static function store(UploadedFile $file): string
    {
        $data = (string) file_get_contents($file->getRealPath());
        $info = @getimagesizefromstring($data);
        $image = $info && in_array($info[2], [IMAGETYPE_JPEG, IMAGETYPE_PNG, IMAGETYPE_WEBP, IMAGETYPE_GIF], true) ? @imagecreatefromstring($data) : false;

        if (! $image) {
            throw ValidationException::withMessages(['image' => 'Choose a JPG, PNG or WEBP picture.']);
        }
        if ($info[0] < 32 || $info[1] < 32 || $info[0] * $info[1] > 40_000_000) {
            throw ValidationException::withMessages(['image' => 'The picture must be between 32 px and about 6000 px on each side.']);
        }

        // Fit inside 512 × 512 on a transparent canvas (logos keep their whole shape)
        $w = imagesx($image);
        $h = imagesy($image);
        $scale = min(1, self::MAX_SIDE / max($w, $h));
        $nw = max(1, (int) round($w * $scale));
        $nh = max(1, (int) round($h * $scale));
        $out = imagecreatetruecolor($nw, $nh);
        imagealphablending($out, false);
        imagesavealpha($out, true);
        imagefill($out, 0, 0, imagecolorallocatealpha($out, 0, 0, 0, 127));
        imagecopyresampled($out, $image, 0, 0, 0, 0, $nw, $nh, $w, $h);

        $name = Str::random(32).'.png';
        ob_start();
        imagepng($out, null, 7);
        Storage::disk('local')->put(self::DIR.'/'.$name, (string) ob_get_clean());

        return $name;
    }

    public static function path(Category $category): ?string
    {
        if (! is_string($category->image) || ! preg_match('/^[A-Za-z0-9]{32}\.png$/', $category->image)) {
            return null;
        }
        $path = Storage::disk('local')->path(self::DIR.'/'.$category->image);

        return is_file($path) ? $path : null;
    }

    public static function delete(?string $name): void
    {
        if (is_string($name) && preg_match('/^[A-Za-z0-9]{32}\.png$/', $name)) {
            Storage::disk('local')->delete(self::DIR.'/'.$name);
        }
    }
}
