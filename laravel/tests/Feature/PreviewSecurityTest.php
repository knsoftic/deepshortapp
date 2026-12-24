<?php

namespace Tests\Feature;

use App\Http\Controllers\Studio\TemplateController;
use App\Http\Middleware\EnsureDeviceSession;
use App\Models\AdminAlert;
use App\Models\Template;
use App\Models\User;
use App\Support\Settings;
use Illuminate\Foundation\Http\Middleware\ValidateCsrfToken;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

/**
 * What a user (or a scraper with a user account) can get from the template screens:
 * never the design itself, never a clean picture before Generate, and not unlimited previews.
 */
class PreviewSecurityTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutMiddleware([EnsureDeviceSession::class, ValidateCsrfToken::class]);
        config(['hashing.argon.memory' => 1024, 'hashing.argon.time' => 1]);
        Storage::fake('local');
        Settings::save(['studio.live_preview' => '1']); // most tests check the preview itself; it is off by default
    }

    private function user(string $role = 'user'): User
    {
        static $n = 0;
        $n++;

        return User::forceCreate(['name' => ucfirst($role).' '.$n, 'whatsapp' => '+92344'.str_pad((string) $n, 7, '0', STR_PAD_LEFT), 'password' => 'Secret-Pass-123', 'role' => $role, 'status' => 'active']);
    }

    private function template(): Template
    {
        return Template::create([
            'name' => 'Birthday Card', 'slug' => 'birthday-card', 'width' => 400, 'height' => 300, 'status' => 'published',
            'background' => '#ffffff',
            'fields' => [['key' => 'name', 'label' => 'Name', 'type' => 'text', 'placeholder' => '', 'default' => 'Ali', 'max' => 40, 'required' => false]],
            'layers' => [
                ['type' => 'shape', 'x' => 0, 'y' => 0, 'w' => 400, 'h' => 120, 'fill' => '#2255ee'],
                ['type' => 'text', 'x' => 20, 'y' => 150, 'w' => 360, 'h' => 60, 'text' => 'Happy birthday {{name}}', 'color' => '#111111', 'size' => 32, 'secretMarker' => 'LAYER-SECRET-123'],
            ],
        ]);
    }

    public function test_the_template_page_never_contains_the_design(): void
    {
        $template = $this->template();

        $page = $this->actingAs($this->user())->get("/t/{$template->slug}")->assertOk()->getContent();

        foreach (['LAYER-SECRET-123', '#2255ee', 'Happy birthday {{name}}', '"layers"', 'secretMarker'] as $leak) {
            $this->assertStringNotContainsString($leak, $page);
        }
    }

    public function test_users_get_watermarked_thumbnails_and_admins_clean_ones(): void
    {
        $template = $this->template();

        $user = $this->actingAs($this->user())->get("/thumbs/{$template->id}.png")->assertOk()->assertHeader('Content-Type', 'image/jpeg');
        $admin = $this->actingAs($this->user('admin'))->get("/thumbs/{$template->id}.png")->assertOk()->assertHeader('Content-Type', 'image/png');

        $userBytes = $user->baseResponse->getFile()->getContent();
        $adminBytes = $admin->baseResponse->getFile()->getContent();
        $this->assertNotSame(md5($userBytes), md5($adminBytes));
        $this->assertLessThanOrEqual(480, getimagesizefromstring($userBytes)[0]);

        // Both copies stay cached side by side
        $this->assertCount(2, Storage::disk('local')->files('cache/thumbs'));
    }

    public function test_previews_are_marked_with_who_made_them(): void
    {
        $template = $this->template();
        $values = ['values' => ['name' => 'Sara']];

        $a = $this->actingAs($this->user())->post("/t/{$template->slug}/preview", $values)->assertOk()->assertHeader('Content-Type', 'image/jpeg')->getContent();
        $b = $this->actingAs($this->user())->post("/t/{$template->slug}/preview", $values)->assertOk()->getContent();

        $this->assertNotSame(md5($a), md5($b), 'same input, different accounts: each preview carries its own ID');
        $this->assertLessThanOrEqual(520, getimagesizefromstring($a)[0]);
    }

    public function test_live_preview_is_off_unless_the_admin_turns_it_on(): void
    {
        $template = $this->template();
        \Illuminate\Support\Facades\DB::table('settings')->where('key', 'studio.live_preview')->delete();
        Settings::flush();

        $user = $this->user();
        $this->actingAs($user)->post("/t/{$template->slug}/preview", ['values' => ['name' => 'x']])->assertNotFound();
        $page = $this->get("/t/{$template->slug}")->assertOk()->assertSee('Sample picture')->getContent();
        // Nothing about the preview reaches the user: no address, no script, no spinner
        foreach (['/t/birthday-card/preview', 'studio-live.js', 'data-busy'] as $part) {
            $this->assertStringNotContainsString($part, $page);
        }
        $this->assertStringNotContainsString('preview', strtolower(file_get_contents(public_path('assets/js/studio.js'))));

        // Switched on: the preview script and address are included
        Settings::save(['studio.live_preview' => '1']);
        $this->get("/t/{$template->slug}")->assertSee('studio-live.js')->assertSee('\/t\/birthday-card\/preview', false);
        Settings::save(['studio.live_preview' => '0']);

        // Admins still test their templates with it
        $this->actingAs($this->user('admin'))->post("/t/{$template->slug}/preview", ['values' => ['name' => 'x']])->assertOk();
    }

    public function test_heavy_preview_use_is_paused_and_reported(): void
    {
        $template = $this->template();
        $user = $this->user();
        Cache::put('previews:'.$user->id.':'.now()->format('Ymd'), TemplateController::PREVIEWS_PER_DAY, now()->endOfDay());

        $this->actingAs($user)->postJson("/t/{$template->slug}/preview", ['values' => ['name' => 'x']])->assertStatus(429);
        $this->postJson("/t/{$template->slug}/preview", ['values' => ['name' => 'x']])->assertStatus(429);

        $this->assertSame(1, AdminAlert::where('type', 'security')->count(), 'reported once');
    }

    public function test_one_busy_screen_does_not_block_another(): void
    {
        $template = $this->template();
        $user = $this->user();

        // Many thumbnail loads (a long templates list) must not use up the preview limit
        for ($i = 0; $i < 70; $i++) {
            $this->actingAs($user)->get("/thumbs/{$template->id}.png");
        }
        $this->actingAs($user)->post("/t/{$template->slug}/preview", ['values' => ['name' => 'x']])->assertOk();
    }
}
