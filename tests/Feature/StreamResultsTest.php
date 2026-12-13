<?php

declare(strict_types=1);

use Chronicle\Entry\Entry;
use Chronicle\Filament\Support\LedgerStreams;
use Chronicle\Filament\Support\VerificationRecord;
use Chronicle\Filament\Support\VerificationResultStore;
use Chronicle\Filament\Support\VerificationState;
use Chronicle\Verification\EntryVerifier;
use Illuminate\Support\Facades\DB;

beforeEach(fn () => needsStreams());

function recordChainOf(string $stream): void
{
    app(VerificationResultStore::class)->recordChain(app(LedgerStreams::class)->integrity($stream)->verify(), $stream);
}

function recordEntryOf(string $stream, int $sequence): string
{
    $id = (string) Entry::query()->where('stream', $stream)->where('sequence', $sequence)->firstOrFail()->id;
    app(VerificationResultStore::class)->recordEntry($id, app(EntryVerifier::class)->verify($id));

    return $id;
}

it('a chain is stale when its own stream grew', function () {
    seedStream('default', 10);
    seedStream('tenant:12', 3);
    recordChainOf('tenant:12');

    expect(app(VerificationResultStore::class)->chainState('tenant:12'))->toBe(VerificationState::Verified);

    seedStream('tenant:12', 2);

    expect(app(VerificationResultStore::class)->chainState('tenant:12'))->toBe(VerificationState::Stale);
});

it('a chain is not stale when another stream grew', function () {
    seedStream('default', 3);
    seedStream('tenant:12', 3);
    recordChainOf('tenant:12');
    seedStream('default', 5);

    expect(app(VerificationResultStore::class)->chainState('tenant:12'))->toBe(VerificationState::Verified);
});

it('an entry is stale when its own stream grew, and only then', function (bool $primed) {
    seedStream('default', 10);
    seedStream('12', 3);
    $numeric = recordEntryOf('12', 2);
    $default = recordEntryOf('default', 2);
    seedStream('12', 1);
    $store = app(VerificationResultStore::class);

    if ($primed) {
        $store->primeEntries([$numeric, $default]);
        DB::enableQueryLog();
    }

    expect($store->entryState($numeric))->toBe(VerificationState::Stale)
        ->and($store->entryState($default))->toBe(VerificationState::Verified);

    if ($primed) {
        expect(DB::getQueryLog())->toBe([]);
    }
})->with(['read one by one' => false, 'primed' => true]);

it('filters verified and stale entries by their own stream', function () {
    seedStream('default', 10);
    seedStream('tenant:12', 3);
    seedStream('12', 3);
    $tenant = recordEntryOf('tenant:12', 1);
    $numeric = recordEntryOf('12', 1);
    $default = recordEntryOf('default', 1);
    seedStream('tenant:12', 1);
    $store = app(VerificationResultStore::class);

    expect($store->entryIdsWithState(VerificationState::Stale))->toBe([$tenant])
        ->and($store->entryIdsWithState(VerificationState::Verified))->toEqualCanonicalizing([$numeric, $default]);
});

it('leaves out the result of an entry that was pruned', function () {
    seedStream('default', 3);
    seedStream('tenant:12', 3);
    $id = recordEntryOf('tenant:12', 1);
    DB::table('chronicle_entries')->where('id', $id)->delete();

    expect(app(VerificationResultStore::class)->entryIdsWithState(VerificationState::Verified))->toBe([])
        ->and(app(VerificationResultStore::class)->entryIdsWithState(VerificationState::Stale))->toBe([]);
});

it('keeps a stream called segment apart from a segment check', function () {
    seedStream('segment', 3);
    seedStream('tenant:12', 3);
    $store = app(VerificationResultStore::class);
    $store->recordSegment(app(LedgerStreams::class)->integrity('tenant:12')->verifyEntryRange(1, 2), 'tenant:12');

    expect($store->chainState('segment'))->toBe(VerificationState::Unverified)
        ->and($store->segmentState('tenant:12'))->toBe(VerificationState::Verified)
        ->and($store->segmentState('segment'))->toBe(VerificationState::Unverified);
});

it('gives the state of every stream with entries', function () {
    foreach (['default', 'tenant:1', '12', 'tenant:3'] as $stream) {
        seedStream($stream, 3);
    }

    tamperEntry('tenant:1', 2);
    recordChainOf('tenant:1');
    recordChainOf('12');
    recordChainOf('default');
    seedStream('default', 1);

    expect(app(VerificationResultStore::class)->chainStates())->toBe([
        '12' => VerificationState::Verified,
        'default' => VerificationState::Stale,
        'tenant:1' => VerificationState::Failed,
        'tenant:3' => VerificationState::Unverified,
    ])->and(array_keys(app(VerificationResultStore::class)->chainRecords()))->toEqualCanonicalizing([12, 'default', 'tenant:1']);
});

it('reads the states of many streams in a flat number of queries', function () {
    $count = function (): int {
        DB::flushQueryLog();
        app(VerificationResultStore::class)->chainStates();

        return count(DB::getQueryLog());
    };
    DB::enableQueryLog();

    foreach (range(1, 3) as $i) {
        seedStream("tenant:$i", 1);
    }

    $count(); // looks once whether the migrations of core have run
    $few = $count();

    foreach (range(4, 30) as $i) {
        seedStream("tenant:$i", 1);
    }

    expect($count())->toBe($few);
});

it('tells streams apart that differ in case only', function () {
    seedStream('tenant:1', 3);
    seedStream('Tenant:1', 3);
    recordChainOf('tenant:1');
    $store = app(VerificationResultStore::class);

    expect($store->chainState('Tenant:1'))->toBe(VerificationState::Unverified);

    recordChainOf('Tenant:1');

    // MySQL compares the keys of this table without regard to case.
    $keys = VerificationRecord::query()->pluck('subject_key')->map(fn (string $key): string => strtolower($key));

    expect($keys->unique())->toHaveCount(2)
        ->and($store->chainStates())->toEqual(['Tenant:1' => VerificationState::Verified, 'tenant:1' => VerificationState::Verified]);
});

it('keeps the results that 1.5.0 stored for default', function () {
    seedStream('default', 3);
    seedStream('tenant:12', 9);
    VerificationRecord::query()->create([
        'scope' => 'chain', 'subject_key' => 'default', 'state' => 'verified',
        'checked_count' => 3, 'verified_through' => 3, 'last_verified_at' => now(),
    ]);

    expect(app(VerificationResultStore::class)->chainState())->toBe(VerificationState::Verified);
});

it('does not trust the head that 1.5.0 stored', function () {
    needsStreams();
    seedStream('default', 3);
    seedStream('tenant:12', 10);
    $store = app(VerificationResultStore::class);
    $store->recordChain(app(LedgerStreams::class)->integrity('default')->verify());
    // 1.5.0 took the highest number of all streams.
    VerificationRecord::query()->update(['verified_through' => 10]);

    expect($store->chainState())->toBe(VerificationState::Verified);

    seedStream('default', 1);

    expect($store->chainState())->toBe(VerificationState::Stale);
});

it('does not take the segment result of 1.5.0 for a stream called segment', function () {
    needsStreams();
    seedStream('default', 3);
    $store = app(VerificationResultStore::class);
    $store->recordChain(app(LedgerStreams::class)->integrity('default')->verify());
    VerificationRecord::query()->update(['subject_key' => 'segment']);
    seedStream('segment', 3);

    expect($store->chainState('segment'))->toBe(VerificationState::Unverified);
});
