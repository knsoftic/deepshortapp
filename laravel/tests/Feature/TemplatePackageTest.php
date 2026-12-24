<?php

namespace Tests\Feature;

use App\Http\Middleware\EnsureDeviceSession;
use App\Models\Asset;
use App\Models\Category;
use App\Models\Plan;
use App\Models\Template;
use App\Models\User;
use App\Services\AssetFiles;
use App\Support\Settings;
use Illuminate\Foundation\Http\Middleware\ValidateCsrfToken;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;
use ZipArchive;

/** Export a template family with everything it needs, and bring it back in safely. */
class TemplatePackageTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutMiddleware([EnsureDeviceSession::class, ValidateCsrfToken::class]);
        config(['hashing.argon.memory' => 1024, 'hashing.argon.time' => 1]);
        Storage::fake('local');
    }

    private function admin(string $role = 'admin'): User
    {
        static $n = 0;
        $n++;

        return User::forceCreate(['name' => 'Admin '.$n, 'whatsapp' => '+92355'.str_pad((string) $n, 7, '0', STR_PAD_LEFT), 'password' => 'Secret-Pass-123', 'role' => $role, 'status' => 'active']);
    }

    private function png(): string
    {
        $im = imagecreatetruecolor(20, 20);
        imagefill($im, 0, 0, imagecolorallocate($im, 200, 40, 40));
        $tmp = tempnam(sys_get_temp_dir(), 'png');
        imagepng($im, $tmp);

        return $tmp;
    }

    /** A main template with one variant, a picture, a category, a plan link and two saves. */
    private function family(): array
    {
        $asset = AssetFiles::store($this->png(), 'logo.png', 'Logo');
        $category = Category::forceCreate(['name' => 'Festive', 'slug' => 'festive', 'icon' => 'cake', 'tone' => 'violet', 'sort' => 3, 'is_active' => true]);
        $gold = Plan::forceCreate(['name' => 'Gold', 'slug' => 'gold', 'price' => 500, 'days' => 30, 'is_free' => false, 'is_active' => true, 'watermark' => false, 'features' => '[]', 'sort' => 1]);
        Plan::forceCreate(['name' => 'Silver', 'slug' => 'silver', 'price' => 200, 'days' => 30, 'is_free' => false, 'is_active' => true, 'watermark' => false, 'features' => '[]', 'sort' => 2]);

        $root = Template::create([
            'name' => 'Eid Card', 'slug' => 'eid-card', 'category_id' => $category->id, 'width' => 400, 'height' => 300, 'status' => 'published', 'sort' => 7,
            'background' => '#ffeecc',
            'fields' => [['key' => 'name', 'label' => 'Name', 'type' => 'text', 'placeholder' => '', 'default' => 'Ali', 'max' => 40, 'required' => false]],
            'layers' => [
                ['type' => 'image', 'x' => 10, 'y' => 10, 'w' => 80, 'h' => 80, 'asset' => (string) $asset->id],
                ['type' => 'text', 'x' => 20, 'y' => 150, 'w' => 360, 'h' => 60, 'text' => 'Eid Mubarak {{name}}', 'size' => 32],
            ],
        ]);
        $root->plans()->sync([$gold->id]); // only Gold, not every paid plan
        $root->snapshot();
        $root->update(['background' => '#ffffff']);
        $root->snapshot();

        Template::create([
            'parent_id' => $root->id, 'name' => 'Eid Card Green', 'slug' => 'eid-card-green', 'width' => 400, 'height' => 300, 'status' => 'draft',
            'background' => '#ccffcc', 'fields' => [], 'layers' => [['type' => 'image', 'x' => 0, 'y' => 0, 'w' => 50, 'h' => 50, 'asset' => (string) $asset->id]],
        ]);

        return [$root->fresh(), $asset, $gold];
    }

    private function exportZip(User $admin, Template $root): string
    {
        $response = $this->actingAs($admin)->get("/admin/templates/{$root->id}/export")->assertOk();
        $file = tempnam(sys_get_temp_dir(), 'pkg');
        copy($response->baseResponse->getFile()->getPathname(), $file);

        return $file;
    }

    private function import(User $admin, string $file, array $options = [])
    {
        return $this->actingAs($admin)->post('/admin/templates/import', [
            'package' => new UploadedFile($file, 'package.zip', 'application/zip', null, true),
        ] + $options);
    }

    public function test_export_holds_every_value_files_plans_and_history(): void
    {
        $admin = $this->admin();
        [$root, $asset] = $this->family();

        $zip = new ZipArchive;
        $this->assertTrue($zip->open($this->exportZip($admin, $root)));
        $manifest = json_decode($zip->getFromName('deepshot.json'), true);

        $entry = $manifest['templates'][0];
        $this->assertSame(2, $manifest['version']);
        $this->assertSame(['eid-card', 'published', 7, 'festive'], [$entry['slug'], $entry['status'], $entry['sort'], $entry['category']]);
        $this->assertSame(['gold'], array_column($entry['plans'], 'slug'));
        $this->assertCount(2, $entry['history']);
        $this->assertSame('eid-card-green', $entry['variants'][0]['slug']);
        $this->assertSame(3, $manifest['categories'][0]['sort']);
        $this->assertSame(['templates' => 1, 'variants' => 1, 'history' => 2, 'files' => 1], $manifest['counts']);
        $this->assertNotFalse($zip->getFromName("assets/{$asset->id}.png"));
        $this->assertNotFalse($zip->getFromName('README.txt'));
    }

    public function test_import_on_another_site_brings_everything_back(): void
    {
        $admin = $this->admin();
        [$root, $asset] = $this->family();
        $file = $this->exportZip($admin, $root);

        // "Another site": the template and its file are gone
        Template::query()->delete();
        Storage::disk('local')->delete($asset->path);
        $asset->delete();

        $this->import($admin, $file, ['status' => 'keep'])->assertSessionHasNoErrors()->assertRedirect();

        $copy = Template::main()->where('slug', 'eid-card')->firstOrFail();
        $this->assertSame('published', $copy->status);
        $this->assertSame(7, (int) $copy->sort);
        $this->assertSame('festive', $copy->category->slug);
        $this->assertSame(['gold'], $copy->plans()->pluck('slug')->all());
        $this->assertSame(2, $copy->versions()->count());
        $this->assertSame('draft', $copy->variants()->first()->status);

        $newAsset = Asset::sole();
        $this->assertNotSame($asset->id, $newAsset->id);
        $this->assertSame((string) $newAsset->id, $copy->layers[0]['asset']);
        $this->assertSame((string) $newAsset->id, $copy->variants()->first()->layers[0]['asset']);
    }

    public function test_import_here_reuses_files_and_can_copy_skip_or_replace(): void
    {
        $admin = $this->admin();
        [$root] = $this->family();
        $file = $this->exportZip($admin, $root);

        // Copy (default): a second family, drafts, same file reused
        $this->import($admin, $file)->assertSessionHas('status', fn ($m) => str_contains($m, '1 file(s) already here were reused'));
        $this->assertSame(1, Asset::count());
        $copy = Template::main()->where('slug', '!=', 'eid-card')->sole();
        $this->assertSame('draft', $copy->status);

        // Skip
        $this->import($admin, $file, ['existing' => 'skip'])->assertSessionHas('status', fn ($m) => str_contains($m, 'Skipped 1'));
        $this->assertSame(2, Template::main()->count());

        // Replace: same template updated, old design kept in history, status untouched
        $root->update(['background' => '#000000', 'name' => 'Changed here']);
        $before = $root->versions()->count();
        $this->import($admin, $file, ['existing' => 'replace'])->assertSessionHasNoErrors();
        $root->refresh();
        $this->assertSame(['Eid Card', '#ffffff', 'published'], [$root->name, $root->background, $root->status]);
        $this->assertGreaterThan($before, $root->versions()->count());
        $this->assertSame(2, Template::main()->count());
        $this->assertSame(1, $root->variants()->count(), 'the variant was updated, not added again');
    }

    public function test_the_same_file_can_be_imported_again_and_again_under_new_names(): void
    {
        $admin = $this->admin();
        [$root] = $this->family();
        $file = $this->exportZip($admin, $root);

        $this->import($admin, $file, ['name' => 'Eid Card Blue'])->assertSessionHasNoErrors()
            ->assertSessionHas('status', fn ($m) => str_contains($m, 'Name: “Eid Card Blue”'));
        $this->import($admin, $file, ['name' => 'Eid Card Red', 'existing' => 'replace'])->assertSessionHasNoErrors();

        // No name typed: a free name is picked, never a second "Eid Card"
        $this->import($admin, $file)->assertSessionHasNoErrors();
        $this->import($admin, $file)->assertSessionHasNoErrors();

        $names = Template::main()->pluck('name')->sort()->values()->all();
        $this->assertSame(['Eid Card', 'Eid Card (2)', 'Eid Card (3)', 'Eid Card Blue', 'Eid Card Red'], $names);
        $this->assertCount(5, array_unique(Template::main()->pluck('slug')->all()));
        $this->assertSame('eid-card-blue', Template::main()->where('name', 'Eid Card Blue')->value('slug'));
        $this->assertSame(5, Template::whereNotNull('parent_id')->count(), 'each import brought its variant');
        $this->assertSame(1, Asset::count(), 'the picture is stored once');
        $this->assertSame('#ffffff', $root->fresh()->background, 'a typed name never replaces the one here');
    }

    public function test_a_name_already_used_is_refused_and_nothing_is_imported(): void
    {
        $admin = $this->admin();
        [$root] = $this->family();
        $file = $this->exportZip($admin, $root);

        $this->import($admin, $file, ['name' => '  eid CARD '])->assertSessionHasErrors(['package' => 'A template named “eid CARD” is already here. Type a different name.']);
        $this->assertSame(1, Template::main()->count());
        $this->assertSame(2, Template::count());
    }

    public function test_duplicate_asks_for_a_name_and_never_repeats_one(): void
    {
        $admin = $this->admin();
        [$root] = $this->family();
        $this->actingAs($admin);

        $this->post(route('admin.templates.duplicate', $root), ['name' => ''])->assertRedirect()
            ->assertSessionHas('status', 'Template copied as “Copy of Eid Card”.');
        $this->post(route('admin.templates.duplicate', $root))->assertRedirect();
        $this->post(route('admin.templates.duplicate', $root), ['name' => 'Eid Special'])->assertRedirect();
        $this->post(route('admin.templates.duplicate', $root), ['name' => 'eid special'])->assertSessionHasErrors('name');

        $this->assertSame(['Copy of Eid Card', 'Copy of Eid Card (2)', 'Eid Card', 'Eid Special'], Template::main()->pluck('name')->sort()->values()->all());
        $this->get(route('admin.templates.index'))->assertOk()->assertSee('data-ask-name', false)->assertSee('name="name"', false);
    }

    public function test_new_templates_and_renames_cannot_take_a_used_name(): void
    {
        $admin = $this->admin();
        [$root] = $this->family();
        $other = Template::create(['name' => 'Birthday', 'slug' => 'birthday', 'width' => 300, 'height' => 300, 'status' => 'draft', 'layers' => []]);
        $this->actingAs($admin);

        $this->post(route('admin.templates.store'), ['name' => 'Eid card', 'width' => 300, 'height' => 300])->assertSessionHasErrors('name');
        $this->assertSame(2, Template::main()->count());

        $design = ['width' => 300, 'height' => 300, 'background' => '#ffffff', 'fields' => [], 'layers' => []];
        $this->putJson(route('admin.templates.update', $other), ['name' => 'Eid Card', 'design' => $design])->assertStatus(422)
            ->assertJsonPath('message', 'Not saved: another template is already called “Eid Card”. Choose a different name.');
        $this->putJson(route('admin.templates.update', $other), ['name' => 'Birthday', 'design' => $design])->assertOk();
        $this->putJson(route('admin.templates.update', $other), ['name' => 'Birthday Party', 'design' => $design])->assertOk();
        $this->assertSame('Birthday Party', $other->fresh()->name);
    }

    private function badZip(array $files, array $manifest): string
    {
        $file = tempnam(sys_get_temp_dir(), 'bad');
        $zip = new ZipArchive;
        $zip->open($file, ZipArchive::OVERWRITE);
        foreach ($files as $name => $content) {
            $zip->addFromString($name, $content);
        }
        $zip->addFromString('deepshot.json', json_encode(['format' => 'deepshot-templates', 'version' => 2] + $manifest));
        $zip->close();

        return $file;
    }

    public function test_bad_files_in_a_package_are_dropped_and_designs_cleaned(): void
    {
        $admin = $this->admin();
        $file = $this->badZip(['assets/5.png' => "<?php echo 'not a picture'; ?>"], [
            'assets' => [['id' => 5, 'kind' => 'image', 'name' => 'x', 'file' => 'assets/5.png']],
            'templates' => [[
                'name' => '<script>alert(1)</script>Promo', 'slug' => 'promo', 'status' => 'published', 'width' => 300, 'height' => 300,
                'plans' => [['slug' => 'does-not-exist']],
                'layers' => [['type' => 'image', 'x' => 0, 'y' => 0, 'w' => 10, 'h' => 10, 'asset' => '5'], ['type' => 'script', 'code' => 'x']],
            ]],
        ]);

        $this->import($admin, $file)->assertSessionHasNoErrors();

        $template = Template::sole();
        $this->assertSame(0, Asset::count(), 'the fake picture (PHP code) was not saved');
        $this->assertSame('alert(1)Promo', $template->name);
        $this->assertSame('draft', $template->status);
        $this->assertCount(1, $template->layers);
        $this->assertSame('', $template->layers[0]['asset']);
        $this->assertFalse(Plan::where('slug', 'does-not-exist')->exists(), 'imports never create plans');
    }

    public function test_a_package_with_unsafe_file_names_is_refused_whole(): void
    {
        $admin = $this->admin();
        $file = $this->badZip(['../evil.php' => "<?php echo 'x';"], [
            'templates' => [['name' => 'Promo', 'width' => 300, 'height' => 300, 'layers' => []]],
        ]);

        $this->import($admin, $file)->assertSessionHasErrors('package');
        $this->assertSame(0, Template::count());
    }
    public function test_bulk_publish_unpublish_and_export_of_ticked_templates(): void
    {
        $admin = $this->admin();
        [$root] = $this->family();
        $other = Template::create(['name' => 'Other', 'slug' => 'other', 'width' => 100, 'height' => 100, 'status' => 'draft', 'background' => '#ffffff', 'fields' => [], 'layers' => []]);

        $this->actingAs($admin)->post('/admin/templates/bulk', ['action' => 'unpublish', 'ids' => [$root->id, $other->id]])->assertSessionHas('status');
        $this->assertSame(['draft', 'draft'], [$root->fresh()->status, $other->fresh()->status]);

        $this->post('/admin/templates/bulk', ['action' => 'publish', 'ids' => [$other->id]]);
        $this->assertSame('published', $other->fresh()->status);

        $response = $this->post('/admin/templates/bulk', ['action' => 'export', 'ids' => [$root->id, $other->id]])->assertOk();
        $zip = new ZipArchive;
        $zip->open($response->baseResponse->getFile()->getPathname());
        $this->assertEqualsCanonicalizing(['eid-card', 'other'], array_column(json_decode($zip->getFromName('deepshot.json'), true)['templates'], 'slug'));

        $this->post('/admin/templates/bulk', ['action' => 'publish', 'ids' => []])->assertSessionHasErrors('ids');
    }

    public function test_full_export_carries_brand_colours_and_users_cannot_use_any_of_it(): void
    {
        $admin = $this->admin();
        [$root] = $this->family();
        Settings::save(['editor.palette' => json_encode(['#112233'])]);

        $json = $this->actingAs($admin)->get('/admin/templates/export?format=json')->assertOk()->json();
        $this->assertSame(['#112233'], $json['brand']['palette']);

        $user = $this->admin('user');
        $this->actingAs($user)->get("/admin/templates/{$root->id}/export")->assertNotFound();
        $this->actingAs($user)->post('/admin/templates/bulk', ['action' => 'publish', 'ids' => [$root->id]])->assertNotFound();
        $this->actingAs($user)->post('/admin/templates/import', [])->assertNotFound();
    }
}
