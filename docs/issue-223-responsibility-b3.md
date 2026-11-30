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

## Compatibility observations requiring separate tracking

The expanded, exploratory local runs exposed compatibility assumptions in existing tests beyond the dedicated B3 security cases. A pinned-baseline-only execution has not been performed, so these are not claimed as independently proven pre-existing failures. They are not silently treated as passes:

1. `QuickStockPurchaseResponsibilityPrivacyTest`, the two "different platform warehouse" datasets, expects own-allocation visibility for a physical warehouse carrying another marketplace ID. The unchanged B2 owned-inventory scope returns zero for that combination. B3 retains physical receiving eligibility but does not rewrite B2 stock visibility or balances to make the assertion pass. Confirm warehouse metadata/expected visibility before release clearance.
2. `ServiceCaseResponsibilityOwnershipTest::test_multiple_matches_leave_cases_unassigned_and_inactive_employees_never_match` creates overlapping assignments through the public service. The approved B1 overlap safeguard rejects that fixture. Do not disable the safeguard to create the legacy test setup.
3. Running the entire recorded-renewed-QC test file under MySQL also exposes two SQLite-specific `sqlite_master` concurrency harnesses and legacy temporary-exception tests without current Owner posting/activation approval. B3 does not enable exceptions, alter posting settings, or weaken database protections. The relevant ordinary intake start, technician Mobile contract and scoped queue summary tests are validated separately.

These observations must remain visible alongside the focused B3 CI result. B3 is not an authorization to deploy B2 or B3, enable financial/QC exception features, or perform a stock handoff. Broader B4 report/notification/API work still needs its separately approved batch; only B3 module read paths are covered here.

## Local validation evidence (30 November 2026)

- PHP 8.3.30 / isolated MySQL 8.4.3, verified by the fail-closed MySQL bootstrap. No SQLite fallback, operational database, package update or `.env` edit.
- Final dedicated B3 plus B1/B2 security regressions: **49 tests, 273 assertions, PASS** (`storage/logs/b3-final-security.xml`). Includes 13 B3 synthetic scenarios, mixed returns, actual Mobile GRN/return/incident endpoints, six-dimension negatives, successor/predecessor access and rejected mutations with unchanged balances.
- Focused recorded-QC start/technician-Mobile/scoped-summary contracts: **3 tests, 48 assertions, PASS** (`storage/logs/b3-recorded-qc.xml`).
- Earlier expanded domain run: 83/85 passed; its missing-cost synthetic fixture and MySQL numeric-string presentation issue were corrected and retested in the final security/damaged-stock checks. Do not substitute that earlier exploratory result for the final consolidated CI run.
- Changed-file PHP syntax, Pint `--test` and `git diff --check`: PASS. No database migration or dependency-lock changes.
- Branch-specific non-deploying PHP 8.3 / MySQL 8.4 CI includes locked Composer/npm dependencies, frontend build, schema migration on a new disposable database, Blade compilation, ancestry/schema-delta guards, B3/B1/B2 and focused domain workflows.

An independent second-reviewer sign-off and B2 deployment/approval are still release gates. No claim of independent security review, Staging approval or operational UAT is made.
