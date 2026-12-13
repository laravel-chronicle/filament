<?php

declare(strict_types=1);

namespace Chronicle\Filament\Support;

use Chronicle\Entry\Entry;

/**
 * The "previous hash" for an entry is the chain_hash of the entry one sequence
 * earlier in its stream; there is no previous_hash column. The first entry of a
 * stream has that stream's own start value instead ('0' for the default one),
 * matching core's EntryVerifier.
 */
final class PreviousHash
{
    public static function for(Entry $entry): string
    {
        $streams = app(LedgerStreams::class);
        $stream = LedgerStreams::of($entry);
        $query = $entry->newQuery()->where('sequence', $entry->sequence - 1);

        if (LedgerStreams::supported() && $streams->ready()) {
            $query->where('stream', $stream);
        }

        return $query->first()->chain_hash ?? $streams->genesis($stream);
    }
}
