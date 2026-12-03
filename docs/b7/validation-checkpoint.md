# B7 foundation checkpoint — 3 December 2026

Historical intermediate evidence. Superseded by `staging-candidate.md` and `module-completion-matrix.md`. The separately authorized Quotation/Proforma terms defect is now corrected in commit `3844dbcb691b74dc5ad89e2f66c76ff96c648646`; the older blocked status below describes the earlier checkpoint only.

## Status

In progress, not a consolidated release candidate. No GitHub PR/CI run, merge or deployment has been performed for this checkpoint. Main/UAT and live records remain unchanged. See `workspace-gap-matrix.md` for outstanding modules and processing actions.

## Implemented and exercised

- Shared four-line operational product formatter/component, original-title hover/fallback, all-manufacturer graphics strings, nullable touch handling, recorded identifiers, manual internal heading override and category-aware omissions.
- Product Create/Edit preview, Product list/details, Purchasing Products and consolidated stock rows. Existing images, SKU and condition remain available; original document-title service unchanged.
- Approved additive metadata fields; existing actions validate/save them. Old DTO/import callers preserve stored metadata unless explicitly submitting it. Before/after metadata changes are audited.
- Scoped product search in Product, Purchasing and Inventory lists; filtered dry-run preview (up to 50 products), missing fields and conservative RAM/storage suggestions requiring human verification.
- Generic operational resource previews paginate instead of silently truncating to 8/20 records.
- Returns/QC embedded resource tables reuse existing scopes, filters and Quick View schemas. Module/user preferences remain isolated. Quick Views do not serialize raw record attributes into editable form state.
- Ordinary Return Receive/QC/Cancel UI actions extracted once for full-page and embedded use. Existing services, reference allocation, QC ceilings, source protections and transactions remain authoritative. Parent counters refresh without resetting child table state.
- Custom reservation forms opt into B6.1 sizing while retaining focus/background scroll locking. Small confirmations remain compact.
- Supplier Create/Edit popups use existing SupplierResource schema, DTOs and domain actions; view-only employees cannot mount mutation actions. GRNs reuse the immutable table and infolist with financial gating, and retain received-date sorting.
- Sales supports existing Quotation/Proforma creation inside a modal, including visible validation, preserved entered data, document-type identity and existing VAT calculations. No stock or invoice is created.
- Team & HR embeds existing Attendance and Leave tools through permission-rechecking adapters, with separate filter URL aliases and shared accessible form modal styling. No HR calculation, approval or posting service changes.
- Sales and Web Sales product cells show full saved descriptions with SKU and authorized Quick View. Historical configurations are not replaced by current catalog fields; the read-only snapshot formatter accepts verified historical attributes only.

## Local QA evidence

| Check | Result |
|---|---|
| Locked Composer and npm installation | PASS; Owner-approved B7 checkout only; lockfiles unchanged |
| PHP syntax | PASS for changed/new PHP files in initial slice; final action-factory files checked again before commit |
| Pint | PASS after formatting |
| Blade compilation | PASS |
| Frontend production build | PASS; existing optional fontaine warning only; no package added |
| Pure formatter tests | 7 tests / 46 assertions PASS, including historical snapshot fallback |
| New MySQL B7 workspace + metadata + HR tests | 15 tests / 170 assertions PASS, including both Sales channels, Supplier denial, Quotation/Proforma modal and immutable GRN |
| Existing product title/import regressions | 10 tests / 43 assertions PASS |
| Focused existing native workspace regressions | 6 tests / 75 assertions PASS |
| Responsibility and financial isolation regressions | 3 tests / 22 assertions PASS |
| Reservation confirmation/rollback/QC regressions | 3 tests / 23 assertions PASS |
| Canonical Return receiving/rollback/cancellation regressions | 3 tests / 37 assertions PASS |
| SQLite full migration chain + metadata/audit tests | PASS, 3 tests / 14 assertions |
| Browser screenshots / 100% zoom visual QA | NOT VERIFIED; initial browser instructions were unavailable; browser setup and visual review remain outstanding |
| GitHub CI / full consolidated release gates | NOT RUN; B7 scope remains incomplete |

The focused groups above were run incrementally, not as a full historical suite. Failures found in the new tests were corrected (fresh-row comparison and record-aware/lazy Filament modal assertions); no failing business behavior was hidden or disabled.

MySQL QA used only `tpz_b7_workspace_qa_test` on local MySQL 8.4. The first disposable schema, `tpz_b7_workspace_test`, was interrupted by the desktop update inside an old migration and retained unchanged as evidence. A new empty schema completed the chain successfully. No historical migration edits, destructive reset commands or operational database changes were used.

## Confirmed pre-existing document regression (not modified in B7)

`QuotationWorkflowTest::test_quotation_and_proforma_use_matching_gold_bilingual_a4_non_tax_layout` fails with undefined `$englishTermsHeavy` in `resources/views/invoices/partials/tax-invoice-terms.blade.php`. The exact pinned Staging source (`e8c76b6687ec45629914b1af0208f59adb2f905c`) was replayed from a local Git archive against disposable MySQL and reproduces the same failure. The terms partial has identical Git blob `ac07511522c68201b487de82aaf8ec8b381c532b` on baseline and B7. No invoice/quotation PDF or calculation code was changed to hide this failure. The separate existing footer-snapshot regression passed (1 test / 5 assertions).

This is a release-readiness limitation requiring a separately reviewed document correction or incorporation of its approved fix. The successful Quotation/Proforma creation-modal test does not claim successful PDF rendering. Do not describe the consolidated B7 candidate as release-ready while this remains unresolved.

## Migration and deployment boundary

One Owner-approved additive migration: `2026_12_02_230000_add_operational_display_metadata_to_products` (three nullable text fields, no backfill). Dependency changes: zero.

Do not deploy this checkpoint as completed B7. Remaining work includes richer product selector/search integration, other workspace modules, remaining appropriate create/edit/process dialogs, QC operational refinements, browser/performance review, final consolidated CI and guarded Staging release preparation. No Main/UAT deployment is authorized.
