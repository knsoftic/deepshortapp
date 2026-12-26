<?php

namespace App\Services\ImageImport;

use RuntimeException;

/** What every AI word reader shares: the instructions, the answer shape and the clean-up. */
abstract class AiTextReader implements TextReader
{
    /** Long side of the copy sent to the AI (keeps small text readable without huge uploads). */
    protected const SEND_SIDE = 1568;

    protected function prompt(int $w, int $h, bool $describeJson = false): string
    {
        $prompt = <<<TXT
        This image is {$w} x {$h} pixels. It is a design that an admin wants to turn into an editable template.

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
        - font: the font family's name if you recognise it (for example Montserrat, Poppins, Roboto,
          Playfair Display, Great Vibes, Helvetica Neue, SF Pro Display, Calibri); empty if unsure
        - free_font: the Google Fonts family that looks most like it (the same one when it is a Google font)
        - weight: 100 thin, 300 light, 400 regular, 500 medium, 600 semibold, 700 bold, 800, 900 black
        - italic: true for italic or slanted letters
        TXT;

        if ($describeJson) {
            $prompt .= "\n\nReply with JSON only, no other words, in this shape:\n"
                .'{"blocked": false, "reason": "", "items": [{"text": "Hello", "x": 10, "y": 20, "w": 120, "h": 30, "align": "left", "family": "sans", "bold": false, "font": "Poppins", "free_font": "Poppins", "weight": 500, "italic": false}]}';
        }

        return $prompt;
    }

    /** JSON Schema of the answer. */
    protected function schema(): array
    {
        return [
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
                            'font' => ['type' => 'string'],
                            'free_font' => ['type' => 'string'],
                            'weight' => ['type' => 'integer'],
                            'italic' => ['type' => 'boolean'],
                        ],
                        'required' => ['text', 'x', 'y', 'w', 'h', 'align', 'family', 'bold', 'font', 'free_font', 'weight', 'italic'],
                        'additionalProperties' => false,
                    ],
                ],
            ],
            'required' => ['blocked', 'reason', 'items'],
            'additionalProperties' => false,
        ];
    }

    /** Pull the JSON object out of a text answer (some models wrap it in ``` fences or words). */
    protected function decode(string $text): ?array
    {
        $start = strpos($text, '{');
        $end = strrpos($text, '}');
        if ($start === false || $end === false || $end < $start) {
            return null;
        }
        $json = json_decode(substr($text, $start, $end - $start + 1), true);

        return is_array($json) ? $json : null;
    }

    /** Check every field (other AIs do not always follow the shape) and scale boxes back to full size. */
    protected function normalize(array $json, float $scale): array
    {
        $items = [];
        foreach ((array) ($json['items'] ?? []) as $item) {
            if (! is_array($item)) {
                continue;
            }
            $text = trim((string) ($item['text'] ?? ''));
            $box = array_map(fn ($k) => is_numeric($item[$k] ?? null) ? (float) $item[$k] : 0.0, ['x', 'y', 'w', 'h']);
            if ($text === '' || $box[2] <= 0 || $box[3] <= 0) {
                continue;
            }
            $align = in_array($item['align'] ?? '', ['left', 'center', 'right'], true) ? $item['align'] : 'left';
            $family = in_array($item['family'] ?? '', ['sans', 'serif', 'mono'], true) ? $item['family'] : 'sans';
            $items[] = [
                'text' => mb_substr($text, 0, 500),
                'x' => (int) round(max(0, $box[0]) / $scale),
                'y' => (int) round(max(0, $box[1]) / $scale),
                'w' => (int) round($box[2] / $scale),
                'h' => (int) round($box[3] / $scale),
                'align' => $align,
                'family' => $family,
                'bold' => filter_var($item['bold'] ?? false, FILTER_VALIDATE_BOOL),
                // Font hints: the matcher checks them against the pixels, so a wrong guess does no harm
                'font' => self::fontName($item['font'] ?? ''),
                'free_font' => self::fontName($item['free_font'] ?? ''),
                'weight' => is_numeric($item['weight'] ?? null) ? max(100, min(900, (int) round($item['weight'] / 100) * 100)) : null,
                'italic' => isset($item['italic']) ? filter_var($item['italic'], FILTER_VALIDATE_BOOL) : null,
            ];
        }

        return [
            'blocked' => filter_var($json['blocked'] ?? false, FILTER_VALIDATE_BOOL),
            'reason' => mb_substr(trim((string) ($json['reason'] ?? '')), 0, 200),
            'items' => array_slice($items, 0, 200),
        ];
    }

    /** A font name as the AI wrote it: letters, digits, spaces and a few signs only. */
    private static function fontName(mixed $name): string
    {
        $name = is_string($name) ? trim($name) : '';

        return preg_match('/^[A-Za-z0-9 .\'&+-]{1,80}$/', $name) ? $name : '';
    }

    /** PNG small enough to send, as base64, with the scale used. */
    protected function prepare(string $pngPath, int $width, int $height): array
    {
        $scale = min(1, static::SEND_SIDE / max($width, $height));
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

    /** A clear message for the admin from an HTTP error, without echoing secrets. */
    protected function httpError(int $status, string $body): RuntimeException
    {
        $detail = '';
        $json = json_decode($body, true);
        if (is_array($json)) {
            $detail = (string) ($json['error']['message'] ?? $json['message'] ?? (is_string($json['error'] ?? null) ? $json['error'] : ''));
        }
        $detail = mb_substr(trim(preg_replace('/\s+/', ' ', $detail)), 0, 180);

        return new RuntimeException(match (true) {
            in_array($status, [401, 403], true) => 'The AI service did not accept the API key.'.($detail ? " ({$detail})" : ''),
            $status === 404 => 'Model not found. Check the model name in AI settings.'.($detail ? " ({$detail})" : ''),
            $status === 429 => 'The AI service says the limit or free quota is used up. Try again later.',
            $status >= 500 => 'The AI service is having trouble right now. Try again in a minute.',
            default => 'The AI service refused the request'.($detail ? ": {$detail}" : '.'),
        });
    }
}
