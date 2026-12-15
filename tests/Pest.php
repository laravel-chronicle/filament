<?php

declare(strict_types=1);

use Chronicle\ChronicleServiceProvider;
use Chronicle\Contracts\SigningProvider;
use Chronicle\Entry\Entry;
use Chronicle\Filament\Support\LedgerStreams;
use Chronicle\Filament\Tests\Fixtures\NotifiableUser;
use Chronicle\Filament\Tests\TestCase;
use Chronicle\Signing\KeyRing;
use Chronicle\Testing\LedgerSeeder;
use Chronicle\Verification\IntegrityVerifier;
use Chronicle\Verification\VerificationFailure;
use Chronicle\Verification\VerificationResult;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\Schema;

pest()->extends(TestCase::class)->in(__DIR__);

/**
 * Skip a test of streams on a core that has none.
 */
function needsStreams(): void
{
    if (! LedgerStreams::supported()) {
        test()->markTestSkipped('Core has no streams before 1.18.');
    }
}

function seedStream(string $stream, int $count, int $checkpointEvery = 0): void
{
    LedgerSeeder::make()->stream($stream)->count($count)->checkpointEvery($checkpointEvery)->seed();
}

/**
 * Change a stored entry behind the model, so its stream no longer verifies.
 */
function tamperEntry(string $stream, int $sequence): void
{
    Entry::query()->toBase()
        ->where('stream', $stream)
        ->where('sequence', $sequence)
        ->update(['payload' => json_encode(['tampered' => true])]);
}

/**
 * The database as it is after an update of core, before its migrations ran.
 */
function withoutStreamMigrations(): void
{
    $core = dirname((string) (new ReflectionClass(ChronicleServiceProvider::class))->getFileName(), 2);

    foreach (['000011', '000010', '000009', '000008'] as $number) {
        foreach ((array) glob("$core/database/migrations/*_{$number}_*.php") as $migration) {
            (require (string) $migration)->down();
        }
    }
}

/**
 * A user whose notifications are stored, with the tables that takes.
 */
function userToNotify(): NotifiableUser
{
    Config::set('auth.providers.users.model', NotifiableUser::class);

    Schema::create('users', function (Blueprint $table): void {
        $table->id();
        $table->string('name')->nullable();
    });

    Schema::create('notifications', function (Blueprint $table): void {
        $table->uuid('id')->primary();
        $table->string('type');
        $table->morphs('notifiable');
        $table->text('data');
        $table->timestamp('read_at')->nullable();
        $table->timestamps();
    });

    return NotifiableUser::query()->create(['name' => 'Auditor']);
}

function needsFailureDetail(): void
{
    if (! method_exists(VerificationResult::class, 'failureDetail')) {
        test()->markTestSkipped('Core says why a key cannot be used from 1.18.');
    }
}

/**
 * Make a configured signing key unusable, as an empty public_key does (#93).
 */
function breakKey(string $id, string $publicKey = ''): void
{
    config()->set("chronicle.signing.keys.$id.public_key", $publicKey);
    app()->forgetInstance(KeyRing::class);
    app()->forgetInstance(SigningProvider::class);
}

function needsNothingBound(): void
{
    if (VerificationFailure::tryFrom('nothing_bound') === null) {
        test()->markTestSkipped('Core says that nothing the chain binds is left from 1.21.');
    }
}

function needsRetained(): void
{
    if (! method_exists(IntegrityVerifier::class, 'verifyRetained')) {
        test()->markTestSkipped('Core verifies a pruned ledger from 1.18.');
    }
}

/**
 * Remove the oldest entries of a stream, as chronicle:prune --force does.
 */
function pruneThrough(string $stream, int $sequence): void
{
    Entry::query()->toBase()->where('stream', $stream)->where('sequence', '<=', $sequence)->delete();
}
