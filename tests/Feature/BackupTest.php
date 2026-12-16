<?php

namespace Tests\Feature;

use App\Models\User;
use App\Support\Backups;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Process\PendingProcess;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Process;
use Illuminate\Support\Facades\Storage;
use PDO;
use Tests\TestCase;

class BackupTest extends TestCase
{
    use RefreshDatabase;

    /** @var list<string> */
    private array $dumpCommand = [];

    private string $loginSeen = '';

    private string $loginPath = '';

    private int $tarRuns = 0;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('local');
    }

    /** A MySQL database to copy, with a password full of symbols. The copying itself is faked. */
    private function useMysql(): void
    {
        config([
            'database.connections.church' => [
                'driver' => 'mysql', 'host' => 'localhost', 'port' => 3306, 'unix_socket' => '',
                'database' => 'church', 'username' => 'church', 'password' => 'pa"ss\\word#1!',
            ],
            'nachal.backup.connection' => 'church',
            'nachal.backup.dump_tool' => '/usr/bin/mariadb-dump',
        ]);
    }

    /** @param  'ok'|'refused'|'cut'  $dump */
    private function fakeTools(string $dump = 'ok'): void
    {
        Process::fake(function (PendingProcess $process) use ($dump) {
            $command = (array) $process->command;

            if (str_ends_with($command[0], 'mariadb-dump')) {
                $this->dumpCommand = $command;
                $this->loginPath = substr($command[1], strlen('--defaults-extra-file='));
                $this->loginSeen = (string) @file_get_contents($this->loginPath);

                if ($dump === 'refused') {
                    return Process::result(
                        errorOutput: "mariadb-dump: Got error: 1045: \"Access denied for user 'church'@'localhost' (using password: YES)\" when trying to connect",
                        exitCode: 2,
                    );
                }

                $into = substr((string) collect($command)->first(fn ($arg) => str_starts_with($arg, '--result-file=')), strlen('--result-file='));
                file_put_contents($into, "-- MariaDB dump\nCREATE TABLE members (id int);\n".($dump === 'cut' ? '' : "-- Dump completed on 2026-12-17  2:00:00\n"));

                return Process::result();
            }

            if ($command[0] === 'tar') {
                $this->tarRuns++;
                file_put_contents($process->path.'/'.$command[2], 'photos');

                return Process::result();
            }

            return Process::result(exitCode: 127);
        });
    }

    private function copies(string $kind = 'database'): array
    {
        return glob("{$this->backupFolder}/nachal-{$kind}-*.gz") ?: [];
    }

    private function oldCopy(int $daysAgo): string
    {
        File::ensureDirectoryExists($this->backupFolder);
        $file = $this->backupFolder.'/nachal-database-'.now()->subDays($daysAgo)->format('Y-m-d-His').'.sql.gz';
        file_put_contents($file, gzencode("-- Dump completed\n"));

        return $file;
    }

    public function test_the_nightly_backup_saves_a_complete_copy_of_the_database(): void
    {
        $this->useMysql();
        $this->fakeTools();

        $this->assertSame(0, Artisan::call('nachal:backup'));
        $this->assertStringContainsString('Saved a copy of the database', Artisan::output());

        $this->assertCount(1, $this->copies());
        $this->assertStringContainsString('-- Dump completed', gzdecode(file_get_contents($this->copies()[0])));
        $this->assertSame([], glob("{$this->backupFolder}/*.part"));

        $status = Backups::status();
        $this->assertNotNull($status['last_at']);
        $this->assertNull($status['error']);
    }

    public function test_the_password_is_read_from_a_private_file_never_from_the_command_line(): void
    {
        $this->useMysql();
        $this->fakeTools();

        Artisan::call('nachal:backup');

        $this->assertStringStartsWith('--defaults-extra-file=', $this->dumpCommand[1]);
        $this->assertStringNotContainsString('pa"ss', implode(' ', $this->dumpCommand));
        // Quoted so MariaDB reads the symbols exactly: " and \ get a backslash, and # isn't a comment.
        $this->assertStringContainsString('password="pa\"ss\\\\word#1!"', $this->loginSeen);
        $this->assertFileDoesNotExist($this->loginPath);
    }

    public function test_a_backup_the_database_refuses_is_noted_and_the_older_copies_are_kept(): void
    {
        $this->useMysql();
        $this->fakeTools('refused');
        $old = $this->oldCopy(40);

        $this->assertSame(1, Artisan::call('nachal:backup'));
        $this->assertStringContainsString("The database didn't allow the copy", Artisan::output());

        $this->assertFileExists($old);
        $this->assertCount(1, $this->copies());
        $status = Backups::status();
        $this->assertSame('database', $status['failed_part']);
        $this->assertStringContainsString('Access denied', $status['error']);
    }

    public function test_a_copy_that_stops_before_the_end_is_not_kept(): void
    {
        $this->useMysql();
        $this->fakeTools('cut');

        $this->assertSame(1, Artisan::call('nachal:backup'));
        $this->assertStringContainsString('stopped before the end', Artisan::output());
        $this->assertSame([], $this->copies());
        $this->assertSame([], glob("{$this->backupFolder}/*.part"));
    }

    public function test_the_next_good_backup_clears_the_warning(): void
    {
        $this->useMysql();
        $this->fakeTools('refused');
        Artisan::call('nachal:backup');
        $this->assertNotNull(Backups::status()['error']);

        $this->fakeTools();
        $this->assertSame(0, Artisan::call('nachal:backup'));
        $this->assertNull(Backups::status()['error']);
        $this->assertNull(Backups::status()['failed_at']);
    }

    public function test_old_copies_are_removed_only_after_a_new_one_has_worked(): void
    {
        $this->useMysql();
        $this->fakeTools();
        $tooOld = $this->oldCopy(31);
        $recent = $this->oldCopy(29);

        Artisan::call('nachal:backup');

        $this->assertFileDoesNotExist($tooOld);
        $this->assertFileExists($recent);
        $this->assertCount(2, $this->copies());
    }

    public function test_photos_are_copied_when_they_change_and_the_newest_four_copies_are_kept(): void
    {
        $this->useMysql();
        $this->fakeTools();
        Storage::disk('local')->put('members/ama.jpg', 'photo');

        Artisan::call('nachal:backup');
        $this->assertStringContainsString('and of 1 photo', Artisan::output());
        $this->assertSame(1, $this->tarRuns);

        // Nothing changed: the database is copied again, the photos aren't.
        $this->travel(1)->minutes();
        Artisan::call('nachal:backup');
        $this->assertStringContainsString("The photo hasn't changed", Artisan::output());
        $this->assertSame(1, $this->tarRuns);

        foreach (range(1, 5) as $i) {
            $this->travel(1)->minutes();
            Storage::disk('local')->put("members/new-{$i}.jpg", "photo {$i}");
            Artisan::call('nachal:backup');
        }
        $this->assertSame(6, $this->tarRuns);
        $this->assertCount(4, $this->copies('photos'));
        $this->assertSame(6, Backups::status()['photos']);
    }

    public function test_an_sqlite_database_is_copied_whole(): void
    {
        $file = storage_path('framework/testing/church-'.uniqid().'.sqlite');
        touch($file);
        config([
            'database.connections.church_file' => ['driver' => 'sqlite', 'database' => $file, 'prefix' => '', 'foreign_key_constraints' => true],
            'nachal.backup.connection' => 'church_file',
        ]);
        DB::connection('church_file')->statement('create table members (name text)');
        DB::connection('church_file')->table('members')->insert(['name' => 'Ama Owusu']);

        $this->assertSame(0, Artisan::call('nachal:backup'));

        $restored = "{$file}.restored";
        file_put_contents($restored, gzdecode(file_get_contents($this->copies()[0])));
        $pdo = new PDO("sqlite:{$restored}");
        $this->assertSame('Ama Owusu', $pdo->query('select name from members')->fetchColumn());

        $pdo = null;
        DB::purge('church_file');
        @unlink($restored);
        @unlink($file);
    }

    public function test_only_administrators_are_told_about_backups(): void
    {
        $admin = User::factory()->create(['role' => 'admin']);
        $this->actingAs($admin)->getJson('/api/sync')
            ->assertOk()
            ->assertJsonPath('backup.last_at', null)
            ->assertJsonPath('backup.time', '02:00')
            ->assertJsonPath('backup.keep_days', 30)
            ->assertJsonStructure(['backup' => ['since']]);

        $this->actingAs(User::factory()->create(['role' => 'worker', 'permissions' => ['manage_ministries']]))
            ->getJson('/api/sync')->assertOk()->assertJsonPath('backup', null);
        $this->actingAs(User::factory()->create(['role' => 'leader', 'permissions' => ['take_attendance']]))
            ->getJson('/api/sync')->assertOk()->assertJsonPath('backup', null);

        $this->useMysql();
        $this->fakeTools();
        Artisan::call('nachal:backup');
        $this->assertNotNull($this->actingAs($admin)->getJson('/api/sync')->json('backup.last_at'));
    }

    public function test_the_backup_runs_every_night(): void
    {
        $event = collect(app(Schedule::class)->events())->first(fn ($event) => str_contains((string) $event->command, 'nachal:backup'));

        $this->assertNotNull($event);
        $this->assertSame('0 2 * * *', $event->expression);
    }
}
