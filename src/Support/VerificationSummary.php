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

        if (! $named || $count === 1) {
            $start = self::start($checked[$stream] ?? null);
            $from = $start === null ? '' : " from entry $start";
            if ($failed !== []) {
                return $named
                    ? new self(false, "Stream $stream failed verification", e(self::describe($failed[$stream])))
                    : new self(false, 'Chain verification failed', e('Failure: '.self::reason($failed[$stream])));
            }

            return new self(true, ($named ? "Stream $stream verified" : 'Chain verified').$from, $start === null ? null : 'Earlier entries are gone or cannot be tied to the chain, as after pruning.');
        }

        $notes = [];
        $later = [];

        foreach ($checked as $name => $result) {
            $start = self::start($result);

            if ($start !== null && $result->isValid()) {
                $later[] = "$name ($start)";
            }
        }

        if ($failed === [] && $later !== []) {
            $notes[] = e('From a later entry, as earlier ones are gone or cannot be tied to the chain: '.self::names($later));
        }

        if ($empty !== []) {
            $notes[] = e(self::names($empty).(count($empty) === 1 ? ' has no entries and was' : ' have no entries and were').' not verified.');
        }

        $note = $notes === [] ? null : implode('<br>', $notes);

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
                ? new self(false, "$segment of $stream failed verification", e(self::describe($failed[$stream])))
                : new self(false, "$segment verification failed", e(self::first($failed[$stream])));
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
        $start = $mode === 'chain' ? self::start($result) : null;

        return $result->isValid()
            ? new self(true, ucfirst($mode).' verification passed', $start === null ? null : "From entry $start. Earlier entries are gone or cannot be tied to the chain, as after pruning.")
            : new self(false, ucfirst($mode).' verification failed', e('Failure: '.self::reason($result)));
    }

    /**
     * The first entry a passed check read when that was not the first one, as on
     * a pruned stream. Core before 1.18 doesn't say, and reads from entry 1.
     */
    private static function start(?object $result): ?int
    {
        $from = $result !== null && method_exists($result, 'fromSequence') ? $result->fromSequence() : null;

        return is_int($from) && $from > 1 ? $from : null;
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

    /**
     * Where a segment first failed and why. Plain text, not escaped.
     */
    private static function first(VerificationResult $result): string
    {
        // The id of a key_unusable failure is a checkpoint's; the reason names the key.
        return $result->failureType() === FailureText::KEY_UNUSABLE
            ? 'Failure: '.self::reason($result)
            : 'First failure at entry '.$result->entryId().': '.self::reason($result);
    }

    /**
     * Plain text, not escaped.
     */
    private static function describe(VerificationResult $result): string
    {
        $entry = $result->entryId();

        // The reason names the key; the id is that of a checkpoint or an entry.
        // The text of nothing_bound names the entry itself.
        if (in_array($result->failureType(), [FailureText::KEY_UNUSABLE, FailureText::NOTHING_BOUND], true)) {
            return self::reason($result);
        }

        // Only a checkpoint can miss its entry.
        $what = $result->failureType() === VerificationFailure::CheckpointHeadMismatch->value ? 'checkpoint' : 'entry';

        return self::reason($result).($entry === null ? '' : " at $what $entry");
    }

    private static function reason(VerificationResult $result): string
    {
        if ($result->failureType() === FailureText::NOTHING_BOUND) {
            $entry = $result->failureSequence() ?? $result->entryId();

            return "Nothing after entry $entry is left: nothing the chain binds can be verified before the next entry is recorded.";
        }

        return FailureText::reason($result->failureType(), $result);
    }
}
