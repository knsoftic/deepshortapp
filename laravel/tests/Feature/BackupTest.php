<?php

namespace Tests\Feature;

use App\Http\Middleware\EnsureDeviceSession;
use App\Models\User;
use App\Services\Backups;
use App\Support\Admins;
use App\Support\Settings;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Foundation\Http\Middleware\ValidateCsrfToken;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

/** Admin → Backups: daily database copies only the main admin can see, download or delete. */
class BackupTest extends TestCase
{
    use RefreshDatabase;

    private User $owner;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutMiddleware([EnsureDeviceSession::class, ValidateCsrfToken::class]);
        config(['hashing.argon.memory' => 1024, 'hashing.argon.time' => 1]);
        Storage::fake('local');
        Admins::forget();
        $this->owner = $this->user('Owner', '+923001110001', 'admin');
        Admins::setOwner($this->owner);
    }

    private function user(string $name, string $whatsapp, string $role = 'user'): User
    {
        return User::forceCreate(['name' => $name, 'whatsapp' => $whatsapp, 'password' => 'Secret-Pass-123', 'role' => $role, 'status' => 'active']);
    }

    private function sql(string $name): string
    {
        return (string) gzdecode(file_get_contents(Backups::path($name)));
    }

    public function test_a_backup_holds_every_table_and_its_rows_but_not_temporary_data(): void
    {
        $this->user("Ali O'Brien", '+923001110002');
        DB::table('sessions')->insert(['id' => 'secret-session', 'payload' => 'x', 'last_activity' => time()]);

        $name = Backups::run();
        $sql = $this->sql($name);

        $this->assertMatchesRegularExpression('/^deepshot-db-\d{4}-\d{2}-\d{2}-\d{6}\.sql\.gz$/', $name);
        $this->assertStringContainsString('CREATE TABLE "users"', $sql);
        $this->assertStringContainsString("'Ali O''Brien'", $sql);
        $this->assertStringContainsString('+923001110002', $sql);
        $this->assertStringContainsString('CREATE TABLE "sessions"', $sql);
        $this->assertStringNotContainsString('secret-session', $sql);
        $this->assertStringEndsWith("-- Backup complete\n", $sql);
        $this->assertNotSame('', Settings::raw('backup.last_at'));
        $this->assertSame([], glob(Backups::dir().'/.*.part') ?: []);
    }

    public function test_only_the_newest_backups_are_kept(): void
    {
        foreach (range(1, 5) as $i) {
            $this->travel(1)->minutes();
            Backups::run();
        }
        $this->assertCount(5, Backups::list());

        $this->actingAs($this->owner)
            ->put(route('admin.backups.settings'), ['enabled' => '1', 'keep' => 3, 'time' => '21:00'])
            ->assertRedirect()->assertSessionHas('status');

        $this->assertCount(3, Backups::list());
        $this->assertSame(['1', '3', '21:00'], [Settings::raw('backup.enabled'), Settings::raw('backup.keep'), Backups::time()]);
    }

    public function test_the_main_admin_can_back_up_download_and_delete(): void
    {
        $this->actingAs($this->owner)->get(route('admin.backups.index'))->assertOk()->assertSee('No backups yet');
        $this->post(route('admin.backups.store'))->assertRedirect()->assertSessionHas('status');

        $name = Backups::list()[0]['name'];
        $this->assertStringEndsWith('-manual.sql.gz', $name);
        $this->get(route('admin.backups.index'))->assertOk()->assertSee($name)->assertSee('made by hand');

        $download = $this->get(route('admin.backups.download', $name))->assertOk();
        $this->assertStringContainsString('no-store', (string) $download->headers->get('Cache-Control'));
        $this->assertStringContainsString('attachment', (string) $download->headers->get('Content-Disposition'));

        $this->delete(route('admin.backups.destroy', $name))->assertRedirect();
        $this->assertSame([], Backups::list());
    }

    public function test_other_admins_and_users_cannot_reach_backups(): void
    {
        $name = Backups::run();
        $admin = $this->user('Helper', '+923001110003', 'admin');
        $user = $this->user('User', '+923001110004');

        foreach ([$admin, $user] as $who) {
            $this->actingAs($who);
            $this->get(route('admin.backups.index'))->assertNotFound();
            $this->get(route('admin.backups.download', $name))->assertNotFound();
            $this->post(route('admin.backups.store'))->assertNotFound();
            $this->delete(route('admin.backups.destroy', $name))->assertNotFound();
            $this->delete(route('admin.backups.destroy-many'), ['names' => [$name]])->assertNotFound();
        }
        $this->actingAs($admin)->get(route('admin.dashboard'))->assertOk()->assertDontSee(route('admin.backups.index'));
        $this->actingAs($this->owner)->get(route('admin.dashboard'))->assertOk()->assertSee(route('admin.backups.index'));

        $this->assertCount(1, Backups::list());
    }

    public function test_several_ticked_backups_are_deleted_together(): void
    {
        $names = [];
        foreach (range(1, 4) as $i) {
            $this->travel(1)->minutes();
            $names[] = Backups::run();
        }
        Storage::disk('local')->put('keep-me.txt', 'x');

        $this->actingAs($this->owner)->get(route('admin.backups.index'))->assertOk()
            ->assertSee('Delete selected')->assertSee('data-bulk-item', false);

        $this->delete(route('admin.backups.destroy-many'), ['names' => [$names[0], $names[2], '../keep-me.txt']])
            ->assertRedirect()->assertSessionHas('status', 'Deleted 2 backups.');

        $this->assertEqualsCanonicalizing([$names[1], $names[3]], array_column(Backups::list(), 'name'));
        Storage::disk('local')->assertExists('keep-me.txt');

        $this->delete(route('admin.backups.destroy-many'), [])->assertSessionHasErrors('names');
    }

    public function test_the_dashboard_tells_the_main_admin_how_backups_are_doing(): void
    {
        $this->actingAs($this->owner)->get(route('admin.dashboard'))->assertOk()->assertSee('No database backup yet');

        Backups::run();
        $this->get(route('admin.dashboard'))->assertOk()->assertSee('1 database backup saved');

        $this->travel(1)->minutes();
        Settings::save(['backup.last_error' => 'disk full', 'backup.last_error_at' => (string) now()->timestamp]);
        $this->get(route('admin.dashboard'))->assertOk()->assertSee('The last database backup failed');
    }

    public function test_names_outside_the_backup_folder_are_refused(): void
    {
        Storage::disk('local')->put('secret.txt', 'x');
        $this->actingAs($this->owner);

        foreach (['..%2Fsecret.txt', 'secret.txt', 'deepshot-db-2026-01-01-000000.sql.gz'] as $bad) {
            $this->get('/admin/backups/'.$bad)->assertNotFound();
        }
        $this->assertNull(Backups::path('../secret.txt'));
        $this->assertFalse(Backups::delete('../secret.txt'));
        Storage::disk('local')->assertExists('secret.txt');
    }

    public function test_the_daily_backup_is_scheduled_and_can_be_turned_off(): void
    {
        $event = collect(app(Schedule::class)->events())->first(fn ($e) => $e->description === 'db-backup');
        $this->assertNotNull($event);
        $this->assertSame('0 22 * * *', $event->expression);
        $this->assertTrue($event->filtersPass($this->app));

        Settings::save(['backup.enabled' => '0']);
        $this->assertFalse($event->filtersPass($this->app));
    }
    public function test_files_backup_zips_uploads_but_not_backups_or_cache(): void
    {
        Storage::disk('local')->put('assets/images/logo.png', 'png-bytes');
        Storage::disk('local')->put('chat/5/voice.webm', 'voice');
        Storage::disk('local')->put('cache/render/x.png', 'cache');
        Backups::run();

        $this->actingAs($this->owner)->post(route('admin.backups.files'))->assertSessionHasNoErrors();
        $files = array_values(array_filter(Backups::list(), fn ($b) => $b['kind'] === 'files'));
        $this->assertCount(1, $files);
        $zip = new \ZipArchive;
        $zip->open(Backups::path($files[0]['name']));
        $names = array_map(fn ($i) => $zip->getNameIndex($i), range(0, $zip->numFiles - 1));
        $zip->close();
        $this->assertContains('assets/images/logo.png', $names);
        $this->assertContains('chat/5/voice.webm', $names);
        $this->assertEmpty(array_filter($names, fn ($n) => str_starts_with($n, 'backups/') || str_starts_with($n, 'cache/')));
        $this->actingAs($this->owner)->get(route('admin.backups.download', $files[0]['name']))->assertOk()->assertHeader('Content-Type', 'application/zip');

        // Only the newest two files backups stay; database backups are counted on their own
        $this->travel(1)->minutes();
        Backups::runFiles();
        $this->travel(1)->minutes();
        Backups::runFiles();
        $this->assertCount(Backups::FILES_KEEP, array_filter(Backups::list(), fn ($b) => $b['kind'] === 'files'));
        $this->assertCount(1, array_filter(Backups::list(), fn ($b) => $b['kind'] === 'db'));

        $admin = $this->user('Helper', '+923001110009', 'admin');
        $this->actingAs($admin)->post(route('admin.backups.files'))->assertNotFound();
    }

    public function test_backups_are_copied_off_site_signed_locked_and_pruned(): void
    {
        \Illuminate\Support\Facades\Http::fake(['s3.us-west-004.backblazeb2.com/*' => \Illuminate\Support\Facades\Http::response('', 200)]);
        \App\Services\OffsiteBackup::save(['on' => 1, 'provider' => 'b2', 'endpoint' => 'https://s3.us-west-004.backblazeb2.com', 'bucket' => 'my-backups', 'key_id' => '0041234abcd', 'secret' => 'K004secret', 'prefix' => 'site one', 'keep' => 7, 'password' => 'Very-Long-Pass-1']);
        $this->assertSame('site-one', \App\Services\OffsiteBackup::config()['prefix']);
        $this->assertNotSame('K004secret', Settings::raw('offsite.secret'), 'kept encrypted');

        $name = Backups::run();

        \Illuminate\Support\Facades\Http::assertSent(function ($request) use ($name) {
            if ($request->method() !== 'PUT' || $request->url() !== 'https://s3.us-west-004.backblazeb2.com/my-backups/site-one/'.$name.'.zip') {
                return false;
            }
            $this->assertMatchesRegularExpression('#^AWS4-HMAC-SHA256 Credential=0041234abcd/\d{8}/us-west-004/s3/aws4_request, SignedHeaders=host;x-amz-content-sha256;x-amz-date, Signature=[0-9a-f]{64}$#', $request->header('Authorization')[0]);
            $body = $request->body();
            $this->assertSame(hash('sha256', $body), $request->header('x-amz-content-sha256')[0]);

            // The copy is a password-locked zip: unreadable without the password
            $tmp = tempnam(sys_get_temp_dir(), 'zt');
            file_put_contents($tmp, $body);
            $zip = new \ZipArchive;
            $zip->open($tmp);
            $this->assertSame(\ZipArchive::EM_AES_256, $zip->statIndex(0)['encryption_method']);
            $this->assertFalse($zip->getFromIndex(0));
            $zip->setPassword('Very-Long-Pass-1');
            $this->assertStringContainsString('-- Backup complete', (string) gzdecode($zip->getFromIndex(0)));
            $zip->close();
            @unlink($tmp);

            return true;
        });
        $this->assertSame($name.'.zip', Settings::raw('offsite.last_name'));

        // Only the newest 7 database copies stay off-site
        foreach (range(1, 8) as $i) {
            $this->travel(1)->hours();
            Backups::run();
        }
        \Illuminate\Support\Facades\Http::assertSentCount(9 + 2);
        $this->assertCount(7, \App\Services\OffsiteBackup::uploaded());
        \Illuminate\Support\Facades\Http::assertSent(fn ($request) => $request->method() === 'DELETE' && $request->url() === 'https://s3.us-west-004.backblazeb2.com/my-backups/site-one/'.$name.'.zip');
    }

    public function test_a_failed_upload_keeps_the_backup_and_shows_why(): void
    {
        \Illuminate\Support\Facades\Http::fake(['*' => \Illuminate\Support\Facades\Http::response('<Error><Code>SignatureDoesNotMatch</Code></Error>', 403)]);
        \App\Services\OffsiteBackup::save(['on' => 1, 'provider' => 'r2', 'endpoint' => 'https://abc.r2.cloudflarestorage.com', 'bucket' => 'b1', 'key_id' => 'id1', 'secret' => 'wrong', 'keep' => 30]);

        $name = Backups::run();
        $this->assertNotNull(Backups::path($name));
        $this->assertStringContainsString('secret key does not match', Settings::raw('offsite.last_error'));
        $this->actingAs($this->owner)->get(route('admin.backups.index'))->assertSee('The last off-site copy');
        $this->actingAs($this->owner)->post(route('admin.backups.offsite-test'))->assertSessionHasErrors('offsite');
    }

    public function test_off_site_settings_refuse_unsafe_addresses_and_hide_secrets(): void
    {
        $base = ['provider' => 'other', 'bucket' => 'my-bucket', 'key_id' => 'KEY1', 'secret' => 's3cr3t-value', 'keep' => 30];
        foreach (['http://93.184.216.34', 'https://127.0.0.1', 'https://10.0.0.8', 'https://192.168.1.10', 'https://localhost', 'https://93.184.216.34/folder'] as $endpoint) {
            $this->actingAs($this->owner)->put(route('admin.backups.offsite'), $base + ['endpoint' => $endpoint])->assertSessionHasErrors('endpoint');
        }
        $this->assertSame('', Settings::raw('offsite.endpoint'));

        $this->actingAs($this->owner)->put(route('admin.backups.offsite'), $base + ['endpoint' => 'https://93.184.216.34', 'on' => 1])->assertSessionHasNoErrors();
        $this->assertTrue(\App\Services\OffsiteBackup::on());
        $this->actingAs($this->owner)->get(route('admin.backups.index'))->assertOk()->assertDontSee('s3cr3t-value')->assertSee('Saved — type only to change it');

        // Saving again without typing the secret keeps it
        $this->actingAs($this->owner)->put(route('admin.backups.offsite'), array_diff_key($base, ['secret' => 1]) + ['endpoint' => 'https://93.184.216.34'])->assertSessionHasNoErrors();
        $this->assertSame('s3cr3t-value', \App\Services\OffsiteBackup::secret());

        $helper = $this->user('Helper', '+923001110008', 'admin');
        $this->actingAs($helper)->put(route('admin.backups.offsite'), $base + ['endpoint' => 'https://93.184.216.34'])->assertNotFound();
    }
}