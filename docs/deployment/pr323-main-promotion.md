# PR323 Main promotion and Owner release decision

Main baseline: `65bd3b7e9fe197d5efbb789aec1abe43bce95e0a`.
Accepted Staging source/deployment: `ff3404433e888a9f5c1d558021ef63e489a2fb23`.
Promote only PR323's delta, preserving Main's latest Sales Workspace UI and its
additional duplicate-execution regression tests. Do not merge Staging history.
Reservation PR310/311/318, dependencies, permissions and deployment automation
are excluded. Main deployment requires the Owner's exact release/window approval.

## Reused evidence and search impact

PR323's final source passed 46 MySQL stock-request tests / 253 assertions, locked
Pint, complete required ERP CI and Phase 2C. Staging's guarded deployment verified
one database-only backup, one migration, clean worktree, permissions, maintenance
inactive and login HTTP 200. Read-only checks verified nullable new columns,
unique request identity, zero pending migrations and the authenticated form route.
Do not repeat accepted local suites or build unchanged frontend assets. The new
Main PR must still satisfy its mandatory current-base checks.

The documented search reproduction grants only marketplace responsibility while
expecting neutral physical warehouse stock. `searchInventories` uses existing
`stockRequestInventoryIds`: physical stock needs qualifying operational dimensions
or warehouse stock-and-holder visibility. Marketplace listing metadata does not
by itself satisfy that physical-stock branch. Both new form selectors reuse this
query, so that permission setup can produce empty results. It is not introduced
by PR323 and must not be worked around by broadening permissions in this release.
Owner lookup is unrestricted. A read-only Main assessment on 14 December found
17 active Staff/Manager users and zero with a marketplace-only assignment.
This is a current snapshot, not a guarantee about later responsibility changes.

## Exact schema and scope

Exactly one new migration, byte-identical to deployed Staging:
`2026_12_13_180000_add_marketplace_identity_to_stock_requests`.
Four nullable marketplace identity/request-key columns; one FK and a nullable
unique request guard. No backfill or stock/financial mutations. Existing Sales
creation, reservation, cancellation, invoice and UI behavior remains Main's.

Approved pre-order stock is custody, not a reservation. Later Sales creation
retains normal stock validation. Partial approvals wait for complete source
approval. Cancellation after transfer needs reviewed ordinary custody handling;
never automatically reclaim stock already reserved/sold. Reference/quantity or
employee mismatches remain blocked for Owner review.

## Guarded supervised procedure — do not execute before Owner authorization

1. Record the final protected Main merge SHA and confirm its application tree is
   the reviewed PR candidate. Record the live baseline above, the single migration
   name, a bounded exclusive window and Owner acceptance of these risks. Freshly
   verify host, Main path `/var/www/tpz-erp-uat`, branch `main`, database
   `tpz_erp_uat`, clean worktree, inactive maintenance, pending-name set and no
   dependency/deployment-script delta. No PHP unit tests on the VPS.
2. In the existing privileged operator session, validate and hold both existing
   advisory locks, in order, for the whole release:

   ```bash
   exec 8<>/home/tpzadmin/.tpz-deployments/staging.lock
   flock -n 8
   exec 9<>/home/tpzadmin/.tpz-deployments/uat.lock
   flock -n 9
   test ! -e /home/tpzadmin/.tpz-deployments/DO_NOT_DEPLOY
   ```

   Confirm no competing deployment, active apt/dpkg/upgrade, VPS maintenance or
   external write producer. The idle unattended-upgrade shutdown waiter is not
   an active package update. A missing/unsafe lock or failed check means stop.
3. Retain private paired recovery evidence for baseline code, existing
   `public/build`, Composer autoload metadata and generated caches; checksum it.
   Preserve current `.env`, dependency identities, supervisor definitions and
   scheduler bytes without printing their contents. Do not change configuration.
4. Use the existing supervised Main runtime controls: preserve the tpzadmin
   crontab byte-for-byte and pause only its direct Main `schedule:run` entry;
   leave Staging entries and cron service running. Confirm no active Main
   scheduler. Identify each current worker by supervisor program, PID, cwd and
   command before signalling SIGUSR2 to pause consumption. Wait within the
   reviewed 1850-second drain bound for all three Main database queues to have
   zero reserved jobs on two checks; never kill in-flight work. Stop only:

   - `tpz-erp-uat-worker:tpz-erp-uat-worker_00`
   - `tpz-erp-uat-return-evidence-labels`
   - `tpz-erp-uat-return-evidence-uploads`

   The existing queue leases/configuration remain unchanged. A scope mismatch or
   drain timeout requires a reviewed hold/recovery decision, not a forced stop.
5. In a clean local checkout at the exact protected merge SHA, invoke the
   unchanged `scripts/deployment/Deploy-TpzRelease.ps1` with `-Environment uat`,
   the exact `-Commit`, the baseline above, and
   `-ExpectedMigrations @('2026_12_13_180000_add_marketplace_identity_to_stock_requests')`.
   Omit `-BuildAssets`: this release changes no frontend source/assets. The helper
   must create and verify one fresh Main database-only backup before applying the
   migration. Retain its backup path and release logs. It verifies its own initial
   maintenance state; do not bypass it or reuse an old code-only PR320 operator,
   which is bound to another release and explicitly rejects schema changes.
6. Require helper SUCCESS, expected commit, one migration, no pending migrations,
   clean worktree, unchanged environment/dependencies/build, correct nullable FK/
   unique-key schema, valid cache permissions and login HTTP 200. Verify effective
   Main FPM behavior and the new authenticated route on the existing mapped Main
   pool/socket. Never restart shared FPM/Supervisor/cron or flush another app's
   cache. If effective runtime freshness cannot be proved, hold for the existing
   supervised runtime verification route rather than assume CLI equals FPM.
7. Resume only the three recorded Main worker programs; verify identities and
   queue configuration. Restore the exact Main scheduler entry, checking for
   concurrent crontab edits before restoration. Recheck Main health, zero pending
   migrations and the unchanged Staging SHA. Retain before/after evidence and
   release both locks only after supervision is complete.
8. Owner performs operational acceptance using genuine marketplace orders:
   existing and new order paths, multi-product/source approval, one custody
   transfer, later Sales linkage and normal reservation, with audit records.
   Inspect the existing Sales Workspace UI and invoice actions. Do not create
   synthetic live orders, replay stock operations or issue historical invoices.

## Failure and recovery

Before schema application, a failure uses the helper's recorded safe recovery
state and the existing paired code/build/cache recovery decision. After any
migration begins, retain schema, all identity claims, approvals, executions and
business records. Never roll back/drop the populated columns, reset protected
branches, blindly rerun a failed release or automatically restore a database.
Keep Main consumers held as required by the observed failure stage; use a
reviewed forward correction and deliberate Owner recovery decision. Do not expose
a partially migrated application merely to restore HTTP availability.

Monitor 5xx/Livewire errors, duplicate-reference rejection, link-review activity,
approval/ownership failures and execution retry records. Stop genuine-order
acceptance on unexpected stock movement, duplicate posting or unauthorized access.
