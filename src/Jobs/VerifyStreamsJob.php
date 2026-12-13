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
 * Queued verification of streams, whole or in part, for ledgers above the
 * synchronous threshold. Stores the outcome for each stream and notifies the
 * initiating user via a database notification.
 */
class VerifyStreamsJob implements ShouldQueue
{
    use Dispatchable;
    use InteractsWithQueue;
    use Queueable;
    use SerializesModels;

    /**
     * @param  string  $stream  The stream to verify, LedgerStreams::ALL for each of them
     * @param  array<string, array{int, int}>|null  $ranges  First and last entry of the segments to verify instead, by stream
     */
    public function __construct(
        public readonly int|string|null $notifyUserId,
        public readonly string $stream = LedgerStreams::ALL,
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

        if ($this->ranges !== null) {
            $results = $verification->segments($this->ranges);
            $summary = VerificationSummary::segments($results, $this->ranges, $named);
        } else {
            $results = $verification->chains($this->stream);
            $summary = VerificationSummary::chains($results, $named);
        }

        $default = $results[LedgerStreams::DEFAULT] ?? null;

        if (! $named && $default !== null) {
            $summary = VerificationSummary::job($this->ranges === null ? 'chain' : 'segment', $default);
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
