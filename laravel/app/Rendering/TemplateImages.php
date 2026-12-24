<?php

namespace App\Rendering;

use App\Models\Template;
use Illuminate\Support\Facades\Storage;

/** Thumbnails and full renders of saved templates (cached thumbnails live in private storage). */
class TemplateImages
{
    public const THUMB_WIDTH = 540;

    public function __construct(private TemplateRenderer $renderer) {}

    public static function design(Template $template): array
    {
        return $template->design();
    }

    /** Absolute path of an up-to-date thumbnail (rendered with sample photos). */
    public function thumbnail(Template $template): string
    {
        $disk = Storage::disk('local');
        $path = "cache/thumbs/{$template->id}-{$template->updated_at?->timestamp}.png";

        if (! $disk->exists($path)) {
            foreach ($disk->files('cache/thumbs') as $old) {
                if (str_starts_with(basename($old), $template->id.'-')) {
                    $disk->delete($old);
                }
            }

            $design = self::design($template);
            $image = $this->renderer->render($design, TemplateFields::samples($design['fields']), [], ['placeholders' => true]);
            $disk->put($path, $this->renderer->encode($this->renderer->scaleTo($image, self::THUMB_WIDTH)));
        }

        return $disk->path($path);
    }
}
