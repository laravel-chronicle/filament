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
     * @param  string  $stream  A name, or LedgerStreams::ALL
     * @return array<string, VerificationResult> By stream
     *
     * @throws JsonException
     */
    public function chains(string $stream): array
    {
        $names = $stream === LedgerStreams::ALL ? array_keys($this->streams->heads()) : [$stream];
        $results = [];

        // Without entries there is still the default stream, which is then intact.
        foreach ($names === [] ? [LedgerStreams::DEFAULT] : $names as $name) {
            $name = (string) $name; // a name like 12 is an int as a key
            $results[$name] = $this->streams->integrity($name)->verify();
            $this->store->recordChain($results[$name], $name);
        }

        return $results;
    }

    /**
     * Verify a range of entries in each stream.
     *
     * @param  array<string, array{int, int}>  $ranges  First and last sequence, by stream
     * @return array<string, VerificationResult> By stream
     *
     * @throws JsonException
     */
    public function segments(array $ranges): array
    {
        $results = [];

        foreach ($ranges as $name => [$from, $to]) {
            $name = (string) $name;
            $results[$name] = $this->streams->integrity($name)->verifyEntryRange($from, $to);
            $this->store->recordSegment($results[$name], $name);
        }

        return $results;
    }
}
