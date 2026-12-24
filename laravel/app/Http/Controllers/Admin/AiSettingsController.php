<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Services\ImageImport\ConfiguredTextReader;
use App\Support\AiSettings;
use App\Support\Settings;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\View\View;
use Throwable;

/** Which AI reads the words in imported designs. Keys are write-only and stored encrypted. */
class AiSettingsController extends Controller
{
    public function edit(): View
    {
        $providers = [];
        foreach (AiSettings::PROVIDERS as $key => $info) {
            $providers[$key] = $info + [
                'model_value' => trim(Settings::raw('ai.model.'.$key)),
                'has_key' => AiSettings::hasKey($key),
            ];
        }

        return view('admin.ai-settings', [
            'providers' => $providers,
            'active' => AiSettings::provider(),
            'ready' => AiSettings::ready(),
            'baseUrl' => Settings::raw('ai.base_url'),
            'sdk' => class_exists(\Anthropic\Client::class),
        ]);
    }

    public function update(Request $request): RedirectResponse
    {
        $names = array_keys(AiSettings::PROVIDERS);
        $data = $request->validate([
            'provider' => ['required', 'in:'.implode(',', $names)],
            'models' => ['array'],
            'models.*' => ['nullable', 'string', 'max:120'],
            'keys' => ['array'],
            'keys.*' => ['nullable', 'string', 'max:400'],
            'remove_keys' => ['array'],
            'base_url' => ['nullable', 'url:https', 'max:200'],
        ]);

        $values = ['ai.provider' => $data['provider']];
        foreach ($names as $name) {
            $model = trim((string) ($data['models'][$name] ?? ''));
            if ($model !== '' && ! AiSettings::validModel($model)) {
                return back()->withInput()->withErrors(['models' => "The model name for {$name} has characters that are not allowed."]);
            }
            $values['ai.model.'.$name] = $model;
        }

        $base = rtrim(trim((string) ($data['base_url'] ?? '')), '/');
        if ($base !== '' && ! AiSettings::safeUrl($base)) {
            return back()->withInput()->withErrors(['base_url' => 'Use a public https address (not this server or a private network).']);
        }
        $values['ai.base_url'] = $base;
        Settings::save($values);

        foreach ($names as $name) {
            if ($request->boolean("remove_keys.{$name}")) {
                AiSettings::saveKey($name, null);
            } elseif (filled($data['keys'][$name] ?? null)) {
                AiSettings::saveKey($name, trim($data['keys'][$name]));
            }
        }

        return back()->with('status', 'AI settings saved.'.(AiSettings::ready() ? '' : ' Add an API key for '.AiSettings::info()['label'].' to start reading words.'));
    }

    /** Reads a small test picture with the chosen AI. */
    public function test(ConfiguredTextReader $reader): RedirectResponse
    {
        if (! $reader->available()) {
            return back()->withErrors(['test' => 'Save an API key for '.AiSettings::info()['label'].' first.']);
        }

        $img = imagecreatetruecolor(360, 120);
        imagefill($img, 0, 0, imagecolorallocate($img, 255, 255, 255));
        $small = imagecreatetruecolor(90, 30);
        imagefill($small, 0, 0, imagecolorallocate($small, 255, 255, 255));
        imagestring($small, 5, 8, 7, 'HELLO 42', imagecolorallocate($small, 20, 20, 20));
        imagecopyresampled($img, $small, 0, 0, 0, 0, 360, 120, 90, 30);
        $file = tempnam(sys_get_temp_dir(), 'dsai');
        imagepng($img, $file);

        try {
            $result = $reader->read($file, 360, 120);
            $words = implode(' ', array_column($result['items'], 'text'));

            return back()->with('status', 'Connected to '.$reader->label().'. It read: “'.($words !== '' ? mb_substr($words, 0, 60) : 'nothing').'” (the test picture says “HELLO 42”).');
        } catch (Throwable $e) {
            return back()->withErrors(['test' => 'Test failed: '.mb_substr($e->getMessage(), 0, 240)]);
        } finally {
            @unlink($file);
        }
    }
}
