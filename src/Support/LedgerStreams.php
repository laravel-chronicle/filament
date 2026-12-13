<?php

declare(strict_types=1);

namespace Chronicle\Filament\Support;

use Chronicle\Entry\Entry;
use Chronicle\Filament\Resources\ChronicleEntryResource;
use Chronicle\Hashing\ChainHasher;
use Chronicle\Verification\CheckpointChainVerifier;
use Chronicle\Verification\IntegrityVerifier;
use Chronicle\Verification\VerificationResult;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Config;
use JsonException;
use RuntimeException;

/**
 * The streams of the ledger. Since core 1.18 a ledger can hold several hash
 * chains, each with its own sequence from 1. An older core has only the one
 * called `default`, and everything here then speaks of that.
 *
 * The only place that calls what core before 1.18 does not have.
 */
final class LedgerStreams
{
    public const DEFAULT = 'default';

    /**
     * Stands for every stream. Not a name a stream can have.
     */
    public const ALL = '*';

    /**
     * The most streams to name one by one; the rest is counted.
     */
    public const NAMED = 5;

    private ?bool $ready = null;

    private ?bool $inUse = null;

    /**
     * Whether core has streams.
     */
    public static function supported(): bool
    {
        return class_exists('Chronicle\\Streams\\StreamName');
    }

    /**
     * The stream of an entry. Reads the raw attributes, as an application can
     * forbid to read one that is not there.
     */
    public static function of(Entry $entry): string
    {
        $stream = $entry->getAttributes()['stream'] ?? null;

        return is_string($stream) ? $stream : self::DEFAULT;
    }

    /**
     * False when core has streams and its migrations for them have not run. On
     * SQLite its verifiers then pass without reading an entry.
     */
    public function ready(): bool
    {
        if (! self::supported()) {
            return true;
        }

        if ($this->ready === null) {
            $entry = $this->entry();
            $schema = $entry->getConnection()->getSchemaBuilder();

            $this->ready = $schema->hasTable($this->registry())
                && $schema->hasColumn($entry->getTable(), 'stream');
        }

        return $this->ready;
    }

    /**
     * Whether the ledger has, or had, a stream other than the default one. Asked
     * many times per page, so it is kept for the request.
     */
    public function inUse(): bool
    {
        if ($this->inUse === null) {
            $streams = $this->read();

            $this->inUse = array_diff([...array_keys($streams['heads']), ...$streams['emptied']], [self::DEFAULT]) !== [];
        }

        return $this->inUse;
    }

    /**
     * The highest sequence of every stream that has entries, by name.
     *
     * Reads the names from core's registry and looks up one entry for each, so
     * the size of the ledger does not matter.
     *
     * @return array<string, int>
     */
    public function heads(): array
    {
        return $this->read()['heads'];
    }

    /**
     * The streams that had entries and have none left. They were pruned, or
     * somebody deleted them.
     *
     * @return list<string>
     */
    public function emptied(): array
    {
        return $this->read()['emptied'];
    }

    /**
     * @return array{heads: array<string, int>, emptied: list<string>}
     */
    private function read(): array
    {
        if (! self::supported() || ! $this->ready()) {
            $head = $this->entry()->newQuery()->max('sequence');

            return ['heads' => is_numeric($head) ? [self::DEFAULT => (int) $head] : [], 'emptied' => []];
        }

        $entry = $this->entry();
        $registry = $this->registry();

        $head = fn (Builder $entries): Builder => $entries
            ->selectRaw('max(sequence)')
            ->whereColumn($entry->getTable().'.stream', "$registry.stream");

        $heads = [];
        $emptied = [];

        // Through the model, so a stream its global scopes hide is not listed.
        // Without them, such a stream is not taken for an emptied one.
        foreach ($entry->getConnection()->table($registry)
            ->select("$registry.stream")
            ->selectSub($head($entry->newQuery()), 'head')
            ->selectSub($head($entry->newQueryWithoutScopes()), 'last')
            ->orderBy("$registry.stream")
            ->get() as $row) {
            ['stream' => $stream, 'head' => $sequence, 'last' => $last] = (array) $row;

            if (! is_string($stream)) {
                continue;
            }

            if (is_numeric($sequence)) {
                $heads[$stream] = (int) $sequence;
            } elseif ($last === null) {
                $emptied[] = $stream;
            }
        }

        return ['heads' => $heads, 'emptied' => $emptied];
    }

    /**
     * The highest sequence of one stream, 0 without entries.
     */
    public function head(string $stream = self::DEFAULT): int
    {
        return $this->highest($this->entry()->newQuery(), $stream);
    }

    /**
     * The same, also counting what global scopes hide. Core verifies without them.
     */
    public function last(string $stream): int
    {
        return $this->highest($this->entry()->newQueryWithoutScopes(), $stream);
    }

    /**
     * @param  Builder<Entry>  $query
     */
    private function highest(Builder $query, string $stream): int
    {
        if (self::supported() && $this->ready()) {
            $query->where('stream', $stream);
        } elseif ($stream !== self::DEFAULT) {
            return 0;
        }

        $head = $query->max('sequence');

        return is_numeric($head) ? (int) $head : 0;
    }

    /**
     * The streams to choose from, the default one first.
     *
     * @return array<string, string>
     */
    public function options(): array
    {
        $names = array_map(strval(...), array_keys($this->heads()));
        $options = array_combine($names, $names);

        return isset($options[self::DEFAULT]) ? [self::DEFAULT => self::DEFAULT] + $options : $options;
    }

    /**
     * What the hash of the first entry of a stream is chained to.
     */
    public function genesis(string $stream): string
    {
        $genesis = $this->call(app(ChainHasher::class), 'genesis', $stream);

        return is_string($genesis) ? $genesis : ChainHasher::GENESIS;
    }

    public function integrity(string $stream): IntegrityVerifier
    {
        return $this->forStream(app(IntegrityVerifier::class), $stream);
    }

    /**
     * Verify everything a stream still holds. On a pruned stream core 1.18 starts
     * at the first entry that is left; an older core starts at entry 1, so there
     * a pruned stream fails as it always did.
     *
     * @throws JsonException
     */
    public function verifyWhole(string $stream): VerificationResult
    {
        $verifier = $this->integrity($stream);
        $result = $this->call($verifier, 'verifyRetained');

        return $result instanceof VerificationResult ? $result : $verifier->verify();
    }

    public function spine(string $stream): CheckpointChainVerifier
    {
        return $this->forStream(app(CheckpointChainVerifier::class), $stream);
    }

    /**
     * The argument for core's export and report, to be spread into the call.
     *
     * @return array<string, string>
     */
    public function argument(string $stream): array
    {
        $this->mustBeReady();

        return self::supported() ? ['stream' => $stream] : [];
    }

    /**
     * @template T of object
     *
     * @param  T  $verifier
     * @return T
     */
    private function forStream(object $verifier, string $stream): object
    {
        $this->mustBeReady();

        $scoped = $this->call($verifier, 'forStream', $stream);

        if ($scoped instanceof $verifier) {
            return $scoped;
        }

        // Never hand out a verifier that reads another stream than asked for.
        return $stream === self::DEFAULT
            ? $verifier
            : throw new RuntimeException("This version of core can't verify the stream [$stream].");
    }

    /**
     * A button checks this before and says so. This is for a job that was queued
     * before an update.
     */
    private function mustBeReady(): void
    {
        if (! $this->ready()) {
            throw new RuntimeException("Core's migrations have not run. Run php artisan chronicle:install --migrate.");
        }
    }

    /**
     * Call a method that core before 1.18 does not have. Null without it.
     */
    private function call(object $target, string $method, string ...$arguments): mixed
    {
        return method_exists($target, $method) ? $target->{$method}(...$arguments) : null;
    }

    private function entry(): Entry
    {
        $model = ChronicleEntryResource::getModel();

        return new $model;
    }

    private function registry(): string
    {
        return Config::string('chronicle.tables.streams', 'chronicle_streams');
    }
}
