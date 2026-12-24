<?php

namespace App\Rendering;

use App\Models\Template;
use Illuminate\Support\Facades\Storage;

/** Thumbnails and full renders of saved templates (cached thumbnails live in private storage). */
class TemplateImages
{
    public const THUMB_WIDTH = 540;

    public const USER_THUMB_WIDTH = 480;

    public function __construct(private TemplateRenderer $renderer) {}

    public static function design(Template $template): array
    {
        return $template->design();
    }

    /** Absolute path of an up-to-date thumbnail (rendered with sample photos). */
    /** Clean PNG for admins; for users a smaller JPEG with a soft watermark all over it. */
    public function thumbnail(Template $template, bool $clean = false): string
    {
        $disk = Storage::disk('local');
        $path = "cache/thumbs/{$template->id}-{$template->updated_at?->timestamp}".($clean ? '.png' : '-w.jpg');

        if (! $disk->exists($path)) {
            foreach ($disk->files('cache/thumbs') as $old) {
                $name = basename($old); // older versions only; keep the other copy (admin/user) of this one
                if (str_starts_with($name, $template->id.'-') && ! str_starts_with($name, "{$template->id}-{$template->updated_at?->timestamp}")) {
                    $disk->delete($old);
                }
            }

            $design = self::design($template);
            $image = $this->renderer->render($design, TemplateFields::samples($design['fields']), [], ['placeholders' => true, 'watermark' => $clean ? false : 'light']);
            $image = $this->renderer->scaleTo($image, $clean ? self::THUMB_WIDTH : self::USER_THUMB_WIDTH);
            $disk->put($path, $clean ? $this->renderer->encode($image) : $this->renderer->encode($image, 'jpg', 80));
        }

        return $disk->path($path);
    }
}
