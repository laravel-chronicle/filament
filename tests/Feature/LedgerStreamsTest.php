<?php

declare(strict_types=1);

use Chronicle\Entry\Entry;
use Chronicle\Filament\Support\LedgerStreams;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

it('is not in use on a ledger without named streams', function () {
    $this->seedLedger(count: 3, checkpointEvery: 3);
    $streams = app(LedgerStreams::class);

    expect($streams->ready())->toBeTrue()
        ->and($streams->inUse())->toBeFalse()
        ->and($streams->heads())->toBe(['default' => 3])
        ->and($streams->head('default'))->toBe(3)
        ->and($streams->integrity('default')->verify()->checked())->toBe(3)
        ->and($streams->spine('default')->verify()->isValid())->toBeTrue()
        ->and($streams->genesis('default'))->toBe('0');
});

it('has no heads on an empty ledger', function () {
    expect(app(LedgerStreams::class)->heads())->toBe([])
        ->and(app(LedgerStreams::class)->head('default'))->toBe(0);
});

it('reads the stream of an entry in strict mode', function () {
    $this->seedLedger(count: 1);
    Model::preventAccessingMissingAttributes();

    try {
        expect(LedgerStreams::of(Entry::query()->firstOrFail()))->toBe('default')
            ->and(LedgerStreams::of(Entry::query()->firstOrFail(['id'])))->toBe('default');
    } finally {
        Model::preventAccessingMissingAttributes(false);
    }
});

it('lists each stream with its own head', function () {
    needsStreams();
    seedStream('tenant:12', 5);
    seedStream('acme', 2);
    seedStream('default', 3);
    $streams = app(LedgerStreams::class);

    expect($streams->inUse())->toBeTrue()
        ->and($streams->heads())->toBe(['acme' => 2, 'default' => 3, 'tenant:12' => 5])
        ->and($streams->head('tenant:12'))->toBe(5)
        ->and($streams->head('unknown'))->toBe(0)
        ->and($streams->options())->toBe(['default' => 'default', 'acme' => 'acme', 'tenant:12' => 'tenant:12'])
        ->and(LedgerStreams::of(Entry::query()->where('stream', 'acme')->firstOrFail()))->toBe('acme');
});

it('does not offer a stream whose entries are gone, and knows it was there', function () {
    needsStreams();
    seedStream('default', 3);
    seedStream('tenant:12', 3);
    DB::table('chronicle_entries')->where('stream', 'tenant:12')->delete();

    expect(app(LedgerStreams::class)->heads())->toBe(['default' => 3])
        ->and(app(LedgerStreams::class)->emptied())->toBe(['tenant:12'])
        ->and(app(LedgerStreams::class)->inUse())->toBeTrue();
});

it('verifies the stream it is asked for', function () {
    needsStreams();
    seedStream('default', 3, 3);
    seedStream('tenant:12', 3, 3);
    tamperEntry('tenant:12', 2);
    DB::table('chronicle_checkpoints')->where('stream', 'tenant:12')->update(['signature' => 'broken']);
    $streams = app(LedgerStreams::class);

    expect($streams->integrity('default')->verify()->isValid())->toBeTrue()
        ->and($streams->integrity('tenant:12')->verify()->isValid())->toBeFalse()
        ->and($streams->spine('default')->verify()->isValid())->toBeTrue()
        ->and($streams->spine('tenant:12')->verify()->isValid())->toBeFalse();
});

it('is not ready without the migrations of core', function () {
    needsStreams();
    $this->seedLedger(count: 3);
    withoutStreamMigrations();
    $streams = app(LedgerStreams::class);

    expect($streams->ready())->toBeFalse()
        ->and($streams->inUse())->toBeFalse()
        ->and($streams->heads())->toBe(['default' => 3]);
});

it('gives no verifier and no export without the migrations of core', function (string $method) {
    needsStreams();
    $this->seedLedger(count: 3);
    withoutStreamMigrations();

    // Also for a job that was queued before the update.
    expect(fn () => app(LedgerStreams::class)->{$method}('default'))->toThrow(RuntimeException::class, 'chronicle:install --migrate');
})->with(['integrity', 'spine', 'argument']);

it('does not list a stream that the entry model of the application hides', function () {
    needsStreams();
    seedStream('default', 1);
    seedStream('tenant:12', 1);
    seedStream('tenant:13', 1);
    Config::set('chronicle-filament.entry_model', $model = get_class(new class extends Entry
    {
        protected static function booted(): void
        {
            self::addGlobalScope('tenant', fn (Builder $query) => $query->where('stream', '!=', 'tenant:13'));
        }
    }));

    expect((new $model)->getTable())->toBe('chronicle_entries')
        ->and(app(LedgerStreams::class)->heads())->toBe(['default' => 1, 'tenant:12' => 1]);
});

it('works with own table names and a connection of its own', function () {
    needsStreams();
    seedStream('default', 2);
    seedStream('tenant:12', 4);
    Schema::rename('chronicle_entries', 'audit_entries');
    Schema::rename('chronicle_streams', 'audit_streams');
    Config::set('chronicle.tables.entries', 'audit_entries');
    Config::set('chronicle.tables.streams', 'audit_streams');
    Config::set('chronicle.connection', 'testing');
    Config::set('database.connections.other', ['driver' => 'sqlite', 'database' => ':memory:', 'prefix' => '']);
    Config::set('database.default', 'other');

    try {
        expect(app(LedgerStreams::class)->ready())->toBeTrue()
            ->and(app(LedgerStreams::class)->heads())->toBe(['default' => 2, 'tenant:12' => 4]);
    } finally {
        Config::set('database.default', 'testing');
    }
});
