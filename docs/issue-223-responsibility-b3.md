# Issue 223 — B3 responsibility audit and candidate

Foundation: PR 227 `1f232578352a589aa3148615d1bd5dcd77dfbe95`.
This candidate must not be integrated until B2 is deployed and approved. No live records are used.

## Source audit

| Module | Finding | Required correction |
| --- | --- | --- |
| Purchasing | PurchaseAuthorization checks module permission only; PurchaseReadService lists all purchases. | Require current coverage of every purchase line for lists and record actions. Preserve financial/action permissions. |
| GRN | Filament and Mobile receipt lists are unscoped; detail checks only parent purchase permission. | Require both parent document and actual receipt warehouse/line coverage, including retry responses. |
| Customer returns | Read service has a separate OR-based matcher without effective date; detail checks the original order instead. | Use the shared conjunctive matcher for every returned line and actual return context; preserve creation authorization on the source order. |
| Damaged stock | Queue has a separate product/brand/warehouse OR matcher without category, condition or effective date. | Reuse shared current context matching for queue, details and summaries. |
| QC | Historical technician ID or ViewAll can authorize any role independently of responsibilities. | Preserve independent Technician assignments; ordinary responsibility-controlled employees must also match current record context. Revalidate retries. |
| Warranty/internal repairs | Shared authorization and list scope already use actual product/platform/warehouse. | Check mutation/retry paths and retain assignee history, not an authorization bypass. |
| Safe-T | Shared claim authorization already scopes product/platform/damage warehouse. | Retain scope and financial controls; verify direct actions and transition coverage. |
| Marketplace incidents | Historical notification recipient authorizes acknowledgement; resolver omits effective date. | End stale recipient operational access; current successor access must not rewrite original incident attribution. Listing warehouse context requires explicit review. |

## Implementation constraints

Reuse OrderResponsibilityScopeService and existing module permission services. All populated dimensions must match within one active, effective assignment. Whole-document endpoints must fail closed for mixed uncovered lines rather than trimming immutable documents. Platform-neutral physical procurement must not create marketplace stock pools or allow platform-only assignments to authorize every product. Actual marketplace records must match their marketplace.

No migrations, automatic stock handoffs, accounting activation, historical ownership changes, or operational data corrections are intended. Existing allocation and reservation obligations remain intact. Separate QC technician and existing explicit warehouse permissions must not become general product authorization bypasses.

## Validation and release gate

Use synthetic disposable MySQL fixtures; test predecessor/successor, future/inactive assignments, dimension mismatches, mixed documents, direct access, denied mutations and unchanged stock. Run Pint, syntax and focused existing workflow tests. Report incomplete paths honestly; do not open a Staging PR before the B2 release gate and final approved Staging integration.

## Implemented candidate

- Central contextual/document helpers reuse the existing assignment matcher. B1/B2 defaults remain unchanged; B3 does not give Technician role a general non-QC bypass.
- Purchases require complete line coverage in read services, policies, mutations, receiving retries, reports, exports and dashboard purchase alerts. Procurement validates actual marketplace-fulfilment locations; product-bounded physical receiving remains marketplace-neutral. GRNs additionally require parent and actual receipt coverage. Financial permission defaults are unchanged.
- Returns share complete returned-line coverage between lists and direct actions, including locked receive/inspect/cancel checks and idempotent unified-workflow responses. Partial responsibility cannot authorize an entire return.
- Damaged queue/details/filter summaries reuse the central matcher; MySQL quantity presentation is normalized to integer without changing balances or calculations.
- Warranty/internal repair and Safe-T retain existing shared permission gates, now closing non-QC role bypasses, refreshing eligible warranty assignees and revalidating mutations/replays. Existing assignees are not automatically replaced.
- QC list/detail/mutation coverage follows current assignments for ordinary employees. Technician assignments retain their independent QC contract. Recorded-renewed-stock intake lists and direct start checks use the same current coverage, preserving exhausted-slot validation and transaction/quantity protections.
- Marketplace incident lists, Mobile details/search/deep links, summaries, acknowledgement and reminders no longer use old recipients as operational grants. Module View is required. An explicit successor acknowledgement creates one new recipient acknowledgement row under the incident lock; original incident ownership and recipient audit rows remain untouched. Warehouse and quantity dimensions match one actual product location because listings themselves have no warehouse field. Account condition overrides are retained.

## Final integration and pinned-baseline compatibility comparison

Staging was fetched and rechecked immediately before integration: `8f813906a5771f02f15bfe11a943c700e292c994`. Main was `d953df70599aa7c516362ed8a4eb8ff15e25a059` (GitHub reference only, not a new server verification). The clean B3 candidate merged Staging without conflicts. PR 229 invoice files and PR 231 Access Control registry are retained unchanged from Staging. No separate invoice pagination/stamp-size development was imported.

The exact same 12 compatibility cases ran against pinned pre-B3 `1f232578352a589aa3148615d1bd5dcd77dfbe95` and integrated B3 before corrections. **Both produced 2 passes, 3 assertion failures and 7 errors, with 63 assertions.** Evidence: `storage/logs/b3-pinned-baseline-compat.xml` and `storage/logs/b3-integrated-before-compat.xml`. All documented compatibility findings are therefore confirmed baseline failures, not B3 regressions.

| Finding | Confirmed cause | Correction |
| --- | --- | --- |
| Two physical receiving visibility cases | Receiving accepts the current bounded product assignment, but the general B2 own-inventory projection rejects a mismatched warehouse marketplace tag. | A receiving-only projection requires current receiving scope and Receive/QuickReceive permission, then uses the unchanged own-balance projection. Normal Sales/Inventory scope is untouched; no company/other-holder quantities are exposed. |
| Legacy overlapping-assignment fixture | The test attempted to create overlapping scope through the public service, correctly rejected by approved B1 protection. | Assert that public rejection still occurs, then seed the second legacy assignment explicitly as synthetic historical state. |
| Five positive QC exception cases | MySQL auto-increment does not reset after rollback; raw create no longer guaranteed the singleton ID 1 read by the settings service. | Test-only activation through the real Owner-controlled singleton service; transaction rollback restores disabled state. No production activation or environment fallback. |
| Two concurrency tests | The fixture-copy harness queried `sqlite_master` on MySQL. | Real MySQL 8.4 snapshot schemas and two independent workers synchronized by a barrier. All FKs are restored/validated before racing; triggers are copied; reference transaction guard is enabled in workers. No lock errors are silently converted to business rejection. |

Once the singleton fixture was corrected, three later QC assertions exposed MySQL's string return type for integer `SUM(quantity)`. Those test assertions now compare integer quantities explicitly; no business calculations were changed.

`DisposableMysqlQcRace` accepts only the exact pre-migrated synthetic test schema and randomized `tpz_b3_race_<hex>` destinations. Snapshot DDL uses a separate connection so it cannot commit the parent fixture. It never disables MySQL FK checks, drops schemas, truncates tables or commits the parent transaction. New schemas remain disposable diagnostic fixtures locally; CI destroys its isolated MySQL service afterward. CI grants its test user rights only to the disposable race-schema prefix.

Current-effective default receipt assignments are checked before selecting a holder for *new* receipts; no existing allocation is rewritten. Regression coverage verifies future-effective assignments are ineligible and that responsibility handover does not hand the former holder's balance to the successor.

No B3 migration/dependency delta exists relative to Staging. The existing Staging invoice stamp-settings migration was applied only to the disposable test schema for integration QA; it is not a new B3 migration. B4 remains a separate batch.

## Local validation evidence (30 November 2026)

- PHP 8.3.30 / isolated MySQL 8.4.3, verified by the fail-closed MySQL bootstrap. No SQLite fallback, operational database, package update or `.env` edit.
- Final dedicated B3 plus B1/B2 security regressions: **49 tests, 273 assertions, PASS** (`storage/logs/b3-final-security.xml`). Includes 13 B3 synthetic scenarios, mixed returns, actual Mobile GRN/return/incident endpoints, six-dimension negatives, successor/predecessor access and rejected mutations with unchanged balances.
- Focused recorded-QC start/technician-Mobile/scoped-summary contracts: **3 tests, 48 assertions, PASS** (`storage/logs/b3-recorded-qc.xml`).
- Earlier expanded domain run: 83/85 passed; its missing-cost synthetic fixture and MySQL numeric-string presentation issue were corrected and retested in the final security/damaged-stock checks. Do not substitute that earlier exploratory result for the final consolidated CI run.
- Changed-file PHP syntax, Pint `--test` and `git diff --check`: PASS. No database migration or dependency-lock changes.
- Branch-specific non-deploying PHP 8.3 / MySQL 8.4 CI includes locked Composer/npm dependencies, frontend build, schema migration on a new disposable database, Blade compilation, ancestry/schema-delta guards, B3/B1/B2 and focused domain workflows.

The original candidate's consolidated GitHub QA passed **125 tests / 1,249 assertions**: https://github.com/adiljaved104-hub/tpz-erp/actions/runs/46398207633. This suite is retained, with necessary compatibility cases added separately.

Manual security review covers conjunctive current scope, complete-document guards, direct/retry/Mobile paths, independent Technician access, own-balance-only receiving projection and fail-closed disposable race guards. Independent second-reviewer sign-off remains pending; no claim of independent security approval is made.

B2 was deployed per Owner confirmation, but B2 functional verification and B3 release approval are still mandatory gates. The Staging PR must stay draft. Do not merge/deploy, hand off live stock, change live assignments, activate accounting or enable temporary QC exceptions.

### Compatibility correction local checks

- Both actual MySQL races passed: one adjustment succeeds and the other is rejected (remaining intake/QC pending quantity 2); one technician starts and the other is rejected (one device/job/claimed slot). Parent test stock remains unchanged. FK/trigger counts and enabled FK checks are verified before workers execute.
- Receiving Staff/Manager cases and legacy-overlap test passed after correction. The three subsequent MySQL quantity-type assertions were corrected and retested, including complete exception-reservation/fulfillment behavior.
- New regressions cover receiving handover without allocation transfer and future-effective default-holder denial. General B2 Inventory/Sales scopes are unchanged; receiving uses only current scope and the actor's own ledger balance, including for any non-Owner/Admin receiving actor.
- Final CI retains the original 125-test selection, adds the two receiving/default-holder regressions and the 12 pinned-baseline compatibility cases. No broad unrelated suite or invoice redesign is added.
