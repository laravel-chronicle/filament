<?php

declare(strict_types=1);

namespace Chronicle\Filament\Support;

use Chronicle\Verification\VerificationFailure;
use Chronicle\Verification\VerificationResult;
use Filament\Notifications\Notification;
use Illuminate\Support\Str;

/**
 * What a verification says to the user. Names the streams when the ledger uses
 * them, and not otherwise.
 */
final readonly class VerificationSummary
{
    private function __construct(
        public bool $passed,
        public string $title,
        public ?string $body = null,
        public bool $nothing = false,
    ) {
        //
    }

    /**
     * @param  array<string, VerificationResult|null>  $results  By stream, null without entries
     * @param  bool  $named  Whether the ledger uses streams
     */
    public static function chains(array $results, bool $named): self
    {
        $checked = array_filter($results);
        $failed = self::failed($checked);
        $empty = self::missing($results);
        $count = count($results);
        $stream = (string) array_key_first($results);

        if ($checked === []) {
            return new self(false, $count === 1 ? "Stream $stream has no entries" : "$count streams have no entries", 'Nothing was verified.', nothing: true);
        }

        if (! $named) {
            return $failed === []
                ? new self(true, 'Chain verified')
                : new self(false, 'Chain verification failed', 'Failure: '.self::reason($failed[$stream]));
        }

        if ($count === 1) {
            return $failed === []
                ? new self(true, "Stream $stream verified")
                : new self(false, "Stream $stream failed verification", self::describe($failed[$stream]));
        }

        $note = $empty === [] ? null : e(self::names($empty).(count($empty) === 1 ? ' has no entries and was' : ' have no entries and were').' not verified.');

        return $failed === []
            ? new self(true, self::count($checked).' verified', $note)
            : new self(false, count($failed)." of $count streams failed verification", self::list($failed, note: $note));
    }

    /**
     * @param  array<string, VerificationResult|null>  $results  By stream, null for a range that is gone
     * @param  array<string, array{int, int}>  $ranges  First and last sequence, by stream
     * @param  bool  $named  Whether the ledger uses streams
     */
    public static function segments(array $results, array $ranges, bool $named): self
    {
        $checked = array_filter($results);
        $failed = self::failed($checked);
        $gone = self::missing($results);
        $count = count($results);
        $stream = (string) array_key_first($results);

        if ($checked === []) {
            return new self(false, 'The entries are gone', 'Nothing was verified.', nothing: true);
        }

        if ($count === 1) {
            $segment = 'Segment '.implode('-', $ranges[$stream]);

            if ($failed === []) {
                return new self(true, $named ? "$segment of $stream verified" : "$segment verified");
            }

            return $named
                ? new self(false, "$segment of $stream failed verification", self::describe($failed[$stream]))
                : new self(false, "$segment verification failed", 'First failure at entry '.$failed[$stream]->entryId().': '.self::reason($failed[$stream]));
        }

        $note = $gone === [] ? null : e('Entries of '.self::names($gone).' are gone and were not verified.');

        return $failed === []
            ? new self(true, (count($checked) === 1 ? 'Segment of ' : 'Segments of ').self::count($checked).' verified', $note)
            : new self(false, 'Segments of '.count($failed)." of $count streams failed verification", self::list($failed, $ranges, $note));
    }

    /**
     * Of a queued job on a ledger without streams.
     *
     * @param  string  $mode  chain | segment
     */
    public static function job(string $mode, VerificationResult $result): self
    {
        return $result->isValid()
            ? new self(true, ucfirst($mode).' verification passed')
            : new self(false, ucfirst($mode).' verification failed', 'Failure: '.self::reason($result));
    }

    public function notification(): Notification
    {
        $notification = Notification::make()->title($this->title)->body($this->body);

        return match (true) {
            $this->nothing => $notification->warning(),
            $this->passed => $notification->success(),
            default => $notification->danger(),
        };
    }

    /**
     * @param  array<string, VerificationResult>  $results
     * @return array<string, VerificationResult>
     */
    private static function failed(array $results): array
    {
        return array_filter($results, fn (VerificationResult $result): bool => $result->hasFailed());
    }

    /**
     * One line per stream, up to LedgerStreams::NAMED, and how many more.
     *
     * @param  array<string, VerificationResult>  $failed
     * @param  array<string, array{int, int}>  $ranges
     */
    private static function list(array $failed, array $ranges = [], ?string $note = null): string
    {
        $lines = [];

        foreach (array_slice($failed, 0, LedgerStreams::NAMED, true) as $stream => $result) {
            $range = isset($ranges[$stream]) ? ' '.implode('-', $ranges[$stream]) : '';
            $lines[] = e("$stream$range: ".self::describe($result));
        }

        $more = count($failed) - LedgerStreams::NAMED;

        if ($more > 0) {
            $lines[] = "and $more more";
        }

        if ($note !== null) {
            $lines[] = $note;
        }

        return implode('<br>', $lines);
    }

    /**
     * The streams without a result.
     *
     * @param  array<string, VerificationResult|null>  $results
     * @return list<string>
     */
    private static function missing(array $results): array
    {
        return array_map(strval(...), array_keys($results, null, true));
    }

    /**
     * @param  array<string, VerificationResult>  $results
     */
    private static function count(array $results): string
    {
        return count($results).' '.Str::plural('stream', count($results));
    }

    /**
     * The names, up to LedgerStreams::NAMED, and how many more.
     *
     * @param  list<string>  $streams
     */
    public static function names(array $streams): string
    {
        $more = count($streams) - LedgerStreams::NAMED;

        return implode(', ', array_slice($streams, 0, LedgerStreams::NAMED)).($more > 0 ? " and $more more" : '');
    }

    private static function describe(VerificationResult $result): string
    {
        $entry = $result->entryId();

        // Only a checkpoint can miss its entry.
        $what = $result->failureType() === VerificationFailure::CheckpointHeadMismatch->value ? 'checkpoint' : 'entry';

        return self::reason($result).($entry === null ? '' : " at $what $entry");
    }

    private static function reason(VerificationResult $result): string
    {
        return VerificationFailure::tryFrom((string) $result->failureType())->name ?? 'unknown';
    }
}
