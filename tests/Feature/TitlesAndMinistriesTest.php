<?php

namespace Tests\Feature;

use App\Models\Member;
use App\Models\Ministry;
use App\Models\Title;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Tests\TestCase;

class TitlesAndMinistriesTest extends TestCase
{
    use RefreshDatabase;

    private function admin(): User
    {
        return User::factory()->create(['role' => 'admin']);
    }

    private function worker(array $permissions = []): User
    {
        return User::factory()->create(['role' => 'worker', 'permissions' => $permissions]);
    }

    private function reverend(): Title
    {
        return Title::where('name', 'Reverend')->firstOrFail();
    }

    public function test_the_church_titles_are_there_from_the_start_and_reach_phones(): void
    {
        $this->assertSame(
            [['Bishop', 'Bp.'], ['Reverend', 'Rev.'], ['Pastor', 'Ps.'], ['Minister Shepherd', 'MS']],
            Title::orderBy('id')->get()->map(fn (Title $t) => [$t->name, $t->short_name])->all(),
        );

        $this->actingAs($this->worker())->getJson('/api/sync')
            ->assertOk()
            ->assertJsonCount(4, 'titles')
            ->assertJsonPath('titles.1.name', 'Reverend')
            ->assertJsonPath('titles.1.short_name', 'Rev.');
    }

    public function test_a_member_can_be_given_a_title(): void
    {
        $id = (string) Str::uuid();
        $reverend = $this->reverend();

        $this->actingAs($this->admin())->postJson("/api/members/{$id}", [
            'title_id' => $reverend->id, 'first_name' => 'Kwame', 'last_name' => 'Mensah', 'gender' => 'male',
        ])->assertCreated()->assertJsonPath('member.title_id', $reverend->id);

        $this->assertSame('Rev. Kwame', Member::find($id)->greetingName());
    }

    public function test_a_change_queued_before_titles_existed_leaves_the_title_alone(): void
    {
        $id = (string) Str::uuid();
        $admin = $this->admin();
        $reverend = $this->reverend();
        $person = ['first_name' => 'Kwame', 'last_name' => 'Mensah', 'gender' => 'male'];

        $this->actingAs($admin)->postJson("/api/members/{$id}", ['title_id' => $reverend->id, ...$person])->assertCreated();
        // An older phone sends an edit without title_id at all.
        $this->actingAs($admin)->postJson("/api/members/{$id}", [...$person, 'location' => 'Kumasi'])
            ->assertOk()
            ->assertJsonPath('member.title_id', $reverend->id);
        // Sent empty on purpose: the title is taken off.
        $this->actingAs($admin)->postJson("/api/members/{$id}", ['title_id' => '', ...$person])
            ->assertOk()
            ->assertJsonPath('member.title_id', null);
    }

    public function test_a_title_deleted_while_a_phone_was_offline_is_left_off(): void
    {
        $id = (string) Str::uuid();
        $gone = Title::create(['name' => 'Deacon', 'short_name' => 'Dcn.']);
        $gone->delete();

        $this->actingAs($this->admin())->postJson("/api/members/{$id}", [
            'title_id' => $gone->id, 'first_name' => 'Kwame', 'last_name' => 'Mensah', 'gender' => 'male',
        ])->assertCreated()->assertJsonPath('member.title_id', null);
    }

    public function test_workers_need_permission_to_add_or_rename_ministries_and_titles(): void
    {
        $plain = $this->worker(['take_attendance']);
        $message = "You haven't been allowed to change ministries and titles. Ask an administrator.";

        $this->actingAs($plain)->postJson('/api/ministries', ['name' => 'Media'])
            ->assertForbidden()->assertJsonPath('message', $message);
        $this->actingAs($plain)->postJson('/api/titles', ['name' => 'Deacon'])
            ->assertForbidden()->assertJsonPath('message', $message);

        $allowed = $this->worker(['manage_ministries']);

        $ministryId = $this->actingAs($allowed)->postJson('/api/ministries', ['name' => 'Media'])->assertCreated()->json('ministry.id');
        $this->actingAs($allowed)->putJson("/api/ministries/{$ministryId}", ['name' => 'Media team'])
            ->assertOk()->assertJsonPath('ministry.name', 'Media team');

        $titleId = $this->actingAs($allowed)->postJson('/api/titles', ['name' => 'Deacon', 'short_name' => ' Dcn. '])
            ->assertCreated()->assertJsonPath('title.short_name', 'Dcn.')->json('title.id');
        $this->actingAs($allowed)->putJson("/api/titles/{$titleId}", ['name' => 'Deaconess', 'short_name' => ''])
            ->assertOk()->assertJsonPath('title.name', 'Deaconess')->assertJsonPath('title.short_name', null);
    }

    public function test_only_administrators_delete_ministries_and_titles(): void
    {
        $allowed = $this->worker(['manage_ministries']);
        $choir = Ministry::create(['name' => 'Choir']);
        $reverend = $this->reverend();

        $this->actingAs($allowed)->deleteJson("/api/ministries/{$choir->id}")->assertForbidden();
        $this->actingAs($allowed)->deleteJson("/api/titles/{$reverend->id}")->assertForbidden();

        $this->actingAs($this->admin())->deleteJson("/api/titles/{$reverend->id}")->assertNoContent();
        $this->assertSoftDeleted($reverend);
    }

    public function test_each_new_title_gets_the_colour_the_others_use_least(): void
    {
        $admin = $this->admin();

        // Bishop, Reverend, Pastor and Minister Shepherd wear colours 0 to 3, so the fifth is free.
        $this->actingAs($admin)->postJson('/api/titles', ['name' => 'Deacon'])->assertJsonPath('title.colour', 4);

        // Deleting Bishop frees its colour for the next one.
        $this->actingAs($admin)->deleteJson('/api/titles/'.Title::where('name', 'Bishop')->value('id'));
        $this->actingAs($admin)->postJson('/api/titles', ['name' => 'Elder'])->assertJsonPath('title.colour', 0);

        // Renaming keeps the colour.
        $reverend = $this->reverend();
        $this->actingAs($admin)->putJson("/api/titles/{$reverend->id}", ['name' => 'Very Reverend'])->assertJsonPath('title.colour', 1);
    }

    public function test_title_names_must_be_unique(): void
    {
        $this->actingAs($this->admin())->postJson('/api/titles', ['name' => 'Reverend'])
            ->assertUnprocessable()
            ->assertJsonPath('errors.name.0', 'There is already a title with that name.');
    }

    /** The starting titles were made moments ago with the test database; make them old news. */
    private function ageTheStartingTitles(): void
    {
        Title::query()->update(['updated_at' => now()->subDay()]);
    }

    public function test_deleting_a_title_keeps_its_people_and_tells_their_phones(): void
    {
        $this->ageTheStartingTitles();
        $reverend = $this->reverend();
        $kwame = Member::create(['first_name' => 'Kwame', 'last_name' => 'Mensah', 'gender' => 'male']);
        $kwame->forceFill(['title_id' => $reverend->id, 'updated_at' => now()->subDay()])->save();
        $since = now()->subMinute()->toIso8601String();

        $this->actingAs($this->admin())->deleteJson("/api/titles/{$reverend->id}")->assertNoContent();

        $this->assertNull($kwame->fresh()->title_id);
        $this->actingAs($this->worker())->getJson('/api/sync?since='.urlencode($since))
            ->assertJsonPath('members.0.id', $kwame->id)
            ->assertJsonPath('members.0.title_id', null)
            ->assertJsonPath('titles.0.id', $reverend->id)
            ->assertJsonPath('titles.0.deleted_at', fn ($at) => $at !== null);
    }

    public function test_renaming_a_title_tells_the_phones_of_the_people_who_hold_it(): void
    {
        $this->ageTheStartingTitles();
        $reverend = $this->reverend();
        $kwame = Member::create(['first_name' => 'Kwame', 'last_name' => 'Mensah', 'gender' => 'male']);
        $kwame->forceFill(['title_id' => $reverend->id, 'updated_at' => now()->subDay()])->save();
        $since = now()->subMinute()->toIso8601String();

        $this->actingAs($this->admin())->putJson("/api/titles/{$reverend->id}", ['name' => 'Reverend', 'short_name' => 'Revd.'])->assertOk();

        $this->actingAs($this->worker())->getJson('/api/sync?since='.urlencode($since))
            ->assertJsonPath('members.0.id', $kwame->id)
            ->assertJsonPath('titles.0.short_name', 'Revd.');
    }

    public function test_texts_greet_people_with_their_title(): void
    {
        config(['services.smsonlinegh.key' => 'test-key']);
        $kwame = Member::create(['first_name' => 'Kwame', 'last_name' => 'Mensah', 'gender' => 'male', 'phone' => '+233241110001']);
        $kwame->forceFill(['title_id' => $this->reverend()->id])->save();
        $ama = Member::create(['first_name' => 'Ama', 'last_name' => 'Mensah', 'gender' => 'female', 'phone' => '+233241110002']);

        Http::fake(['*' => Http::response(
            '<?xml version="1.0"?><response><handshake><id>0</id><label>HSHK</label></handshake><data><batch>b</batch><destinations>'
            .'<item><to>233241110001</to><id>a</id><status><id>2105</id></status></item>'
            .'<item><to>233241110002</to><id>b</id><status><id>2105</id></status></item></destinations></data></response>',
            200, ['Content-Type' => 'application/xml'],
        )]);

        $this->actingAs($this->worker(['send_messages']))->postJson('/api/messages/'.Str::uuid(), [
            'body' => 'Hello {name}, see you on Sunday.',
            'member_ids' => [$kwame->id, $ama->id],
            'audience' => 'Picked',
        ])->assertCreated();

        Http::assertSent(fn (Request $request) => str_contains($request->body(), '<value>Rev. Kwame</value>')
            && str_contains($request->body(), '<value>Ama</value>'));
    }
}
