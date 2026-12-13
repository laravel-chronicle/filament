<?php

declare(strict_types=1);

use Chronicle\Entry\Entry;
use Chronicle\Events\VerificationPassed;
use Chronicle\Filament\Jobs\ComplianceReportJob;
use Chronicle\Filament\Jobs\ExportLedgerJob;
use Chronicle\Filament\Jobs\VerifyLedgerJob;
use Chronicle\Filament\Jobs\VerifyStreamsJob;
use Chronicle\Filament\Support\LedgerStreams;
use Chronicle\Filament\Support\StreamVerification;
use Chronicle\Filament\Support\VerificationResultStore;
use Chronicle\Filament\Support\VerificationState;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;

it('verifies an empty ledger as before', function () {
    $results = app(StreamVerification::class)->chains(LedgerStreams::ALL);

    expect(array_keys($results))->toBe(['default'])
        ->and($results['default']->isValid())->toBeTrue();
});

it('verifies a ledger without named streams as before', function () {
    $this->seedLedger(count: 4, checkpointEvery: 4);

    expect(array_keys(app(StreamVerification::class)->chains(LedgerStreams::ALL)))->toBe(['default'])
        ->and(app(StreamVerification::class)->segments(['default' => [2, 3]])['default']->isValid())->toBeTrue()
        ->and(app(VerificationResultStore::class)->chainState())->toBe(VerificationState::Verified)
        ->and(app(VerificationResultStore::class)->segmentState())->toBe(VerificationState::Verified);
});

it('records every stream when one fails', function () {
    needsStreams();

    foreach (['12', 'default', 'tenant:1', 'tenant:2'] as $stream) {
        seedStream($stream, 3);
    }

    tamperEntry('default', 2);
    $results = app(StreamVerification::class)->chains(LedgerStreams::ALL);

    expect(array_map(fn ($result): bool => $result->isValid(), $results))
        ->toBe(['12' => true, 'default' => false, 'tenant:1' => true, 'tenant:2' => true])
        ->and(app(VerificationResultStore::class)->chainStates())->toBe([
            '12' => VerificationState::Verified,
            'default' => VerificationState::Failed,
            'tenant:1' => VerificationState::Verified,
            'tenant:2' => VerificationState::Verified,
        ]);
});

it('verifies one stream and leaves the others alone', function () {
    needsStreams();
    seedStream('default', 3);
    seedStream('12', 3);

    expect(array_keys(app(StreamVerification::class)->chains('12')))->toBe([12])
        ->and(app(VerificationResultStore::class)->chainState())->toBe(VerificationState::Unverified)
        ->and(app(VerificationResultStore::class)->chainState('12'))->toBe(VerificationState::Verified);
});

it('verifies a range in each stream', function () {
    needsStreams();
    seedStream('default', 5);
    seedStream('12', 5);
    tamperEntry('12', 4);

    $results = app(StreamVerification::class)->segments(['default' => [3, 5], '12' => [2, 4]]);

    expect($results['default']->isValid())->toBeTrue()
        ->and($results['12']->isValid())->toBeFalse()
        ->and(app(VerificationResultStore::class)->segmentState('12'))->toBe(VerificationState::Failed)
        ->and(app(VerificationResultStore::class)->chainState('12'))->toBe(VerificationState::Unverified);
});

it('runs a chain job that 1.5.0 queued', function () {
    $this->seedLedger(count: 3, checkpointEvery: 3);

    (new VerifyLedgerJob('chain', null, null, null))->handle();

    expect(app(VerificationResultStore::class)->chainState())->toBe(VerificationState::Verified);
});

it('runs a segment job that 1.5.0 queued', function () {
    $this->seedLedger(count: 6, checkpointEvery: 2);
    Entry::query()->toBase()->where('sequence', 5)->update(['payload' => json_encode(['tampered' => true])]);

    (new VerifyLedgerJob('segment', 1, 2, null, 'segment'))->handle();

    expect(app(VerificationResultStore::class)->segmentState())->toBe(VerificationState::Verified);

    (new VerifyLedgerJob('segment', 5, 6, null, 'segment'))->handle();

    expect(app(VerificationResultStore::class)->segmentState())->toBe(VerificationState::Failed);
});

it('sends one notification for a job over all streams', function () {
    needsStreams();
    $user = userToNotify();

    foreach (['default', 'tenant:1', 'tenant:2'] as $stream) {
        seedStream($stream, 3);
    }

    tamperEntry('tenant:1', 2);
    (new VerifyStreamsJob($user->getKey()))->handle();

    $notifications = DB::table('notifications')->get();

    expect($notifications)->toHaveCount(1)
        ->and($notifications[0]->data)->toContain('1 of 3 streams failed verification')->toContain('tenant:1: ');
});

it('verifies the ranges of a job in their streams', function () {
    needsStreams();
    $user = userToNotify();
    seedStream('default', 6, 2);
    seedStream('tenant:1', 6, 2);
    tamperEntry('default', 6);
    tamperEntry('tenant:1', 1);

    (new VerifyStreamsJob($user->getKey(), ranges: ['default' => [1, 2], 'tenant:1' => [5, 6]]))->handle();

    expect(app(VerificationResultStore::class)->segmentState('tenant:1'))->toBe(VerificationState::Verified)
        ->and(app(VerificationResultStore::class)->segmentState())->toBe(VerificationState::Verified)
        ->and(DB::table('notifications')->value('data'))->toContain('Segments of 2 streams verified');
});

/**
 * Title and body of the only notification.
 *
 * @return array{string, string|null}
 */
function notified(): array
{
    $data = json_decode((string) DB::table('notifications')->sole()->data, true);

    return [$data['title'], $data['body']];
}

function deleteStream(string $stream): void
{
    DB::table('chronicle_entries')->where('stream', $stream)->delete();
}

it('does not verify a stream that never had entries', function () {
    needsStreams();
    $user = userToNotify();
    seedStream('tenant:12', 3);
    tamperEntry('tenant:12', 2);

    // What 1.5.0 queued, also for a ledger with only named streams.
    (new VerifyLedgerJob('chain', null, null, $user->getKey()))->handle();

    expect(notified())->toBe(['Stream default has no entries', 'Nothing was verified.'])
        ->and(app(VerificationResultStore::class)->chainRecord())->toBeNull();
});

it('does not verify a stream that was emptied while its job waited', function () {
    needsStreams();
    $user = userToNotify();
    seedStream('default', 3);
    seedStream('12', 3);
    deleteStream('12');

    (new VerifyStreamsJob($user->getKey(), '12'))->handle();

    expect(notified())->toBe(['Stream 12 has no entries', 'Nothing was verified.'])
        ->and(app(VerificationResultStore::class)->chainRecord('12'))->toBeNull();
});

it('does not verify a range that is gone', function () {
    needsStreams();
    $user = userToNotify();
    seedStream('default', 3);
    seedStream('12', 3);
    deleteStream('12');

    (new VerifyStreamsJob($user->getKey(), ranges: ['12' => [1, 3], 'default' => [1, 3]]))->handle();

    expect(notified())->toBe(['Segment of 1 stream verified', 'Entries of 12 are gone and were not verified.'])
        ->and(app(VerificationResultStore::class)->segmentRecord('12'))->toBeNull();
});

it('fails for a deleted stream that has checkpoints', function (string $stream) {
    needsStreams();
    seedStream('default', 4, 2);
    seedStream('tenant:12', 4, 2);
    deleteStream($stream);

    $results = app(StreamVerification::class)->chains(LedgerStreams::ALL);

    expect($results)->toHaveCount(2)
        ->and($results[$stream]?->hasFailed())->toBeTrue()
        ->and(app(VerificationResultStore::class)->chainRecord($stream)?->state)->toBe('failed');
})->with(['default', 'tenant:12']);

it('says that a stream without entries and checkpoints was not verified', function () {
    needsStreams();
    $user = userToNotify();
    seedStream('default', 3);
    seedStream('tenant:12', 3);
    DB::table('chronicle_checkpoints')->delete();
    deleteStream('tenant:12');

    (new VerifyStreamsJob($user->getKey()))->handle();

    expect(notified())->toBe(['1 stream verified', 'tenant:12 has no entries and was not verified.']);
});

it('does not call entries verified that came after the check', function () {
    needsStreams(); // the event is new in 1.18 too
    $this->seedLedger(count: 3);
    $added = false;

    // Once the entries are read, before the result is stored.
    Event::listen(VerificationPassed::class, function () use (&$added): void {
        if (! $added) {
            $added = true;
            $this->seedLedger(count: 2);
        }
    });

    app(StreamVerification::class)->chains('default');

    expect($added)->toBeTrue()
        ->and(app(VerificationResultStore::class)->chainState())->toBe(VerificationState::Stale);
});

it('queues nothing new in a job that a worker with 1.5.0 can take', function () {
    $arguments = fn (string $job): array => array_map(
        fn (ReflectionParameter $argument): string => $argument->getName(),
        (new ReflectionMethod($job, '__construct'))->getParameters(),
    );

    // It would ignore what it does not know and work on the default stream.
    expect($arguments(VerifyLedgerJob::class))->toBe(['mode', 'fromSequence', 'toSequence', 'notifyUserId', 'chainKey'])
        ->and($arguments(ExportLedgerJob::class))->toBe(['notifyUserId'])
        ->and($arguments(ComplianceReportJob::class))->toBe(['fromIso', 'toIso', 'notifyUserId']);
});
