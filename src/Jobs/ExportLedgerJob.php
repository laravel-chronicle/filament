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
 * Queued export of a ledger without named streams. As version 1.5 has it; see
 * VerifyLedgerJob for why it takes no stream.
 */
class ExportLedgerJob implements ShouldQueue
{
    use Dispatchable;
    use InteractsWithQueue;
    use Queueable;
    use SerializesModels;

    public function __construct(
        public readonly int|string|null $notifyUserId,
    ) {
        //
    }

    /**
     * @throws JsonException
     */
    public function handle(): void
    {
        (new ExportStreamJob($this->notifyUserId, LedgerStreams::DEFAULT))->handle();
    }
}
