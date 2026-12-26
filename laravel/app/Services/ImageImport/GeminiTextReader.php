<?php

namespace App\Services\ImageImport;

use App\Support\AiSettings;
use Illuminate\Support\Facades\Http;
use RuntimeException;

/** Reads the words with Google Gemini (generateContent, JSON answer). */
class GeminiTextReader extends AiTextReader
{
    private const BLOCKED = ['SAFETY', 'PROHIBITED_CONTENT', 'BLOCKLIST', 'SPII', 'IMAGE_SAFETY'];

    public function __construct(private string $provider = 'gemini') {}

    public function available(): bool
    {
        return AiSettings::hasKey($this->provider);
    }

    public function read(string $pngPath, int $width, int $height): array
    {
        [$data, $scale, $sw, $sh] = $this->prepare($pngPath, $width, $height);
        $model = preg_replace('#^models/#', '', AiSettings::model($this->provider));
        $url = AiSettings::baseUrl($this->provider).'/models/'.rawurlencode($model).':generateContent';

        foreach ([true, false] as $withSchema) {
            $config = ['responseMimeType' => 'application/json'];
            if ($withSchema) {
                $config['responseSchema'] = $this->geminiSchema();
            }

            $response = Http::withHeaders(['x-goog-api-key' => AiSettings::key($this->provider)])
                ->acceptJson()
                ->timeout(150)
                ->withOptions(['allow_redirects' => false])
                ->post($url, [
                    'contents' => [[
                        'role' => 'user',
                        'parts' => [
                            ['text' => $this->prompt($sw, $sh, ! $withSchema)],
                            ['inline_data' => ['mime_type' => 'image/png', 'data' => $data]],
                        ],
                    ]],
                    'generationConfig' => $config,
                ]);

            if ($response->status() === 400 && $withSchema) {
                continue;
            }
            if (! $response->successful()) {
                throw $this->httpError($response->status(), $response->body());
            }

            $candidate = (array) $response->json('candidates.0', []);
            if ($response->json('promptFeedback.blockReason') || in_array($candidate['finishReason'] ?? '', self::BLOCKED, true)) {
                return ['blocked' => true, 'reason' => 'This image cannot be imported.', 'items' => []];
            }

            $text = implode('', array_map(fn ($part) => (string) ($part['text'] ?? ''), (array) ($candidate['content']['parts'] ?? [])));
            if (($json = $this->decode($text)) !== null) {
                return $this->normalize($json, $scale);
            }
        }

        throw new RuntimeException('The AI answer could not be understood. Try again, or pick another model in AI settings.');
    }

    /** Gemini takes its own (OpenAPI style) schema format. */
    private function geminiSchema(): array
    {
        $item = [
            'type' => 'OBJECT',
            'properties' => [
                'text' => ['type' => 'STRING'],
                'x' => ['type' => 'INTEGER'],
                'y' => ['type' => 'INTEGER'],
                'w' => ['type' => 'INTEGER'],
                'h' => ['type' => 'INTEGER'],
                'align' => ['type' => 'STRING', 'enum' => ['left', 'center', 'right']],
                'family' => ['type' => 'STRING', 'enum' => ['sans', 'serif', 'mono']],
                'bold' => ['type' => 'BOOLEAN'],
                'font' => ['type' => 'STRING'],
                'free_font' => ['type' => 'STRING'],
                'weight' => ['type' => 'INTEGER'],
                'italic' => ['type' => 'BOOLEAN'],
            ],
            'required' => ['text', 'x', 'y', 'w', 'h', 'align', 'family', 'bold', 'font', 'free_font', 'weight', 'italic'],
        ];

        return [
            'type' => 'OBJECT',
            'properties' => [
                'blocked' => ['type' => 'BOOLEAN'],
                'reason' => ['type' => 'STRING'],
                'items' => ['type' => 'ARRAY', 'items' => $item],
            ],
            'required' => ['blocked', 'reason', 'items'],
        ];
    }
}
