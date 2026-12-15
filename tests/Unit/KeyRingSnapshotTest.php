<?php

declare(strict_types=1);

use Chronicle\Checkpoints\Checkpoint;
use Chronicle\Contracts\SigningProvider;
use Chronicle\Entry\Entry;
use Chronicle\Filament\Support\KeyRingSnapshot;
use Chronicle\Filament\Support\SigningKeyState;
use Chronicle\Signing\Ed25519SigningProvider;
use Chronicle\Signing\KeyRing;

/**
 * Register a second, retired (verify-only) key alongside the active dev key so
 * the ring lists two keys: ed25519:chronicle-dev-key (active) + ed25519:retired-key.
 */
function withRetiredKey(): void
{
    config()->set('chronicle.signing.keys.retired-key', [
        'provider' => Ed25519SigningProvider::class,
        'algorithm' => 'ed25519',
        'public_key' => 'S3M/krzRO2474ArA6LY55R3ycmeF1v5FF3praMmmvdk=',
    ]);
    // Rebind the singleton so the new key is visible.
    app()->forgetInstance(KeyRing::class);
}

it('marks the active key active and others retired in the key list', function () {
    withRetiredKey();

    $keys = KeyRingSnapshot::make()->keys();

    expect($keys)->toHaveKey('ed25519:chronicle-dev-key')
        ->and($keys['ed25519:chronicle-dev-key']['active'])->toBeTrue()
        ->and($keys['ed25519:chronicle-dev-key']['algorithm'])->toBe('ed25519')
        ->and($keys['ed25519:chronicle-dev-key']['keyId'])->toBe('chronicle-dev-key')
        ->and($keys)->toHaveKey('ed25519:retired-key')
        ->and($keys['ed25519:retired-key']['active'])->toBeFalse();
});

it('reports the active key label', function () {
    expect(KeyRingSnapshot::make()->activeLabel())->toBe('ed25519:chronicle-dev-key');
});

it('derives active, retired, and unsigned state by (algorithm, key_id)', function () {
    $snapshot = KeyRingSnapshot::make();

    expect($snapshot->stateFor('ed25519', 'chronicle-dev-key'))->toBe(SigningKeyState::Active)
        ->and($snapshot->stateFor('ed25519', 'retired-key'))->toBe(SigningKeyState::Retired)
        ->and($snapshot->stateFor('ecdsa-p256', 'chronicle-dev-key'))->toBe(SigningKeyState::Retired)
        ->and($snapshot->stateFor(null, null))->toBe(SigningKeyState::Unsigned);
});

it('derives a checkpoint state from its stored key without querying', function () {
    $snapshot = KeyRingSnapshot::make();

    $active = new Checkpoint(['algorithm' => 'ed25519', 'key_id' => 'chronicle-dev-key']);
    $retired = new Checkpoint(['algorithm' => 'ed25519', 'key_id' => 'old-key']);

    expect($snapshot->forCheckpoint($active))->toBe(SigningKeyState::Active)
        ->and($snapshot->forCheckpoint($retired))->toBe(SigningKeyState::Retired);
});

it('derives an entry state from its checkpoint, Unsigned when none', function () {
    $snapshot = KeyRingSnapshot::make();

    $unlinked = new Entry;
    $unlinked->checkpoint_id = null;
    expect($snapshot->forEntry($unlinked))->toBe(SigningKeyState::Unsigned);

    $linked = new Entry;
    $linked->checkpoint_id = 'cp-1';
    $linked->setRelation('checkpoint', new Checkpoint(['algorithm' => 'ed25519', 'key_id' => 'chronicle-dev-key']));
    expect($snapshot->forEntry($linked))->toBe(SigningKeyState::Active);
});

it('counts checkpoints per key with a single aggregate', function () {
    $this->seedLedger(count: 6, checkpointEvery: 2); // 3 checkpoints, all under the active dev key

    $counts = KeyRingSnapshot::make()->checkpointCounts();

    expect($counts['ed25519:chronicle-dev-key'])->toBe(3);
});

/*
 * A key whose config cannot be used, such as an empty public_key (#93).
 */

const MISSING_PUBLIC_KEY = 'Missing public_key';

it('lists the other keys when one cannot be used', function () {
    withRetiredKey();
    breakKey('retired-key');

    $keys = KeyRingSnapshot::make()->keys();

    expect(array_keys($keys))->toBe(['ed25519:chronicle-dev-key', 'ed25519:retired-key'])
        ->and($keys['ed25519:chronicle-dev-key']['active'])->toBeTrue()
        ->and($keys['ed25519:chronicle-dev-key']['unusable'])->toBeNull()
        ->and($keys['ed25519:retired-key']['active'])->toBeFalse()
        ->and($keys['ed25519:retired-key']['unusable'])->toContain(MISSING_PUBLIC_KEY);
});

it('marks a checkpoint signed with that key unusable', function () {
    withRetiredKey();
    breakKey('retired-key');
    $snapshot = KeyRingSnapshot::make();

    expect($snapshot->stateFor('ed25519', 'retired-key'))->toBe(SigningKeyState::Unusable)
        ->and($snapshot->reasonFor('ed25519', 'retired-key'))->toContain(MISSING_PUBLIC_KEY)
        ->and($snapshot->stateFor('ed25519', 'chronicle-dev-key'))->toBe(SigningKeyState::Active)
        ->and($snapshot->reasonFor('ed25519', 'chronicle-dev-key'))->toBeNull()
        ->and($snapshot->activeUnusable())->toBeNull();
});

it('takes the active key from config when it cannot be used', function () {
    breakKey('chronicle-dev-key');
    $snapshot = KeyRingSnapshot::make();

    // Read through resolve(), which names the key.
    expect($snapshot->activeLabel())->toBe('ed25519:chronicle-dev-key')
        ->and($snapshot->activeUnusable())->toStartWith('The signing key chronicle-dev-key (ed25519) cannot be used: '.MISSING_PUBLIC_KEY)
        ->and($snapshot->stateFor('ed25519', 'chronicle-dev-key'))->toBe(SigningKeyState::Unusable)
        ->and($snapshot->keys()['ed25519:chronicle-dev-key']['active'])->toBeTrue();
});

it('lists both when the active and a retired key cannot be used', function () {
    withRetiredKey();
    breakKey('retired-key');
    breakKey('chronicle-dev-key');

    $keys = KeyRingSnapshot::make()->keys();

    expect($keys['ed25519:chronicle-dev-key']['unusable'])->toContain(MISSING_PUBLIC_KEY)
        ->and($keys['ed25519:retired-key']['unusable'])->toContain(MISSING_PUBLIC_KEY);
});

it('lists a key without an algorithm as unknown', function () {
    config()->set('chronicle.signing.keys.odd-key', ['provider' => 'NotAProvider']);
    app()->forgetInstance(KeyRing::class);

    $keys = KeyRingSnapshot::make()->keys();

    expect($keys)->toHaveKey('unknown:odd-key')
        ->and($keys['unknown:odd-key']['unusable'])->not->toBeEmpty()
        ->and($keys['ed25519:chronicle-dev-key']['unusable'])->toBeNull();
});

it('marks an active key that is not configured', function () {
    config()->set('chronicle.signing.active', 'missing-key');
    app()->forgetInstance(KeyRing::class);
    $snapshot = KeyRingSnapshot::make();

    expect($snapshot->activeLabel())->toBe('unknown:missing-key')
        ->and($snapshot->activeUnusable())->not->toBeEmpty()
        ->and($snapshot->keys()['ed25519:chronicle-dev-key']['active'])->toBeFalse();
});

it('shows no keys for a ring that throws without config behind it', function () {
    config()->set('chronicle.signing.keys', []);
    app()->instance(KeyRing::class, new class implements KeyRing
    {
        public function active(): SigningProvider
        {
            throw new RuntimeException('');
        }

        public function resolve(string $algorithm, ?string $keyId): SigningProvider
        {
            throw new RuntimeException('');
        }

        public function all(): array
        {
            throw new RuntimeException('');
        }
    });

    $snapshot = KeyRingSnapshot::make();

    expect($snapshot->keys())->toBe([])
        ->and($snapshot->activeUnusable())->toBe(RuntimeException::class);
});

it('builds one snapshot per key ring', function () {
    $first = KeyRingSnapshot::make();

    expect(KeyRingSnapshot::make())->toBe($first);

    app()->forgetInstance(KeyRing::class);

    expect(KeyRingSnapshot::make())->not->toBe($first);
});

it('reads the flat signing config of core before 1.10', function () {
    config()->set('chronicle.signing', ['key_id' => 'legacy-key', 'public_key' => '']);
    app()->forgetInstance(KeyRing::class);
    $snapshot = KeyRingSnapshot::make();

    expect($snapshot->activeLabel())->toBe('ed25519:legacy-key')
        ->and($snapshot->activeUnusable())->toContain(MISSING_PUBLIC_KEY)
        ->and($snapshot->keys()['ed25519:legacy-key']['unusable'])->toContain(MISSING_PUBLIC_KEY)
        ->and($snapshot->stateFor('ed25519', 'legacy-key'))->toBe(SigningKeyState::Unusable);
});

it('marks a key that loads but has no algorithm in its config', function () {
    config()->set('chronicle.signing.keys.noalg-key', [
        'provider' => Ed25519SigningProvider::class,
        'public_key' => 'S3M/krzRO2474ArA6LY55R3ycmeF1v5FF3praMmmvdk=',
    ]);
    app()->forgetInstance(KeyRing::class);
    $snapshot = KeyRingSnapshot::make();

    // Core resolves keys by the algorithm in their config, so this one never verifies.
    expect($snapshot->keys()['unknown:noalg-key']['unusable'])->not->toBeEmpty()
        ->and($snapshot->stateFor('ed25519', 'noalg-key'))->toBe(SigningKeyState::Unusable)
        ->and($snapshot->stateFor('ed25519', 'chronicle-dev-key'))->toBe(SigningKeyState::Active);
});
