<?php

namespace Tests\Feature;

use App\Console\Commands\SendBirthdayTexts;
use App\Models\Member;
use App\Models\MemberNote;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;
use Tests\TestCase;

class ArchiveAndNotesTest extends TestCase
{
    use RefreshDatabase;

    private function admin(): User
    {
        return User::factory()->create(['role' => 'admin', 'name' => 'Pastor Admin']);
    }

    private function worker(array $permissions = [], string $name = 'Grace'): User
    {
        return User::factory()->create(['role' => 'worker', 'permissions' => $permissions, 'name' => $name]);
    }

    private function member(array $attributes = []): Member
    {
        return Member::create(['first_name' => 'Ama', 'last_name' => 'Mensah', 'gender' => 'female', ...$attributes]);
    }

    public function test_archiving_needs_its_own_permission(): void
    {
        $ama = $this->member();

        $this->actingAs($this->worker(['edit_members']))->postJson("/api/members/{$ama->id}/archive", ['reason' => 'moved'])
            ->assertForbidden()
            ->assertJsonPath('message', "You haven't been allowed to archive members. Ask an administrator.");

        $this->actingAs($this->worker(['archive_members'], 'Yaw'))->postJson("/api/members/{$ama->id}/archive", ['reason' => 'moved'])
            ->assertOk()
            ->assertJsonPath('member.archive_reason', 'moved')
            ->assertJsonPath('member.archived_by_name', 'Yaw');
    }

    public function test_archiving_keeps_everything_and_records_who_and_why(): void
    {
        $admin = $this->admin();
        $ama = $this->member(['phone' => '+233241110001']);

        $this->actingAs($admin)->postJson("/api/members/{$ama->id}/archive", ['reason' => 'died', 'note' => 'Funeral on 3 January'])
            ->assertOk()
            ->assertJsonPath('member.archive_reason', 'died')
            ->assertJsonPath('member.archive_note', 'Funeral on 3 January')
            ->assertJsonPath('member.phone', '+233241110001');

        $this->assertNotNull($ama->fresh()->archived_at);
        $this->assertDatabaseHas('member_notes', ['member_id' => $ama->id, 'kind' => 'archived', 'reason' => 'Passed away', 'body' => 'Funeral on 3 January']);

        // Phones get the archived person (to show under Archived), not a deletion.
        $this->actingAs($admin)->getJson('/api/sync')
            ->assertJsonPath('members.0.id', $ama->id)
            ->assertJsonPath('members.0.archive_reason', 'died')
            ->assertJsonPath('options.archive_reasons.died', 'Passed away');
    }

    public function test_archiving_twice_or_bringing_back_twice_is_harmless(): void
    {
        $admin = $this->admin();
        $ama = $this->member();

        $this->actingAs($admin)->postJson("/api/members/{$ama->id}/archive", ['reason' => 'stopped'])->assertOk();
        $this->actingAs($admin)->postJson("/api/members/{$ama->id}/archive", ['reason' => 'moved'])
            ->assertOk()
            ->assertJsonPath('member.archive_reason', 'stopped');
        $this->assertSame(1, MemberNote::where('kind', 'archived')->count());

        $this->actingAs($admin)->deleteJson("/api/members/{$ama->id}/archive")->assertOk()->assertJsonPath('member.archived_at', null);
        $this->actingAs($admin)->deleteJson("/api/members/{$ama->id}/archive")->assertOk();
        $this->assertSame(1, MemberNote::where('kind', 'restored')->count());
        $this->assertNull($ama->fresh()->archive_reason);
    }

    public function test_archiving_needs_a_known_reason_and_a_deleted_member_does_not_get_stuck(): void
    {
        $admin = $this->admin();
        $ama = $this->member();

        $this->actingAs($admin)->postJson("/api/members/{$ama->id}/archive", ['reason' => 'bored'])->assertUnprocessable();
        $this->actingAs($admin)->postJson("/api/members/{$ama->id}/archive", [])
            ->assertUnprocessable()
            ->assertJsonPath('errors.reason.0', 'Choose why they are being archived.');

        $ama->delete();
        $this->actingAs($admin)->postJson("/api/members/{$ama->id}/archive", ['reason' => 'moved'])
            ->assertOk()
            ->assertJsonPath('member', null);
    }

    public function test_archived_people_get_no_texts_and_no_birthday_texts(): void
    {
        $date = Carbon::parse('2026-03-14');
        $ama = $this->member(['phone' => '+233241110001', 'date_of_birth' => '1990-03-14']);
        $kofi = $this->member(['first_name' => 'Kofi', 'gender' => 'male', 'phone' => '+233241110002', 'date_of_birth' => '1985-03-14']);
        $kofi->forceFill(['archived_at' => now(), 'archive_reason' => 'died'])->save();

        $this->assertSame([$ama->id], SendBirthdayTexts::birthdaysOn($date)->pluck('id')->all());

        config(['services.smsonlinegh.key' => 'test-key']);
        $this->actingAs($this->admin())->postJson('/api/messages/'.Str::uuid(), [
            'body' => 'Hello', 'member_ids' => [$kofi->id],
        ])->assertUnprocessable()->assertJsonPath('errors.member_ids.0', 'None of these people has a phone number in the directory.');
    }

    public function test_anyone_who_can_see_a_member_writes_a_note_and_everyone_reads_it(): void
    {
        $grace = $this->worker([], 'Grace');
        $ama = $this->member();
        $id = (string) Str::uuid();

        $this->actingAs($grace)->postJson("/api/notes/{$id}", [
            'member_id' => $ama->id, 'reason' => 'Sick', 'body' => 'Malaria, will come when better.', 'contacted_on' => now()->toDateString(),
        ])
            ->assertCreated()
            ->assertJsonPath('note.author_name', 'Grace')
            ->assertJsonPath('note.reason', 'Sick')
            ->assertJsonPath('note.confidential', false);

        // Sending the same note again (a retry from an offline phone) doesn't make a second one.
        $this->actingAs($grace)->postJson("/api/notes/{$id}", ['member_id' => $ama->id, 'reason' => 'Sick', 'body' => 'Malaria, will come when better.'])
            ->assertOk();
        $this->assertSame(1, MemberNote::count());

        $this->actingAs($this->worker([], 'Yaw'))->getJson('/api/sync')
            ->assertJsonCount(1, 'notes')
            ->assertJsonPath('notes.0.body', 'Malaria, will come when better.')
            ->assertJsonPath('options.note_reasons.0', 'Sick');
    }

    public function test_a_note_needs_a_reason_or_some_words_and_no_future_date(): void
    {
        $grace = $this->worker();
        $ama = $this->member();

        $this->actingAs($grace)->postJson('/api/notes/'.Str::uuid(), ['member_id' => $ama->id, 'reason' => ' ', 'body' => ''])
            ->assertUnprocessable()
            ->assertJsonPath('errors.body.0', 'Choose a reason or write what happened.');

        $this->actingAs($grace)->postJson('/api/notes/'.Str::uuid(), ['member_id' => $ama->id, 'reason' => 'Sick', 'contacted_on' => now()->addDay()->toDateString()])
            ->assertUnprocessable()
            ->assertJsonPath('errors.contacted_on.0', "The date can't be in the future.");
    }

    public function test_a_confidential_note_is_for_administrators_and_its_writer_only(): void
    {
        $admin = $this->admin();
        $grace = $this->worker([], 'Grace');
        $yaw = $this->worker([], 'Yaw');
        $ama = $this->member();

        $this->actingAs($grace)->postJson('/api/notes/'.Str::uuid(), [
            'member_id' => $ama->id, 'reason' => 'Family matters', 'body' => 'Private: marriage trouble.', 'confidential' => true,
        ])->assertCreated()->assertJsonPath('note.confidential', true);

        $this->actingAs($grace)->getJson('/api/sync')->assertJsonCount(1, 'notes');
        $this->actingAs($admin)->getJson('/api/sync')->assertJsonCount(1, 'notes');
        $this->actingAs($yaw)->getJson('/api/sync')->assertJsonCount(0, 'notes');
    }

    public function test_a_note_made_confidential_disappears_from_other_phones(): void
    {
        $grace = $this->worker([], 'Grace');
        $yaw = $this->worker([], 'Yaw');
        $ama = $this->member();
        $id = (string) Str::uuid();

        $this->actingAs($grace)->postJson("/api/notes/{$id}", ['member_id' => $ama->id, 'reason' => 'Bereaved'])->assertCreated();
        $since = now()->subSecond()->toIso8601String();

        $this->travel(5)->seconds();
        $this->actingAs($grace)->postJson("/api/notes/{$id}", ['member_id' => $ama->id, 'reason' => 'Bereaved', 'confidential' => true])->assertOk();

        // Yaw's phone already had it: it's told to remove it, without the words.
        $this->actingAs($yaw)->getJson('/api/sync?since='.urlencode($since))
            ->assertJsonCount(1, 'notes')
            ->assertJsonPath('notes.0.id', $id)
            ->assertJsonMissingPath('notes.0.reason')
            ->assertJsonPath('notes.0.deleted_at', fn ($v) => $v !== null);
    }

    public function test_only_the_writer_changes_a_note_and_the_writer_or_an_admin_removes_it(): void
    {
        $admin = $this->admin();
        $grace = $this->worker([], 'Grace');
        $yaw = $this->worker([], 'Yaw');
        $ama = $this->member();
        $id = (string) Str::uuid();

        $this->actingAs($grace)->postJson("/api/notes/{$id}", ['member_id' => $ama->id, 'reason' => 'Travelled'])->assertCreated();

        $this->actingAs($yaw)->postJson("/api/notes/{$id}", ['member_id' => $ama->id, 'reason' => 'Sick'])
            ->assertForbidden()
            ->assertJsonPath('message', 'Only the person who wrote a note can change it.');
        $this->actingAs($admin)->postJson("/api/notes/{$id}", ['member_id' => $ama->id, 'reason' => 'Sick'])->assertForbidden();

        $this->actingAs($yaw)->deleteJson("/api/notes/{$id}")->assertForbidden();
        $this->actingAs($admin)->deleteJson("/api/notes/{$id}")->assertNoContent();
        // Removing it again (a retry) is fine, and an edit queued offline gets "it's gone".
        $this->actingAs($grace)->deleteJson("/api/notes/{$id}")->assertNoContent();
        $this->actingAs($grace)->postJson("/api/notes/{$id}", ['member_id' => $ama->id, 'reason' => 'Sick'])
            ->assertOk()
            ->assertJsonPath('note.id', $id)
            ->assertJsonPath('note.deleted_at', fn ($v) => $v !== null);
    }

    public function test_the_apps_own_archive_entries_cannot_be_edited(): void
    {
        $admin = $this->admin();
        $ama = $this->member();
        $this->actingAs($admin)->postJson("/api/members/{$ama->id}/archive", ['reason' => 'moved'])->assertOk();
        $entry = MemberNote::where('kind', 'archived')->firstOrFail();

        $this->actingAs($admin)->postJson("/api/notes/{$entry->id}", ['member_id' => $ama->id, 'reason' => 'Changed'])->assertForbidden();
    }

    public function test_notes_about_a_deleted_member_are_not_sent(): void
    {
        $admin = $this->admin();
        $ama = $this->member();
        $this->actingAs($admin)->postJson('/api/notes/'.Str::uuid(), ['member_id' => $ama->id, 'reason' => 'Sick'])->assertCreated();

        $ama->delete();

        $this->actingAs($admin)->getJson('/api/sync')->assertJsonCount(0, 'notes');
        $this->actingAs($admin)->postJson('/api/notes/'.Str::uuid(), ['member_id' => $ama->id, 'reason' => 'Sick'])->assertNotFound();
    }
}
