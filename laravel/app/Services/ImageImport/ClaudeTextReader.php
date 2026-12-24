<?php

namespace App\Services\ImageImport;

use App\Support\AiSettings;
use Illuminate\Support\Facades\Log;

/**
 * Reads the words in a design with Claude (vision + structured output), through the official SDK.
 * Key: Admin → AI settings, or ANTHROPIC_API_KEY in .env, or an `ant auth login` profile
 * (ANTHROPIC_PROFILE) on a developer machine.
 *
 * Positions are approximate; the importer snaps them to the pixels it found itself, so only
 * the words, alignment, font style and weight come from here.
 */
class ClaudeTextReader extends AiTextReader
{
    public function __construct(private string $provider = 'anthropic') {}

    public function available(): bool
    {
        return class_exists(\Anthropic\Client::class)
            && (AiSettings::hasKey($this->provider) || config('services.anthropic.profile'));
    }

    public function read(string $pngPath, int $width, int $height): array
    {
        [$data, $scale, $sw, $sh] = $this->prepare($pngPath, $width, $height);

        $key = AiSettings::key($this->provider);
        $client = $key !== '' ? new \Anthropic\Client(apiKey: $key) : new \Anthropic\Client();
        $model = AiSettings::model($this->provider);

        // Server-side fallback when a safety check declines (only models that support it)
        $fallback = match (true) {
            str_starts_with($model, 'claude-opus-5'), str_starts_with($model, 'claude-fable-5') => [['model' => 'claude-opus-4-8']],
            in_array($model, ['claude-sonnet-5-5', 'claude-sonnet-5-6'], true) => [['model' => 'claude-sonnet-5']],
            default => null,
        };

        // A schema miss can succeed on a second try
        for ($attempt = 1; $attempt <= 2; $attempt++) {
            $args = [
                'model' => $model,
                'maxTokens' => 16000,
                'messages' => [[
                    'role' => 'user',
                    'content' => [
                        ['type' => 'image', 'source' => ['type' => 'base64', 'mediaType' => 'image/png', 'data' => $data]],
                        ['type' => 'text', 'text' => $this->prompt($sw, $sh)],
                    ],
                ]],
                'outputConfig' => [
                    'effort' => 'medium',
                    'format' => ['type' => 'json_schema', 'schema' => $this->schema()],
                ],
            ];
            if ($fallback !== null) {
                $args['fallbacks'] = $fallback;
                $args['betas'] = ['server-side-fallback-2026-07-01'];
            }

            $message = $client->beta->messages->create(...$args);

            if ($message->stopReason === 'refusal') {
                return ['blocked' => true, 'reason' => 'This image cannot be imported.', 'items' => []];
            }
            if ($message->stopReason !== 'end_turn') {
                Log::warning('Image import: text reader stopped', ['reason' => $message->stopReason, 'attempt' => $attempt]);

                continue;
            }

            foreach (array_reverse($message->content) as $block) {
                if ($block->type === 'text' && ($json = $this->decode($block->text)) !== null) {
                    return $this->normalize($json, $scale);
                }
            }
        }

        throw new \RuntimeException('The words could not be read. Try again, or import without reading the words.');
    }
}
