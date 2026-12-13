<?php

declare(strict_types=1);

namespace Chronicle\Filament\Jobs;

use Chronicle\Filament\Support\ComplianceReportArtifact;
use Chronicle\Filament\Support\ComplianceReportStore;
use Chronicle\Filament\Support\LedgerStreams;
use Chronicle\Filament\Support\StreamChoice;
use Chronicle\Reports\ComplianceReport;
use Chronicle\Reports\ComplianceReportResult;
use Filament\Notifications\Notification;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Auth;
use JsonException;

/**
 * Queued signed compliance report. Runs core's ComplianceReport::generate() for
 * the given period into a temp file, stores the signed report bundle on the
 * exports disk via ComplianceReportStore, then notifies the initiating user with
 * the entry count and covered period. Reads entries and writes artifact files
 * only - never a ledger mutation. Dispatched only above exports.queue_threshold.
 */
class ComplianceReportJob implements ShouldQueue
{
    use Dispatchable;
    use InteractsWithQueue;
    use Queueable;
    use SerializesModels;

    /**
     * New arguments go last and are read with a fallback: a job that an earlier
     * version queued comes out of the queue without them.
     *
     * @param  string|null  $stream  The stream to report on, null for the default one
     */
    public function __construct(
        public readonly ?string $fromIso,
        public readonly ?string $toIso,
        public readonly int|string|null $notifyUserId,
        public readonly ?string $stream = null,
    ) {
        //
    }

    /**
     * Generate the signed report for the stored period, store the bundle, then notify.
     *
     * @throws JsonException
     */
    public function handle(): void
    {
        $from = $this->fromIso !== null ? Carbon::parse($this->fromIso) : null;
        $to = $this->toIso !== null ? Carbon::parse($this->toIso) : null;

        $stream = $this->stream ?? LedgerStreams::DEFAULT;

        $tmp = (string) tempnam(sys_get_temp_dir(), 'chronicle-report-');

        try {
            $result = app(ComplianceReport::class)->generate($tmp, $from, $to, ...app(LedgerStreams::class)->argument($stream));
            $artifact = app(ComplianceReportStore::class)->store($result, $stream);
        } finally {
            @unlink($tmp);
        }

        $this->notify($result, $artifact, $stream);
    }

    /**
     * Send the initiating user a database notification carrying the report bundle
     * name, entry count, and covered period. No-op when there is no user to notify.
     */
    protected function notify(ComplianceReportResult $result, ComplianceReportArtifact $artifact, string $stream): void
    {
        $user = $this->resolveUser();

        if ($user === null) {
            return;
        }

        $period = $result->from !== null || $result->to !== null
            ? ($result->from?->toDateString() ?? '∞').' – '.($result->to?->toDateString() ?? '∞')
            : 'all entries';

        Notification::make()
            ->title('Report ready')
            ->body("Report $artifact->name: $result->entryCount entries".StreamChoice::suffix($stream)." for $period.")
            ->success()
            ->sendToDatabase($user);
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
