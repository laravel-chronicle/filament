<?php

declare(strict_types=1);

namespace Chronicle\Filament\Jobs;

use Chronicle\Filament\Support\LedgerStreams;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use JsonException;

/**
 * Queued verification of a ledger without named streams.
 *
 * As version 1.5 has it, so jobs from before an update still run. Don't add
 * arguments: a worker that still runs 1.5 would ignore them, verify the default
 * stream and store that as the result. A new class makes it fail instead.
 */
class VerifyLedgerJob implements ShouldQueue
{
    use Dispatchable;
    use InteractsWithQueue;
    use Queueable;
    use SerializesModels;

    /**
     * @param  string  $mode  chain | segment
     */
    public function __construct(
        public readonly string $mode,
        public readonly ?int $fromSequence,
        public readonly ?int $toSequence,
        public readonly int|string|null $notifyUserId,
        public readonly string $chainKey = LedgerStreams::DEFAULT,
    ) {
        //
    }

    /**
     * @throws JsonException
     */
    public function handle(): void
    {
        $ranges = $this->mode === 'segment'
            ? [LedgerStreams::DEFAULT => [(int) $this->fromSequence, (int) $this->toSequence]]
            : null;

        (new VerifyStreamsJob($this->notifyUserId, LedgerStreams::DEFAULT, $ranges))->handle();
    }
}
