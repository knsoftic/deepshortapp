<?php

namespace App\Services\ImageImport;

use Illuminate\Support\Facades\Log;

/**
 * Reads the words in a design with Claude (vision + structured output).
 *
 * Needs the official SDK (composer require anthropic-ai/sdk) and a key in .env:
 *   ANTHROPIC_API_KEY=...        (on the server)
 *   ANTHROPIC_PROFILE=default    (on a developer machine after `ant auth login`)
 *
 * Positions from Claude are approximate; the importer snaps them to the pixels it
 * found itself, so only the words, alignment, font style and weight come from here.
 */
class ClaudeTextReader implements TextReader
{
    /** Claude reads images up to about this many pixels on the long side without scaling. */
    private const SEND_SIDE = 1568;

    public function available(): bool
    {
        return class_exists(\Anthropic\Client::class)
            && (config('services.anthropic.key') || config('services.anthropic.profile'));
    }

    public function read(string $pngPath, int $width, int $height): array
    {
        [$data, $scale, $sw, $sh] = $this->prepare($pngPath, $width, $height);

        $key = (string) config('services.anthropic.key');
        $client = $key !== '' ? new \Anthropic\Client(apiKey: $key) : new \Anthropic\Client();

        $prompt = <<<TXT
        This image is {$sw} x {$sh} pixels. It is a design that an admin wants to turn into an editable template.

        First decide if it must be refused: a real bank or wallet receipt, a payment slip or transaction record,
        an ID card, passport or other official document, or a screenshot of someone's private chat.
        If so, set blocked to true, give a short reason, and return no items.

        Otherwise list every piece of visible text, one item per line of text. Text in different places
        (for example a label on the left and a value on the right of a row) are separate items.
        Do not list icons, logos drawn as pictures, or text inside photos.
        For each item give:
        - text: exactly as written (keep case, punctuation and emoji)
        - x, y, w, h: the box around the letters, in pixels of this image
        - align: left, center or right, by how the text sits in its card, button or the page
        - family: sans, serif or mono
        - bold: true for bold or heavy text
        TXT;

        $schema = [
            'type' => 'object',
            'properties' => [
                'blocked' => ['type' => 'boolean'],
                'reason' => ['type' => 'string'],
                'items' => [
                    'type' => 'array',
                    'items' => [
                        'type' => 'object',
                        'properties' => [
                            'text' => ['type' => 'string'],
                            'x' => ['type' => 'integer'],
                            'y' => ['type' => 'integer'],
                            'w' => ['type' => 'integer'],
                            'h' => ['type' => 'integer'],
                            'align' => ['type' => 'string', 'enum' => ['left', 'center', 'right']],
                            'family' => ['type' => 'string', 'enum' => ['sans', 'serif', 'mono']],
                            'bold' => ['type' => 'boolean'],
                        ],
                        'required' => ['text', 'x', 'y', 'w', 'h', 'align', 'family', 'bold'],
                        'additionalProperties' => false,
                    ],
                ],
            ],
            'required' => ['blocked', 'reason', 'items'],
            'additionalProperties' => false,
        ];

        // A schema miss can succeed on a second try
        for ($attempt = 1; $attempt <= 2; $attempt++) {
            $message = $client->beta->messages->create(
                model: (string) config('services.anthropic.model', 'claude-opus-5-6'),
                maxTokens: 16000,
                messages: [[
                    'role' => 'user',
                    'content' => [
                        ['type' => 'image', 'source' => ['type' => 'base64', 'mediaType' => 'image/png', 'data' => $data]],
                        ['type' => 'text', 'text' => $prompt],
                    ],
                ]],
                outputConfig: [
                    'effort' => 'medium',
                    'format' => ['type' => 'json_schema', 'schema' => $schema],
                ],
                fallbacks: [['model' => 'claude-opus-4-8']],
                betas: ['server-side-fallback-2026-07-01'],
            );

            if ($message->stopReason === 'refusal') {
                return ['blocked' => true, 'reason' => 'This image cannot be imported.', 'items' => []];
            }
            if ($message->stopReason !== 'end_turn') {
                Log::warning('Image import: text reader stopped', ['reason' => $message->stopReason, 'attempt' => $attempt]);

                continue;
            }

            $json = null;
            foreach (array_reverse($message->content) as $block) {
                if ($block->type === 'text') {
                    $json = json_decode($block->text, true);
                    break;
                }
            }
            if (! is_array($json)) {
                continue;
            }

            $items = [];
            foreach ((array) ($json['items'] ?? []) as $item) {
                $text = trim((string) ($item['text'] ?? ''));
                if ($text === '' || ($item['w'] ?? 0) <= 0 || ($item['h'] ?? 0) <= 0) {
                    continue;
                }
                $items[] = [
                    'text' => mb_substr($text, 0, 500),
                    'x' => (int) round($item['x'] / $scale),
                    'y' => (int) round($item['y'] / $scale),
                    'w' => (int) round($item['w'] / $scale),
                    'h' => (int) round($item['h'] / $scale),
                    'align' => (string) $item['align'],
                    'family' => (string) $item['family'],
                    'bold' => (bool) $item['bold'],
                ];
            }

            return [
                'blocked' => (bool) ($json['blocked'] ?? false),
                'reason' => mb_substr(trim((string) ($json['reason'] ?? '')), 0, 200),
                'items' => $items,
            ];
        }

        throw new \RuntimeException('The words could not be read. Try again, or import without reading the words.');
    }

    /** PNG small enough for Claude to read at full detail, and the scale used. */
    private function prepare(string $pngPath, int $width, int $height): array
    {
        $scale = min(1, self::SEND_SIDE / max($width, $height));
        if ($scale >= 1) {
            return [base64_encode((string) file_get_contents($pngPath)), 1.0, $width, $height];
        }

        $sw = max(1, (int) round($width * $scale));
        $sh = max(1, (int) round($height * $scale));
        $src = imagecreatefrompng($pngPath);
        $small = imagescale($src, $sw, $sh, IMG_BICUBIC);
        ob_start();
        imagepng($small, null, 6);

        return [base64_encode((string) ob_get_clean()), $sw / $width, $sw, $sh];
    }
}
