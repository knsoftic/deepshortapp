<?php

namespace App\Console\Commands;

use App\Rendering\GoogleFonts;
use App\Services\ImageImport\FontMatcher;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Http;

/**
 * Google Fonts for "Template from an image" and the editor's font menu.
 *   --catalog  refresh the list of families from Google (resources/fonts/google-fonts.json)
 *   --warm     download the fonts the importer compares first, so the first import is quick
 */
class GoogleFontsCommand extends Command
{
    protected $signature = 'deepshot:fonts {--catalog : Refresh the Google Fonts catalogue} {--warm : Download the fonts the importer compares first}';

    protected $description = 'Refresh the Google Fonts catalogue or download the most used fonts ahead of time';

    public function handle(): int
    {
        if (! $this->option('catalog') && ! $this->option('warm')) {
            $this->line(count(GoogleFonts::catalog()).' families in the catalogue. Use --catalog to refresh it, --warm to download the common fonts.');

            return self::SUCCESS;
        }

        if ($this->option('catalog')) {
            $response = Http::timeout(60)->get('https://fonts.google.com/metadata/fonts');
            $catalog = $response->successful() ? GoogleFonts::buildCatalog((array) $response->json()) : ['families' => []];
            if (count($catalog['families']) < 500) {
                $this->error('Google did not send the font list. Nothing was changed.');

                return self::FAILURE;
            }
            file_put_contents(GoogleFonts::catalogPath(), json_encode($catalog, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE));
            $this->info(count($catalog['families']).' families saved.');
        }

        if ($this->option('warm')) {
            if (! GoogleFonts::enabled()) {
                $this->error('Font downloads are off (DS_FONT_DOWNLOAD=false).');

                return self::FAILURE;
            }
            $styles = FontMatcher::warmList();
            $this->line('Downloading '.count($styles).' font styles…');
            $done = 0;
            foreach (array_chunk($styles, 16) as $chunk) {
                $done += count(GoogleFonts::files($chunk));
                $this->line("  {$done} ready");
            }
            $this->info("{$done} of ".count($styles).' font styles are on this server.');
        }

        return self::SUCCESS;
    }
}
