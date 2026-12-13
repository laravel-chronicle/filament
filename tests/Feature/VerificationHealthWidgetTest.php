<?php

declare(strict_types=1);

use Chronicle\Filament\Support\StreamVerification;
use Chronicle\Filament\Support\VerificationResultStore;
use Chronicle\Filament\Widgets\VerificationHealthWidget;
use Chronicle\Verification\IntegrityVerifier;
use Illuminate\Support\Facades\DB;
use Livewire\Livewire;

it('renders the chain state and spine check from cheap sources', function () {
    $this->seedLedger(checkpointEvery: 5);
    app(VerificationResultStore::class)->recordChain(app(IntegrityVerifier::class)->verify());

    Livewire::test(VerificationHealthWidget::class)
        ->assertOk()
        ->assertSee('Chain status')
        ->assertSee('Spine check');
});

it('does not run a full integrity re-hash on widget load', function () {
    $this->seedLedger(checkpointEvery: 5);

    // The widget may run the O(#checkpoints) CheckpointChainVerifier, but must
    // never trigger a full IntegrityVerifier re-hash on render. IntegrityVerifier
    // is final and cannot be Mockery-mocked, so bind a container spy that blows up
    // if the widget ever resolves and calls it during render.
    $this->app->bind(IntegrityVerifier::class, fn () => new class
    {
        public function verify(): never
        {
            throw new RuntimeException('IntegrityVerifier::verify() must not run during widget render');
        }
    });

    Livewire::test(VerificationHealthWidget::class)->assertOk();
});

/**
 * The label and the description of both stats.
 *
 * @return array<string, array{string, string}>
 */
function healthStats(): array
{
    $widget = new VerificationHealthWidget;
    $stats = [];

    foreach ((new ReflectionMethod($widget, 'getStats'))->invoke($widget) as $stat) {
        $stats[(string) $stat->getLabel()] = [(string) $stat->getValue(), (string) $stat->getDescription()];
    }

    return $stats;
}

function verifyStreams(string ...$streams): void
{
    foreach ($streams as $stream) {
        app(StreamVerification::class)->chains($stream);
    }
}

it('looks as before without named streams', function () {
    $this->seedLedger(count: 2, checkpointEvery: 2);

    expect(healthStats())->toBe([
        'Chain status' => ['Unverified', 'Never verified'],
        'Spine check' => ['Verified', 'Checkpoint chain intact'],
    ]);

    verifyStreams('default');

    expect(healthStats()['Chain status'][0])->toBe('Verified')
        ->and(healthStats()['Chain status'][1])->toStartWith('Last verified ');
});

it('looks as before on an empty ledger', function () {
    expect(healthStats())->toBe([
        'Chain status' => ['Unverified', 'Never verified'],
        'Spine check' => ['Verified', 'Checkpoint chain intact'],
    ]);
});

it('shows the worst state of all streams', function () {
    needsStreams();

    foreach (['default', '12', 'tenant:1'] as $stream) {
        seedStream($stream, 3);
    }

    verifyStreams('default');

    expect(healthStats()['Chain status'])->toBe(['Unverified', '2 of 3 streams were never verified']);

    $this->travel(-3)->days();
    verifyStreams('12');
    $this->travelBack();
    verifyStreams('tenant:1');

    expect(healthStats()['Chain status'])->toBe(['Verified', '3 streams, oldest check 3 days ago']);

    seedStream('tenant:1', 1);

    expect(healthStats()['Chain status'])->toBe(['Stale', '1 of 3 streams has new entries, oldest check 3 days ago']);

    tamperEntry('12', 2);
    verifyStreams('12');

    expect(healthStats()['Chain status'])->toBe(['Failed', 'Failed: 12']);
});

it('names five failed streams and counts the rest', function () {
    needsStreams();

    foreach (range(1, 8) as $i) {
        seedStream("t:$i", 2);
        tamperEntry("t:$i", 1);
        verifyStreams("t:$i");
    }

    expect(healthStats()['Chain status'][1])->toBe('Failed: t:1, t:2, t:3, t:4, t:5 and 3 more');
});

it('finds a broken checkpoint of a named stream', function () {
    needsStreams();
    seedStream('default', 2, 2);
    seedStream('tenant:12', 2, 2);

    expect(healthStats()['Spine check'])->toBe(['Verified', 'Checkpoints of 2 streams intact']);

    DB::table('chronicle_checkpoints')->where('stream', 'tenant:12')->update(['signature' => 'broken']);
    $checkpoint = DB::table('chronicle_checkpoints')->where('stream', 'tenant:12')->value('id');

    expect(healthStats()['Spine check'])->toBe(['Failed', "First gap in tenant:12 at $checkpoint"]);
});

it('checks the checkpoints of 50 streams and not of more', function () {
    needsStreams();

    foreach (range(1, 50) as $i) {
        seedStream("t:$i", 1);
    }

    DB::table('chronicle_checkpoints')->delete();

    expect(healthStats()['Spine check'])->toBe(['Verified', 'Checkpoints of 50 streams intact']);

    seedStream('t:51', 1);

    expect(healthStats()['Spine check'])->toBe(['Unverified', 'Not checked: 51 streams. Use Verify chain.']);
});

it('says what to do when the migrations of core have not run', function () {
    needsStreams();
    $this->seedLedger(count: 2, checkpointEvery: 2);
    verifyStreams('default');
    withoutStreamMigrations();
    $this->app->forgetScopedInstances();

    expect(healthStats())->toBe([
        'Chain status' => ['Unverified', 'Run php artisan chronicle:install --migrate'],
        'Spine check' => ['Unverified', 'Run php artisan chronicle:install --migrate'],
    ]);
});

it('does not hide a stream whose entries were deleted', function (string $stream) {
    needsStreams();
    seedStream('default', 4, 2);
    seedStream('tenant:12', 4, 2);
    $this->freezeTime();
    verifyStreams('default', 'tenant:12');
    DB::table('chronicle_entries')->where('stream', $stream)->delete();
    $this->app->forgetScopedInstances();

    expect(healthStats()['Chain status'][1])->toBe('1 stream, oldest check 0 seconds ago. 1 stream has no entries left.')
        ->and(healthStats()['Spine check'][0])->toBe('Failed')
        ->and(healthStats()['Spine check'][1])->toStartWith("First gap in $stream at ");
})->with(['default', 'tenant:12']);

it('verifies nothing when no stream has entries left', function () {
    needsStreams();
    seedStream('tenant:12', 4, 2);
    DB::table('chronicle_entries')->delete();

    expect(healthStats()['Chain status'])->toBe(['Unverified', '1 stream has no entries left.'])
        ->and(healthStats()['Spine check'][0])->toBe('Failed');
});
