<?php

declare(strict_types=1);

namespace Chronicle\Filament\Support;

use Chronicle\Checkpoints\Checkpoint;
use Chronicle\Entry\Entry;
use Chronicle\Signing\KeyRing;
use Chronicle\Signing\LegacySigningConfigAdapter;
use Throwable;
use WeakMap;

/**
 * A read-only snapshot of core's signing key ring: which keys exist (with an
 * active flag) and how to derive a checkpoint's / entry's SigningKeyState by
 * comparing its stored (algorithm, key_id) to the active key.
 *
 * Reads KeyRing::all() + active() metadata only - never sign() or verify().
 * Provider resolution is local (config-backed); reading algorithm()/keyId()
 * makes no network call. Per-key checkpoint counts come from one cheap
 * aggregate over the checkpoint table.
 *
 * A key whose config cannot be used (an empty public_key, a bad provider) is
 * listed as unusable with the reason core gives, and the other keys still show.
 * Core's all() and active() throw for such a key, so the ring is then read key
 * by key from chronicle.signing.keys (#93).
 */
final readonly class KeyRingSnapshot
{
    /**
     * @param  array<string, array{algorithm: string, keyId: ?string, active: bool, unusable: ?string}>  $keys
     * @param  string|null  $activeUnusable  Why the active key cannot be used, null when it can
     */
    protected function __construct(
        protected array $keys,
        protected string $activeAlgorithm,
        protected ?string $activeKeyId,
        protected ?string $activeUnusable = null,
    ) {}

    /**
     * One snapshot per key ring: it is read on every row, and the ring keeps
     * its providers as long.
     */
    public static function make(): self
    {
        static $snapshots = null;

        if (! $snapshots instanceof WeakMap) {
            $snapshots = new WeakMap;
        }

        $ring = app(KeyRing::class);
        $snapshot = $snapshots[$ring] ?? null;

        if (! $snapshot instanceof self) {
            $snapshot = self::fromRing($ring);
            $snapshots[$ring] = $snapshot;
        }

        return $snapshot;
    }

    public static function fromRing(KeyRing $ring): self
    {
        [$activeAlgorithm, $activeKeyId, $activeUnusable] = self::readActive($ring);

        $keys = [];

        try {
            foreach ($ring->all() as $label => $provider) {
                $algorithm = $provider->algorithm();
                $keyId = $provider->keyId();

                $keys[$label] = self::entry($algorithm, $keyId, $activeAlgorithm, $activeKeyId, self::resolveFailure($ring, $algorithm, $keyId));
            }
        } catch (Throwable) {
            $keys = self::readEach($ring, $activeAlgorithm, $activeKeyId);
        }

        // Core's resolve() names the key in its reason, active() does not.
        foreach ($keys as $key) {
            if ($activeUnusable !== null && $key['active'] && $key['unusable'] !== null) {
                $activeUnusable = $key['unusable'];
            }
        }

        return new self($keys, $activeAlgorithm, $activeKeyId, $activeUnusable);
    }

    /**
     * The active key's algorithm and id, and why it cannot be used. When it
     * cannot be loaded they come from config.
     *
     * @return array{string, ?string, ?string}
     */
    protected static function readActive(KeyRing $ring): array
    {
        try {
            $active = $ring->active();

            return [$active->algorithm(), $active->keyId(), null];
        } catch (Throwable $e) {
            $id = self::signingConfig()['active'] ?? null;
            $id = is_scalar($id) ? (string) $id : null;

            return [self::configuredAlgorithm($id), $id, self::reason($e)];
        }
    }

    /**
     * Read the configured keys one by one, so one that cannot be loaded does
     * not hide the others. A ring not backed by this config lists nothing.
     *
     * @return array<string, array{algorithm: string, keyId: ?string, active: bool, unusable: ?string}>
     */
    protected static function readEach(KeyRing $ring, string $activeAlgorithm, ?string $activeKeyId): array
    {
        $keys = [];

        foreach (self::configuredKeys() as $id => $config) {
            $id = (string) $id;
            $algorithm = self::configuredAlgorithm($id);

            try {
                $provider = $ring->resolve($algorithm, $id);
                $keys["$algorithm:$id"] = self::entry($provider->algorithm(), $provider->keyId(), $activeAlgorithm, $activeKeyId, null);
            } catch (Throwable $e) {
                $keys["$algorithm:$id"] = self::entry($algorithm, $id, $activeAlgorithm, $activeKeyId, self::reason($e));
            }
        }

        return $keys;
    }

    /**
     * Why core cannot resolve a key it loaded, as when its config names no
     * algorithm: what it signed then never verifies. Null when it resolves.
     */
    protected static function resolveFailure(KeyRing $ring, string $algorithm, ?string $keyId): ?string
    {
        try {
            $ring->resolve($algorithm, $keyId);

            return null;
        } catch (Throwable $e) {
            return self::reason($e);
        }
    }

    /**
     * @return array{algorithm: string, keyId: ?string, active: bool, unusable: ?string}
     */
    protected static function entry(string $algorithm, ?string $keyId, string $activeAlgorithm, ?string $activeKeyId, ?string $unusable): array
    {
        return [
            'algorithm' => $algorithm,
            'keyId' => $keyId,
            'active' => $algorithm === $activeAlgorithm && $keyId === $activeKeyId,
            'unusable' => $unusable,
        ];
    }

    /**
     * @return array<array-key, mixed>
     */
    protected static function configuredKeys(): array
    {
        $keys = self::signingConfig()['keys'] ?? null;

        return is_array($keys) ? $keys : [];
    }

    /**
     * The signing config as core reads it, the flat shape of core before 1.10
     * included.
     *
     * @return array<array-key, mixed>
     */
    protected static function signingConfig(): array
    {
        $raw = config('chronicle.signing');
        $config = [];

        foreach (is_array($raw) ? $raw : [] as $key => $value) {
            if (is_string($key)) {
                $config[$key] = $value;
            }
        }

        return LegacySigningConfigAdapter::isLegacy($config) ? LegacySigningConfigAdapter::adapt($config) : $config;
    }

    protected static function configuredAlgorithm(?string $id): string
    {
        $config = $id === null ? null : (self::configuredKeys()[$id] ?? null);
        $algorithm = is_array($config) ? ($config['algorithm'] ?? null) : null;

        return is_string($algorithm) ? $algorithm : 'unknown';
    }

    protected static function reason(Throwable $e): string
    {
        return $e->getMessage() !== '' ? $e->getMessage() : $e::class;
    }

    /**
     * @return array<string, array{algorithm: string, keyId: ?string, active: bool, unusable: ?string}>
     */
    public function keys(): array
    {
        return $this->keys;
    }

    public function activeLabel(): string
    {
        return $this->activeAlgorithm.':'.($this->activeKeyId ?? '');
    }

    /**
     * Why the active key cannot be used, or null when it can.
     */
    public function activeUnusable(): ?string
    {
        return $this->activeUnusable;
    }

    /**
     * Why the key with this algorithm and id cannot be used, or null when it
     * can or is not in the ring.
     */
    public function reasonFor(?string $algorithm, ?string $keyId): ?string
    {
        if ($algorithm === $this->activeAlgorithm && $keyId === $this->activeKeyId && $this->activeUnusable !== null) {
            return $this->activeUnusable;
        }

        foreach ($this->keys as $key) {
            if ($key['algorithm'] === $algorithm && $key['keyId'] === $keyId) {
                return $key['unusable'];
            }
        }

        return null;
    }

    /**
     * Derive state from a stored (algorithm, key_id). A null algorithm (no
     * checkpoint) is Unsigned; a non-active key is Retired - it still verifies
     * historical artifacts, so retired keys stay in the ring.
     */
    public function stateFor(?string $algorithm, ?string $keyId): SigningKeyState
    {
        if ($algorithm === null) {
            return SigningKeyState::Unsigned;
        }

        if ($this->reasonFor($algorithm, $keyId) !== null) {
            return SigningKeyState::Unusable;
        }

        return $algorithm === $this->activeAlgorithm && $keyId === $this->activeKeyId
            ? SigningKeyState::Active
            : SigningKeyState::Retired;
    }

    public function forCheckpoint(Checkpoint $checkpoint): SigningKeyState
    {
        return $this->stateFor($checkpoint->algorithm, $checkpoint->key_id);
    }

    /**
     * Derive an entry's signing-key state from its checkpoint. An entry with no
     * checkpoint (`checkpoint_id` null) is Unsigned, never an error. Reads the
     * already eager-loaded `checkpoint` relation - no new per-row query.
     */
    public function forEntry(Entry $entry): SigningKeyState
    {
        if ($entry->checkpoint_id === null) {
            return SigningKeyState::Unsigned;
        }

        $checkpoint = $entry->checkpoint;

        return $checkpoint instanceof Checkpoint
            ? $this->forCheckpoint($checkpoint)
            : SigningKeyState::Unsigned;
    }

    /**
     * Per-key checkpoint counts keyed "{algorithm}:{key_id}", from one grouped
     * aggregate over the checkpoint table. Never a provider verification.
     *
     * @return array<string, int>
     */
    public function checkpointCounts(): array
    {
        $rows = Checkpoint::query()
            ->toBase()
            ->selectRaw('algorithm, key_id, count(*) as aggregate')
            ->groupBy('algorithm', 'key_id')
            ->get();

        $counts = [];

        foreach ($rows as $row) {
            $algorithm = is_string($row->algorithm) ? $row->algorithm : 'unknown';
            $keyId = is_string($row->key_id) ? $row->key_id : '';
            $counts["$algorithm:$keyId"] = is_numeric($row->aggregate) ? (int) $row->aggregate : 0;
        }

        return $counts;
    }
}
