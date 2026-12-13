<?php

declare(strict_types=1);

namespace Chronicle\Filament\Support;

use Filament\Forms\Components\Select;
use Filament\Notifications\Notification;

/**
 * The stream an action works on: the field that asks for it, and what was
 * chosen. A form can be sent with any value, so the action checks it again.
 */
final class StreamChoice
{
    /**
     * The field, for the form of an action. Empty when the ledger has no streams
     * to choose from.
     *
     * @param  bool  $all  Whether all streams can be chosen
     * @return list<Select>
     */
    public static function field(bool $all): array
    {
        $streams = app(LedgerStreams::class);

        if (! $streams->inUse()) {
            return [];
        }

        $options = $streams->options();

        if ($all) {
            $options = [LedgerStreams::ALL => 'All streams ('.count($options).')'] + $options;
        }

        return [
            Select::make('stream')
                ->label('Stream')
                ->options($options)
                ->default(array_key_first($options))
                ->selectablePlaceholder(false)
                ->searchable()
                ->required(),
        ];
    }

    /**
     * The chosen stream, or null after telling the user why there is none.
     *
     * @param  array<array-key, mixed>  $data  Of the form
     * @param  bool  $all  Whether all streams can be chosen, which is then the default
     */
    public static function from(array $data, bool $all): ?string
    {
        if (! self::ready()) {
            return null;
        }

        $stream = $data['stream'] ?? ($all ? LedgerStreams::ALL : LedgerStreams::DEFAULT);
        $stream = is_int($stream) ? (string) $stream : $stream;
        $streams = app(LedgerStreams::class);

        $known = is_string($stream) && (
            ($all && $stream === LedgerStreams::ALL)
            // An empty ledger has the default stream too.
            || ($stream === LedgerStreams::DEFAULT && ! $streams->inUse())
            || array_key_exists($stream, $streams->heads())
        );

        if ($known) {
            return $stream;
        }

        Notification::make()->title('Stream not found')->danger()->send();

        return null;
    }

    /**
     * " of <stream>" for a message, or nothing on a ledger without streams.
     */
    public static function suffix(string $stream): string
    {
        return app(LedgerStreams::class)->inUse() ? " of $stream" : '';
    }

    /**
     * The start of a file name. The default stream has the name it always had.
     */
    public static function fileName(string $prefix, string $stream): string
    {
        return $stream === LedgerStreams::DEFAULT ? $prefix : $prefix.strtr($stream, [':' => '-', '.' => '-']).'-';
    }

    /**
     * Whether core can read its streams. Tells the user what to do if not.
     */
    public static function ready(): bool
    {
        if (app(LedgerStreams::class)->ready()) {
            return true;
        }

        self::notReady()->send();

        return false;
    }

    public static function notReady(): Notification
    {
        return Notification::make()
            ->title("Core's migrations have not run")
            ->body('Run php artisan chronicle:install --migrate.')
            ->danger();
    }
}
