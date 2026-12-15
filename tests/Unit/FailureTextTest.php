<?php

declare(strict_types=1);

use Chronicle\Filament\Support\FailureText;
use Chronicle\Verification\ExportVerificationResult;
use Chronicle\Verification\VerificationResult;

it('says a key_unusable signature could not be checked', function () {
    expect(FailureText::label('key_unusable'))->toBe('Signature could not be checked');
});

it('keeps the case name for other codes', function () {
    expect(FailureText::label('payload_hash_mismatch'))->toBe('PayloadHashMismatch');
});

it('shows an unknown code as it is', function () {
    expect(FailureText::label('something_new'))->toBe('something_new')
        ->and(FailureText::label(null))->toBe('unknown');
});

it('adds the reason core gives', function () {
    needsFailureDetail();

    $result = new VerificationResult;
    $result->fail('key_unusable', 'cp1', detail: 'The signing key k1 (ed25519) cannot be used: bad key');
    $export = ExportVerificationResult::failure('key_unusable', 'The signing key k1 (ed25519) cannot be used: bad key');

    expect(FailureText::reason('key_unusable', $result))
        ->toBe('Signature could not be checked: The signing key k1 (ed25519) cannot be used: bad key')
        ->and(FailureText::reason('key_unusable', $export))
        ->toBe('Signature could not be checked: The signing key k1 (ed25519) cannot be used: bad key');
});

it('has no reason without failureDetail()', function () {
    expect(FailureText::reason('key_unusable', new class {}))->toBe('Signature could not be checked');
});

it('adds no reason to other codes', function () {
    needsFailureDetail();

    $result = new VerificationResult;
    $result->fail('payload_hash_mismatch', '01J', detail: 'not shown');

    expect(FailureText::reason('payload_hash_mismatch', $result))->toBe('PayloadHashMismatch');
});

it('says that nothing the chain binds is left yet', function () {
    expect(FailureText::label('nothing_bound'))->toBe('Nothing the chain binds is left yet');
});
