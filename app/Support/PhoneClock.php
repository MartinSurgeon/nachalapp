<?php

namespace App\Support;

use Illuminate\Support\Carbon;

/**
 * Times a phone gives, by its own clock, put on the server's clock. A phone says when it sent
 * a change (sent_at), so if its clock is wrong, every time it gives can be put right by the same
 * amount. A phone that was offline still says when each tap really happened, so marks made
 * during a service count even when they upload after it ends.
 *
 * The app from before services had set times sends no sent_at; then nothing is checked.
 */
final class PhoneClock
{
    private function __construct(private readonly ?int $shift) {}

    public static function from(?string $sentAt): self
    {
        if (blank($sentAt)) {
            return new self(null);
        }
        $shift = now()->getTimestamp() - Carbon::parse($sentAt)->getTimestamp();

        // A difference this small is the time the upload took, not a wrong clock.
        return new self(abs($shift) < 120 ? 0 : $shift);
    }

    /** Whether the phone says when things happened. */
    public function knowsTimes(): bool
    {
        return $this->shift !== null;
    }

    /** A time the phone gave, on the server's clock. Null when it gave none. */
    public function shift(?string $time): ?Carbon
    {
        if ($this->shift === null || blank($time)) {
            return null;
        }

        return Carbon::parse($time)->addSeconds($this->shift);
    }

    /** When something happened: never later than now, and now when the phone didn't say. */
    public function happened(?string $time): Carbon
    {
        $at = $this->shift($time);

        return $at === null || $at->isFuture() ? now() : $at;
    }
}
