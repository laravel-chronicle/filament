<?php

declare(strict_types=1);

use Chronicle\Filament\Jobs\VerifyLedgerJob;
use Chronicle\Filament\Resources\ChronicleEntryResource\Pages\ListEntries;
use Chronicle\Filament\Support\StreamVerification;
use Chronicle\Filament\Support\VerificationResultStore;
use Chronicle\Filament\Support\VerificationState;
use Filament\Notifications\Notification;
use Livewire\Livewire;

/*
 * Verify chain on a pruned ledger verifies what is left (#84).
 */

beforeEach(fn () => needsRetained());

it('verifies what is left of a pruned ledger', function () {
    $this->seedLedger(count: 12, checkpointEvery: 4);
    pruneThrough('default', 6);
    $store = app(VerificationResultStore::class);

    Livewire::test(ListEntries::class)->callAction('verifyChain');

    expect($store->chainState())->toBe(VerificationState::Verified);

    seedStream('default', 1);

    expect($store->chainState())->toBe(VerificationState::Stale);

    Livewire::test(ListEntries::class)->callAction('verifyChain');

    expect($store->chainState())->toBe(VerificationState::Verified);
});

it('verifies a pruned stream next to whole ones', function () {
    seedStream('default', 6, 3);
    seedStream('tenant:12', 12, 4);
    pruneThrough('tenant:12', 6);

    $results = app(StreamVerification::class)->chains('*');

    expect(array_map(fn ($result) => $result?->isValid(), $results))->toBe(['default' => true, 'tenant:12' => true])
        ->and(app(VerificationResultStore::class)->chainState('tenant:12'))->toBe(VerificationState::Verified);
});

it('verifies a pruned ledger in the queue', function () {
    $this->seedLedger(count: 12, checkpointEvery: 4);
    pruneThrough('default', 6);

    (new VerifyLedgerJob('chain', null, null, null))->handle();

    expect(app(VerificationResultStore::class)->chainState())->toBe(VerificationState::Verified);
});

it('fails on a changed entry of a pruned ledger', function () {
    $this->seedLedger(count: 12, checkpointEvery: 4);
    pruneThrough('default', 6);
    tamperEntry('default', 9);

    expect(app(StreamVerification::class)->chains('default')['default']?->isValid())->toBeFalse()
        ->and(app(VerificationResultStore::class)->chainState())->toBe(VerificationState::Failed);
});

it('stores the last entry read', function (int $pruned) {
    $this->seedLedger(count: 12, checkpointEvery: 4);
    pruneThrough('default', $pruned);

    app(StreamVerification::class)->chains('default');

    expect(app(VerificationResultStore::class)->chainRecord()?->checked_count)->toBe(12);
})->with(['not pruned' => 0, 'pruned' => 6]);

it('says from where it verified', function () {
    $this->seedLedger(count: 12, checkpointEvery: 4);
    pruneThrough('default', 6);

    Livewire::test(ListEntries::class)->callAction('verifyChain')->assertNotified('Chain verified from entry 8');
});

it('says that nothing the chain binds is left on a ledger pruned to its checkpoint head', function () {
    needsNothingBound();
    $this->seedLedger(count: 12, checkpointEvery: 4);
    pruneThrough('default', 11);

    // Still a failure: nothing was verified (#90).
    Livewire::test(ListEntries::class)
        ->callAction('verifyChain')
        ->assertNotified(
            Notification::make()
                ->title('Chain verification failed')
                ->body('Failure: Nothing after entry 12 is left: nothing the chain binds can be verified before the next entry is recorded.')
                ->danger(),
        );

    $store = app(VerificationResultStore::class);

    expect($store->chainState())->toBe(VerificationState::Failed)
        ->and($store->chainRecord()?->failure_code)->toBe('nothing_bound');
});
