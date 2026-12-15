<?php

declare(strict_types=1);

use Chronicle\Checkpoints\Checkpoint;
use Chronicle\Entry\Entry;
use Chronicle\Filament\Resources\ChronicleEntryResource;
use Chronicle\Filament\Resources\ChronicleEntryResource\Pages\ListEntries;
use Chronicle\Filament\Resources\ChronicleEntryResource\Pages\ViewEntry;
use Chronicle\Filament\Widgets\SigningKeyRingWidget;
use Chronicle\Signing\Ed25519SigningProvider;
use Livewire\Livewire;

/*
 * A key in chronicle.signing.keys whose config cannot be used, such as an
 * empty public_key, is marked unusable and the panel still renders (#93).
 */

const RETIRED_KEY_REASON = 'The signing key retired-key (ed25519) cannot be used: Missing public_key: set the environment variable to a base64-encoded key.';

/** A ledger whose last checkpoint was signed by retired-key, which cannot be used. */
function signedWithBrokenRetiredKey(object $test): Entry
{
    $ledger = $test->seedLedger(count: 2, checkpointEvery: 2);
    Checkpoint::query()->whereKey($ledger->lastCheckpointId)->update(['key_id' => 'retired-key']);
    config()->set('chronicle.signing.keys.retired-key', [
        'provider' => Ed25519SigningProvider::class,
        'algorithm' => 'ed25519',
    ]);
    breakKey('retired-key');

    return Entry::query()->where('checkpoint_id', $ledger->lastCheckpointId)->firstOrFail();
}

function filterOptions(): array
{
    return (new ReflectionMethod(ChronicleEntryResource::class, 'signingKeyFilterOptions'))->invoke(null);
}

it('renders the entry list with the key marked unusable', function () {
    signedWithBrokenRetiredKey($this);

    Livewire::test(ListEntries::class)
        ->loadTable()
        ->assertOk()
        ->assertSee('retired-key')
        ->assertSee('ed25519 - key cannot be used: '.RETIRED_KEY_REASON);
});

it('renders the entry page with an Unusable badge and the reason', function () {
    $entry = signedWithBrokenRetiredKey($this);

    Livewire::test(ViewEntry::class, ['record' => $entry->getKey()])
        ->assertOk()
        ->assertSee('Unusable')
        ->assertSee('Key cannot be used: signatures by it cannot be checked. '.RETIRED_KEY_REASON)
        ->assertDontSee('still verifies historical entries');
});

it('marks the key unusable in the filter', function () {
    signedWithBrokenRetiredKey($this);

    expect(filterOptions())->toBe([
        'ed25519:chronicle-dev-key' => 'ed25519:chronicle-dev-key (active)',
        'ed25519:retired-key' => 'ed25519:retired-key (unusable)',
    ]);
});

it('marks the active key unusable in the filter', function () {
    $this->seedLedger(count: 2, checkpointEvery: 2);
    breakKey('chronicle-dev-key');

    expect(filterOptions())->toBe(['ed25519:chronicle-dev-key' => 'ed25519:chronicle-dev-key (active, unusable)']);
});

it('counts the unusable keys in the key-ring widget', function () {
    signedWithBrokenRetiredKey($this);

    Livewire::test(SigningKeyRingWidget::class)
        ->assertOk()
        ->assertSee('Unusable keys')
        ->assertSee('ed25519:retired-key. Fix its config.');
});

it('has no unusable stat when every key can be used', function () {
    $this->registerRetiredKey();
    $this->seedLedger(count: 2, checkpointEvery: 2);

    Livewire::test(SigningKeyRingWidget::class)
        ->assertOk()
        ->assertDontSee('Unusable keys');
});

it('says in the key-ring widget that the active key cannot be used', function () {
    $this->seedLedger(count: 2, checkpointEvery: 2);
    breakKey('chronicle-dev-key');

    Livewire::test(SigningKeyRingWidget::class)
        ->assertOk()
        ->assertSee('ed25519:chronicle-dev-key')
        ->assertSee('Cannot be used: fix its config');
});

it('renders the entry list with a broken active key', function () {
    $this->seedLedger(count: 2, checkpointEvery: 2);
    breakKey('chronicle-dev-key');

    Livewire::test(ListEntries::class)
        ->loadTable()
        ->assertOk()
        ->assertSee('ed25519 - key cannot be used: The signing key chronicle-dev-key (ed25519) cannot be used: Missing public_key');
});
