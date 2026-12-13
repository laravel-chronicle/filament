<?php

declare(strict_types=1);

namespace Chronicle\Filament\Support;

use Chronicle\Verification\VerificationResult;
use JsonException;

/**
 * Verifies streams, whole or in part, and stores what came out. Used by the
 * verify buttons and by the queued job, so both do the same.
 *
 * A stream that fails says nothing about another one, so all are verified.
 */
final readonly class StreamVerification
{
    public function __construct(
        private LedgerStreams $streams,
        private VerificationResultStore $store,
    ) {
        //
    }

    /**
     * Verify whole streams from their start. Each result is stored as soon as it
     * is there, so those of a job that is stopped are not lost.
     *
     * Core calls a stream without entries intact. Here its checkpoints have to
     * agree: they fail when somebody deleted the entries they sign. Otherwise
     * nothing was verified, which is null and not stored.
     *
     * @param  string  $stream  A name, or LedgerStreams::ALL
     * @return array<string, VerificationResult|null> By stream
     *
     * @throws JsonException
     */
    public function chains(string $stream): array
    {
        $names = $stream === LedgerStreams::ALL
            ? [...array_keys($this->streams->heads()), ...$this->streams->emptied()]
            : [$stream];
        $results = [];

        // An empty ledger still has the default stream, which is then intact.
        foreach ($names === [] ? [LedgerStreams::DEFAULT] : $names as $name) {
            $name = (string) $name; // a name like 12 is an int as a key
            $results[$name] = null;

            if ($this->streams->inUse() && $this->streams->last($name) === 0) {
                $spine = $this->streams->spine($name)->verify();

                if ($spine->isValid()) {
                    continue;
                }

                $results[$name] = $spine;
            }

            $results[$name] ??= $this->streams->integrity($name)->verify();
            $this->store->recordChain($results[$name], $name);
        }

        return $results;
    }

    /**
     * Verify a range of entries in each stream. Null for a range that is gone.
     *
     * @param  array<string, array{int, int}>  $ranges  First and last sequence, by stream
     * @return array<string, VerificationResult|null> By stream
     *
     * @throws JsonException
     */
    public function segments(array $ranges): array
    {
        $results = [];

        foreach ($ranges as $name => [$from, $to]) {
            $name = (string) $name;
            $results[$name] = null;

            if ($this->streams->last($name) < $to) {
                continue;
            }

            $results[$name] = $this->streams->integrity($name)->verifyEntryRange($from, $to);
            $this->store->recordSegment($results[$name], $name);
        }

        return $results;
    }
}
