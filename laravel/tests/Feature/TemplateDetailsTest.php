<?php

namespace Tests\Feature;

use App\Http\Middleware\EnsureDeviceSession;
use App\Models\Category;
use App\Models\Plan;
use App\Models\Template;
use App\Models\User;
use App\Rendering\TemplateFields;
use Illuminate\Foundation\Http\Middleware\ValidateCsrfToken;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

/** Template details, the variant manager, category pictures and the new input types. */
class TemplateDetailsTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutMiddleware([EnsureDeviceSession::class, ValidateCsrfToken::class]);
        config(['hashing.argon.memory' => 1024, 'hashing.argon.time' => 1]);
        Storage::fake('local');
    }

    private function user(string $role = 'admin'): User
    {
        static $n = 0;
        $n++;

        return User::forceCreate(['name' => 'Person '.$n, 'whatsapp' => '+92366'.str_pad((string) $n, 7, '0', STR_PAD_LEFT), 'password' => 'Secret-Pass-123', 'role' => $role, 'status' => 'active']);
    }

    private function family(): Template
    {
        $root = Template::create(['name' => 'Eid Card', 'slug' => 'eid-card', 'width' => 400, 'height' => 300, 'layers' => [], 'status' => 'draft']);
        $admin = $this->user();
        $this->actingAs($admin)->post(route('admin.templates.variant', $root));
        $this->actingAs($admin)->post(route('admin.templates.variant', $root));

        return $root->fresh();
    }

    public function test_details_page_saves_name_category_description_status_and_plans(): void
    {
        $root = $this->family();
        $admin = $this->user();
        $category = Category::forceCreate(['name' => 'Festive', 'slug' => 'festive', 'icon' => 'cake', 'tone' => 'violet', 'sort' => 1, 'is_active' => true]);
        $gold = Plan::forceCreate(['name' => 'Gold', 'slug' => 'gold', 'price' => 500, 'days' => 30, 'is_free' => false, 'is_active' => true, 'watermark' => false, 'features' => '[]', 'sort' => 1]);
        [$v1, $v2] = $root->variants()->get()->all();
        $this->assertSame(['Eid Card · Variant 1', 'Eid Card · Variant 2'], [$v1->name, $v2->name]);

        $this->actingAs($admin)->get(route('admin.templates.details', $root))->assertOk()->assertSee('Template details')->assertSee('Eid Card · Variant 2');
        $this->actingAs($this->user('user'))->get(route('admin.templates.details', $root))->assertNotFound();

        $this->actingAs($admin)->put(route('admin.templates.details.save', $root), [
            'name' => '  Eid   Mubarak ', 'description' => 'Gold wishes', 'category_id' => $category->id, 'status' => 'published',
            'plans_shown' => 1, 'plans' => [$gold->id],
            'variants' => [$v1->id => ['name' => 'Eid Card · Variant 1', 'status' => 'published'], $v2->id => ['name' => 'Green style', 'description' => 'Fresh', 'status' => 'draft']],
        ])->assertRedirect(route('admin.templates.details', $root))->assertSessionHasNoErrors();

        $root->refresh();
        $this->assertSame('Eid Mubarak', $root->name);
        $this->assertSame('Gold wishes', $root->description);
        $this->assertSame('published', $root->status);
        $this->assertSame([$gold->id], $root->plans()->pluck('plans.id')->all());
        $this->assertSame('Eid Mubarak · Variant 1', $v1->fresh()->name, 'variants named after the main template follow the new name');
        $this->assertSame('Green style', $v2->fresh()->name);
        $this->assertSame('Fresh', $v2->fresh()->description);
        $this->assertSame($category->id, $v2->fresh()->category_id);

        // No two names in one family, and no main name used twice
        Template::create(['name' => 'Birthday', 'slug' => 'birthday', 'width' => 10, 'height' => 10, 'layers' => []]);
        $this->actingAs($admin)->put(route('admin.templates.details.save', $root), ['name' => 'birthday', 'status' => 'draft'])->assertSessionHasErrors('name');
        $this->actingAs($admin)->put(route('admin.templates.details.save', $root), [
            'name' => 'Eid Mubarak', 'status' => 'draft',
            'variants' => [$v1->id => ['name' => 'Same', 'status' => 'draft'], $v2->id => ['name' => 'same', 'status' => 'draft']],
        ])->assertSessionHasErrors('variants');
        $this->assertSame('Green style', $v2->fresh()->name);

        // A variant renamed in the editor to a sibling's name is refused
        $this->actingAs($admin)->putJson(route('admin.templates.update', $v1), ['name' => 'GREEN STYLE', 'design' => ['width' => 400, 'height' => 300, 'background' => '#ffffff', 'fields' => [], 'layers' => []]])->assertStatus(422);
    }

    public function test_variants_can_be_reordered_deleted_and_get_free_names(): void
    {
        $root = $this->family();
        $admin = $this->user();
        [$v1, $v2] = $root->variants()->get()->all();

        $this->actingAs($admin)->post(route('admin.templates.move', $v2), ['direction' => 'up'])->assertRedirect();
        $this->assertSame([$v2->id, $v1->id], $root->variants()->pluck('id')->all());
        $this->actingAs($admin)->post(route('admin.templates.move', $root), ['direction' => 'up'])->assertNotFound();

        // Deleting from the details page comes back to it; from the editor (JSON) it opens the main template
        $this->actingAs($admin)->delete(route('admin.templates.destroy', $v1))->assertRedirect(route('admin.templates.details', $root).'#variants');
        $this->actingAs($admin)->deleteJson(route('admin.templates.destroy', $v2))->assertOk()->assertJson(['url' => route('admin.templates.edit', $root)]);
        $this->assertSame(0, $root->variants()->count());
        $this->assertNotNull($root->fresh(), 'deleting variants keeps the main template');

        // New variants never repeat a name that is still used
        $this->actingAs($admin)->post(route('admin.templates.variant', $root));
        $this->actingAs($admin)->post(route('admin.templates.variant', $root));
        $root->variants()->orderBy('id')->first()->delete();
        $this->actingAs($admin)->post(route('admin.templates.variant', $root));
        $names = $root->variants()->pluck('name')->all();
        $this->assertCount(2, $names);
        $this->assertSame(count($names), count(array_unique($names)));
    }

    public function test_categories_take_a_cleaned_picture_shown_to_users(): void
    {
        $admin = $this->user();
        $this->actingAs($admin)->post(route('admin.categories.store'), [
            'name' => 'Ramadan', 'subtitle' => 'Wishes for family', 'icon' => 'gift', 'tone' => 'gold', 'sort' => 1, 'is_active' => 1,
            'image' => UploadedFile::fake()->image('logo.png', 800, 600),
        ])->assertSessionHasNoErrors();

        $category = Category::where('slug', 'ramadan')->sole();
        $this->assertSame('Wishes for family', $category->subtitle);
        $this->assertMatchesRegularExpression('/^[A-Za-z0-9]{32}\.png$/', $category->image);
        $stored = Storage::disk('local')->path('category-images/'.$category->image);
        [$w, $h, $type] = getimagesize($stored);
        $this->assertSame([512, 384, IMAGETYPE_PNG], [$w, $h, $type], 'redrawn as PNG, at most 512 px');

        // Users see the card with the picture; the file comes only through the app
        $user = $this->user('user');
        $this->actingAs($user)->get('/')->assertOk()->assertSee('Wishes for family')->assertSee($category->imageUrl(), false);
        $this->actingAs($user)->get($category->imageUrl())->assertOk()->assertHeader('Content-Type', 'image/png');

        // A script dressed as a picture is refused
        $fake = UploadedFile::fake()->createWithContent('logo.png', '<?php echo "x"; ?>');
        $this->actingAs($admin)->put(route('admin.categories.update', $category), ['name' => 'Ramadan', 'icon' => 'gift', 'tone' => 'gold', 'is_active' => 1, 'image' => $fake])->assertSessionHasErrors('image');
        $this->assertNotNull($category->fresh()->image);

        // Hidden categories hide their picture from users; removing the picture deletes the file
        $category->update(['is_active' => false]);
        $this->actingAs($user)->get($category->imageUrl())->assertNotFound();
        $this->actingAs($admin)->put(route('admin.categories.update', $category), ['name' => 'Ramadan', 'icon' => 'gift', 'tone' => 'gold', 'remove_image' => 1])->assertSessionHasNoErrors();
        $this->assertNull($category->fresh()->image);
        $this->assertFileDoesNotExist($stored);
        $this->actingAs($admin)->put(route('admin.categories.update', $category), ['name' => 'Ramadan', 'icon' => 'not-an-icon', 'tone' => 'gold'])->assertSessionHasErrors('icon');
    }

    public function test_random_choice_and_time_inputs_are_cleaned_checked_and_formatted(): void
    {
        $fields = TemplateFields::clean([
            ['key' => 'amount', 'type' => 'random_number', 'from' => 5000, 'to' => 100, 'decimals' => 0, 'grouping' => true, 'prefix' => 'Rs '],
            ['key' => 'who', 'type' => 'random_name', 'names' => 'nope', 'style' => 'first'],
            ['key' => 'pick', 'type' => 'random_pick', 'options' => "Red\n\nRed\nBlue"],
            ['key' => 'size', 'type' => 'select', 'options' => ['S', 'M']],
            ['key' => 'at', 'type' => 'time', 'format' => 'H:i'],
            ['key' => 'n', 'type' => 'number', 'grouping' => true, 'decimals' => 2, 'suffix' => ' pcs'],
        ]);
        [$amount, $who, $pick, $size, $at, $n] = $fields;
        $this->assertSame([100.0, 5000.0], [(float) $amount['from'], (float) $amount['to']], 'a reversed range is put the right way round');
        $this->assertSame('pk_any', $who['names']);
        $this->assertSame(['Red', 'Blue'], $pick['options']);

        for ($i = 0; $i < 20; $i++) {
            $value = (float) TemplateFields::initial($amount);
            $this->assertTrue($value >= 100 && $value <= 5000);
            $this->assertContains(TemplateFields::initial($pick), ['Red', 'Blue']);
            $this->assertStringNotContainsString(' ', TemplateFields::initial($who), 'first name only');
        }

        $user = $this->user('user');
        [$values] = TemplateFields::resolve($fields, ['amount' => '2500', 'who' => 'Sara', 'pick' => 'Blue', 'size' => 'M', 'at' => '21:05', 'n' => '1234.5'], [], $user, true);
        $this->assertSame(['amount' => 'Rs 2,500', 'who' => 'Sara', 'pick' => 'Blue', 'size' => 'M', 'at' => '21:05', 'n' => '1,234.50 pcs'], $values);

        try {
            TemplateFields::resolve($fields, ['amount' => 'lots', 'pick' => 'Green', 'size' => 'XL', 'at' => '24:10'], [], $user, true);
            $this->fail('invalid values must be refused');
        } catch (\Illuminate\Validation\ValidationException $e) {
            $this->assertEqualsCanonicalizing(['values.amount', 'values.pick', 'values.size', 'values.at'], array_keys($e->errors()));
        }
    }

    public function test_users_get_random_values_with_a_roll_button(): void
    {
        $template = Template::create(['name' => 'Lucky', 'slug' => 'lucky', 'width' => 200, 'height' => 200, 'status' => 'published', 'layers' => [],
            'fields' => TemplateFields::clean([
                ['key' => 'ticket', 'label' => 'Ticket', 'type' => 'random_number', 'from' => 1000, 'to' => 9999],
                ['key' => 'who', 'label' => 'Winner', 'type' => 'random_name'],
                ['key' => 'prize', 'label' => 'Prize', 'type' => 'random_pick', 'options' => ['Cup', 'Bag']],
            ])]);
        $template->plans()->sync(Plan::pluck('id'));

        $page = $this->actingAs($this->user('user'))->get(route('studio.show', $template->slug))->assertOk();
        $page->assertSee('data-dice="number"', false)->assertSee('data-dice="name"', false)->assertSee('data-dice="pick"', false);
        preg_match('/name="values\[ticket\]" value="(\d+)"/', $page->getContent(), $m);
        $this->assertNotEmpty($m, 'the ticket starts with a random number');
        $this->assertTrue((int) $m[1] >= 1000 && (int) $m[1] <= 9999);
    }
    public function test_users_and_admins_pick_from_light_and_dark_themes(): void
    {
        $admin = $this->user();
        $user = $this->user('user');
        $this->actingAs($user)->get('/account')->assertOk()->assertSee('Black Gold VIP')->assertSee('Royal Purple');

        $this->actingAs($user)->put(route('account.theme'), ['theme' => 'gold'])->assertSessionHasNoErrors();
        $this->actingAs($user->fresh())->get('/')->assertSee('data-skin="gold" data-theme="dark"', false);
        $this->actingAs($user)->put(route('account.theme'), ['theme' => 'hacker'])->assertSessionHasErrors('theme');

        $this->actingAs($admin)->put('/admin/settings', ['theme__default' => 'emerald', 'theme__admin' => 'midnight', 'brand__name' => 'Deep Shot'])->assertSessionHasNoErrors();
        $this->actingAs($admin)->get('/admin')->assertSee('data-skin="midnight" data-theme="dark"', false);
        $this->actingAs($this->user('user'))->get('/')->assertSee('data-skin="emerald" data-theme="light"', false);

        // Users cannot pick when the admin turns the choice off
        \App\Support\Settings::save(['theme.user_choice' => '0']);
        $this->actingAs($user->fresh())->get('/')->assertSee('data-skin="emerald"', false);
        $this->actingAs($user)->put(route('account.theme'), ['theme' => 'rose'])->assertNotFound();
    }
    public function test_users_pick_their_own_random_time_range_and_options_show_six_picks(): void
    {
        [$at] = TemplateFields::clean([['key' => 'at', 'label' => 'Time', 'type' => 'random_time', 'time_from' => '09:10', 'time_to' => '09:50', 'format' => 'g:i A']]);
        for ($i = 0; $i < 30; $i++) {
            $this->assertMatchesRegularExpression('/^09:(1\d|[2-4]\d|50)$/', TemplateFields::initial($at));
        }
        // The user's own range wins; a range past midnight works; junk keeps the starting range
        $night = TemplateFields::withRange($at, ['from' => '23:55', 'to' => '00:05']);
        for ($i = 0; $i < 30; $i++) {
            $this->assertMatchesRegularExpression('/^(23:5[5-9]|00:0[0-5])$/', TemplateFields::random($night));
        }
        $this->assertSame(['09:10', '09:50'], array_values(array_intersect_key(TemplateFields::withRange($at, ['from' => '<b>', 'to' => '25:99']), ['time_from' => 1, 'time_to' => 1])));

        $user = $this->user('user');
        [$values] = TemplateFields::resolve([$at], ['at' => '15:25'], [], $user, true);
        $this->assertSame(['at' => '3:25 PM'], $values, 'any exact time the user sets is fine');
        try {
            TemplateFields::resolve([$at], ['at' => '24:10'], [], $user, true);
            $this->fail('a broken time must be refused');
        } catch (\Illuminate\Validation\ValidationException $e) {
            $this->assertArrayHasKey('values.at', $e->errors());
        }

        $template = Template::create(['name' => 'Clock', 'slug' => 'clock', 'width' => 200, 'height' => 200, 'status' => 'published', 'layers' => [],
            'fields' => TemplateFields::clean([
                ['key' => 'at', 'label' => 'Time', 'type' => 'random_time', 'time_from' => '09:10', 'time_to' => '09:50'],
                ['key' => 'name', 'label' => 'Name', 'type' => 'text'],
            ])]);
        $template->plans()->sync(Plan::pluck('id'));

        $this->actingAs($user)->get(route('studio.show', $template->slug))->assertOk()
            ->assertSee('data-dice="time"', false)->assertSee('name="ranges[at][from]" value="09:10"', false)->assertSee('data-options', false)->assertSee('Show 6 options');

        $json = $this->actingAs($user)->postJson(route('studio.options', $template->slug), ['values' => ['name' => 'Ali', 'at' => '09:30'], 'ranges' => ['at' => ['from' => '14:00', 'to' => '14:05']]])->assertOk()->json('options');
        $this->assertCount(6, $json);
        foreach ($json as $option) {
            $this->assertStringStartsWith('data:image/jpeg;base64,', $option['image']);
            $this->assertSame(['at'], array_keys($option['values']), 'only random inputs change');
            $this->assertTrue($option['values']['at'] >= '14:00' && $option['values']['at'] <= '14:05', 'options use the range the user chose');
        }

        // A template without random inputs has no options; the admin can switch the button off
        $plain = Template::create(['name' => 'Plain', 'slug' => 'plain', 'width' => 200, 'height' => 200, 'status' => 'published', 'layers' => [],
            'fields' => TemplateFields::clean([['key' => 'name', 'label' => 'Name', 'type' => 'text']])]);
        $plain->plans()->sync(Plan::pluck('id'));
        $this->actingAs($user)->postJson(route('studio.options', $plain->slug))->assertNotFound();
        \App\Support\Settings::save(['studio.options' => '0']);
        $this->actingAs($user)->get(route('studio.show', $template->slug))->assertOk()->assertDontSee('Show 6 options');
        $this->actingAs($user)->postJson(route('studio.options', $template->slug))->assertNotFound();
    }
    public function test_random_mobile_numbers_use_real_network_codes(): void
    {
        [$mobile] = TemplateFields::clean([['key' => 'mobile', 'label' => 'Mobile', 'type' => 'random_phone', 'networks' => ['jazz', 'zong', 'hack'], 'codes' => '0355, junk', 'phone_format' => 'dash', 'mask' => true]]);
        $this->assertSame(['jazz', 'zong'], $mobile['networks']);
        $this->assertSame(['0355'], $mobile['codes']);
        $allowed = array_merge(TemplateFields::NETWORKS['jazz'][1], TemplateFields::NETWORKS['zong'][1], ['0355']);
        for ($i = 0; $i < 40; $i++) {
            $value = TemplateFields::initial($mobile);
            $this->assertMatchesRegularExpression('/^03\d{2}[1-9]\d{6}$/', $value);
            $this->assertContains(substr($value, 0, 4), $allowed);
        }
        // The user picks one network
        $zong = TemplateFields::withRange($mobile, ['network' => 'zong']);
        for ($i = 0; $i < 20; $i++) {
            $this->assertContains(substr(TemplateFields::random($zong), 0, 4), TemplateFields::NETWORKS['zong'][1]);
        }
        $this->assertSame($mobile, TemplateFields::withRange($mobile, ['network' => 'telenor']), 'a network the admin did not allow is ignored');

        $user = $this->user('user');
        [$values] = TemplateFields::resolve([$mobile], ['mobile' => '+92 301 2345678'], [], $user, true);
        $this->assertSame(['mobile' => '0301-***5678'], $values, 'formatted and masked');
        [[$intl]] = [TemplateFields::clean([['key' => 'm', 'type' => 'random_phone', 'phone_format' => 'intl']])];
        $this->assertSame(['m' => '+92 345 1234567'], TemplateFields::resolve([$intl], ['m' => '03451234567'], [], $user, true)[0]);
        try {
            TemplateFields::resolve([$mobile], ['mobile' => '12345'], [], $user, true);
            $this->fail('not a mobile number');
        } catch (\Illuminate\Validation\ValidationException $e) {
            $this->assertArrayHasKey('values.mobile', $e->errors());
        }

        $template = Template::create(['name' => 'Call', 'slug' => 'call', 'width' => 200, 'height' => 200, 'status' => 'published', 'layers' => [], 'fields' => [$mobile]]);
        $template->plans()->sync(Plan::pluck('id'));
        $this->actingAs($user)->get(route('studio.show', $template->slug))->assertOk()
            ->assertSee('data-dice="phone"', false)->assertSee('name="ranges[mobile][network]"', false)->assertSee('Zong (0310–0319)');
        $json = $this->actingAs($user)->postJson(route('studio.options', $template->slug), ['ranges' => ['mobile' => ['network' => 'jazz']]])->assertOk()->json('options');
        foreach ($json as $option) {
            $this->assertContains(substr($option['values']['mobile'], 0, 4), TemplateFields::NETWORKS['jazz'][1]);
        }
    }
    public function test_users_set_amount_minimum_maximum_and_step_and_admin_can_hide_options(): void
    {
        [$amount] = TemplateFields::clean([['key' => 'amount', 'label' => 'Amount', 'type' => 'random_number', 'from' => 1000, 'to' => 2000, 'step' => 100, 'decimals' => 0]]);
        $this->assertSame(100.0, (float) $amount['step']);
        for ($i = 0; $i < 40; $i++) {
            $value = (int) TemplateFields::random($amount);
            $this->assertTrue($value >= 1000 && $value <= 2000 && $value % 100 === 0, "{$value} is in steps of 100");
        }
        $mine = TemplateFields::withRange($amount, ['from' => '5,000', 'to' => '2500', 'step' => '500']);
        for ($i = 0; $i < 30; $i++) {
            $this->assertContains((int) TemplateFields::random($mine), [2500, 3000, 3500, 4000, 4500, 5000]);
        }
        $this->assertSame(1.0, (float) TemplateFields::withRange($amount, ['step' => '-4'])['step'], 'a step is never below the smallest');

        $template = Template::create(['name' => 'Bill', 'slug' => 'bill', 'width' => 200, 'height' => 200, 'status' => 'published', 'layers' => [], 'fields' => [$amount]]);
        $template->plans()->sync(Plan::pluck('id'));
        $user = $this->user('user');
        $this->actingAs($user)->get(route('studio.show', $template->slug))->assertOk()
            ->assertSee('name="ranges[amount][step]" value="100"', false)->assertSee('Show 6 options');
        $json = $this->actingAs($user)->postJson(route('studio.options', $template->slug), ['ranges' => ['amount' => ['from' => '700', 'to' => '1000', 'step' => '150']]])->assertOk()->json('options');
        foreach ($json as $option) {
            $this->assertContains((int) $option['values']['amount'], [700, 850, 1000]);
        }

        // The admin hides the options for this one template
        $admin = $this->user();
        $this->actingAs($admin)->put(route('admin.templates.details.save', $template), ['name' => 'Bill', 'status' => 'published', 'options_shown' => '1', 'show_options' => '0'])->assertSessionHasNoErrors();
        $this->assertFalse($template->fresh()->show_options);
        $this->actingAs($user)->get(route('studio.show', $template->slug))->assertOk()->assertDontSee('Show 6 options');
        $this->actingAs($user)->postJson(route('studio.options', $template->slug))->assertNotFound();
    }
}
