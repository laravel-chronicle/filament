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

/**
 * A passed result that started at a later entry, as on a pruned stream.
 */
function prunedResult(int $from, int $to = 12): VerificationResult
{
    $result = new VerificationResult;
    $result->covering($from, $to);
    $result->success($to - $from + 1);

    return $result;
}

it('says from which entry a pruned ledger was verified', function () {
    needsRetained();

    $chain = VerificationSummary::chains(['default' => prunedResult(3)], false);
    $stream = VerificationSummary::chains(['tenant:12' => prunedResult(3)], true);
    $job = VerificationSummary::job('chain', prunedResult(3));

    expect([$chain->passed, $chain->title, $chain->body])->toBe([true, 'Chain verified from entry 3', 'Earlier entries are gone or cannot be tied to the chain, as after pruning.'])
        ->and([$stream->title, $stream->body])->toBe(['Stream tenant:12 verified from entry 3', 'Earlier entries are gone or cannot be tied to the chain, as after pruning.'])
        ->and([$job->title, $job->body])->toBe(['Chain verification passed', 'From entry 3. Earlier entries are gone or cannot be tied to the chain, as after pruning.']);
});

it('names the pruned streams among several', function () {
    needsRetained();

    $results = ['default' => passedResult(), 'tenant:12' => prunedResult(3), 'b' => prunedResult(7)];

    foreach (range(1, 5) as $i) {
        $results["t:$i"] = prunedResult(2);
    }

    $summary = VerificationSummary::chains($results, true);

    expect([$summary->passed, $summary->title])->toBe([true, '8 streams verified'])
        ->and($summary->body)->toBe('From a later entry, as earlier ones are gone or cannot be tied to the chain: tenant:12 (3), b (7), t:1 (2), t:2 (2), t:3 (2) and 2 more');
});

it('keeps its texts for a check from entry 1', function () {
    needsRetained();

    $result = prunedResult(1);

    expect(VerificationSummary::chains(['default' => $result], false)->title)->toBe('Chain verified')
        ->and(VerificationSummary::chains(['default' => $result, 'b' => $result], true)->body)->toBeNull()
        ->and(VerificationSummary::job('chain', $result)->body)->toBeNull();
});

it('says a signature could not be checked, with the reason', function () {
    needsFailureDetail();

    $result = new VerificationResult;
    $result->fail('key_unusable', 'C1', detail: 'k1 <b>');

    $chain = VerificationSummary::chains(['default' => $result], false);
    $stream = VerificationSummary::chains(['tenant:12' => $result], true);
    $list = VerificationSummary::chains(['tenant:12' => $result, 'b' => failedResult()], true);
    $job = VerificationSummary::job('chain', $result);

    expect([$chain->passed, $chain->body])->toBe([false, 'Failure: Signature could not be checked: k1 &lt;b&gt;'])
        ->and([$stream->passed, $stream->body])->toBe([false, 'Signature could not be checked: k1 &lt;b&gt;'])
        ->and([$list->passed, $list->body])->toBe([false, 'tenant:12: Signature could not be checked: k1 &lt;b&gt;<br>b: PayloadHashMismatch at entry 01J'])
        ->and([$job->passed, $job->body])->toBe([false, 'Failure: Signature could not be checked: k1 &lt;b&gt;']);
});

it('names no entry for a segment whose signature could not be checked', function () {
    needsFailureDetail();

    // The id there is a checkpoint's; the reason names the key.
    $result = new VerificationResult;
    $result->fail('key_unusable', 'CP1', detail: 'k1 broke');

    $summary = VerificationSummary::segments(['default' => $result], ['default' => [2, 5]], false);

    expect([$summary->passed, $summary->body])->toBe([false, 'Failure: Signature could not be checked: k1 broke']);
});

it('says that nothing after the entry left can be verified yet', function () {
    $result = new VerificationResult;
    $result->fail('nothing_bound', '01J', 12);
    $text = 'Nothing after entry 12 is left: nothing the chain binds can be verified before the next entry is recorded.';

    $chain = VerificationSummary::chains(['default' => $result], false);
    $stream = VerificationSummary::chains(['tenant:12' => $result], true);
    $list = VerificationSummary::chains(['tenant:12' => $result, 'b' => passedResult()], true);
    $job = VerificationSummary::job('chain', $result);

    expect([$chain->passed, $chain->title, $chain->body])->toBe([false, 'Chain verification failed', "Failure: $text"])
        ->and([$stream->passed, $stream->body])->toBe([false, $text])
        ->and([$list->passed, $list->body])->toBe([false, "tenant:12: $text"])
        ->and([$job->passed, $job->body])->toBe([false, "Failure: $text"]);
});

it('names the entry id when core gives no sequence', function () {
    $result = new VerificationResult;
    $result->fail('nothing_bound', '01J');

    expect(VerificationSummary::chains(['tenant:12' => $result], true)->body)
        ->toBe('Nothing after entry 01J is left: nothing the chain binds can be verified before the next entry is recorded.');
});
