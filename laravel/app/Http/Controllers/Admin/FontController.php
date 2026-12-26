<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Rendering\GoogleFonts;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Google Fonts in the editor: the list to search (1,900+ free families) and adding one style
 * to the site's fonts. Only the font file is fetched from Google; nothing about the site is sent.
 */
class FontController extends Controller
{
    /** [family, category, weights, italic weights] most used first. */
    public function google(): JsonResponse
    {
        $list = array_values(GoogleFonts::catalog());
        usort($list, fn ($a, $b) => $a['rank'] <=> $b['rank']);
        $rows = array_map(fn ($e) => [$e['family'], $e['category'], $e['weights'], $e['italics']], $list);

        return response()->json(['enabled' => GoogleFonts::enabled(), 'families' => $rows])
            ->setPublic()->setMaxAge(86400);
    }

    public function add(Request $request): JsonResponse
    {
        $data = $request->validate([
            'family' => ['required', 'string', 'max:80'],
            'weight' => ['required', 'integer', 'between:100,900'],
            'italic' => ['boolean'],
        ]);

        if (GoogleFonts::find($data['family']) === null) {
            return response()->json(['message' => 'That family is not on Google Fonts.'], 422);
        }
        $asset = GoogleFonts::asset($data['family'], (int) $data['weight'], (bool) ($data['italic'] ?? false));
        if ($asset === null) {
            return response()->json(['message' => 'The font could not be downloaded. Check that this server can reach fonts.googleapis.com, or upload the font file instead.'], 502);
        }
        preg_match('/^google:(.+):([1-9]00):([01])$/', (string) $asset->source, $m);

        return response()->json([
            'key' => $asset->fontKey(), 'label' => $asset->name, 'family' => $m[1] ?? $data['family'],
            'weight' => (int) ($m[2] ?? $data['weight']), 'italic' => ($m[3] ?? '0') === '1', 'google' => true,
        ]);
    }
}
