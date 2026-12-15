<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Member;
use App\Models\Ministry;
use App\Models\Title;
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
        Gate::authorize('edit_members');

        $data = $request->validate([
            'title_id' => ['nullable', 'integer'],
            'first_name' => ['required', 'string', 'max:80'],
            'last_name' => ['required', 'string', 'max:80'],
            'gender' => ['required', Rule::in(array_keys(config('nachal.genders')))],
            'date_of_birth' => ['nullable', 'date_format:Y-m-d', 'before_or_equal:today', 'after:1900-01-01'],
            'location' => ['nullable', 'string', 'max:120'],
            'phone' => ['nullable', 'string', 'max:30'],
            'email' => ['nullable', 'email', 'max:120'],
            'ministry_ids' => ['nullable', 'array'],
            'ministry_ids.*' => ['integer'],
            'relatives_sent' => ['nullable', 'boolean'],
            'relatives' => ['nullable', 'array', 'max:50'],
            'relatives.*.member_id' => ['required', 'uuid'],
            'relatives.*.kind' => ['required', Rule::in(Relatives::kinds())],
            'photo' => ['nullable', 'image', 'max:12288'],
            'remove_photo' => ['nullable', 'boolean'],
        ], [
            'date_of_birth.before_or_equal' => 'The date of birth cannot be in the future.',
            'photo.max' => 'That photo is larger than 12 MB. Choose a smaller one.',
            'email.email' => 'That doesn\'t look like an email address.',
        ]);

        // Stored one way (+233241234567) however it was typed, so call and WhatsApp links work.
        $phone = null;
        if (filled($data['phone'] ?? null)) {
            $phone = PhoneNumber::normalize($data['phone']);
            if ($phone === null) {
                throw ValidationException::withMessages(['phone' => 'That doesn\'t look like a phone number. Type it like 0241234567.']);
            }
        }

        $member = Member::withTrashed()->find($id);
        $created = $member === null;

        $member = DB::transaction(function () use ($request, $data, $member, $id, $phone) {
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
                'date_of_birth' => $data['date_of_birth'] ?? null,
                'location' => isset($data['location']) ? trim($data['location']) : null,
                'phone' => $phone,
                'email' => filled($data['email'] ?? null) ? strtolower(trim($data['email'])) : null,
            ]);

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

            // Always bump updated_at so a change to ministries alone still reaches other phones.
            $member->updated_by = $request->user()->id;
            $member->updated_at = now();
            $member->save();

            // Ignore ministries deleted while the phone was offline.
            $ministryIds = Ministry::whereIn('id', $data['ministry_ids'] ?? [])->pluck('id');
            $member->ministries()->sync($ministryIds);

            // Family links, kept in step on both sides. Only sent when they were changed, so an
            // edit of someone's address on one phone can't undo a link made on another.
            if ($request->boolean('relatives_sent')) {
                Relatives::sync($id, $data['relatives'] ?? []);
            }

            return $member;
        });

        return response()->json(['member' => $member->toSyncArray()], $created ? 201 : 200);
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

    public function photo(string $id): BinaryFileResponse
    {
        $member = Member::findOrFail($id);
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
