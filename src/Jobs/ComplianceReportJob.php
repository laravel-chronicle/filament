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
 * Queued report on a ledger without named streams. As version 1.5 has it; see
 * VerifyLedgerJob for why it takes no stream.
 */
class ComplianceReportJob implements ShouldQueue
{
    use Dispatchable;
    use InteractsWithQueue;
    use Queueable;
    use SerializesModels;

    public function __construct(
        public readonly ?string $fromIso,
        public readonly ?string $toIso,
        public readonly int|string|null $notifyUserId,
    ) {
        //
    }

    /**
     * @throws JsonException
     */
    public function handle(): void
    {
        (new StreamReportJob($this->fromIso, $this->toIso, $this->notifyUserId, LedgerStreams::DEFAULT))->handle();
    }
}
