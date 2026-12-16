<?php

namespace App\Console\Commands;

use App\Models\Member;
use App\Models\Setting;
use App\Models\TextMessage;
use App\Models\TextRecipient;
use App\Support\Sms\SmsGateway;
use App\Support\Sms\SmsText;
use App\Support\Sms\Texter;
use Illuminate\Console\Command;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;

/**
 * Texts happy birthday to everyone whose birthday is today, when an
 * administrator has switched birthday texts on. The scheduler runs it each
 * morning and again at midday; nobody gets two birthday texts in a year, so the
 * second run only reaches people the first one missed.
 */
class SendBirthdayTexts extends Command
{
    protected $signature = 'nachal:birthday-texts {--date= : Send for this day instead of today (YYYY-MM-DD)}';

    protected $description = 'Text happy birthday to members whose birthday is today (if switched on in the app)';

    public function handle(SmsGateway $gateway, Texter $texter): int
    {
        $settings = Setting::birthdayTexts();
        if (! $settings['enabled']) {
            $this->info('Birthday texts are switched off. An administrator can switch them on under Account > Text messages.');

            return self::SUCCESS;
        }
        if (! $gateway->isConfigured()) {
            $this->error("Text messages aren't set up yet: add SMSONLINEGH_API_KEY to .env.");

            return self::FAILURE;
        }

        $date = $this->option('date') ? Carbon::parse($this->option('date')) : today();
        $members = self::birthdaysOn($date);

        $alreadyTexted = TextRecipient::query()
            ->where('status', 'sent')
            ->whereIn('member_id', $members->pluck('id'))
            ->whereHas('message', fn (Builder $q) => $q->where('kind', 'birthday')->whereYear('created_at', $date->year))
            ->pluck('member_id');
        $members = $members->reject(fn (Member $m) => $alreadyTexted->contains($m->id))->values();

        if ($members->isEmpty()) {
            $this->info('No birthday texts to send for '.$date->format('j F').'.');

            return self::SUCCESS;
        }

        $message = TextMessage::create([
            'kind' => 'birthday',
            'body' => SmsText::tidy($settings['text']),
            'audience' => 'Birthdays on '.$date->format('j F'),
        ]);
        $texter->send($message, $members);

        $this->info("Birthday texts for {$date->format('j F')}: {$message->sent_count} sent, {$message->failed_count} not sent.");
        if ($message->error) {
            $this->error($message->error);
        }

        return $message->sent_count > 0 || $message->failed_count === 0 ? self::SUCCESS : self::FAILURE;
    }

    /**
     * Members with a phone number whose birthday falls on this day. People born on
     * 29 February are texted on the 28th when the year has no 29th.
     *
     * @return Collection<int, Member>
     */
    public static function birthdaysOn(Carbon $date): Collection
    {
        $leapDay = $date->month === 2 && $date->day === 28 && ! $date->isLeapYear();

        return Member::query()
            // No birthday texts for anyone archived (for instance, someone who has passed away).
            ->whereNull('archived_at')
            ->whereNotNull('phone')
            ->whereNotNull('date_of_birth')
            ->where(function (Builder $q) use ($date, $leapDay) {
                $q->where(fn (Builder $q) => $q->whereMonth('date_of_birth', $date->month)->whereDay('date_of_birth', $date->day));
                if ($leapDay) {
                    $q->orWhere(fn (Builder $q) => $q->whereMonth('date_of_birth', 2)->whereDay('date_of_birth', 29));
                }
            })
            ->orderBy('first_name')
            ->get();
    }
}
