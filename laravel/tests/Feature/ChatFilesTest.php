<?php

namespace Tests\Feature;

use App\Http\Middleware\EnsureDeviceSession;
use App\Models\ChatMessage;
use App\Models\User;
use App\Services\ChatFiles;
use App\Support\Settings;
use Illuminate\Foundation\Http\Middleware\ValidateCsrfToken;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

/**
 * Pictures and voice notes in live chat, and the attacks they must stop:
 * disguised PHP, code hidden inside a real picture, other people's files, documents.
 */
class ChatFilesTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutMiddleware([EnsureDeviceSession::class, ValidateCsrfToken::class]);
        config(['hashing.argon.memory' => 1024, 'hashing.argon.time' => 1]);
        Storage::fake('local');
        Settings::save(['contact.chat' => '1']);
    }

    private function user(string $role = 'user'): User
    {
        static $n = 0;
        $n++;

        return User::forceCreate(['name' => ucfirst($role).' '.$n, 'whatsapp' => '+92322'.str_pad((string) $n, 7, '0', STR_PAD_LEFT), 'password' => 'Secret-Pass-123', 'role' => $role, 'status' => 'active']);
    }

    private function png(int $w = 300, int $h = 200): string
    {
        $im = imagecreatetruecolor($w, $h);
        imagefill($im, 0, 0, imagecolorallocate($im, 30, 120, 220));
        ob_start();
        imagepng($im);

        return (string) ob_get_clean();
    }

    private function storedFiles(): array
    {
        return Storage::disk('local')->allFiles('chat');
    }

    public function test_a_picture_is_redrawn_and_only_the_conversation_can_open_it(): void
    {
        $user = $this->user();
        $other = $this->user();
        $admin = $this->user('admin');

        $res = $this->actingAs($user)->post('/chat', [
            'body' => 'Here is my screen',
            'image' => UploadedFile::fake()->createWithContent('screen.png', $this->png()),
        ], ['Accept' => 'application/json'])->assertCreated()
            ->assertJsonPath('message.kind', 'image')
            ->assertJsonPath('message.body', 'Here is my screen');

        $message = ChatMessage::sole();
        $this->assertSame('image/jpeg', $message->file_mime);
        $this->assertStringEndsWith('.jpg', $message->file_path);
        $this->assertStringStartsWith("chat/{$user->id}/", $message->file_path);
        $this->assertSame("\xFF\xD8\xFF", substr(Storage::disk('local')->get($message->file_path), 0, 3), 'stored as a fresh JPEG');

        $url = $res->json('message.file');
        $this->get($url)->assertOk()->assertHeader('Content-Type', 'image/jpeg')->assertHeader('X-Content-Type-Options', 'nosniff');
        $this->actingAs($other)->get($url)->assertNotFound();
        $this->actingAs($admin)->get("/admin/chat/files/{$message->id}")->assertOk();
        $this->actingAs($user)->get("/admin/chat/files/{$message->id}")->assertNotFound(); // admin pages stay hidden
    }

    public function test_code_hidden_inside_a_real_picture_is_thrown_away(): void
    {
        $evil = $this->png()."<?php system(\$_GET['c']); ?>";

        $this->actingAs($this->user())->post('/chat', [
            'image' => UploadedFile::fake()->createWithContent('cat.php.png', $evil),
        ], ['Accept' => 'application/json'])->assertCreated();

        $stored = Storage::disk('local')->get(ChatMessage::sole()->file_path);
        $this->assertStringNotContainsString('<?php', $stored);
        $this->assertStringNotContainsString('system(', $stored);
    }

    public function test_php_json_svg_and_documents_are_refused(): void
    {
        $user = $this->user();
        $send = fn (array $data) => $this->actingAs($user)->post('/chat', $data, ['Accept' => 'application/json']);

        $send(['image' => UploadedFile::fake()->createWithContent('photo.jpg', "<?php echo 'hacked'; ?>")])->assertStatus(422);
        $send(['image' => UploadedFile::fake()->createWithContent('data.json', '{"a":1}')])->assertStatus(422);
        $send(['image' => UploadedFile::fake()->createWithContent('logo.svg', '<svg xmlns="http://www.w3.org/2000/svg"><script>alert(1)</script></svg>')])->assertStatus(422);
        $send(['image' => UploadedFile::fake()->createWithContent('file.pdf', "%PDF-1.4\n1 0 obj")])->assertStatus(422);
        $send(['voice' => UploadedFile::fake()->createWithContent('voice.webm', "<?php echo 'hacked'; ?>".str_repeat('x', 400))])->assertStatus(422);
        $send(['voice' => UploadedFile::fake()->createWithContent('voice.webm', "\x1A\x45\xDF\xA3".str_repeat("\0", 300)."<?php system('id'); ?>")])->assertStatus(422);
        $send(['voice' => UploadedFile::fake()->createWithContent('voice.mp3', '{"json":true}'.str_repeat(' ', 400))])->assertStatus(422);
        $send(['document' => UploadedFile::fake()->createWithContent('notes.txt', 'hello')])->assertStatus(422); // nothing to send
        $send(['image' => UploadedFile::fake()->createWithContent('a.png', $this->png()), 'voice' => UploadedFile::fake()->createWithContent('v.webm', "\x1A\x45\xDF\xA3".random_bytes(600))])->assertStatus(422);
        $send(['body' => '   '])->assertStatus(422);

        $this->assertSame(0, ChatMessage::count());
        $this->assertSame([], $this->storedFiles());
    }

    public function test_a_voice_note_is_kept_with_our_own_name_and_type(): void
    {
        $user = $this->user();
        $webm = "\x1A\x45\xDF\xA3".random_bytes(2000);

        $res = $this->actingAs($user)->post('/chat', [
            'voice' => UploadedFile::fake()->createWithContent('../../shell.php', $webm),
            'duration' => '500',
        ], ['Accept' => 'application/json'])->assertCreated()
            ->assertJsonPath('message.kind', 'voice')
            ->assertJsonPath('message.duration', 120);

        $message = ChatMessage::sole();
        $this->assertMatchesRegularExpression('#^chat/'.$user->id.'/[A-Za-z0-9]{40}\.webm$#', $message->file_path);
        $this->assertSame('audio/webm', $message->file_mime);
        $this->get($res->json('message.file'))->assertOk()->assertHeader('Content-Type', 'audio/webm');

        $this->assertSame(['ogg', 'audio/ogg'], ChatFiles::audioType('OggS'.str_repeat("\0", 10)));
        $this->assertSame(['m4a', 'audio/mp4'], ChatFiles::audioType("\0\0\0\x20ftypM4A "));
    }

    public function test_the_admin_can_reply_with_a_picture(): void
    {
        $user = $this->user();
        $admin = $this->user('admin');

        $this->actingAs($admin)->post("/admin/chat/{$user->id}", [
            'image' => UploadedFile::fake()->createWithContent('help.png', $this->png()),
        ], ['Accept' => 'application/json'])->assertCreated();

        $message = ChatMessage::sole();
        $this->assertTrue($message->from_admin);
        $this->actingAs($user)->getJson('/chat/messages')->assertJsonPath('messages.0.kind', 'image')
            ->assertJsonPath('messages.0.file', "/chat/files/{$message->id}");
    }

    public function test_nothing_is_cleared_unless_the_admin_chooses(): void
    {
        $user = $this->user();
        $admin = $this->user('admin');
        $old = ChatMessage::create(['user_id' => $user->id, 'body' => 'old', 'kind' => 'image', 'file_path' => "chat/{$user->id}/old.jpg", 'file_mime' => 'image/jpeg']);
        $old->forceFill(['created_at' => now()->subDays(40)])->save();
        Storage::disk('local')->put("chat/{$user->id}/old.jpg", 'x');
        ChatMessage::create(['user_id' => $user->id, 'body' => 'new']);

        // Automatic clearing is off by default
        $this->assertSame(0, ChatFiles::prune((int) Settings::get('contact.chat_keep')));
        $this->assertSame(2, ChatMessage::count());

        // The admin picks "older than 1 month"
        Settings::save(['contact.chat_keep' => '30']);
        $this->assertSame(1, ChatFiles::prune((int) Settings::get('contact.chat_keep')));
        $this->assertSame(['new'], ChatMessage::pluck('body')->all());
        Storage::disk('local')->assertMissing("chat/{$user->id}/old.jpg");

        // By hand on the Chat page; users cannot do this
        $this->actingAs($user)->post("/admin/chat/clear", ["older" => "all"])->assertNotFound();
        $this->actingAs($admin)->post('/admin/chat/clear', ['older' => 'all'])->assertSessionHas('status');
        $this->assertSame(0, ChatMessage::count());
    }

    public function test_microphone_only_on_chat_and_no_open_storage_route(): void
    {
        $user = $this->user();

        $this->actingAs($user)->get('/chat')->assertOk()->assertHeader('Permissions-Policy', 'camera=(), microphone=(self), geolocation=(), payment=(), usb=(), interest-cohort=()');
        $this->get('/account')->assertOk()->assertHeader('Permissions-Policy', 'camera=(), microphone=(), geolocation=(), payment=(), usb=(), interest-cohort=()');
        $this->get('/storage/chat/1/anything.jpg')->assertNotFound();
    }
}
