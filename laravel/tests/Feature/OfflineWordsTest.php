<?php

namespace Tests\Feature;

use App\Http\Middleware\EnsureDeviceSession;
use App\Models\Template;
use App\Models\User;
use Illuminate\Foundation\Http\Middleware\ValidateCsrfToken;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

/** Words read in the browser (offline) become the text layers of an imported design. */
class OfflineWordsTest extends TestCase
{
    use RefreshDatabase;

    public function test_offline_words_are_placed_on_the_text_found_in_the_image(): void
    {
        $this->withoutMiddleware([EnsureDeviceSession::class, ValidateCsrfToken::class]);
        Storage::fake('local');
        $admin = User::forceCreate(['name' => 'Boss', 'whatsapp' => '+923006666666', 'password' => 'x', 'role' => 'admin', 'status' => 'active']);

        $im = imagecreatetruecolor(600, 300);
        imagefill($im, 0, 0, imagecolorallocate($im, 255, 255, 255));
        $ink = imagecolorallocate($im, 20, 20, 20);
        imagettftext($im, 36, 0, 60, 110, $ink, resource_path('fonts/sans-bold.ttf'), 'Eid Mubarak');
        imagettftext($im, 18, 0, 60, 220, $ink, resource_path('fonts/sans.ttf'), 'From Ali');
        $file = tempnam(sys_get_temp_dir(), 'dso').'.png';
        imagepng($im, $file);

        // The browser read the image at twice the size; junk items are dropped
        $words = ['w' => 1200, 'h' => 600, 'items' => [
            ['text' => 'Eid Mubarak', 'x' => 120, 'y' => 150, 'w' => 560, 'h' => 80],
            ['text' => 'From Ali', 'x' => 120, 'y' => 400, 'w' => 250, 'h' => 45],
            ['text' => '', 'x' => 1, 'y' => 1, 'w' => 5, 'h' => 5],
            ['text' => 'bad box', 'x' => -5, 'y' => 1, 'w' => 5, 'h' => 5],
        ]];

        $this->actingAs($admin)->post('/admin/templates/from-image', [
            'image' => new UploadedFile($file, 'card.png', 'image/png', null, true),
            'name' => 'Eid card',
            'read_offline' => '1',
            'offline_words' => json_encode($words),
            'rights' => '1',
        ])->assertRedirect()->assertSessionHas('status', fn ($m) => str_contains($m, 'read offline'));

        $texts = collect(Template::sole()->layers)->where('type', 'text')->pluck('text')->sort()->values()->all();
        $this->assertSame(['Eid Mubarak', 'From Ali'], $texts);
        @unlink($file);
    }
}
