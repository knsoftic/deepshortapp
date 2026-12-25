<?php

namespace App\Support;

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Throwable;

/**
 * Site texts and options the admin can change from Admin → Site settings.
 * Every key has a default here, so the site works before anything is saved.
 */
class Settings
{
    /** Colour themes. "dark" ones always show the app dark; the rest are light. */
    public const THEMES = [
        'blue' => ['label' => 'Deep Shot Blue', 'colors' => ['#3A9BF0', '#1A7FD8', '#1260B5']],
        'slate' => ['label' => 'Deep Shot Slate', 'colors' => ['#5B6670', '#414C55', '#1A7FD8']],
        'emerald' => ['label' => 'Emerald', 'colors' => ['#34D399', '#16A34A', '#15803D']],
        'royal' => ['label' => 'Royal Purple', 'colors' => ['#A78BFA', '#7C3AED', '#5B21B6']],
        'rose' => ['label' => 'Rose', 'colors' => ['#FB7185', '#E11D48', '#9F1239']],
        'sunset' => ['label' => 'Sunset Orange', 'colors' => ['#FDBA74', '#EA580C', '#C2410C']],
        'teal' => ['label' => 'Ocean Teal', 'colors' => ['#5EEAD4', '#0D9488', '#0F766E']],
        'midnight' => ['label' => 'Midnight (dark)', 'colors' => ['#0D1117', '#1E262E', '#5AAAF2'], 'dark' => true],
        'gold' => ['label' => 'Black Gold VIP (dark)', 'colors' => ['#0B0B0C', '#2A2214', '#E3B341'], 'dark' => true],
    ];

    public static function themeIsDark(?string $theme): bool
    {
        return (bool) (self::THEMES[$theme ?? '']['dark'] ?? false);
    }

    /** group => [key => [label, type, default, help]] */
    public const FIELDS = [
        'Branding' => [
            'brand.name' => ['App name', 'text', 'Deep Shot', 'Shown in the sidebar, page titles and on the login page.'],
            'brand.tagline' => ['Tagline', 'text', 'Create stunning images in seconds', 'Short line under the name on the login and sign-up pages. Leave empty to hide.'],
            'brand.item' => ['Users call one design', 'text', 'Template', 'The word users see instead of "template", e.g. Design, Card or Picture. The admin panel keeps "Templates".'],
            'brand.items' => ['Users call many designs', 'text', 'Templates', 'Plural of the word above, e.g. Designs, Cards or Pictures.'],
        ],
        'Theme' => [
            'theme.default' => ['User side theme', 'theme', 'blue', 'Used for users and on the login pages. Light / dark follows each device.'],
            'theme.user_choice' => ['Let users pick their own theme', 'toggle', '1', 'Adds a theme picker on the Account page.'],
            'theme.admin' => ['Admin panel theme', 'theme', 'blue', 'Colour theme of the admin panel and template editor.'],
        ],
        'Announcement bar' => [
            'banner.enabled' => ['Show announcement', 'toggle', '0', 'A message at the top of every user page.'],
            'banner.text' => ['Announcement text', 'text', '', 'Example: New Eid templates are live!'],
            'banner.tone' => ['Colour', 'select:info=Blue,success=Green,warning=Amber', 'info', ''],
        ],
        'Login & sign up' => [
            'auth.login_title' => ['Login heading', 'text', 'Welcome back', ''],
            'auth.login_subtitle' => ['Login sub-heading', 'text', 'Log in to keep creating.', 'Leave empty to hide.'],
            'auth.register_title' => ['Sign up heading', 'text', 'Create your account', ''],
            'auth.register_subtitle' => ['Sign up sub-heading', 'text', 'Your account will be locked to this device for safety.', 'Leave empty to hide.'],
            'auth.country_code' => ['Default country code', 'text', '92', 'Added to WhatsApp numbers typed with a leading 0 (92 = Pakistan).'],
        ],
        'Home page' => [
            'home.eyebrow' => ['Greeting', 'text', 'Welcome back', 'Small line above the user\'s name.'],
            'home.text' => ['Intro text', 'textarea', 'Pick a template, add your details and download a ready image.', ''],
            'home.button' => ['Button label', 'text', 'Start creating', ''],
            'home.categories_title' => ['Categories heading', 'text', 'Categories', ''],
            'home.templates_title' => ['Templates heading', 'text', 'New templates', ''],
            'home.designs_title' => ['Recent designs heading', 'text', 'Your recent designs', ''],
            'home.no_plan' => ['No-plan strip', 'text', 'No active plan. Subscribe to download HD images without a watermark.', ''],
        ],
        'Templates & studio' => [
            'templates.note' => ['Templates page note', 'text', 'Designs are rendered on our server, so you always get a clean HD image.', ''],
            'templates.empty' => ['When no templates', 'text', 'No templates here yet. New designs are added regularly.', ''],
            'studio.live_preview' => ['Live preview while typing', 'toggle', '0', 'Off (safest): users see a watermarked sample picture, and their own image appears in its place after they press Generate. On: users also see a small preview with a watermark and their user ID while they type. Admins always see the preview.'],
            'studio.options' => ['"Show options" button', 'toggle', '1', 'On: templates with random inputs (numbers, names, times, picks) get a "Show 6 options" button. Users see 6 small watermarked previews with different random values and tap the one they like, then press Generate. Each set counts as 6 previews toward the daily preview limit.'],
            'studio.free_note' => ['Free plan note', 'text', 'Free plan images have a watermark. Subscribe to remove it.', 'Shown on the template page.'],
            'studio.generate' => ['Generate button', 'text', 'Generate image', ''],
            'designs.empty_title' => ['My Designs — empty heading', 'text', 'No designs yet', ''],
            'designs.empty_text' => ['My Designs — empty text', 'text', 'Images you create will appear here, ready to download again.', ''],
        ],
        'Plans & payment' => [
            'plans.intro' => ['Plans intro', 'textarea', 'Choose a plan to unlock HD downloads without a watermark.', ''],
            'plans.payment_note' => ['How to pay (no payment method on)', 'textarea', 'Send your payment and your account WhatsApp number to our support. Your plan is activated as soon as the payment is confirmed.', ''],
            'support.contact' => ['Support contact', 'text', '', 'WhatsApp number or email, shown on the Plans page.'],
        ],
        'Devices' => [
            'device.max_user' => ['Most devices per user', 'select:1=1 device (no second device),2=2 devices,3=3 devices,4=4 devices,5=5 devices', '2', 'A user starts on one device. Each extra device is added only when an admin approves the request; this is just the upper limit.'],
            'device.transfer_fee' => ['Paid device transfer fee (Rs)', 'number', '0', 'Users can move their account to a new device without waiting for approval by paying this fee (Easypaisa / JazzCash or by hand). The move happens by itself once the payment is confirmed. 0 = off (every move needs your approval). Admin accounts always need approval.'],
            'device.max_admin' => ['Most devices per admin', 'select:1=1 device,2=2 devices,3=3 devices,5=5 devices,8=8 devices,10=10 devices', '5', 'An admin\'s new device also needs approval from a device they already use.'],
        ],
        'Help button' => [
            'contact.whatsapp' => ['WhatsApp number', 'text', '', 'With country code, e.g. 923001234567. Leave empty to hide WhatsApp.'],
            'contact.telegram' => ['Telegram username', 'text', '', 'Without @. Leave empty to hide Telegram.'],
            'contact.chat' => ['Live chat', 'toggle', '1', 'Users can message you inside the app; you get a notification.'],
            'contact.chat_keep' => ['Clear chats automatically', 'select:0=Never (clear by hand on the Chat page),7=Messages older than 1 week,30=Messages older than 1 month,90=Messages older than 3 months', '0', 'Old messages, pictures and voice notes are deleted to save server space. Nothing is deleted while this is Never.'],
            'contact.message' => ['Message text', 'textarea', "Assalam o Alaikum, I need help with Deep Shot.\n\nName: {name}\nWhatsApp: {whatsapp}\nPlan: {plan}\nUser ID: {id}", 'Written for the user before they send it on WhatsApp or Telegram. {name}, {whatsapp}, {plan} and {id} become their details.'],
        ],
    ];

    /** @var array<string, string>|null */
    private static ?array $loaded = null;

    /** @var array<string, string> every stored row */
    private static array $stored = [];

    /** @return array<string, string> */
    public static function all(): array
    {
        if (self::$loaded !== null) {
            return self::$loaded;
        }

        $values = [];
        try {
            $values = Cache::rememberForever('ds_settings', fn () => Schema::hasTable('settings')
                ? DB::table('settings')->pluck('value', 'key')->all()
                : []);
        } catch (Throwable) {
            // Database not ready (fresh install): defaults only
        }

        self::$stored = array_map('strval', $values);

        $all = [];
        foreach (self::FIELDS as $fields) {
            foreach ($fields as $key => [, , $default]) {
                $all[$key] = array_key_exists($key, $values) ? (string) $values[$key] : $default;
            }
        }

        return self::$loaded = $all;
    }

    public static function get(string $key): string
    {
        return self::all()[$key] ?? '';
    }

    /**
     * The word users see for templates (set in Site settings): word() = "Templates",
     * word(1) = "Template", word(3, lower: true) = "templates".
     */
    public static function word(?int $count = null, bool $lower = false): string
    {
        $one = trim(self::get('brand.item')) ?: 'Template';
        $many = trim(self::get('brand.items')) ?: 'Templates';
        $word = $count === 1 ? $one : $many;

        return $lower ? mb_strtolower($word) : $word;
    }

    /** Any stored value, also keys outside the settings form (ai.*, admin.owner…). Not shared with views. */
    public static function raw(string $key): string
    {
        self::all();

        return self::$stored[$key] ?? '';
    }

    public static function enabled(string $key): bool
    {
        return self::get($key) === '1';
    }

    /** @param array<string, string> $values */
    /** Forget what was read in this process (tests run many requests in one process). */
    public static function flush(): void
    {
        self::$loaded = null;
        self::$stored = [];
    }

    public static function save(array $values): void
    {
        $now = now();
        foreach ($values as $key => $value) {
            DB::table('settings')->updateOrInsert(['key' => $key], ['value' => $value, 'updated_at' => $now, 'created_at' => $now]);
        }

        Cache::forget('ds_settings');
        self::$loaded = null;
        self::$stored = [];
    }

    /** Lines of a multi-line setting, empty lines removed. */
    public static function lines(string $key): array
    {
        return array_values(array_filter(array_map('trim', explode("\n", self::get($key)))));
    }

    public static function themeFor(?\App\Models\User $user, bool $admin = false): string
    {
        $theme = match (true) {
            $admin => self::get('theme.admin'),
            $user && self::enabled('theme.user_choice') && isset(self::THEMES[$user->theme ?? '']) => $user->theme,
            default => self::get('theme.default'),
        };

        return isset(self::THEMES[$theme]) ? $theme : array_key_first(self::THEMES);
    }
}
