<?php

declare(strict_types=1);

namespace Chronicle\Filament\Support;

use Carbon\CarbonImmutable;
use Chronicle\Filament\Resources\ChronicleEntryResource;
use Chronicle\Verification\EntryVerificationResult;
use Chronicle\Verification\VerificationFailure;
use Chronicle\Verification\VerificationResult;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;

/**
 * Records and reads back verification outcomes for chains, segments, and entries,
 * deriving the effective state (verified / failed / unverified / stale) so badge
 * state never depends on core's resume-only run log. Batch-primes a page of
 * entries in one query to keep badge rendering N+1-free.
 */
class VerificationResultStore
{
    /**
     * Per-request memo of entry records keyed by entry id, populated by
     * primeEntries() so badge rendering stays query-free (no N+1).
     *
     * @var array<string, VerificationRecord|null>|null
     */
    protected ?array $primedEntries = null;

    /**
     * The head of the stream of each primed entry, by entry id.
     *
     * @var array<string, int>
     */
    protected array $primedHeads = [];

    /**
     * Record the outcome of verifying a whole stream. Its name is the key.
     */
    public function recordChain(VerificationResult $result, string $chainKey = 'default'): VerificationRecord
    {
        return $this->upsert(
            'chain',
            $this->streamKey($chainKey),
            $result->isValid(),
            $result->failureType(),
            $result->entryId(),
            $this->lastRead($result),
            $this->currentHeadSequence($chainKey),
        );
    }

    /**
     * For a chain the count stored is the last entry read, which is what its
     * state compares with the head. On a pruned stream fewer entries are read.
     * Core before 1.18 doesn't say, and reads from entry 1.
     */
    protected function lastRead(object $result): int
    {
        $last = method_exists($result, 'toSequence') ? $result->toSequence() : null;

        return is_int($last) ? $last : ($result instanceof VerificationResult ? $result->checked() : 0);
    }

    /**
     * Record the outcome of verifying a range of a stream. The latest one of
     * each stream is kept.
     */
    public function recordSegment(VerificationResult $result, string $stream = LedgerStreams::DEFAULT): VerificationRecord
    {
        return $this->upsert(
            'segment',
            $this->streamKey($stream),
            $result->isValid(),
            $result->failureType(),
            $result->entryId(),
            $result->checked(),
            $this->currentHeadSequence($stream),
        );
    }

    /**
     * Record the outcome of a single-entry verification.
     */
    public function recordEntry(string $entryId, EntryVerificationResult $result): VerificationRecord
    {
        return $this->upsert(
            'entry',
            $entryId,
            $result->isValid(),
            $result->failureCode(),
            $result->isValid() ? null : $entryId,
            1,
            $this->headsOfEntries([$entryId])[$entryId] ?? 0,
        );
    }

    /**
     * Record the outcome of a deliberate anchor verification for a checkpoint,
     * under the `anchor` scope. Reuses the existing store - no new migration.
     */
    public function recordAnchor(string $checkpointId, bool $valid): VerificationRecord
    {
        return $this->upsert(
            'anchor',
            $checkpointId,
            $valid,
            $valid ? null : VerificationFailure::AnchorInvalid->value,
            null,
            1,
            $this->currentHeadSequence(),
        );
    }

    /**
     * The raw stored anchor-verification record for a checkpoint, or null.
     */
    public function anchorRecord(string $checkpointId): ?VerificationRecord
    {
        return VerificationRecord::query()
            ->where('scope', 'anchor')
            ->where('subject_key', $checkpointId)
            ->first();
    }

    /**
     * The anchor state derived from the stored anchor-verification outcome:
     * Anchored (verified), Invalid (failed), or Unanchored (never verified).
     * Anchor records are not subject to chain-head staleness.
     */
    public function anchorState(string $checkpointId): AnchorState
    {
        $record = $this->anchorRecord($checkpointId);

        if ($record === null) {
            return AnchorState::Unanchored;
        }

        return $record->state === 'failed' ? AnchorState::Invalid : AnchorState::Anchored;
    }

    /**
     * The effective verification state of a stream.
     */
    public function chainState(string $chainKey = 'default'): VerificationState
    {
        return $this->effectiveState($this->chainRecord($chainKey), $this->currentHeadSequence($chainKey));
    }

    /**
     * The effective state of the latest range that was verified of a stream.
     */
    public function segmentState(string $stream = LedgerStreams::DEFAULT): VerificationState
    {
        return $this->effectiveState($this->segmentRecord($stream), $this->currentHeadSequence($stream));
    }

    /**
     * The effective state of every stream that has entries, by name.
     *
     * @return array<string, VerificationState>
     */
    public function chainStates(): array
    {
        $records = $this->chainRecords();
        $states = [];

        foreach (app(LedgerStreams::class)->heads() as $stream => $head) {
            $states[$stream] = $this->effectiveState($records[$stream] ?? null, $head);
        }

        return $states;
    }

    /**
     * The stored records of the streams that have entries, by name. Streams that
     * were never verified are not in it.
     *
     * @return array<string, VerificationRecord>
     */
    public function chainRecords(): array
    {
        $stored = VerificationRecord::query()->where('scope', 'chain')->get()->keyBy('subject_key');
        $records = [];

        foreach (array_keys(app(LedgerStreams::class)->heads()) as $stream) {
            $record = $stored->get($this->streamKey((string) $stream));

            if ($record !== null) {
                $records[$stream] = $record;
            }
        }

        return $records;
    }

    /**
     * The effective verification state for an entry, served from the primed memo
     * when a render has primed it, otherwise read fresh from the store.
     */
    public function entryState(string $entryId): VerificationState
    {
        return $this->effectiveState(
            $this->entryRecord($entryId),
            $this->primedHeads[$entryId] ?? $this->headsOfEntries([$entryId])[$entryId] ?? 0,
        );
    }

    /**
     * The raw stored record for a stream, or null if never verified.
     */
    public function chainRecord(string $chainKey = 'default'): ?VerificationRecord
    {
        return VerificationRecord::query()
            ->where('scope', 'chain')
            ->where('subject_key', $this->streamKey($chainKey))
            ->first();
    }

    /**
     * The record of the latest range that was verified of a stream, or null.
     */
    public function segmentRecord(string $stream = LedgerStreams::DEFAULT): ?VerificationRecord
    {
        return VerificationRecord::query()
            ->where('scope', 'segment')
            ->where('subject_key', $this->streamKey($stream))
            ->first();
    }

    /**
     * The raw stored record for an entry, or null if never verified. Served from
     * the primed memo when a render has primed it.
     */
    public function entryRecord(string $entryId): ?VerificationRecord
    {
        if ($this->primedEntries !== null && array_key_exists($entryId, $this->primedEntries)) {
            return $this->primedEntries[$entryId];
        }

        return VerificationRecord::query()
            ->where('scope', 'entry')
            ->where('subject_key', $entryId)
            ->first();
    }

    /**
     * Load the stored records and the heads of their streams for a page of entries,
     * memorizing them so subsequent entryState() calls issue no per-row queries.
     *
     * @param  iterable<int, string>  $entryIds
     */
    public function primeEntries(iterable $entryIds): void
    {
        $ids = array_values(
            array_map('strval', is_array($entryIds) ? $entryIds : iterator_to_array($entryIds))
        );

        // Kept for this primed render only, so per-row badges stay query-free.
        $this->primedHeads = $this->headsOfEntries($ids);

        $records = VerificationRecord::query()
            ->where('scope', 'entry')
            ->whereIn('subject_key', $ids)
            ->get()
            ->keyBy('subject_key');

        $this->primedEntries = [];
        foreach ($ids as $id) {
            $this->primedEntries[$id] = $records->get($id);
        }
    }

    /**
     * The entry ids currently in the given effective state, for the table filter.
     * Verified/stale are split by whether the record covers the head of the
     * entry's stream, so a record whose entry was pruned is in neither;
     * unverified (absence of a record) is handled by the filter via whereNotIn.
     *
     * @return array<int, string>
     */
    public function entryIdsWithState(VerificationState $state): array
    {
        $query = VerificationRecord::query()->where('scope', 'entry');

        return match ($state) {
            VerificationState::Failed => $this->subjectKeysOf($query->where('state', 'failed')->get()),
            VerificationState::Verified,
            VerificationState::Stale => $this->passedWithState($query->where('state', 'verified'), $state),
            VerificationState::Unverified => [], // absence of a record - handled by the filter via whereNotIn
        };
    }

    /**
     * The subject keys (entry ids) of records.
     *
     * @param  Collection<int, VerificationRecord>  $records
     * @return array<int, string>
     */
    protected function subjectKeysOf(Collection $records): array
    {
        return $records
            ->map(fn (VerificationRecord $record): string => $record->subject_key)
            ->values()
            ->all();
    }

    /**
     * The entry ids of passed records that are verified, or stale.
     *
     * @param  Builder<VerificationRecord>  $query
     * @return array<int, string>
     */
    protected function passedWithState(Builder $query, VerificationState $state): array
    {
        $ids = [];

        // In chunks, as the records can be in another database than the ledger.
        foreach ($query->get()->chunk(500) as $records) {
            $heads = $this->headsOfEntries($this->subjectKeysOf($records));

            foreach ($records as $record) {
                $head = $heads[$record->subject_key] ?? null;

                if ($head !== null && $this->effectiveState($record, $head) === $state) {
                    $ids[] = $record->subject_key;
                }
            }
        }

        return $ids;
    }

    /**
     * The head of a stream: its highest sequence, against which a stored record
     * is judged current or stale. Read fresh, so a new entry makes it stale.
     */
    public function currentHeadSequence(string $stream = LedgerStreams::DEFAULT): int
    {
        return app(LedgerStreams::class)->head($stream);
    }

    /**
     * The head of the stream of each entry, by entry id. An entry that is not in
     * the ledger is left out.
     *
     * @param  array<int, string>  $entryIds
     * @return array<string, int>
     */
    protected function headsOfEntries(array $entryIds): array
    {
        $streams = app(LedgerStreams::class);
        $named = $streams->inUse();
        $heads = $named ? $streams->heads() : [LedgerStreams::DEFAULT => $streams->head()];
        $model = ChronicleEntryResource::getModel();
        $result = [];

        foreach ($model::query()->whereKey($entryIds)->get($named ? ['id', 'stream'] : ['id']) as $entry) {
            $result[$entry->id] = $heads[LedgerStreams::of($entry)] ?? 0;
        }

        return $result;
    }

    /**
     * The key a stream's records are stored under: its name. One with capitals
     * gets a suffix that no name can have, as MySQL compares keys without regard
     * to case and would mix up Tenant:1 and tenant:1. So does "segment", where
     * version 1.5 stored the result of a segment check.
     */
    protected function streamKey(string $stream): string
    {
        return $stream === strtolower($stream) && $stream !== 'segment' ? $stream : $stream.'#'.hash('crc32b', $stream);
    }

    /**
     * Derive the effective state from a stored record: unverified when absent,
     * failed when the record failed, stale when verified before later entries
     * were appended, otherwise verified.
     */
    protected function effectiveState(?VerificationRecord $record, int $head): VerificationState
    {
        if ($record === null) {
            return VerificationState::Unverified;
        }

        if ($record->state === 'failed') {
            return VerificationState::Failed;
        }

        // A chain is verified up to the last entry read. The stored head can be
        // beyond it: entries came in meanwhile, or 1.5 stored the head of
        // another stream.
        $through = $record->scope === 'chain'
            ? min($record->verified_through, $record->checked_count)
            : $record->verified_through;

        if ($through < $head) {
            return VerificationState::Stale;
        }

        return VerificationState::Verified;
    }

    /**
     * Insert or update the record for a scope/key, stamping the verified-through
     * head and timestamp, and invalidate the per-render memos after the write.
     */
    protected function upsert(
        string $scope,
        string $key,
        bool $valid,
        ?string $failureCode,
        ?string $failedEntryId,
        int $checked,
        int $verifiedThrough,
    ): VerificationRecord {
        $this->primedEntries = null; // invalidate the badge memo after a write
        $this->primedHeads = [];

        $record = VerificationRecord::query()->firstOrNew(['scope' => $scope, 'subject_key' => $key]);
        $record->state = $valid ? 'verified' : 'failed';
        $record->failure_code = $valid ? null : $failureCode;
        $record->failed_entry_id = $failedEntryId;
        $record->checked_count = $checked;
        $record->verified_through = $verifiedThrough;
        $record->last_verified_at = CarbonImmutable::now();
        $record->save();

        return $record;
    }
}
