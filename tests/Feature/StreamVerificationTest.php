<?php

declare(strict_types=1);

use Chronicle\Entry\Entry;
use Chronicle\Filament\Jobs\VerifyLedgerJob;
use Chronicle\Filament\Support\LedgerStreams;
use Chronicle\Filament\Support\StreamVerification;
use Chronicle\Filament\Support\VerificationResultStore;
use Chronicle\Filament\Support\VerificationState;
use Illuminate\Support\Facades\DB;

/**
 * The job as it comes out of the queue when 1.5.0 put it in: without what was
 * added to it since.
 */
function queuedBy150(VerifyLedgerJob $job): VerifyLedgerJob
{
    $old = (new ReflectionClass(VerifyLedgerJob::class))->newInstanceWithoutConstructor();
    $old->__unserialize(array_diff_key($job->__serialize(), ['ranges' => true]));

    return $old;
}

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

    queuedBy150(new VerifyLedgerJob('chain', null, null, null))->handle();

    expect(app(VerificationResultStore::class)->chainState())->toBe(VerificationState::Verified);
});

it('runs a segment job that 1.5.0 queued', function () {
    $this->seedLedger(count: 6, checkpointEvery: 2);
    Entry::query()->toBase()->where('sequence', 5)->update(['payload' => json_encode(['tampered' => true])]);

    queuedBy150(new VerifyLedgerJob('segment', 1, 2, null, 'segment'))->handle();

    expect(app(VerificationResultStore::class)->segmentState())->toBe(VerificationState::Verified);

    queuedBy150(new VerifyLedgerJob('segment', 5, 6, null, 'segment'))->handle();

    expect(app(VerificationResultStore::class)->segmentState())->toBe(VerificationState::Failed);
});

it('sends one notification for a job over all streams', function () {
    needsStreams();
    $user = userToNotify();

    foreach (['default', 'tenant:1', 'tenant:2'] as $stream) {
        seedStream($stream, 3);
    }

    tamperEntry('tenant:1', 2);
    (new VerifyLedgerJob('chain', null, null, $user->getKey(), LedgerStreams::ALL))->handle();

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

    (new VerifyLedgerJob('segment', null, null, $user->getKey(), 'segment', ['default' => [1, 2], 'tenant:1' => [5, 6]]))->handle();

    expect(app(VerificationResultStore::class)->segmentState('tenant:1'))->toBe(VerificationState::Verified)
        ->and(app(VerificationResultStore::class)->segmentState())->toBe(VerificationState::Verified)
        ->and(DB::table('notifications')->value('data'))->toContain('Segments of 2 streams verified');
});
