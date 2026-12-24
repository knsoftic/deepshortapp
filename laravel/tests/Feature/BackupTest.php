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
}
