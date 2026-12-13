<?php

declare(strict_types=1);

use Chronicle\Entry\Entry;
use Chronicle\Filament\ChronicleFilamentPlugin;
use Chronicle\Filament\Jobs\VerifyLedgerJob;
use Chronicle\Filament\Resources\ChronicleEntryResource\Pages\ListEntries;
use Chronicle\Filament\Support\LedgerStreams;
use Chronicle\Filament\Support\StreamChoice;
use Chronicle\Filament\Support\VerificationRecord;
use Chronicle\Filament\Support\VerificationResultStore;
use Chronicle\Filament\Support\VerificationState;
use Filament\Actions\Testing\TestAction;
use Filament\Notifications\Notification;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\Queue;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;

/**
 * @param  Builder<Entry>  $entries
 */
function verifySelected(Builder $entries): Testable
{
    return Livewire::test(ListEntries::class)
        ->selectTableRecords($entries->get())
        ->callAction(TestAction::make('verifySegment')->table()->bulk());
}

it('fails for a segment of a stream that was changed', function (string $stream) {
    needsStreams();
    seedStream('default', 3);
    seedStream($stream, 3);
    tamperEntry($stream, 2);

    verifySelected(Entry::query()->where('stream', $stream))
        ->assertNotified("Segment 1-3 of $stream failed verification");

    expect(app(VerificationResultStore::class)->segmentState($stream))->toBe(VerificationState::Failed)
        ->and(app(VerificationResultStore::class)->segmentState())->toBe(VerificationState::Unverified);
})->with(['tenant:12', '12']);

it('fails for the broken stream of a mixed selection', function () {
    needsStreams();
    seedStream('default', 6, 2);
    seedStream('tenant:12', 4, 2);
    tamperEntry('tenant:12', 4);

    verifySelected(Entry::query()->where(fn (Builder $query) => $query->where('stream', 'default')->orWhere('sequence', 4)))
        ->assertNotified('Segments of 1 of 2 streams failed verification');

    expect(app(VerificationResultStore::class)->segmentState('tenant:12'))->toBe(VerificationState::Failed)
        ->and(app(VerificationResultStore::class)->segmentState())->toBe(VerificationState::Verified);
});

it('verifies every stream of the ledger', function () {
    needsStreams();
    seedStream('default', 3);
    seedStream('tenant:12', 3);
    seedStream('12', 3);
    tamperEntry('tenant:12', 2);

    Livewire::test(ListEntries::class)
        ->callAction('verifyChain')
        ->assertNotified('1 of 3 streams failed verification');

    expect(app(VerificationResultStore::class)->chainStates())->toBe([
        '12' => VerificationState::Verified,
        'default' => VerificationState::Verified,
        'tenant:12' => VerificationState::Failed,
    ]);
});

it('does not verify a ledger with only named streams by reading nothing', function () {
    needsStreams();
    seedStream('tenant:12', 3);
    tamperEntry('tenant:12', 2);

    Livewire::test(ListEntries::class)
        ->callAction('verifyChain')
        ->assertNotified('Stream tenant:12 failed verification');

    expect(app(VerificationResultStore::class)->chainRecord())->toBeNull();
});

it('verifies one chosen stream and leaves the others', function (string $stream) {
    needsStreams();
    seedStream('default', 3);
    seedStream($stream, 3);

    Livewire::test(ListEntries::class)
        ->callAction('verifyChain', data: ['stream' => $stream])
        ->assertHasNoActionErrors()
        ->assertNotified("Stream $stream verified");

    expect(app(VerificationResultStore::class)->chainState())->toBe(VerificationState::Unverified);
})->with(['tenant:12', '12']);

it('offers all streams first, then each', function () {
    needsStreams();
    seedStream('default', 1);
    seedStream('acme', 1);

    $fields = StreamChoice::field(all: true);

    expect($fields)->toHaveCount(1)
        ->and($fields[0]->getOptions())->toBe(['*' => 'All streams (2)', 'default' => 'default', 'acme' => 'acme'])
        ->and(StreamChoice::field(all: false)[0]->getOptions())->toBe(['default' => 'default', 'acme' => 'acme']);
});

it('shows no stream field without named streams', function () {
    $this->seedLedger(count: 3);

    expect(StreamChoice::field(all: true))->toBe([]);

    Livewire::test(ListEntries::class)
        ->callAction('verifyChain')
        ->assertNotified('Chain verified');
});

it('reads the chosen stream', function () {
    needsStreams();
    seedStream('default', 1);
    seedStream('12', 1);

    expect(StreamChoice::from([], all: true))->toBe(LedgerStreams::ALL)
        ->and(StreamChoice::from(['stream' => '*'], all: true))->toBe(LedgerStreams::ALL)
        ->and(StreamChoice::from(['stream' => 12], all: true))->toBe('12')
        ->and(StreamChoice::from(['stream' => '12'], all: false))->toBe('12')
        ->and(StreamChoice::from([], all: false))->toBe('default');
});

it('refuses a stream that does not exist', function (mixed $stream) {
    needsStreams();
    seedStream('default', 1);
    seedStream('tenant:12', 1);

    expect(StreamChoice::from(['stream' => $stream], all: false))->toBeNull();
    Notification::assertNotified('Stream not found');
})->with(['unknown' => 'tenant:13', 'empty' => '', 'array' => [['tenant:12']], 'all, where one is asked for' => '*', 'true' => true]);

it('refuses the default stream when it has no entries and others have', function () {
    needsStreams();
    seedStream('tenant:12', 1);

    expect(StreamChoice::from([], all: false))->toBeNull()
        ->and(StreamChoice::from(['stream' => 'default'], all: true))->toBeNull();
});

it('records nothing for a stream that does not exist', function () {
    needsStreams();
    seedStream('default', 3);
    seedStream('tenant:12', 3);

    Livewire::test(ListEntries::class)->callAction('verifyChain', data: ['stream' => 'tenant:13']);

    expect(VerificationRecord::query()->count())->toBe(0);
});

it('queues by the number of entries of the chosen streams', function () {
    needsStreams();
    Config::set('chronicle-filament.verification.queue_threshold', 5);
    seedStream('default', 3);
    seedStream('tenant:12', 4);
    Queue::fake();

    Livewire::test(ListEntries::class)->callAction('verifyChain', data: ['stream' => 'tenant:12']);
    Queue::assertNothingPushed();

    Livewire::test(ListEntries::class)->callAction('verifyChain')->assertNotified('Chain verification queued');
    Queue::assertPushed(VerifyLedgerJob::class, fn (VerifyLedgerJob $job): bool => $job->mode === 'chain' && $job->chainKey === '*');
});

it('queues a selection of several streams by all its entries', function () {
    needsStreams();
    Config::set('chronicle-filament.verification.queue_threshold', 5);
    seedStream('default', 3);
    seedStream('12', 3);
    Queue::fake();

    verifySelected(Entry::query()->where('stream', '12'));
    Queue::assertNothingPushed();

    verifySelected(Entry::query())->assertNotified('Segment verification queued');
    Queue::assertPushed(VerifyLedgerJob::class, fn (VerifyLedgerJob $job): bool => $job->mode === 'segment'
        && $job->ranges == ['default' => [1, 3], '12' => [1, 3]]);
});

it('stops when the migrations of core have not run', function () {
    needsStreams();
    $this->seedLedger(count: 3);
    withoutStreamMigrations();

    Livewire::test(ListEntries::class)->assertOk()
        ->callAction('verifyChain')
        ->assertNotified(StreamChoice::notReady());
    verifySelected(Entry::query())->assertNotified(StreamChoice::notReady());
    Livewire::test(ListEntries::class)
        ->callAction(TestAction::make('verifyEntry')->table(Entry::query()->firstOrFail()))
        ->assertNotified(StreamChoice::notReady());

    expect(VerificationRecord::query()->count())->toBe(0);
});

it('checks the gate before the stream', function () {
    needsStreams();
    seedStream('default', 3);
    seedStream('tenant:12', 3);
    ChronicleFilamentPlugin::get()->authorize(fn (): bool => false);
    $page = Livewire::test(ListEntries::class)->instance();
    $actions = (new ReflectionMethod($page, 'getHeaderActions'))->invoke($page);
    $verify = collect($actions)->first(fn ($action): bool => $action->getName() === 'verifyChain')->getActionFunction();

    $verify(['stream' => 'tenant:12']);

    Notification::assertNotified('Verification is not permitted');
    expect(VerificationRecord::query()->count())->toBe(0);
});
