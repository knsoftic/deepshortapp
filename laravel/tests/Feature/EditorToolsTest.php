<?php

namespace Tests\Feature;

use App\Http\Middleware\EnsureDeviceSession;
use App\Models\Template;
use App\Models\User;
use App\Rendering\DesignSanitizer;
use App\Rendering\GoogleFonts;
use App\Rendering\TemplateFields;
use App\Rendering\TemplateRenderer;
use Illuminate\Foundation\Http\Middleware\ValidateCsrfToken;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

/** Styled parts, thicker / slanted text, drawings, cover, saved inputs and the new input formats. */
class EditorToolsTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutMiddleware([EnsureDeviceSession::class, ValidateCsrfToken::class]);
        config(['hashing.argon.memory' => 1024, 'hashing.argon.time' => 1, 'deepshot.fonts.download' => false]);
        Storage::fake('local');
    }

    private function admin(string $role = 'admin'): User
    {
        static $n = 0;
        $n++;

        return User::forceCreate(['name' => 'Admin '.$n, 'whatsapp' => '+92377'.str_pad((string) $n, 7, '0', STR_PAD_LEFT), 'password' => 'Secret-Pass-123', 'role' => $role, 'status' => 'active']);
    }

    private function png(array $layers, array $values = [], int $w = 600, int $h = 160): string
    {
        $design = DesignSanitizer::clean(['width' => $w, 'height' => $h, 'background' => '#ffffff', 'fields' => [['key' => 'name', 'type' => 'text']], 'layers' => $layers]);
        $r = new TemplateRenderer;

        return md5($r->encode($r->render($design, $values), 'png'));
    }

    public function test_text_without_parts_renders_exactly_as_before(): void
    {
        $text = ['type' => 'text', 'x' => 10, 'y' => 10, 'w' => 560, 'h' => 80, 'text' => 'Name: {{name}}', 'size' => 40];

        $this->assertSame($this->png([$text], ['name' => 'Ali']), $this->png([$text + ['parts' => [], 'thicken' => 0, 'slant' => 0]], ['name' => 'Ali']));
    }

    public function test_parts_change_only_their_letters_and_push_the_rest(): void
    {
        $base = ['type' => 'text', 'x' => 10, 'y' => 10, 'w' => 580, 'h' => 80, 'text' => 'Name: {{name}} ok', 'size' => 40];
        $part = ['target' => 'value:name', 'size' => 24, 'color' => '#ff0000', 'dx' => 10, 'dy' => -4];

        $this->assertNotSame($this->png([$base], ['name' => 'Ali']), $this->png([$base + ['parts' => [$part]]], ['name' => 'Ali']));
        // A part with nothing changed draws the same letters in the same places
        $same = ['target' => 'value:name', 'size' => 0, 'color' => '', 'dx' => 0, 'dy' => 0, 'font' => ''];
        $this->assertSame($this->png([$base], ['name' => 'Ali']), $this->png([$base + ['parts' => [$same]]], ['name' => 'Ali']));
    }

    public function test_sanitizer_keeps_good_parts_and_drawings_only(): void
    {
        $clean = DesignSanitizer::clean(['width' => 300, 'height' => 300, 'layers' => [
            ['type' => 'text', 'text' => 'Rs 1,000.25', 'thicken' => 99, 'slant' => -5, 'fit' => 'values', 'parts' => [
                ['target' => 'decimals', 'size' => 20, 'dy' => -9000],
                ['target' => 'nonsense'],
                ['target' => 'value:Bad Key'],
                ['target' => 'text:  Total  ', 'font' => 'asset:7', 'color' => 'red'],
                ['target' => 'currency', 'font' => '../../etc/passwd'],
            ]],
            ['type' => 'path', 'points' => [5, 2000, -3, 'x', 9], 'strokeWidth' => 9999, 'closed' => 1],
        ]]);

        [$text, $path] = $clean['layers'];
        $this->assertSame(20, $text['thicken']);
        $this->assertSame(0, $text['slant']);
        $this->assertSame('values', $text['fit']);
        $this->assertSame(['decimals', 'text:Total', 'currency'], array_column($text['parts'], 'target'));
        $this->assertSame(-2000, $text['parts'][0]['dy']);
        $this->assertSame('asset:7', $text['parts'][1]['font']);
        $this->assertSame('', $text['parts'][1]['color']);
        $this->assertSame('', $text['parts'][2]['font'], 'an unknown font means: same font as the text');
        $this->assertSame([5, 1000, 0, 0], $path['points']);
        $this->assertSame(500, $path['strokeWidth']);
        $this->assertTrue($path['closed']);
    }

    public function test_dates_times_names_and_mobile_numbers_follow_their_format(): void
    {
        $fields = TemplateFields::clean([
            ['key' => 'd1', 'type' => 'date', 'format' => 'M j, Y'],
            ['key' => 'd2', 'type' => 'date', 'format' => 'custom', 'pattern' => 'DD MMM, YYYY [at] DDDD', 'case' => 'upper'],
            ['key' => 't1', 'type' => 'time', 'format' => 'g:i'],
            ['key' => 't2', 'type' => 'time', 'format' => 'custom', 'pattern' => 'hh.mm a'],
            ['key' => 'n', 'type' => 'random_name', 'case' => 'title'],
            ['key' => 'p1', 'type' => 'random_phone', 'phone_format' => 'plain'],
            ['key' => 'p2', 'type' => 'random_phone', 'phone_format' => 'plain', 'mask' => true, 'mask_char' => 'x', 'mask_count' => 4, 'mask_keep' => 3],
            ['key' => 'p3', 'type' => 'random_phone', 'mask' => true],
            ['key' => 'p4', 'type' => 'random_phone', 'mask' => true, 'mask_char' => '<b>'],
        ]);
        [$values] = TemplateFields::resolve($fields, [
            'd1' => '2026-12-04', 'd2' => '2026-12-24', 't1' => '21:05', 't2' => '09:30', 'n' => 'muhammad ALI raza',
            'p1' => '0301-2345678', 'p2' => '03012345678', 'p3' => '03012345678', 'p4' => '03012345678',
        ], [], $this->admin(), false);

        $this->assertSame('Dec 4, 2026', $values['d1']);
        $this->assertSame('24 DEC, 2026 AT THURSDAY', $values['d2']);
        $this->assertSame('9:05', $values['t1']);
        $this->assertSame('09.30 am', $values['t2']);
        $this->assertSame('Muhammad Ali Raza', $values['n']);
        $this->assertSame('03012345678', $values['p1']);
        $this->assertSame('0301xxxx678', $values['p2']);
        $this->assertSame('0301-***5678', $values['p3'], 'templates saved before keep their look');
        $this->assertSame('0301-***5678', $values['p4'], 'only the offered signs are used');
    }

    public function test_saved_inputs_are_kept_for_every_template(): void
    {
        $admin = $this->admin();
        $template = Template::create(['name' => 'Card', 'slug' => 'card', 'width' => 400, 'height' => 300, 'layers' => [], 'status' => 'draft']);

        $this->actingAs($admin)->postJson(route('admin.saved-inputs'), ['inputs' => [
            ['key' => 'phone', 'type' => 'random_phone', 'label' => 'Mobile', 'mask' => true],
            ['key' => 'phone', 'type' => 'text'],
            ['key' => 'BAD KEY', 'type' => 'text'],
        ]])->assertOk()->assertJsonCount(1)->assertJsonPath('0.key', 'phone');

        $this->actingAs($admin)->get(route('admin.templates.edit', $template))->assertOk()->assertSee('"savedInputs":[{"key":"phone"', false);
        $this->actingAs($this->admin('user'))->postJson(route('admin.saved-inputs'), ['inputs' => []])->assertNotFound();
    }

    public function test_cover_paints_the_box_with_the_colours_around_it(): void
    {
        $admin = $this->admin();
        $template = Template::create(['name' => 'Card', 'slug' => 'card-2', 'width' => 200, 'height' => 100, 'layers' => [], 'status' => 'draft']);
        $design = ['width' => 200, 'height' => 100, 'background' => '#3366cc', 'layers' => [
            ['type' => 'shape', 'x' => 80, 'y' => 30, 'w' => 40, 'h' => 40, 'fill' => '#ff0000'],
            ['type' => 'text', 'x' => 0, 'y' => 0, 'w' => 200, 'h' => 100, 'text' => 'kept above', 'color' => '#00ff00'],
        ]];

        $response = $this->actingAs($admin)->postJson(route('admin.templates.cover', $template), ['design' => $design, 'x' => 70, 'y' => 20, 'w' => 60, 'h' => 60])
            ->assertOk()->assertJson(['x' => 70, 'y' => 20, 'w' => 60, 'h' => 60]);

        $asset = \App\Models\Asset::findOrFail((int) $response->json('asset'));
        $patch = imagecreatefromstring(Storage::disk('local')->get($asset->path));
        $c = imagecolorat($patch, 30, 30);
        $this->assertSame([0x33, 0x66, 0xcc], [($c >> 16) & 255, ($c >> 8) & 255, $c & 255], 'the red square is gone, the blue around it fills the box');
    }

    public function test_google_font_endpoints_answer_without_downloading_when_switched_off(): void
    {
        $admin = $this->admin();
        $this->actingAs($admin)->getJson(route('admin.fonts.google'))->assertOk()->assertJsonPath('enabled', false)->assertJsonPath('families.0.0', 'Roboto');
        $this->actingAs($admin)->postJson(route('admin.fonts.add'), ['family' => 'Not A Real Family', 'weight' => 400])->assertStatus(422);
        $this->assertSame(['Montserrat', 600, true], GoogleFonts::splitStyle('Montserrat SemiBold Italic'));
    }
}
