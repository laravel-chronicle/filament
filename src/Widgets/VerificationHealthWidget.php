<?php

declare(strict_types=1);

namespace Chronicle\Filament\Widgets;

use Chronicle\Filament\Support\LedgerStreams;
use Chronicle\Filament\Support\VerificationRecord;
use Chronicle\Filament\Support\VerificationResultStore;
use Chronicle\Filament\Support\VerificationState;
use Chronicle\Filament\Support\VerificationSummary;
use Filament\Widgets\StatsOverviewWidget;
use Filament\Widgets\StatsOverviewWidget\Stat;
use Illuminate\Support\Str;
use JsonException;

/**
 * Stats widget on the list page surfacing the stored verification status and
 * last-verified time alongside a cheap checkpoint-spine check (O(#checkpoints),
 * no full per-entry re-hash on load), reporting the first detected gap. Covers
 * every stream of the ledger.
 */
class VerificationHealthWidget extends StatsOverviewWidget
{
    /**
     * The most streams whose checkpoints are checked. It happens on every load
     * of the page and takes a few queries for each stream.
     */
    protected const SPINE_STREAMS = 50;

    /**
     * Build the two stats: the stored status with last-verified time, and a cheap
     * checkpoint-spine check reporting the first detected gap.
     *
     * @return array<int, Stat>
     *
     * @throws JsonException
     */
    protected function getStats(): array
    {
        $streams = app(LedgerStreams::class);

        if (! $streams->ready()) {
            $fix = 'Run php artisan chronicle:install --migrate';

            return [
                $this->stat('Chain status', VerificationState::Unverified, $fix),
                $this->stat('Spine check', VerificationState::Unverified, $fix),
            ];
        }

        return $streams->inUse()
            ? [$this->streamsStatus($streams), $this->streamsSpine($streams)]
            : [$this->chainStatus(), $this->chainSpine($streams)];
    }

    protected function chainStatus(): Stat
    {
        $store = app(VerificationResultStore::class);
        $record = $store->chainRecord();

        return $this->stat(
            'Chain status',
            $store->chainState(),
            $record?->last_verified_at !== null
                ? 'Last verified '.$record->last_verified_at->diffForHumans()
                : 'Never verified',
        );
    }

    /**
     * @throws JsonException
     */
    protected function chainSpine(LedgerStreams $streams): Stat
    {
        $spine = $streams->spine(LedgerStreams::DEFAULT)->verify();

        return $spine->isValid()
            ? $this->stat('Spine check', VerificationState::Verified, 'Checkpoint chain intact')
            : $this->stat('Spine check', VerificationState::Failed, 'First gap at '.((string) $spine->entryId()));
    }

    /**
     * The worst state of all streams, and which or how many have it.
     */
    protected function streamsStatus(LedgerStreams $streams): Stat
    {
        $emptied = count($streams->emptied());
        $note = $emptied === 0 ? '' : '. '.$this->count($emptied).($emptied === 1 ? ' has' : ' have').' no entries left.';
        $store = app(VerificationResultStore::class);
        $states = $store->chainStates();
        $with = fn (VerificationState $state): array => array_keys($states, $state, true);
        $failed = $with(VerificationState::Failed);
        $unverified = count($with(VerificationState::Unverified));
        $stale = count($with(VerificationState::Stale));
        $all = $this->count(count($states));

        if ($failed !== []) {
            return $this->stat('Chain status', VerificationState::Failed, 'Failed: '.VerificationSummary::names(array_map(strval(...), $failed)).$note);
        }

        if ($states === []) {
            return $this->stat('Chain status', VerificationState::Unverified, ltrim($note, '. '));
        }

        if ($unverified > 0) {
            return $this->stat('Chain status', VerificationState::Unverified, $unverified === count($states)
                ? "Never verified$note"
                : "$unverified of $all ".($unverified === 1 ? 'was' : 'were')." never verified$note");
        }

        $oldest = collect($store->chainRecords())
            ->map(fn (VerificationRecord $record) => $record->last_verified_at)
            ->filter()
            ->min();
        $checked = $oldest === null ? '' : ', oldest check '.$oldest->diffForHumans();

        return $stale > 0
            ? $this->stat('Chain status', VerificationState::Stale, "$stale of $all ".($stale === 1 ? 'has' : 'have')." new entries$checked$note")
            : $this->stat('Chain status', VerificationState::Verified, $all.$checked.$note);
    }

    /**
     * @throws JsonException
     */
    protected function streamsSpine(LedgerStreams $streams): Stat
    {
        // Also those without entries: their checkpoints show that they had some.
        $names = array_map(strval(...), [...array_keys($streams->heads()), ...$streams->emptied()]);
        $all = $this->count(count($names));

        if (count($names) > self::SPINE_STREAMS) {
            return $this->stat('Spine check', VerificationState::Unverified, "Not checked: $all. Use Verify chain.");
        }

        foreach ($names as $name) {
            $spine = $streams->spine($name)->verify();

            if ($spine->hasFailed()) {
                return $this->stat('Spine check', VerificationState::Failed, "First gap in $name at ".((string) $spine->entryId()));
            }
        }

        return $this->stat('Spine check', VerificationState::Verified, "Checkpoints of $all intact");
    }

    protected function stat(string $label, VerificationState $state, string $description): Stat
    {
        return Stat::make($label, $state->label())
            ->description($description)
            ->color($state->color())
            ->icon($state->icon());
    }

    protected function count(int $streams): string
    {
        return $streams.' '.Str::plural('stream', $streams);
    }
}
