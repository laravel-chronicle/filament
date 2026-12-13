<?php

declare(strict_types=1);

namespace Chronicle\Filament\Support;

use Chronicle\Verification\VerificationFailure;
use Chronicle\Verification\VerificationResult;
use Filament\Notifications\Notification;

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
    ) {
        //
    }

    /**
     * @param  array<string, VerificationResult>  $results  By stream
     * @param  bool  $named  Whether the ledger uses streams
     */
    public static function chains(array $results, bool $named): self
    {
        $failed = self::failed($results);
        $count = count($results);
        $stream = (string) array_key_first($results);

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

        return $failed === []
            ? new self(true, "$count streams verified")
            : new self(false, count($failed)." of $count streams failed verification", self::list($failed));
    }

    /**
     * @param  array<string, VerificationResult>  $results  By stream
     * @param  array<string, array{int, int}>  $ranges  First and last sequence, by stream
     * @param  bool  $named  Whether the ledger uses streams
     */
    public static function segments(array $results, array $ranges, bool $named): self
    {
        $failed = self::failed($results);
        $count = count($results);
        $stream = (string) array_key_first($results);

        if ($count === 1) {
            $segment = 'Segment '.implode('-', $ranges[$stream]);

            if ($failed === []) {
                return new self(true, $named ? "$segment of $stream verified" : "$segment verified");
            }

            return $named
                ? new self(false, "$segment of $stream failed verification", self::describe($failed[$stream]))
                : new self(false, "$segment verification failed", 'First failure at entry '.$failed[$stream]->entryId().': '.self::reason($failed[$stream]));
        }

        return $failed === []
            ? new self(true, "Segments of $count streams verified")
            : new self(false, 'Segments of '.count($failed)." of $count streams failed verification", self::list($failed, $ranges));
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

        return $this->passed ? $notification->success() : $notification->danger();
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
    private static function list(array $failed, array $ranges = []): string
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

        return implode('<br>', $lines);
    }

    private static function describe(VerificationResult $result): string
    {
        $entry = $result->entryId();

        return self::reason($result).($entry === null ? '' : " at entry $entry");
    }

    private static function reason(VerificationResult $result): string
    {
        return VerificationFailure::tryFrom((string) $result->failureType())->name ?? 'unknown';
    }
}
