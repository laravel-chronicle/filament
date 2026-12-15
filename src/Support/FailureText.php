<?php

declare(strict_types=1);

namespace Chronicle\Filament\Support;

use Chronicle\Verification\VerificationFailure;

/**
 * How a failure code from core reads in the panel. Codes are matched as
 * strings: core before 1.18 has no case for the newer ones.
 */
final class FailureText
{
    public const KEY_UNUSABLE = 'key_unusable';

    public const NOTHING_BOUND = 'nothing_bound';

    public static function label(?string $code): string
    {
        return match (true) {
            $code === null => 'unknown',
            // The key is configured but cannot verify: a config error, not tampering.
            $code === self::KEY_UNUSABLE => 'Signature could not be checked',
            // Core 1.21: a pruned stream holds nothing the chain binds yet. Still a failure.
            $code === self::NOTHING_BOUND => 'Nothing the chain binds is left yet',
            default => VerificationFailure::tryFrom($code)->name ?? $code,
        };
    }

    /**
     * What core says about the failure, such as which key cannot be used and
     * why. Core gives it from 1.18. Plain text, not escaped.
     */
    public static function detail(object $result): ?string
    {
        $detail = method_exists($result, 'failureDetail') ? $result->failureDetail() : null;

        return is_string($detail) && $detail !== '' ? $detail : null;
    }

    /**
     * The label, and for key_unusable the reason core gives. Plain text, not escaped.
     */
    public static function reason(?string $code, object $result): string
    {
        $detail = $code === self::KEY_UNUSABLE ? self::detail($result) : null;

        return self::label($code).($detail === null ? '' : ": $detail");
    }
}
