<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Support\Settings;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\View\View;

class SettingsController extends Controller
{
    public function index(): View
    {
        return view('admin.settings', [
            'groups' => Settings::FIELDS,
            'values' => Settings::all(),
            'themes' => Settings::THEMES,
        ]);
    }

    public function update(Request $request): RedirectResponse
    {
        $values = [];

        foreach (Settings::FIELDS as $fields) {
            foreach ($fields as $key => [$label, $type]) {
                $input = $request->input(str_replace('.', '__', $key));

                $values[$key] = match (true) {
                    $type === 'toggle' => $input ? '1' : '0',
                    $type === 'number' => (string) max(0, min(1000000, (int) $input)),
                    $type === 'theme' => isset(Settings::THEMES[$input]) ? $input : array_key_first(Settings::THEMES),
                    str_starts_with($type, 'select:') => $this->option($type, $input),
                    default => mb_substr(trim(str_replace("\r\n", "\n", (string) $input)), 0, $type === 'textarea' ? 2000 : 255),
                };
            }
        }

        if (trim($values['brand.name']) === '') {
            $values['brand.name'] = 'Deep Shot';
        }

        Settings::save($values);

        return back()->with('status', 'Settings saved. Changes are live for all users.');
    }

    private function option(string $type, mixed $input): string
    {
        $options = [];
        foreach (explode(',', substr($type, 7)) as $pair) {
            $options[] = explode('=', $pair)[0];
        }

        return in_array($input, $options, true) ? $input : $options[0];
    }
}
