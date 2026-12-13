<?php

declare(strict_types=1);

use Chronicle\Entry\Entry;
use Chronicle\Filament\Support\PreviousHash;
use Chronicle\Hashing\ChainHasher;

it('returns genesis 0 for the first entry', function () {
    $this->seedLedger(count: 3);

    $first = Entry::query()->where('sequence', 1)->firstOrFail();

    expect(PreviousHash::for($first))->toBe('0');
});

it('returns the prior entry chain hash for a later entry', function () {
    $this->seedLedger(count: 3);

    $second = Entry::query()->where('sequence', 2)->firstOrFail();
    $first = Entry::query()->where('sequence', 1)->firstOrFail();

    expect(PreviousHash::for($second))->toBe($first->chain_hash);
});

it('takes the entry before it in the same stream', function () {
    needsStreams();
    seedStream('default', 3);
    seedStream('tenant:12', 3);
    $of = fn (int $sequence): Entry => Entry::query()->where('stream', 'tenant:12')->where('sequence', $sequence)->firstOrFail();

    expect(PreviousHash::for($of(2)))->toBe($of(1)->chain_hash);
});

it('starts a named stream from its own value', function () {
    needsStreams();
    seedStream('tenant:12', 1);

    expect(PreviousHash::for(Entry::query()->firstOrFail()))->toBe(ChainHasher::genesis('tenant:12'))->not->toBe('0');
});

it('finds the entry before it without the migrations of core', function () {
    needsStreams();
    $this->seedLedger(count: 2);
    withoutStreamMigrations();

    expect(PreviousHash::for(Entry::query()->where('sequence', 2)->firstOrFail()))
        ->toBe(Entry::query()->where('sequence', 1)->value('chain_hash'));
});
