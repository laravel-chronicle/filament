<?php

declare(strict_types=1);

use Chronicle\Filament\Support\VerificationSummary;
use Chronicle\Verification\VerificationFailure;
use Chronicle\Verification\VerificationResult;

function passedResult(): VerificationResult
{
    $result = new VerificationResult;
    $result->success(3);

    return $result;
}

function failedResult(string $entry = '01J'): VerificationResult
{
    $result = new VerificationResult;
    $result->fail(VerificationFailure::PayloadHashMismatch->value, $entry);

    return $result;
}

it('keeps the texts for a ledger without named streams', function () {
    $passed = VerificationSummary::chains(['default' => passedResult()], false);
    $failed = VerificationSummary::chains(['default' => failedResult()], false);
    $segment = VerificationSummary::segments(['default' => passedResult()], ['default' => [2, 5]], false);
    $broken = VerificationSummary::segments(['default' => failedResult()], ['default' => [2, 5]], false);

    expect([$passed->passed, $passed->title, $passed->body])->toBe([true, 'Chain verified', null])
        ->and([$failed->passed, $failed->title, $failed->body])->toBe([false, 'Chain verification failed', 'Failure: PayloadHashMismatch'])
        ->and([$segment->passed, $segment->title, $segment->body])->toBe([true, 'Segment 2-5 verified', null])
        ->and([$broken->passed, $broken->title, $broken->body])
        ->toBe([false, 'Segment 2-5 verification failed', 'First failure at entry 01J: PayloadHashMismatch']);
});

it('names one stream', function (string $stream) {
    $passed = VerificationSummary::chains([$stream => passedResult()], true);
    $failed = VerificationSummary::chains([$stream => failedResult()], true);

    expect([$passed->passed, $passed->title, $passed->body])->toBe([true, "Stream $stream verified", null])
        ->and([$failed->passed, $failed->title, $failed->body])
        ->toBe([false, "Stream $stream failed verification", 'PayloadHashMismatch at entry 01J']);
})->with(['tenant:12', '12', 'default']);

it('counts the streams that passed', function () {
    $summary = VerificationSummary::chains(['12' => passedResult(), 'a' => passedResult()], true);

    expect([$summary->passed, $summary->title, $summary->body])->toBe([true, '2 streams verified', null]);
});

it('names the streams that failed', function () {
    $summary = VerificationSummary::chains(['12' => failedResult(), 'a' => passedResult(), 'b' => failedResult('02K')], true);

    expect([$summary->passed, $summary->title, $summary->body])->toBe([
        false,
        '2 of 3 streams failed verification',
        '12: PayloadHashMismatch at entry 01J<br>b: PayloadHashMismatch at entry 02K',
    ]);
});

it('names five streams and counts the rest', function (int $failed, string $last) {
    $results = [];

    foreach (range(1, $failed) as $i) {
        $results["tenant:$i"] = failedResult();
    }

    $lines = explode('<br>', (string) VerificationSummary::chains($results, true)->body);

    expect($lines)->toHaveCount($failed > 5 ? 6 : 5)->and(end($lines))->toBe($last);
})->with([[5, 'tenant:5: PayloadHashMismatch at entry 01J'], [8, 'and 3 more']]);

it('names the stream of a segment', function () {
    $ranges = ['tenant:12' => [3, 5]];
    $passed = VerificationSummary::segments(['tenant:12' => passedResult()], $ranges, true);
    $failed = VerificationSummary::segments(['tenant:12' => failedResult()], $ranges, true);

    expect([$passed->passed, $passed->title, $passed->body])->toBe([true, 'Segment 3-5 of tenant:12 verified', null])
        ->and([$failed->passed, $failed->title, $failed->body])
        ->toBe([false, 'Segment 3-5 of tenant:12 failed verification', 'PayloadHashMismatch at entry 01J']);
});

it('sums up segments of several streams', function () {
    $ranges = ['12' => [3, 5], 'default' => [1, 9]];
    $passed = VerificationSummary::segments(['12' => passedResult(), 'default' => passedResult()], $ranges, true);
    $failed = VerificationSummary::segments(['12' => failedResult(), 'default' => passedResult()], $ranges, true);

    expect([$passed->passed, $passed->title, $passed->body])->toBe([true, 'Segments of 2 streams verified', null])
        ->and([$failed->passed, $failed->title, $failed->body])
        ->toBe([false, 'Segments of 1 of 2 streams failed verification', '12 3-5: PayloadHashMismatch at entry 01J']);
});

it('names the checkpoint whose entry is gone', function () {
    $result = new VerificationResult;
    $result->fail('checkpoint_head_mismatch', 'C1');

    expect(VerificationSummary::chains(['tenant:12' => $result], named: true)->body)
        ->toBe('CheckpointHeadMismatch at checkpoint C1');
});
