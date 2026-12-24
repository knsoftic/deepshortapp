<?php

namespace Tests\Feature;

use App\Http\Middleware\EnsureDeviceSession;
use App\Models\User;
use App\Services\ImageImport\ConfiguredTextReader;
use App\Support\AiSettings;
use App\Support\Settings;
use Illuminate\Foundation\Http\Middleware\ValidateCsrfToken;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/** The admin picks which AI reads words; keys stay encrypted and go only to that service. */
class AiSettingsTest extends TestCase
{
    use RefreshDatabase;

    private string $png;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutMiddleware([EnsureDeviceSession::class, ValidateCsrfToken::class]);
        $img = imagecreatetruecolor(400, 200);
        $this->png = tempnam(sys_get_temp_dir(), 'dst');
        imagepng($img, $this->png);
    }

    protected function tearDown(): void
    {
        @unlink($this->png);
        parent::tearDown();
    }

    private function admin(): User
    {
        return User::forceCreate(['name' => 'Boss', 'whatsapp' => '+923007777777', 'password' => 'x', 'role' => 'admin', 'status' => 'active']);
    }

    public function test_keys_are_saved_encrypted_and_never_shown(): void
    {
        $this->actingAs($this->admin())->put('/admin/ai-settings', [
            'provider' => 'gemini',
            'models' => ['gemini' => 'gemini-2.5-flash'],
            'keys' => ['gemini' => 'test-gemini-key-123'],
        ])->assertSessionHas('status');

        $this->assertSame('gemini', AiSettings::provider());
        $this->assertSame('test-gemini-key-123', AiSettings::key('gemini'));
        $this->assertStringNotContainsString('test-gemini-key-123', (string) DB::table('settings')->where('key', 'ai.key.gemini')->value('value'));
        $this->get('/admin/ai-settings')->assertOk()->assertDontSee('test-gemini-key-123')->assertSee('Key saved');

        // Saving again without a key keeps it; ticking remove deletes it
        $this->put('/admin/ai-settings', ['provider' => 'gemini'])->assertSessionHas('status');
        $this->assertTrue(AiSettings::hasKey('gemini'));
        $this->put('/admin/ai-settings', ['provider' => 'gemini', 'remove_keys' => ['gemini' => '1']]);
        $this->assertFalse(AiSettings::hasKey('gemini'));
    }

    public function test_a_custom_address_must_be_public_https(): void
    {
        $this->actingAs($this->admin())->put('/admin/ai-settings', ['provider' => 'custom', 'base_url' => 'https://127.0.0.1/v1'])->assertSessionHasErrors('base_url');
        $this->put('/admin/ai-settings', ['provider' => 'custom', 'base_url' => 'http://example.com/v1'])->assertSessionHasErrors('base_url');
        $this->assertFalse(AiSettings::safeUrl('https://localhost/v1'));
        $this->assertFalse(AiSettings::safeUrl('https://10.0.0.5/v1'));
        $this->assertTrue(AiSettings::safeUrl('https://8.8.8.8/v1'));
    }

    public function test_openai_style_services_read_words_and_fall_back_to_plain_json(): void
    {
        Settings::save(['ai.provider' => 'groq', 'ai.model.groq' => 'some-vision-model']);
        AiSettings::saveKey('groq', 'test-groq-key');

        Http::fake([
            'api.groq.com/*' => Http::sequence()
                ->push(['error' => ['message' => 'response_format json_schema not supported']], 400)
                ->push(['choices' => [['finish_reason' => 'stop', 'message' => ['content' => "```json\n{\"blocked\":false,\"reason\":\"\",\"items\":[{\"text\":\"Happy Birthday\",\"x\":20,\"y\":30,\"w\":200,\"h\":40,\"align\":\"center\",\"family\":\"serif\",\"bold\":true}]}\n```"]]]]),
        ]);

        $result = app(ConfiguredTextReader::class)->read($this->png, 400, 200);

        $this->assertFalse($result['blocked']);
        $this->assertSame('Happy Birthday', $result['items'][0]['text']);
        $this->assertSame('center', $result['items'][0]['align']);
        Http::assertSentCount(2);
        Http::assertSent(fn (Request $r) => $r->url() === 'https://api.groq.com/openai/v1/chat/completions'
            && $r->hasHeader('Authorization', 'Bearer test-groq-key')
            && $r['model'] === 'some-vision-model'
            && str_starts_with($r['messages'][0]['content'][1]['image_url']['url'], 'data:image/png;base64,'));
    }

    public function test_gemini_reads_words_and_reports_a_bad_key(): void
    {
        Settings::save(['ai.provider' => 'gemini']);
        AiSettings::saveKey('gemini', 'test-gemini-key');

        Http::fake([
            'generativelanguage.googleapis.com/*' => Http::sequence()
                ->push(['candidates' => [['finishReason' => 'STOP', 'content' => ['parts' => [['text' => '{"blocked":false,"reason":"","items":[{"text":"Eid Mubarak","x":10,"y":10,"w":150,"h":30,"align":"left","family":"sans","bold":false}]}']]]]]])
                ->push(['error' => ['message' => 'API key not valid']], 400)
                ->push(['error' => ['message' => 'API key not valid']], 403),
        ]);

        $reader = app(ConfiguredTextReader::class);
        $this->assertSame('Eid Mubarak', $reader->read($this->png, 400, 200)['items'][0]['text']);
        Http::assertSent(fn (Request $r) => str_contains($r->url(), '/models/gemini-2.5-flash:generateContent')
            && $r->hasHeader('x-goog-api-key', 'test-gemini-key'));

        $this->expectExceptionMessage('did not accept the API key');
        $reader->read($this->png, 400, 200);
    }
}
