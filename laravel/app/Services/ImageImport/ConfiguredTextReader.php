<?php

namespace App\Services\ImageImport;

use App\Support\AiSettings;

/** The word reader the admin picked in AI settings. */
class ConfiguredTextReader implements TextReader
{
    public function available(): bool
    {
        return AiSettings::ready() && $this->reader()->available();
    }

    public function read(string $pngPath, int $width, int $height): array
    {
        return $this->reader()->read($pngPath, $width, $height);
    }

    public function reader(?string $provider = null): TextReader
    {
        $provider ??= AiSettings::provider();

        return match (AiSettings::info($provider)['kind']) {
            'anthropic' => new ClaudeTextReader($provider),
            'gemini' => new GeminiTextReader($provider),
            default => new OpenAiTextReader($provider),
        };
    }

    /** e.g. "Google Gemini · gemini-2.5-flash" */
    public function label(): string
    {
        return AiSettings::info()['label'].' · '.AiSettings::model();
    }
}
