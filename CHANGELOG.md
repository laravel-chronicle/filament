# Changelog

All notable changes to `laravel-chronicle/filament` are documented here.
The format is based on [Keep a Changelog](https://keepachangelog.com/en/1.1.0/)
and this project adheres to [Semantic Versioning](https://semver.org/).

## [Unreleased]

---

## [1.7.0] - 2026-12-15

Clearer verification failures, and a panel that renders with a broken signing key. Core 1.13 and later still works. No migrations.

### Changed

- A `key_unusable` failure (core 1.18: a signing key whose config cannot be used) now reads "Signature could not be checked", with the key and the reason core gives, in the verify and export notifications. It was shown as `KeyUnusable` or `key_unusable`, next to the same red state as tampering. It is still a failed check. The failure text in the notifications is escaped, as it now carries core's reason (#89).
- With core 1.21, *Verify chain* on a stream pruned down to its checkpoint head says "Nothing after entry N is left: nothing the chain binds can be verified before the next entry is recorded." It showed `ChainHashMismatch`, which reads like tampering. It is still a failed check, as nothing was verified (#90).

### Fixed

- The entry list, the entry page and the key-ring widget render when a signing key cannot be loaded, such as one with an empty `public_key` or no `algorithm` in its config. They failed with core's exception. Such a key is now marked *Unusable* in red, the tooltip and the entry page give the reason core gives, and the other keys still show. A key that loads but fails only when it verifies, such as a broken ECDSA PEM, is not caught here: verification reports it (#93).

---

## [1.6.0] - 2026-12-13

Support for the streams of core 1.18 (#83). Core 1.13 and later still works, and nothing changes for a ledger without named streams. There are no new migrations.

**Run `php artisan queue:restart` after the update.** Work on named streams is queued in new jobs, which a worker that still runs 1.5 can't take for a check of the `default` stream.

### Added

- A *Stream* column and filter, and the stream on the entry page.
- *Verify chain* asks for a stream or all of them, and stores a result for each.
- The newest entry of all streams is first in the list, as every stream counts from 1.
- *Export ledger* and *Compliance report* ask for a stream. The file name, the notification and the report's `signature.json` say which one it is.
- The verify, export and report actions stop with a message when core 1.18 is installed and its migrations have not run.

### Fixed

On a ledger with named streams:

- *Verify segment* checked the `default` stream, whichever rows were selected, so changed entries of other streams passed.
- *Verify chain* checked the `default` stream only. A ledger without entries in it was reported as verified with 0 entries checked.
- A result became stale when another stream got new entries, and stayed *Verified* when its own did.
- *Previous hash* showed the hash of an entry of the `default` stream.
- The spine check of the health widget read the checkpoints of the `default` stream only.
- Entries of other streams, or entries added during a check, could count as covered by it.

A stream whose entries were deleted stays visible: the spine check and *Verify chain* fail when it has checkpoints, and otherwise say that it has no entries.

On every ledger:

- *Verify chain* failed on every pruned ledger, at the first entry that is left. With core 1.18 it verifies what is left, as `chronicle:verify --resume` does, and says from which entry. That is the entry after the oldest one left: nothing ties the oldest one, or an entry kept by a legal hold in front of the gap, to the chain. Entries deleted from the front look the same as pruned ones. With an older core it fails as before (#84).
- With recent versions of Filament, the list page loaded the stored results about 15 times, and the tooltip ran one query per row. Each is now loaded once.

### Internal

- CI also runs the tests and PHPStan against core `main`.

---

## [1.5.0] - 2026-07-17

### Security

- Execution-time authorization on every gated action (defense in depth). Filament's `->visible()` only hides a button - it does not stop a crafted request that invokes the action directly - so every gated action now **re-checks its own gate at the top of its `->action()` closure and refuses when denied**. This closes a gap where the per-row `verifyEntry` action and the `verifySegment` bulk action ran with no execution-time guard; the `verifyChain`, `verifyAllAnchors`, `exportLedger`, `verifyExport`, `downloadLatestExport`, `complianceReport`, and `downloadLatestReport` header actions now re-check the same gate their `->visible()` uses, matching the `eraseSubject` / `verifyAnchor` reference pattern (render-time and execution-time authorization can no longer disagree). On denial a notification is sent and no work is performed - nothing verified or recorded, no job dispatched, no bundle egressed. Purely additive: no behaviour change for authorized callers.

### Changed

- `composer.json` now requires `ext-intl` (alongside `ext-sodium` / `ext-openssl` / `ext-zip`), needed by the verification / test surface.
- `composer.json` support metadata gains a support `email` and `docs` URL, plus a GitHub `funding` entry; the README gains status badges (Tests, PHPStan, Packagist version / downloads, license).

### Internal

- `ExecutionTimeGuardTest`: a self-enforcing behavioural sweep that, for every gated action, drives the real `->action()` closure with the gate forced off and asserts it denies at execution (denial notification + no side effect) - so "hidden button" and "denied execution" are proven as separate assertions - plus a structural tripwire pinning the registered action set so a newly added action cannot skip a denial test. Adds a focused `verifyEntry` defense-in-depth regression test.
- `ExportArtifactStore`: replaced the three terse `@codeCoverageIgnore` comments on the temp-file / zip-open / temp-dir I/O failure paths with one-line justifications for why each is untestable without mocking the runtime (all allocate under the non-redirectable system temp dir). Comments only - no behaviour change.
- CI / repo tooling: PHPStan and code-style now consume the shared `laravel-chronicle/.github` reusable workflows, the test workflow gains a `pull_request` trigger, and Dependabot auto-merge plus issue / pull-request automation workflows are added; the standalone `pint.yml` and `test-cover.yml` workflows and `.github/FUNDING.yml` are removed, `dependabot.yml` is refreshed, and a package-specific `CONTRIBUTING.md` is added.

---

## [1.4.0] - 2026-07-07

`laravel-chronicle/filament` v1.4 - export & reporting. Surfaces core's verifiable export
(a signed `entries.ndjson` + `manifest.json` + `signature.json` bundle), an
export-verification action, and signed compliance reports over a period - all **read-only**
w.r.t. the ledger; the only things written are artifact files on a storage disk.

### Added

- Confirmed core 1.13's export / reporting / verify surface - `Chronicle\Exports\ExportManager::export()` (writes a signed `entries.ndjson`/`manifest.json`/`signature.json` bundle, full-dataset, appends nothing to the ledger), `Chronicle\Verification\ExportVerifier::verify()` -> `ExportVerificationResult` (`isValid`/`failureCode`/`entryCount`/`datasetHash`/`chainHead`), and `Chronicle\Reports\ComplianceReport::generate()` -> `ComplianceReportResult` - recorded in `docs/chronicle-filament-v1.4-E1-core-confirmation.md`.
- `exports.*` / `reporting.*` config + enablement gates. New `exports.enabled` (default `true`), `exports.disk` (null follows the app's default filesystem disk), `exports.path` (`chronicle-exports`), `exports.queue_threshold` (`1000`), and `reporting.enabled` (default `true`) config blocks. New `ChronicleFilamentPlugin` fluent toggles + getters: `->exports()`/`isExportsEnabled()` and `->reporting()`/`isReportingEnabled()` (fluent override -> config, default true). No export/report surfaces wired yet.
- Export authorization gate. New `ChronicleFilamentPlugin::exportAuthorize(Closure)` fluent setter and `canExport(?Model)` gate. Because an export egresses the **whole dataset**, `canExport()` **defaults to the verify gate** (`canVerify()`) and is never wider - a non-verifier can never export; `->exportAuthorize()` can only tighten it below verify.
- Export disk / path / queue-threshold resolution. New `ChronicleFilamentPlugin` getters: `getExportsDisk()` (the plugin's `exports.disk` config, else the app's default filesystem disk), `getExportsPath()` (default `chronicle-exports`), and `getExportsQueueThreshold()` (report queue threshold, default `1000`). No artifacts are written yet - E2/E3 consume these.
- Export-bundle disk helper. New `Chronicle\Filament\Support\ExportArtifactStore` zips core's `entries.ndjson`/`manifest.json`/`signature.json` from an export directory into a uniquely named `.zip` on `exports.disk`, lists prior bundles (newest first), and extracts a bundle back to a temp directory for re-verification; new `ExportArtifact` value object (`name`/`path`/`sizeBytes`/`lastModified`). Adds the `ext-zip` runtime requirement. Read-only w.r.t. the ledger - writes only artifact files.
- Verifiable **Export ledger** action (always queued). A list-page header action dispatches `Chronicle\Filament\Jobs\ExportLedgerJob`, which runs core's `ExportManager::export()`, zips the signed bundle onto `exports.disk`, and notifies the initiating user with the entry count and dataset hash. Gated on `->exports()` + `canExport()`; the confirmation states the full-dataset egress. Read-only - writes only artifact files, appends nothing to the ledger.
- **Verify export** action. A list-page header action that re-verifies a signed bundle - picked from `exports.disk` or uploaded as a zip - by unpacking it to a temp directory and running core's `ExportVerifier::verify()`, then reporting validity plus the decoded failure code and entry count / dataset hash / chain head. Temp files are cleaned up. Gated on `->exports()` + `canExport()`.
- Last-export widget + **Download latest export** action. A `StatsOverviewWidget` summarises the export bundles on `exports.disk` (count, latest bundle name / size / generated-at) reading disk metadata only; a header action streams the newest bundle for download. The widget is gated on `->exports()`; the download additionally on `canExport()` (it egresses the dataset). Hidden when exports are disabled.
- Compliance-report disk helper. New `Chronicle\Filament\Support\ComplianceReportStore` zips a signed report's `report.html` and a machine-verifiable `signature.json` (`reportHash`/`signature`/`algorithm`/`keyId`, re-checkable via core's `ComplianceReport::verify()`) into a uniquely named `.zip` on `exports.disk` under its own `chronicle-reports/` prefix - kept separate from export bundles so the export listing never mixes the two - and lists prior reports (newest first); new `ComplianceReportArtifact` value object (`name`/`path`/`sizeBytes`/`lastModified`). Read-only w.r.t. the ledger - writes only artifact files.
- Queued **compliance-report** job. New `Chronicle\Filament\Jobs\ComplianceReportJob` runs core's `ComplianceReport::generate($path, $from, $to)` for a period, stores the signed report bundle on `exports.disk` via `ComplianceReportStore`, and notifies the initiating user with the entry count and covered period. Dispatched only above `exports.queue_threshold`. Read-only - writes only artifact files, appends nothing to the ledger.
- Signed **compliance report** action + **Download latest report** action. A list-page header action collects an optional `from`/`to` period and calls core's `ComplianceReport::generate()`: below `exports.queue_threshold` it generates synchronously, stores the signed bundle on `exports.disk`, and renders the report HTML inline; above the threshold it dispatches `ComplianceReportJob` and notifies. An empty period is handled with a friendly notice and stores nothing. A second header action downloads the newest stored report bundle. Both gated on `->reporting()` + `canExport()`; hidden when reporting is disabled or the user cannot export. Read-only - writes only artifact files, appends nothing to the ledger.
- Export + report **read-only guard** sweep. `ExportReportReadOnlyGuardTest` seeds a checkpointed ledger on a fake disk and proves the read-only invariant end-to-end: after running the full-dataset export and a compliance report back to back, the entry count and chain head are unchanged, core's `IntegrityVerifier` still passes, and no mutating resource route exists. Complements the per-surface report/export/verify tests.
- Docs: README "Verifiable export & compliance reports" section (verifiable export, verify-export, signed compliance reports), the `exports.*` / `reporting.*` config rows and `->exports()` / `->reporting()` / `->exportAuthorize()` fluent gates, a prominent **data-egress note** (an export is the whole dataset - gate to the least privilege; defaults to the verify gate) and the read-only framing (artifact files only, never the ledger; core signs them and they re-verify), cross-links to core's export / report / verify-export docs and the `chronicle:export` / `chronicle:report` / `chronicle:verify-export` commands, and screenshot placeholders.

---

## [1.3.0] - 2026-07-01

`laravel-chronicle/filament` v1.3 - crypto-shredding / GDPR erasure. Building on the
read-only v1.2 panel, v1.3 surfaces core's crypto-shredding state (encryption / erasure /
legal hold / KEK) **read-only** and adds one opt-in, off-by-default, separately-authorized
**Erase subject (GDPR)** action. The ledger stays immutable: erasure destroys the subject's
DEK in the key store and **appends** a hash-chained, signed `subject.erased` proof - existing
entries, their hashes, and their signatures are never altered and still verify.

### Added

- Confirmed core 1.13's crypto-shredding surface - `Chronicle::eraseSubject()` (DEK destroy + appended `subject.erased` proof, idempotent), the `SubjectKey` model (`status`/`erased_at`/`kek_id`, readable without unwrapping a DEK), `SubjectKeyManager::stateFor`, `LegalHold::{isHeld,scopeActiveFor}`, `KeyEncryptionManager::provider()->kekId()`, and `Entry::erased()` - recorded in `docs/chronicle-filament-v1.3-S1-core-confirmation.md`.
- `Support\ErasureState` - string-backed enum (`encrypted`/`erased`/`not_encrypted`) that is the single source of truth for the erasure badge color, icon, and label, mirroring `VerificationState`/`AnchorState`/`SigningKeyState`. Derived from a subject's `SubjectKey` status only; legal hold is carried separately. Never unwraps a DEK, decrypts, or erases.
- `Support\SubjectErasureStore` - a per-page priming store that batch-reads core's `SubjectKey` (status/erased_at/kek_id) and active `LegalHold` rows for a page's distinct `(subject_type, subject_id)` pairs in two queries total, memoised; per-entry `stateFor()`/`isHeld()`/`erasedAtFor()`/`kekIdFor()` are then query-free. Reads status only - no DEK unwrap, no decrypt, no erase; degrades to `NotEncrypted`/unheld when no rows exist. Adds the `TestCase::enableEncryption()` fixture.
- crypto-shredding / erasure config + gates. New `crypto_shredding.enabled` (null follows `chronicle.encryption.enabled`), `erasure.enabled` (default **false**), and `erasure.allow_hold_override` (default **false**) config blocks. New `ChronicleFilamentPlugin` fluent toggles + getters: `->cryptoShredding()`/`isCryptoShreddingEnabled()`, `->erasure()`/`isErasureEnabled()`, `->eraseAllowHoldOverride()`/`isEraseHoldOverrideAllowed()`, and `->eraseAuthorize()`/`canErase()` - the erase gate is **off by default and denies by default**, separate from the verify gate, and unreachable unless both the flag and an authorize closure are set.
- `ChronicleEntryResource` "Erasure" table column + filters: a `SubjectErasureState`-colored badge (Encrypted / Erased / Not encrypted) with an "On hold" indicator and a KEK/erased-at/hold tooltip, plus filters by erasure state and by legal hold (correlated `whereExists`/`whereNotExists` over core's `SubjectKey`/`LegalHold`). State comes from the `SubjectErasureStore`, now primed once per render as a container singleton - the column renders in a flat two queries, with no per-row lookup and no DEK unwrap. Gated on `->cryptoShredding()`; hidden when core encryption is off.
- `ChronicleEntryResource` ViewEntry "Subject erasure" detail section: shows the subject's `ErasureState` badge, wrapping `kek_id`, `erased_at`, and active legal-hold status; an erased subject gets a plain statement that its personal data is permanently unreadable **while the entry stays intact and still verifies**. The detail page primes the `SubjectErasureStore` for the single record (two queries, no DEK unwrap). Gated on `->cryptoShredding()`; hidden when core encryption is off.
- `ChronicleEntryResource` `subject.erased` proof trail: an "Erasure proofs only" table preset filtering to `action = 'subject.erased'`, with the requester and reason surfaced from the proof entry's plain metadata on the detail page. The `SubjectErasureStore` now also carries each active hold's reason and placed-at (`heldReasonFor()`/`heldPlacedAtFor()`), surfaced in the erasure detail section. Read-only; gated on `->cryptoShredding()`.
- `CryptoShreddingWidget`: a `StatsOverviewWidget` on the list-page header summarising encrypted subjects, erased subjects, subjects on active legal hold, and the active KEK id - from one grouped `SubjectKey` aggregate, one active-`LegalHold` count, and a guarded `KeyEncryptionManager::provider()->kekId()` read (no unwrap, no per-row query). Mounts only when `->cryptoShredding()` is enabled.
- `ChronicleEntryResource` **Erase subject (GDPR Article 17)** action - the panel's only write, **off by default and authorized separately**. A single-subject row/detail action calling core's `Chronicle::eraseSubject()`, which destroys the subject's DEK and **appends** a `subject.erased` proof; no entry is ever updated or deleted. Guards: hidden unless `->erasure()` is on (default off) **and** `->eraseAuthorize()` grants it (deny by default; never the verify gate) **and** the entry has a subject - each re-checked in the action closure (defense in depth). A confirmation modal requires typing the exact `subject_type:subject_id` and a mandatory reason. An active `LegalHold` blocks the erase (override added separately). Re-erasing an already-shredded subject is a friendly no-op. Never a bulk action; never on a render path.
- Erase action **legal-hold override**: when `->eraseAllowHoldOverride()` is on (default off) and the subject is on an active hold, the confirmation modal adds a distinct, required override checkbox; only when it is accepted does the erase proceed, passing `legalHoldOverride: true` so core records it in the `subject.erased` proof metadata. With override off, an active hold always blocks the erase.
- Immutability guard + crypto-shredding sweep: `SubjectErasureImmutabilityTest` seeds encrypted, erased, and on-hold subjects via core in one ledger and proves the reframed invariant end-to-end - after a panel-driven erase, exactly one `subject.erased` proof is appended, every pre-existing entry is byte-for-byte unchanged (id/hash/sequence/action), core's `IntegrityVerifier` still passes, a held subject is still blocked and a re-erase is a no-op, and no mutating route or entry-mutating affordance exists. Re-asserts the read-only invariant after the panel's only write.
- Docs: README "Crypto-shredding & GDPR erasure" read-only surfaces section, a clearly-marked "Erasing a subject (GDPR Article 17)" section leading with the off-by-default / separately-authorized posture and the reframed invariant (ledger immutable; erasure = key-store destroy + audited append; entries never change and still verify), config-reference rows for `crypto_shredding.enabled` / `erasure.enabled` / `erasure.allow_hold_override`, the fluent-toggle list, and screenshot placeholders. Cross-links core's crypto-shredding / GDPR / legal-hold docs.

---
## [1.2.0] - 2026-06-25

`laravel-chronicle/filament` v1.2 - key-rotation visibility. Building on the read-only
v1.1 panel, v1.2 surfaces which signing key signed each entry (from its checkpoint): an
Active-vs-Retired state, a per-key view, and a key-ring summary. It is **display-only** -
signature verification already happens inside core's chain/entry verifiers, so v1.2 adds
**no** new verify action and the read-only invariant is unchanged.

### Added

- `Support\SigningKeyState`: string-backed enum (`active`/`retired`/`unsigned`) - the single source of truth for signing-key badge color, icon, and label, mirroring `VerificationState`/`AnchorState`. Derived from a checkpoint's stored `(algorithm, key_id)` versus core's active signing key; never runs a provider sign/verify.
- `Support\KeyRingSnapshot`: a read-only snapshot of core's signing key ring built from `KeyRing::all()` + `active()`. Lists configured keys (algorithm, keyId, active flag) keyed `"{algorithm}:{keyId}"`, derives a checkpoint's / entry's `SigningKeyState` by comparing its stored `(algorithm, key_id)` to the active key (non-active -> `Retired`, no checkpoint -> `Unsigned`), and reports cheap per-key checkpoint counts from one grouped aggregate. Reads provider metadata only - no `sign()`/`verify()`, no per-row query.
- `signing_keys` config block in `config/chronicle-filament.php`: `enabled` (default `true`) - the master toggle for the v1.2 signing-key surfaces (column/filter, detail badge, key-ring widget), wired in K2/K3.
- `ChronicleFilamentPlugin::signingKeys(bool)` fluent toggle plus `isSigningKeysEnabled()` getter (override -> `signing_keys.enabled` config, default true), mirroring the verification and anchoring gates.
- `ChronicleEntryResource` "Signing key" table column: shows the entry's `checkpoint.key_id` as a `SigningKeyState`-colored badge (Active/Retired) with the algorithm and a retired-key reassurance in the tooltip; degrades to an `Unsigned` placeholder when the entry has no checkpoint. Derives state via `KeyRingSnapshot::forEntry()` from the already eager-loaded `checkpoint` - no `sign()`/`verify()`, no per-row query. Toggleable and gated on `->signingKeys()`.
- `ChronicleEntryResource` "Signing key" table filter: options come from `KeyRingSnapshot::keys()` (core's `KeyRing::all()`), labelled `"{algorithm}:{keyId}"` with the active key marked `(active)`; selecting one narrows the table via `whereHas('checkpoint', algorithm = ..., key_id = ...)`. Gated on `->signingKeys()`. Adds the `TestCase::registerRetiredKey()` and `TestCase::retireCheckpoint()` fixtures backing the K2 signing-key tests.
- `ChronicleEntryResource` ViewEntry Signature section signing-key badge: a `SigningKeyState` Active/Retired badge beside the key id, plus a retired-key hint ("Retired key - still verifies historical entries.") shown only for retired keys. Derived from the checkpoint via `KeyRingSnapshot::forEntry()`; hidden when the entry is unsigned or `->signingKeys()` is off. Read-only - no new affordance, no provider verify.
- `Widgets\SigningKeyRingWidget`: a `StatsOverviewWidget` on the list-page header summarising core's signing key ring from `KeyRingSnapshot` - the active key (`algorithm:keyId`), the number of keys in the ring, how many are retired, and the active key's checkpoint coverage (checkpoints signed by the active key vs total). Built from provider metadata plus one grouped checkpoint aggregate; no `sign()`/`verify()` on load, no per-row query. Gated on `->signingKeys()`.
- Rotated-ledger signing-key sweep: a `TestCase::seedRotatedLedger()` fixture that seeds a 9-entry ledger across a real `chronicle:key:rotate` (key A -> key B), giving Active-signed, Retired-signed, and Unsigned entries, plus a `SigningKeyRotationSweepTest` covering snapshot/state derivation, the column + filter, the detail badge, the key-ring widget, the no-per-row-query / no-verification-on-render guard, the `->signingKeys(false)` gate hiding every surface, and an explicit re-assertion of the read-only invariant.

---

## [1.1.0] - 2026-06-24

`laravel-chronicle/filament` v1.1 - external anchoring. Building on the read-only v1.0
panel, v1.1 surfaces core's external checkpoint anchoring: a read-only anchor detail
section, a deliberate Verify-anchor action, an anchor status column + filter, an
anchor-coverage widget, and a deliberate "Verify all anchors" action (sync or queued).
Anchor verification is always deliberate and read-only - the panel still can never rewrite
history, and nothing verifies on a render path.

### Added

- `Support\AnchorState`: string-backed enum (`anchored`/`pending`/`failed`/`unanchored`/`invalid`) - the single source of truth for external-anchor badge color, icon, and label. Static helpers `fromStatuses()`, `forCheckpoint()`, and `forEntry()` derive state from core's stored `CheckpointAnchor.status` only (precedence anchored > failed > pending > unanchored), never running a provider verification; an entry with no checkpoint and the anchoring-disabled / no-rows case both map to `Unanchored`, never an error.
- `anchoring` config block in `config/chronicle-filament.php`: `enabled` (null = follow core's `chronicle.anchoring.enabled`, or force `true`/`false`) and `verify_all_queue_threshold` (default 1000) - gating the v1.1 anchor surfaces wired in A2/A3. Default everything hidden when core anchoring is off.
- `ChronicleFilamentPlugin::anchoring(bool)` fluent toggle plus `isAnchoringEnabled()` (override -> plugin config -> core `chronicle.anchoring.enabled`) and `getVerifyAllQueueThreshold()` getters, mirroring the verification gate.
- Test fixtures for external anchors: `TestCase::enableAnchoring()` (turns on core anchoring with the in-DB `NullAnchor` provider so `isAnchoringEnabled()` follows core) and `TestCase::seedAnchor()` (attaches valid or tampered `CheckpointAnchor` rows to a seeded checkpoint), backing the A2 anchor-surface tests.
- `ChronicleEntryResource` ViewEntry "External anchoring" section: renders the entry's checkpoint's anchors read-only - per anchor the provider, an `AnchorState` status badge, `anchored_at`, `reference`, and a copyable/truncated `proof` - from stored `CheckpointAnchor.status` only (no provider verification on render). Degrades to "Unanchored" (no checkpoint), "No anchors" (checkpoint with no rows), or "Anchoring not configured" (anchoring disabled). The detail eager-load widens from `checkpoint` to `checkpoint.anchors`, keeping the section N+1-free.
- `Support\VerificationResultStore` gains an `anchor` scope: `recordAnchor()` persists a deliberate anchor-verification outcome keyed per checkpoint in the existing `chronicle_filament_verification_records` store (no new migration), and `anchorState()`/`anchorRecord()` read it back as `AnchorState::Anchored` (verified), `Invalid` (failed), or `Unanchored` (never verified) - bypassing chain-head staleness, which does not apply to anchors.
- Deliberate Verify-anchor action: a `ChronicleEntryResource::verifyAnchorAction()` shared by the table row and the ViewEntry header, calling core's `AnchorVerifier::checkpointHasValidAnchor()` (never on render), recording the outcome to the store, and notifying success or a non-destructive failure (decoding `AnchorInvalid`; provider errors are caught and surfaced, never thrown). Hidden when the entry is unanchored, anchoring is disabled, or the plugin `->authorize` closure denies it. The read-only invariant is unchanged - it reads and records only.
- Anchor table column + filter: an "Anchor" badge column derived from the checkpoint's stored anchor `status` via `AnchorState::forEntry()` - reading the `checkpoint.anchors` eager-load, so it issues no provider verify and no per-row query - plus a `SelectFilter` by anchor state (anchored/pending/failed/unanchored, respecting the anchored > failed > pending precedence). Both are hidden when anchoring is disabled or `->anchoring(false)`.
- `Widgets\AnchorCoverageWidget`: a `StatsOverviewWidget` on the list page summarising external-anchor coverage from cheap checkpoint table aggregates - checkpoints with an `anchored` anchor vs total, plus checkpoint-level `pending` and `failed` counts (respecting the anchored > failed > pending precedence) and the latest `anchored_at` - reading stored anchor `status` only, never running a provider verification on load. Mounted beside the verification health widget and hidden via `canView()` when anchoring is disabled.
- Deliberate "Verify all anchors" header action: runs core's `AnchorVerifier::verify()` over the in-scope checkpoints (those carrying anchor rows) - synchronously below `anchoring.verify_all_queue_threshold` and via a queued `Jobs\VerifyAnchorsJob` above it, reusing the v1.0 queued-verify pattern and notifying the initiating user on completion (decoding `AnchorInvalid`). Gated behind the plugin `->authorize` closure and hidden when anchoring is disabled. Read-only - it reads and notifies, never mutating.
- Hardened the v1.1 anchor test sweep: coverage-widget counts and the no-provider-verify-on-load guard, the queued "Verify all anchors" path (faking the queue) and its job notification, and an explicit re-assertion that the read-only invariant still holds - the list page exposes only the read-only `verifyChain`/`verifyAllAnchors` header actions, and no mutating route or action was added.
- README anchoring documentation for v1.1: the read-only detail anchor view, the deliberate Verify-anchor and "Verify all anchors" actions, the anchor column/filter, the coverage widget, the `->anchoring()` toggle and hidden-when-disabled behaviour, the new `anchoring.enabled` / `anchoring.verify_all_queue_threshold` config rows, the note that anchoring requires core anchoring configured (RFC 3161 TSA or the `anchor-s3` adapter), and anchor screenshot placeholders. Compatibility unchanged: core 1.13+.

---

## [1.0.0] - 2026-06-22

`laravel-chronicle/filament` v1.0 - a read-only Filament v4/v5 panel for
`laravel-chronicle/core` 1.13+: browse the tamper-evident audit ledger and deliberately
verify it across the whole chain, a single entry, or a selected segment, with results
surfaced as status badges and a health widget. The panel can never rewrite history.

### Added

- Package manifest (`composer.json`) for `laravel-chronicle/filament`: PHP 8.2+, Filament 4/5, Laravel 12/13, `laravel-chronicle/core` ^1.13, with Pest/PHPStan/Pint tooling and `composer test` scripts.
- `ChronicleFilamentServiceProvider` (Spatie package-tools) publishing `config/chronicle-filament.php` - navigation group/sort, slug, verification toggle + queue threshold + result-store connection, and `entry_model` (default `\Chronicle\Entry\Entry::class`) - plus a `chronicle-filament` views namespace.
- Orchestra Testbench + Pest test harness (`tests/TestCase.php`, `tests/Pest.php`, `phpunit.xml.dist`) covering provider auto-discovery, config defaults, and config publishing.
- Static-analysis and code-style gate: PHPStan via Larastan at level 10 with no baseline (`phpstan.neon.dist`) and Laravel Pint on the default preset.
- GitHub Actions CI: test matrix of PHP 8.2/8.4/8.5 × Filament 4/5 × Laravel 12/13 (sodium + openssl on every leg, Livewire v4 on Filament 5), plus PHPStan and Pint (`--test`) checks and a Pint auto-fix workflow.
- MIT `LICENSE` and a placeholder `README.md` describing the read-only positioning and the requirements matrix.
- `ChronicleFilamentPlugin` (`Filament\Contracts\Plugin`): fluent panel configuration - `navigationGroup()`, `navigationSort()`, `slug()`, `cluster()`, `verification()`, `authorize()` (gates the verify actions), and `labelResolver()` - each defaulting from `config/chronicle-filament.php`.
- Read-only `ChronicleEntryResource`: resolves its model from `chronicle-filament.entry_model`, appears in panel navigation (group/sort/slug/cluster from the plugin), and exposes only `ListEntries` + `ViewEntry` pages - no Create/Edit pages, so no mutating routes exist. Every mutation ability (`canCreate`/`canEdit`/`canDelete`/`canDeleteAny`/`canReplicate`) is hard-denied.
- `EntryPolicy` registered for the resolved entry model: allows `viewAny`/`view`, and denies `create`/`update`/`delete`/`deleteAny`/`restore`/`forceDelete`/`replicate` unconditionally for any caller - Gate-layer defence in depth behind the resource overrides and the model's immutability. The plugin's `authorize()` closure gates the verify actions independently of read access.
- A configured `Entry` subclass (`chronicle-filament.entry_model`) is used consistently by the resource's `getModel()`/`getEloquentQuery()`, so hosts that extend `Chronicle\Entry\Entry` browse and (Session 4) verify their own model.
- Read-only invariant guard test: asserts the resource exposes no `create`/`edit`/`delete` routes and that mutation is denied at both the resource and Gate layers - designed to fail loudly if a mutating route or action is ever added.
- Test harness now loads `laravel-chronicle/core` migrations and refreshes the database per test, with a `seedLedger()` helper built on core's `LedgerSeeder` (eloquent driver) so read-path tests run against a genuine, verifiable hash chain.
- `Support\ReferenceLabel`: query-free actor/subject display labels - applies the plugin's `->labelResolver()` override, then delegates to core's `Chronicle::resolveReference()` (honours `Relation::morphMap()`, no forced query), preserving the no-N+1 guarantee.
- `Support\PreviousHash`: resolves an entry's previous chain hash (the prior entry's `chain_hash` by `sequence - 1`, genesis `'0'`) in a single indexed query - there is no `previous_hash` column.
- Entry browse table on `ChronicleEntryResource`: columns for sequence #, recorded time, action (badge), resolved actor and subject labels, and a verification-status slot; filters for action, actor type, subject type, recorded date range, and verification status (the last two backed in Session 4). Defaults to `sequence desc`, defers loading, persists filters in session, and eager-loads the checkpoint so rendering stays N+1-free at volume.
- Entry detail view (`ViewEntry` infolist): collapsible Identity, Integrity, Signature, Payload, and Decrypted sections. Current/previous/payload hashes (previous = prior entry's `chain_hash`, genesis `'0'`); signature, algorithm, and key id read from the entry's checkpoint (placeholder when unanchored); `metadata`/`context`/`diff` rendered through the model's `decrypted*()` accessors with an erased-subject indicator. Read-only - no edit or delete affordances.
- Browse-surface read-only guard test (list + view render against seeded data with no mutating actions) and confirmation that the panel requires no asset build - native Filament CSS variables and classes only, adopting the host panel's primary color and dark mode.
- `Support\VerificationState`: string-backed enum (`verified`/`failed`/`unverified`/`stale`) - the single source of truth for verification badge color, icon, and label across the table, filter, and health widget.
- Plugin-owned, DB-backed verification result store: a `chronicle_filament_verification_records` migration (on the configurable `verification.store.connection`) keyed per entry and per chain, plus the `Support\VerificationRecord` model recording state, failure code, first-failed entry id, checked count, chain head sequence at verification, and last-verified timestamp - so badge state never depends on core's resume-only `VerificationRun`.
- `Support\VerificationResultStore` (singleton): records chain and single-entry verification outcomes to the store and reads back the effective state - `verified` / `failed` / `unverified` (no record) / `stale` (verified before later entries were appended). Batch-primes a page of entries in one query so badge rendering issues no per-row queries.
- Verification badge column now reads the result store: green `Verified`, red `Failed`, gray `Unverified`, amber `Stale`, with a tooltip showing the last-verified time and the decoded failure case. The list page primes the store once per render, so badges add no per-row queries and **no verifier runs on table render**.
- Verification-status table filter (`verified` / `failed` / `unverified` / `stale`) now queries the result store - completing the Session 3 stub - narrowing the audit log by stored verification state without a cross-connection join.
- Row "Verify" action: runs core's `EntryVerifier` for a single entry, records the result to the store (refreshing its badge), and surfaces a success or non-destructive failure notification with the decoded failure case. Gated behind the plugin `->authorize` closure, independently of view access.
- Header "Verify chain" action: runs core's `IntegrityVerifier` over the full ledger, recording the result to the store. Runs synchronously below `verification.queue_threshold` and dispatches a queued `VerifyLedgerJob` above it, notifying the initiating user on completion. Gated behind the plugin `->authorize` closure.
- Bulk "Verify segment" action: reduces the selection to `[minSequence, maxSequence]` and calls core's `IntegrityVerifier::verifyEntryRange()` (CORE-B) - which anchors on the enclosing signed checkpoints, never a selected row's stored hash. Detects a tampered row inside the span (records `failed` with the first-failing entry id), runs sync below the queue threshold and queues above it. Gated behind the plugin `->authorize` closure.
- `VerificationHealthWidget`: a stats widget on the list page showing the chain's stored status and last-verified time plus a cheap `CheckpointChainVerifier` spine check (O(#checkpoints), no full re-hash on load). Surfaces the first detected gap rather than re-walking every entry.
- README rewritten for v1.0: positioning lead (read-only, cannot rewrite history, the only Filament audit plugin with chain/entry/segment cryptographic verification), install + panel-registration snippet, full config reference (`entry_model`, navigation, slug, `verification.enabled`/`queue_threshold`/`store.connection`), compatibility matrix (PHP 8.2/8.4/8.5, Filament 4 & 5, Laravel 12 & 13, core 1.13+, `ext-sodium`/`ext-openssl` required), and screenshot placeholders.
- Hardened the v1.0 test sweep: rendered-badge coverage for every stored status, a read-vs-verify separation guard, a `ViewEntry` no-header-action guard, and a confirmed-green gate (full Pest suite + PHPStan level 10 + Pint) across the CI matrix.

[Unreleased]: https://github.com/laravel-chronicle/filament/compare/1.7.0...HEAD
[1.7.0]: https://github.com/laravel-chronicle/filament/compare/1.6.0...1.7.0
[1.6.0]: https://github.com/laravel-chronicle/filament/compare/1.5.0...1.6.0
[1.5.0]: https://github.com/laravel-chronicle/filament/compare/1.4.0...1.5.0
[1.4.0]: https://github.com/laravel-chronicle/filament/compare/1.3.0...1.4.0
[1.3.0]: https://github.com/laravel-chronicle/filament/compare/1.2.0...1.3.0
[1.2.0]: https://github.com/laravel-chronicle/filament/compare/1.1.0...1.2.0
[1.1.0]: https://github.com/laravel-chronicle/filament/compare/1.0.0...1.1.0
[1.0.0]: https://github.com/laravel-chronicle/filament/releases/tag/1.0.0
