<?php

declare(strict_types=1);

use Chronicle\Entry\Entry;
use Chronicle\Filament\Resources\ChronicleEntryResource\Pages\ListEntries;
use Chronicle\Filament\Resources\ChronicleEntryResource\Pages\ViewEntry;
use Chronicle\Filament\Support\LedgerStreams;
use Illuminate\Support\Facades\DB;
use Livewire\Livewire;

it('shows the stream and filters by it', function (string $stream) {
    needsStreams();
    seedStream('default', 2);
    seedStream($stream, 2);
    $of = fn (string $name) => Entry::query()->where('stream', $name)->get();

    Livewire::test(ListEntries::class)
        ->loadTable()
        ->assertTableColumnVisible('stream')
        ->assertTableColumnStateSet('stream', $stream, $of($stream)->first())
        ->assertCanSeeTableRecords($of('default'))
        ->filterTable('stream', $stream)
        ->assertCanSeeTableRecords($of($stream))
        ->assertCanNotSeeTableRecords($of('default'));
})->with(['tenant:12', '12']);

it('hides the column and the filter without named streams', function () {
    $this->seedLedger(count: 2);

    Livewire::test(ListEntries::class)
        ->loadTable()
        ->assertTableColumnHidden('stream')
        ->assertTableFilterHidden('stream');
});

it('puts the newest entry first across streams', function () {
    needsStreams();
    seedStream('default', 3);
    $this->travel(1)->minutes();
    seedStream('tenant:12', 1);

    Livewire::test(ListEntries::class)
        ->loadTable()
        ->assertCanSeeTableRecords(Entry::query()->orderByDesc('created_at')->orderByDesc('sequence')->get(), inOrder: true);
});

it('keeps the order by number without named streams', function () {
    $this->seedLedger(count: 4);
    // Ids that don't follow the numbers, as of entries that were written at the same time.
    $ids = Entry::query()->orderBy('sequence')->pluck('id');
    DB::table('chronicle_entries')->where('sequence', 1)->update(['id' => str_repeat('7', 26)]);

    expect($ids)->toHaveCount(4);

    Livewire::test(ListEntries::class)
        ->loadTable()
        ->assertCanSeeTableRecords(Entry::query()->orderByDesc('sequence')->get(), inOrder: true);
});

it('shows the stream and its own previous hash on the entry page', function () {
    needsStreams();
    seedStream('default', 2);
    seedStream('tenant:12', 2);
    $entries = Entry::query()->where('stream', 'tenant:12')->orderBy('sequence')->get();

    Livewire::test(ViewEntry::class, ['record' => $entries[1]->id])
        ->assertSee('Stream')
        ->assertSee('tenant:12')
        ->assertSee($entries[0]->chain_hash);

    Livewire::test(ViewEntry::class, ['record' => $entries[0]->id])
        ->assertSee(app(LedgerStreams::class)->genesis('tenant:12'));
});

it('does not name the stream on the entry page without named streams', function () {
    $this->seedLedger(count: 1);

    Livewire::test(ViewEntry::class, ['record' => Entry::query()->firstOrFail()->id])
        ->assertDontSee('Stream');
});

it('adds no query per row', function () {
    needsStreams();
    $count = function (int $perPage): int {
        $page = Livewire::test(ListEntries::class)->set('tableRecordsPerPage', $perPage);
        DB::flushQueryLog();
        DB::enableQueryLog();
        $page->loadTable();
        DB::disableQueryLog();

        return count(DB::getQueryLog());
    };

    seedStream('default', 15);
    seedStream('tenant:12', 15);
    $count(5);

    expect($count(25))->toBe($count(5));
});
