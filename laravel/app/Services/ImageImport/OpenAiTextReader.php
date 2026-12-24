<?php

namespace App\Services\ImageImport;

use App\Support\AiSettings;
use Illuminate\Support\Facades\Http;
use RuntimeException;

/**
 * Reads the words with any service that speaks the OpenAI chat API: OpenAI, OpenRouter,
 * Groq, Mistral, xAI or a custom address. Asks for a strict JSON schema first and falls back
 * to plain JSON for services that do not support schemas.
 */
class OpenAiTextReader extends AiTextReader
{
    public function __construct(private string $provider) {}

    public function available(): bool
    {
        return AiSettings::hasKey($this->provider) && AiSettings::safeUrl(AiSettings::baseUrl($this->provider));
    }

    public function read(string $pngPath, int $width, int $height): array
    {
        $base = AiSettings::baseUrl($this->provider);
        if (! AiSettings::safeUrl($base)) {
            throw new RuntimeException('The AI address in AI settings is not allowed. Use a public https address.');
        }
        [$data, $scale, $sw, $sh] = $this->prepare($pngPath, $width, $height);

        $body = [
            'model' => AiSettings::model($this->provider),
            'messages' => [[
                'role' => 'user',
                'content' => [
                    ['type' => 'text', 'text' => $this->prompt($sw, $sh, true)],
                    ['type' => 'image_url', 'image_url' => ['url' => 'data:image/png;base64,'.$data]],
                ],
            ]],
        ];

        $formats = [
            ['type' => 'json_schema', 'json_schema' => ['name' => 'design_text', 'strict' => true, 'schema' => $this->schema()]],
            ['type' => 'json_object'],
            null,
        ];

        foreach ($formats as $i => $format) {
            $response = Http::withToken(AiSettings::key($this->provider))
                ->acceptJson()
                ->timeout(150)
                ->withOptions(['allow_redirects' => false])
                ->post($base.'/chat/completions', $body + ($format ? ['response_format' => $format] : []));

            if (in_array($response->status(), [400, 422], true) && $i < count($formats) - 1) {
                continue; // this service does not take that answer format: try a simpler one
            }
            if (! $response->successful()) {
                throw $this->httpError($response->status(), $response->body());
            }

            $choice = (array) $response->json('choices.0', []);
            $message = (array) ($choice['message'] ?? []);
            if (! empty($message['refusal']) || ($choice['finish_reason'] ?? '') === 'content_filter') {
                return ['blocked' => true, 'reason' => 'This image cannot be imported.', 'items' => []];
            }

            $content = $message['content'] ?? '';
            if (is_array($content)) {
                $content = implode('', array_map(fn ($part) => is_array($part) ? (string) ($part['text'] ?? '') : '', $content));
            }

            if (($json = $this->decode((string) $content)) !== null) {
                return $this->normalize($json, $scale);
            }
        }

        throw new RuntimeException('The AI answer could not be understood. Try again, or pick another model in AI settings.');
    }
}
