<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Member;
use App\Models\MemberNote;
use App\Models\Ministry;
use App\Models\Service;
use App\Models\Title;
use App\Models\User;
use App\Support\Areas;
use App\Support\DigitalAddress;
use App\Support\MemberPhoto;
use App\Support\PhoneNumber;
use App\Support\Relatives;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpFoundation\BinaryFileResponse;

class MemberController extends Controller
{
    /**
     * Create or update a member by id. Phones make the id themselves (it may have been
     * created offline), so sending the same change twice is harmless.
     */
    public function upsert(Request $request, string $id): JsonResponse
    {
        $user = $request->user();
        $existing = Member::withTrashed()->find($id);

        // Adding someone and changing someone are separate switches for ministry leaders.
        Gate::authorize($existing ? 'edit_members' : 'add_members');
        if ($existing && ! $user->canSeeMember($existing->id)) {
            abort(403, "This person isn't in a ministry you lead.");
        }

        $data = $request->validate([
            'title_id' => ['nullable', 'integer'],
            'first_name' => ['required', 'string', 'max:80'],
            'last_name' => ['required', 'string', 'max:80'],
            'gender' => ['required', Rule::in(array_keys(config('nachal.genders')))],
            // A full date, or "--12-25" when only the day and month are known.
            'date_of_birth' => ['nullable', 'string', function (string $attribute, mixed $value, \Closure $fail) {
                if (preg_match('/^--(\d{2})-(\d{2})$/', $value, $m)) {
                    // 29 February is a real birthday; 2000 was a leap year.
                    if (! checkdate((int) $m[1], (int) $m[2], 2000)) {
                        $fail("That isn't a real day of the year.");
                    }

                    return;
                }
                $date = \DateTimeImmutable::createFromFormat('!Y-m-d', $value);
                if (! $date || $date->format('Y-m-d') !== $value) {
                    $fail("That isn't a real date.");
                } elseif ($value > now()->toDateString()) {
                    $fail('The date of birth cannot be in the future.');
                } elseif ($value <= '1900-01-01') {
                    $fail('Check the year of birth.');
                }
            }],
            'area_id' => ['nullable', 'integer'],
            'directions' => ['nullable', 'string', 'max:300'],
            'digital_address' => ['nullable', 'string', 'max:20'],
            // Sent instead of area_id by phones on an older version of the app, which typed the place.
            'location' => ['nullable', 'string', 'max:120'],
            'phone' => ['nullable', 'string', 'max:30'],
            'email' => ['nullable', 'email', 'max:120'],
            'ministry_ids' => ['nullable', 'array'],
            'ministry_ids.*' => ['integer'],
            // Sent only when changed on the phone, so an edit elsewhere can't undo them.
            'services_sent' => ['nullable', 'boolean'],
            'service_ids' => ['nullable', 'array'],
            'service_ids.*' => ['integer'],
            'relatives_sent' => ['nullable', 'boolean'],
            'relatives' => ['nullable', 'array', 'max:50'],
            'relatives.*.member_id' => ['required', 'uuid'],
            'relatives.*.kind' => ['required', Rule::in(Relatives::kinds())],
            'photo' => ['nullable', 'image', 'max:12288'],
            'remove_photo' => ['nullable', 'boolean'],
        ], [
            'photo.max' => 'That photo is larger than 12 MB. Choose a smaller one.',
            'email.email' => 'That doesn\'t look like an email address.',
            'directions.max' => 'Keep the directions to 300 characters or fewer.',
        ]);

        // Stored one way (+233241234567) however it was typed, so call and WhatsApp links work.
        $phone = null;
        if (filled($data['phone'] ?? null)) {
            $phone = PhoneNumber::normalize($data['phone']);
            if ($phone === null) {
                throw ValidationException::withMessages(['phone' => 'That doesn\'t look like a phone number. Type it like 0241234567.']);
            }
        }

        $digitalAddress = null;
        if (filled($data['digital_address'] ?? null)) {
            $digitalAddress = DigitalAddress::normalize($data['digital_address']);
            if ($digitalAddress === null) {
                throw ValidationException::withMessages(['digital_address' => "That doesn't look like a Ghana Post digital address. Type it like GA-123-4567."]);
            }
        }

        $member = $existing;
        $created = $member === null;

        // A leader changes only their own ministries: the person stays in any others as they were.
        $ministryIds = self::ministriesToKeep($user, $member, $data['ministry_ids'] ?? []);
        if ($created && ! $user->seesEveryone() && array_intersect($ministryIds, $user->ledMinistryIds()) === []) {
            throw ValidationException::withMessages([
                'ministry_ids' => 'Choose at least one of your ministries, so you can still see them.',
            ]);
        }

        $member = DB::transaction(function () use ($request, $data, $member, $id, $phone, $digitalAddress, $ministryIds, $user) {
            if ($member === null) {
                $member = new Member;
                $member->id = $id;
                $member->created_by = $request->user()->id;
            } elseif ($member->trashed()) {
                // Edited on a phone that was offline while someone else deleted them: keep the edit.
                $member->deleted_at = null;
            }

            $member->fill([
                'first_name' => trim($data['first_name']),
                'last_name' => trim($data['last_name']),
                'gender' => $data['gender'],
                'phone' => $phone,
                'email' => filled($data['email'] ?? null) ? strtolower(trim($data['email'])) : null,
            ]);
            $member->setBirthDate($data['date_of_birth'] ?? null);

            if ($request->hasFile('photo')) {
                $old = $member->photo_path;
                $stored = MemberPhoto::store($request->file('photo'), $id);
                $member->photo_path = $stored['path'];
                $member->photo_version = $stored['version'];
                DB::afterCommit(fn () => MemberPhoto::delete($old));
            } elseif ($request->boolean('remove_photo') && $member->photo_path) {
                $old = $member->photo_path;
                $member->photo_path = null;
                $member->photo_version = null;
                DB::afterCommit(fn () => MemberPhoto::delete($old));
            }

            // Only when sent: a change queued on a phone before titles existed leaves it alone.
            // A title deleted while the phone was offline is simply left off.
            if (array_key_exists('title_id', $data)) {
                $titleId = $data['title_id'];
                $member->title_id = $titleId && Title::whereKey($titleId)->exists() ? (int) $titleId : null;
            }

            // Where they live. Each part changes only when sent, so a change queued on an older
            // version of the app (which sent only the typed place) can't clear the others.
            if (array_key_exists('area_id', $data)) {
                // An area merged while the phone was offline leads to the area it went into.
                $area = Areas::resolve($data['area_id']);
                $member->area_id = $area?->id;
                $member->location = $area?->name;
            } elseif (array_key_exists('location', $data)) {
                $area = filled($data['location']) ? Areas::findOrCreate($data['location']) : null;
                $member->area_id = $area?->id;
                $member->location = $area?->name;
            }
            if (array_key_exists('directions', $data)) {
                $member->directions = filled($data['directions']) ? trim($data['directions']) : null;
            }
            if (array_key_exists('digital_address', $data)) {
                $member->digital_address = $digitalAddress;
            }

            // Always bump updated_at so a change to ministries alone still reaches other phones.
            $member->updated_by = $request->user()->id;
            $member->edited_at = now();
            $member->updated_at = now();
            $member->save();

            $member->ministries()->sync($ministryIds);

            // The services and churches they go to. Ones deleted while the phone was offline, and
            // churches with parts (each part has its own list), are left off.
            if ($request->boolean('services_sent')) {
                $member->services()->sync(
                    Service::whereIn('id', $data['service_ids'] ?? [])->whereDoesntHave('parts')->pluck('id')->all(),
                );
            }

            // Family links, kept in step on both sides. Only sent when they were changed, so an
            // edit of someone's address on one phone can't undo a link made on another.
            if ($request->boolean('relatives_sent')) {
                Relatives::sync($id, self::relativesToKeep($user, $id, $data['relatives'] ?? []));
            }

            return $member;
        });
        $user->forgetVisibleMembers();

        return response()->json(['member' => $member->fresh(['archivedBy'])->toSyncArray(viewer: $user)], $created ? 201 : 200);
    }

    /**
     * Take someone off the lists (they stopped coming, moved away, passed away…) without losing
     * anything about them. Sending it twice is harmless.
     */
    public function archive(Request $request, string $id): JsonResponse
    {
        Gate::authorize('archive_members');
        $data = $request->validate([
            'reason' => ['required', Rule::in(array_keys(config('nachal.archive_reasons')))],
            'note' => ['nullable', 'string', 'max:500'],
        ], [
            'reason.required' => 'Choose why they are being archived.',
        ]);

        $member = Member::find($id);
        if ($member === null) {
            // Deleted meanwhile: nothing left to archive, and the phone shouldn't keep retrying.
            return response()->json(['member' => null]);
        }

        if (! $member->isArchived()) {
            DB::transaction(function () use ($member, $data, $request) {
                $note = filled($data['note'] ?? null) ? trim($data['note']) : null;
                $member->forceFill([
                    'archived_at' => now(),
                    'archive_reason' => $data['reason'],
                    'archive_note' => $note,
                    'archived_by' => $request->user()->id,
                    'updated_at' => now(),
                ])->save();
                MemberNote::record($member, $request->user(), 'archived', config('nachal.archive_reasons.'.$data['reason']), $note);
            });
        }

        return response()->json(['member' => $member->fresh(['archivedBy'])->toSyncArray()]);
    }

    /** Bring an archived person back onto the lists. Sending it twice is harmless. */
    public function restore(Request $request, string $id): JsonResponse
    {
        Gate::authorize('archive_members');

        $member = Member::find($id);
        if ($member === null) {
            return response()->json(['member' => null]);
        }

        if ($member->isArchived()) {
            DB::transaction(function () use ($member, $request) {
                $member->forceFill([
                    'archived_at' => null,
                    'archive_reason' => null,
                    'archive_note' => null,
                    'archived_by' => null,
                    'updated_at' => now(),
                ])->save();
                MemberNote::record($member, $request->user(), 'restored');
            });
        }

        return response()->json(['member' => $member->fresh()->toSyncArray()]);
    }

    /**
     * The ministries someone ends up in. Ministries deleted while the phone was offline are
     * ignored. A leader only changes the ministries they lead; the rest stay as they were.
     *
     * @return list<int>
     */
    private static function ministriesToKeep(User $user, ?Member $member, array $submitted): array
    {
        $submitted = Ministry::whereIn('id', $submitted)->pluck('id')->map(fn ($id) => (int) $id)->all();
        if ($user->seesEveryone()) {
            return $submitted;
        }

        $led = $user->ledMinistryIds();
        $current = $member ? $member->ministries()->pluck('ministries.id')->map(fn ($id) => (int) $id)->all() : [];

        return array_values(array_unique([
            ...array_diff($current, $led),
            ...array_intersect($submitted, $led),
        ]));
    }

    /**
     * A leader's phone knows only the family links to people it can see, so links to anyone else
     * are kept as they were, and links it sends to people it can't see are ignored.
     */
    private static function relativesToKeep(User $user, string $memberId, array $submitted): array
    {
        if ($user->seesEveryone()) {
            return $submitted;
        }

        $hidden = collect(Relatives::forMembers(collect([$memberId]))->get($memberId, []))
            ->reject(fn (array $link) => $user->canSeeMember($link['member_id']));
        $mine = collect($submitted)->filter(fn (array $link) => $user->canSeeMember($link['member_id']));

        return $hidden->merge($mine)->values()->all();
    }

    public function destroy(string $id): Response
    {
        Gate::authorize('manage');

        // Already gone counts as success, so a retried delete does not get stuck.
        $member = Member::find($id);

        if ($member) {
            DB::transaction(function () use ($member) {
                Relatives::detachAll($member->id);
                $member->delete();
            });
        }

        return response()->noContent();
    }

    public function photo(Request $request, string $id): BinaryFileResponse
    {
        $member = Member::findOrFail($id);
        abort_unless($request->user()->canSeeMember($member->id), 404);
        $disk = Storage::disk(MemberPhoto::DISK);

        abort_unless($member->photo_path && $disk->exists($member->photo_path), 404);

        $response = response()->file($disk->path($member->photo_path), ['Content-Type' => 'image/jpeg']);

        // Private: photos are only for signed-in users, never shared caches.
        // The URL changes when the photo does, so the browser may keep it for good.
        $response->setPrivate();
        $response->setMaxAge(31536000);
        $response->headers->addCacheControlDirective('immutable');

        return $response;
    }
}
