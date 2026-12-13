<?php

declare(strict_types=1);

namespace Chronicle\Filament\Jobs;

use Chronicle\Filament\Support\LedgerStreams;
use Chronicle\Filament\Support\StreamVerification;
use Chronicle\Filament\Support\VerificationSummary;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Auth;
use JsonException;

/**
 * Queued verification of chains or segments for ledgers above the synchronous
 * threshold. Stores the outcome for each stream and notifies the initiating user via a database notification.
 */
class VerifyLedgerJob implements ShouldQueue
{
    use Dispatchable;
    use InteractsWithQueue;
    use Queueable;
    use SerializesModels;

    /**
     * New arguments go last and are read with a fallback: a job that an earlier
     * version queued comes out of the queue without them.
     *
     * @param  string  $mode  chain | segment
     * @param  int|null  $fromSequence  First entry of a segment of the default stream
     * @param  int|null  $toSequence  Its last entry
     * @param  string  $chainKey  The stream to verify in the mode chain, LedgerStreams::ALL for each of them
     * @param  array<string, array{int, int}>|null  $ranges  First and last entry of the segments to verify, by stream
     */
    public function __construct(
        public readonly string $mode,
        public readonly ?int $fromSequence,
        public readonly ?int $toSequence,
        public readonly int|string|null $notifyUserId,
        public readonly string $chainKey = LedgerStreams::DEFAULT,
        public readonly ?array $ranges = null,
    ) {
        //
    }

    /**
     * Verify what the job was made for, store the outcome per stream, and notify
     * the initiating user once.
     *
     * @throws JsonException
     */
    public function handle(): void
    {
        $verification = app(StreamVerification::class);
        $named = app(LedgerStreams::class)->inUse();

        if ($this->mode === 'segment') {
            $ranges = $this->ranges ?? [LedgerStreams::DEFAULT => [(int) $this->fromSequence, (int) $this->toSequence]];

            $results = $verification->segments($ranges);
            $summary = VerificationSummary::segments($results, $ranges, $named);
        } else {
            $results = $verification->chains($this->chainKey);
            $summary = VerificationSummary::chains($results, $named);
        }

        if (! $named && isset($results[LedgerStreams::DEFAULT])) {
            $summary = VerificationSummary::job($this->mode, $results[LedgerStreams::DEFAULT]);
        }

        $user = $this->resolveUser();

        if ($user !== null) {
            $summary->notification()->sendToDatabase($user);
        }
    }

    /**
     * Resolve the user to notify from the stored id, or null when none was set.
     */
    protected function resolveUser(): ?Authenticatable
    {
        if ($this->notifyUserId === null) {
            return null;
        }

        return Auth::getProvider()->retrieveById($this->notifyUserId);
    }
}
