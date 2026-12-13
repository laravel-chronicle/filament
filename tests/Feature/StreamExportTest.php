<?php

declare(strict_types=1);

use Chronicle\Filament\Jobs\ComplianceReportJob;
use Chronicle\Filament\Jobs\ExportLedgerJob;
use Chronicle\Filament\Jobs\ExportStreamJob;
use Chronicle\Filament\Jobs\StreamReportJob;
use Chronicle\Filament\Resources\ChronicleEntryResource\Pages\ListEntries;
use Chronicle\Filament\Support\ComplianceReportStore;
use Chronicle\Filament\Support\ExportArtifactStore;
use Chronicle\Filament\Support\StreamChoice;
use Chronicle\Reports\ComplianceReport;
use Chronicle\Verification\ExportVerifier;
use Illuminate\Contracts\Filesystem\Filesystem;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Livewire\Livewire;

beforeEach(function () {
    Storage::fake('local');
    Config::set('chronicle-filament.exports.disk', 'local');
});

function fileInBundle(Filesystem $disk, string $path, string $file): string
{
    $tmp = (string) tempnam(sys_get_temp_dir(), 'chronicle-test-');
    file_put_contents($tmp, (string) $disk->get($path));
    $zip = new ZipArchive;
    $zip->open($tmp);
    $contents = (string) $zip->getFromName($file);
    $zip->close();
    unlink($tmp);

    return $contents;
}

it('exports the chosen stream', function (string $stream, string $name) {
    needsStreams();
    seedStream('default', 2, 2);
    seedStream($stream, 5, 5);

    Livewire::test(ListEntries::class)
        ->callAction('exportLedger', data: ['stream' => $stream])
        ->assertHasNoActionErrors()
        ->assertNotified('Export queued');

    $store = app(ExportArtifactStore::class);
    $artifact = $store->latest();
    $dir = $store->extractToLocalDir((string) $store->disk()->get((string) $artifact?->path));

    try {
        $result = app(ExportVerifier::class)->verify($dir);
    } finally {
        $store->deleteLocalDir($dir);
    }

    expect($artifact?->name)->toMatch('/^chronicle-export-'.$name.'-\d{8}-\d{6}-\w{8}\.zip$/')
        ->and($result->isValid())->toBeTrue()
        ->and($result->entryCount())->toBe(5)
        ->and(json_decode(fileInBundle($store->disk(), $artifact->path, 'manifest.json'), true)['stream'])->toBe($stream);
})->with([['tenant:1.2', 'tenant-1-2'], ['12', '12']]);

it('reports on the chosen stream', function () {
    needsStreams();
    seedStream('default', 2);
    seedStream('tenant:12', 5);

    Livewire::test(ListEntries::class)
        ->callAction('complianceReport', data: ['from' => null, 'to' => null, 'stream' => 'tenant:12'])
        ->assertHasNoActionErrors();

    $store = app(ComplianceReportStore::class);
    $artifact = $store->latest();
    $signature = json_decode(fileInBundle($store->disk(), (string) $artifact?->path, ComplianceReportStore::SIGNATURE), true);

    expect($artifact?->name)->toStartWith('chronicle-report-tenant-12-')
        ->and($signature['stream'])->toBe('tenant:12')
        ->and($signature['entryCount'])->toBe(5)
        ->and(app(ComplianceReport::class)->verify(
            $signature['reportHash'], $signature['signature'], $signature['algorithm'], $signature['keyId'],
        ))->toBeTrue();
});

it('counts the entries of the chosen stream for the queue', function () {
    needsStreams();
    Config::set('chronicle-filament.exports.queue_threshold', 3);
    seedStream('default', 2);
    seedStream('12', 5);
    Queue::fake();

    Livewire::test(ListEntries::class)->callAction('complianceReport', data: ['from' => null, 'to' => null, 'stream' => 'default']);
    Queue::assertNothingPushed();

    Livewire::test(ListEntries::class)->callAction('complianceReport', data: ['from' => null, 'to' => null, 'stream' => '12']);
    Queue::assertPushed(StreamReportJob::class, fn (StreamReportJob $job): bool => $job->stream === '12');
});

it('names the stream in the messages of the jobs', function () {
    needsStreams();
    $user = userToNotify();
    seedStream('default', 2);
    seedStream('tenant:12', 5);

    (new ExportStreamJob($user->getKey(), 'tenant:12'))->handle();
    (new StreamReportJob(null, null, $user->getKey(), 'tenant:12'))->handle();

    $bodies = DB::table('notifications')->pluck('data')->map(fn (string $data): string => json_decode($data, true)['body']);

    expect($bodies->filter(fn (string $body): bool => str_contains($body, ': 5 entries of tenant:12, dataset hash ')))->toHaveCount(1)
        ->and($bodies->filter(fn (string $body): bool => str_contains($body, ': 5 entries of tenant:12 for all entries.')))->toHaveCount(1);
});

it('keeps the names and messages without named streams', function () {
    $user = userToNotify();
    $this->seedLedger(count: 3);

    (new ExportLedgerJob($user->getKey()))->handle();
    (new ComplianceReportJob(null, null, $user->getKey()))->handle();

    $bodies = DB::table('notifications')->pluck('data')->implode("\n");
    $reports = app(ComplianceReportStore::class);

    expect(app(ExportArtifactStore::class)->latest()?->name)->toMatch('/^chronicle-export-\d{8}-\d{6}-\w{8}\.zip$/')
        ->and($reports->latest()?->name)->toMatch('/^chronicle-report-\d{8}-\d{6}-\w{8}\.zip$/')
        ->and(json_decode(fileInBundle($reports->disk(), (string) $reports->latest()?->path, ComplianceReportStore::SIGNATURE), true))
        ->not->toHaveKey('stream')
        ->and($bodies)->toContain(': 3 entries, dataset hash ')->toContain(': 3 entries for all entries.');
});

it('says that a file holds one stream', function (string $action, string $with, string $without) {
    needsStreams();
    $description = fn (): string => (string) Livewire::test(ListEntries::class)
        ->mountAction($action)->instance()->getMountedAction()?->getModalDescription();
    seedStream('default', 1);

    expect($description())->toContain($without)->not->toContain($with);

    seedStream('tenant:12', 1);
    app()->forgetScopedInstances();

    expect($description())->toContain($with)->not->toContain($without);
})->with([
    ['exportLedger', 'one stream', 'the entire dataset'],
    ['complianceReport', 'the whole stream', 'the whole ledger'],
]);

it('writes nothing for a stream that does not exist', function () {
    needsStreams();
    seedStream('default', 2);
    seedStream('tenant:12', 2);

    Livewire::test(ListEntries::class)->callAction('exportLedger', data: ['stream' => 'tenant:13']);
    Livewire::test(ListEntries::class)->callAction('complianceReport', data: ['from' => null, 'to' => null, 'stream' => 'tenant:13']);

    // As a crafted call would, past the form.
    $page = Livewire::test(ListEntries::class)->instance();
    $actions = collect((new ReflectionMethod($page, 'getHeaderActions'))->invoke($page))->keyBy(fn ($action): string => $action->getName());
    $actions['exportLedger']->getActionFunction()(['stream' => 'tenant:13']);
    $actions['complianceReport']->getActionFunction()(['stream' => 'tenant:13']);

    expect(Storage::disk('local')->allFiles())->toBe([]);
});

it('exports nothing when the migrations of core have not run', function () {
    needsStreams();
    $this->seedLedger(count: 3);
    withoutStreamMigrations();

    Livewire::test(ListEntries::class)->callAction('exportLedger')->assertNotified(StreamChoice::notReady());
    Livewire::test(ListEntries::class)
        ->callAction('complianceReport', data: ['from' => null, 'to' => null])
        ->assertNotified(StreamChoice::notReady());

    expect(Storage::disk('local')->allFiles())->toBe([]);
});

it('queues an export of a named stream in a job that 1.5.0 does not have', function () {
    needsStreams();
    seedStream('default', 1);
    Queue::fake();

    Livewire::test(ListEntries::class)->callAction('exportLedger');
    Queue::assertPushed(ExportLedgerJob::class, 1);

    seedStream('tenant:12', 1);
    app()->forgetScopedInstances();

    Livewire::test(ListEntries::class)->callAction('exportLedger', data: ['stream' => 'tenant:12']);
    Queue::assertPushed(ExportLedgerJob::class, 1);
    Queue::assertPushed(ExportStreamJob::class, fn (ExportStreamJob $job): bool => $job->stream === 'tenant:12');
});
