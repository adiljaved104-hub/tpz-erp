# Weather Main promotion preparation

## Reconciliation after PR354 — 19 December 2026

The feature branch normally merges protected Main
`748c0c98a2d517b81f6ea8dae2f9b269fecd5610`, preserving PR350 Issue Management,
PR354 Health Center and both Issue/Weather topbar hooks. Execution is conditional
on PR354 deployment and operational verification; a GitHub merge is not a live
receipt. No Staging wholesale merge occurs.

Main has Issue migrations through `2026_12_18_190000`. Weather is first applied
on Main under forward-only names `2026_12_19_120000_create_header_weather_settings_table`
and `2026_12_19_130000_add_encrypted_api_key_to_header_weather_settings`, with
byte-identical accepted payloads. Staging's original 14 December migration files
and applied ledger stay untouched. Neither original file exists in protected
Main history. No applied migration or integrity guard is edited or bypassed.
Preflight rejects pre-existing Weather schema and unexpected pending migrations.

Main already contains the reviewed Vite security lock; this release has no package
or Composer delta. Reuse accepted Weather behavior/UI evidence. PR354 adds
Tailwind-scanned PHP/Blade inputs, so old artifact provenance cannot simply be
relabelled. Use one current mandatory CI workspace build and its exact Main
artifact, without a duplicate local build. Private screenshots/evidence storage
must be covered alongside database, code, runtime, environment and assets.
Weather remains OFF; Owner configures Main's own key later through secure UI.

Historical notes below retain accepted source evidence. Current candidate/base,
forward migration names, private recovery receipts and assets come only from the
latest exact release binding; older operators and plans must never be replayed.

Owner accepted the seven weather effects and actual Islamabad/Dubai operation on Staging after PR339 at471c6daedce6797617150c082ffe4701e2f0b3e3. Promote only accepted weather files and minimal integration into protected Main328c90213eae16c0ecfeb13cdf0e7f74a31b265f. Do not merge Staging wholesale: Main-specific styling, operational fixes, Composer, CI governance, reservation exclusion and Mobile18 deferral remain unchanged. On 17 December the Owner separately authorized Vite 8.3.7 and strictly required transitive security changes, targeted validation/current CI and refreshed artifacts/plan, not Main deployment.

## Scope and evidence

- Reuse accepted provider/security/renderer evidence, sixteen frontend tests, native Chrome false-v2 startup/overlay pause-resume reproduction, and successful Staging CI. Mandatory current-Main-base ERP/Pint still required.
- Add the two existing, unchanged accepted weather migrations: settings table (global/provider approval default false) and nullable encrypted API-key column. No seeds, key/settings transfer, operational-table edits or historical corrections.
- Security-only toolchain patch: exact Vite 8.3.7, Rolldown and its 15 platform bindings 1.2.18, required OXC types 0.156.0, PostCSS 8.5.32 and nanoid 3.3.20. Preserve every unrelated lock record; no optional WASM tree or temporary resolution overrides. The advisory concerns network-exposed development servers, not proof of static production compromise. Keep normal audit gates, use fresh CI-built assets and explicitly bind package/lock hashes in the new operator. No remote Node/package installation; older validated assets remain historical evidence, not a patched artifact.
- Existing Main consolidated workspace job additionally runs weather lifecycle and disposable SQLite privacy/schema tests. Retain existing Main asset-provenance/upload steps; build once in CI and use the exact validated artifact/tree at a later authorized release. Do not use the Staging public build: Main-specific styles differ.
- Twenty FPS/24particles, focus/visibility/idle/reduced-motion and overlay pauses, cache-only page path, shared30minute office backoff, Free-plan server-only provider access, Owner-only masked encrypted credentials and environment fallback unchanged.

## Hard release gates (not authorized by this preparation)

No protected Main merge, host deployment, migration execution, credential provisioning, provider request or activation until separate explicit Owner approval of the exact candidate/tree, current baseline, two migrations, new asset provenance and guarded plan/window.

Coordinate all active sessions and use both existing host locks, current Main and Staging/private completion fences, clean protected release/tree checks, DO_NOT_DEPLOY recognition, private verified fresh database backup plus environment/source/runtime/autoload/public-build recovery, bounded scheduler/three-worker drain and exact restore, effective private FPM verification and health checks. Never stop shared services globally or replay historical operators/plans. The accepted Staging release operator is mechanism evidence, not a Main executable; no armed Main operator is supplied by this PR.

Retain existing application encryption keys and all saved credentials during recovery. Never copy Staging ciphertext or key to Main or return a saved secret to a browser/log/audit. No automatic database restore; down migrations refuse destroying populated settings/key data, so use reviewed forward code recovery and keep global weather off during fallback.

After separately authorized deployment: independently verify exact Main code/assets, migration state, restored workers/scheduler, Staging unchanged and healthy HTTP/FPM. Main weather remains OFF until Owner configures its own key through Administration UI and approves activation. Owner browser acceptance on Main is separate; hard reload to clear old SPA code and verify both offices, contrast/themes, inactive/reduced-motion pauses and unobstructed controls.
