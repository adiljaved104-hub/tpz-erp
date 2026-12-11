# H3.1 native Sales panels — Staging candidate

Base: `9184fc98439d2dea79cf6f41512b6d512849bf62` (Staging PR #296). Preserve its existing changes and migration; this candidate adds **zero migrations**, dependency changes, backfills or business-service changes. Main is outside scope.

## Focused completion matrix

| Approved reference area | Implemented correction |
| --- | --- |
| Recent Sales Orders, Sales Orders, Web Sales | Shared native View, authorized Edit and More Actions entry points. Edit availability evaluates the original action guards, not an alternative permission rule. |
| Native View | One drawer; icon heading, compact identity, paired Customer/Order information, saved products, recorded subtotal/discount/VAT/total, and authorized invoice Payment & Status. |
| Native Edit | Original Web Sale/customer, controlled amendment and post-shipment correction action schemas rendered inside the same drawer. Original validation, transaction, reason, idempotency and authorization callbacks remain unchanged. |
| Actions / overflow | Original permitted operations remain registered in More Actions; no clipped row of operational buttons. No arbitrary Duplicate, payment or shipment operation is introduced. |
| Cancel / Save / Back | Cancel returns to View, successful Save refreshes the scoped infolist immediately, Back returns to the unchanged workspace. Quick View is dismissed before native opening. |
| Status | Distinct Order Status and Web Sale Delivery Status labels. Fulfilled inventory state is not rewritten to Delivered. |
| Financial hierarchy | Recorded selling totals are primary and revenue-gated. Original cost/profit fields retain their guards in the secondary Delivery & Financials tab. Payment is shown only from authorized invoices; never inferred from shipment status. |
| Density / responsiveness | Readable typography, royal-blue native actions, non-wrapping Qty, compact snapshot table, wrapped tab/action navigation, paired cards collapsing on narrow screens, single-column operational queue layout. |

## Validation evidence

- Focused MySQL 8.4 tests exercise actual native components, original Edit mounting/saving, saved description preservation, stock neutrality, stale Edit rejection, row scopes and workspace state.
- Browser-tested on a loopback Laravel server against one explicitly synthetic disposable draft, through normal password and email-OTP authentication. No Staging browser write occurred.
- Desktop: direct row Edit, one visible drawer/form, Cancel back to View, original permitted More Actions, saved totals, Back to Workspace. Measured drawer `clientWidth = scrollWidth = 660px`.
- Narrow-screen check at 390 × 844: readable Edit form; measured `clientWidth = scrollWidth = 390px`. Temporary viewport override reset afterwards.
- Browser Save persisted a synthetic customer update with zero stock movements. A stale infolist binding discovered during this check was corrected and regression-tested; the saved name now appears immediately in View.
- Actual browser screenshots were displayed during review. They contain synthetic local fixtures, not operational data. No downloadable screenshot bundle is claimed.
- The synthetic draft was removed after checking its exact marker/creator, draft status and absence of fulfillments/movements; local preview server stopped.
- Final test counts, formatting/build results and all release workflow outcomes are recorded on the draft PR.
- After integration with PR #296, the focused native runtime/Overview run passed again: 9 tests / 172 assertions. Hosted B7.7 passed 103 MySQL tests / 940 assertions and 23 SQLite tests / 205 assertions on `478ac738`, including scope, schema, Blade and asset checks.

## Historical CI guard correction

DevOps independently confirmed three fixed-baseline migration allowlists (product pictures, product-level stock and final polish) reject the already accepted PR #296 TRN migration identically on `9184fc98`. Their failed runs did not execute PHP tests and are not counted as passing coverage. This candidate adds only that exact migration path to those allowlists and pins its contents to `9184fc98439d2dea79cf6f41512b6d512849bf62`. All other migration/dependency restrictions and test steps remain intact. Fresh CI must execute the previously blocked suites before release; earlier Owner exceptions are not reused.

## Deliberate safeguards / remaining Owner UAT

- The reference's sample figures, names, dates, images and chart curve are not copied. Existing authorized records and historical product descriptions are retained.
- Editable fields follow the existing order status and grants. For example, pre-shipment Web Sale customer editing does not unlock quantities or paid-invoice fields; post-shipment correction retains its documentary restrictions and confirmation. Missing payment details are not invented.
- Owner must verify actual Staging records, including a reserved standard-order amendment, an authorized shipped correction, an invoiced Web Sale, and a restricted employee. These checks are not replaced by CI or synthetic browser fixtures.
- No Staging merge/deployment or Main change was performed by this task.

## Guarded Staging preparation

Use `scripts/deployment/Prepare-TpzH31Staging.ps1` with the full Owner-reviewed candidate SHA and the approved Staging integration SHA. The script requires the deployed baseline above, identical reviewed/integration trees, unchanged dependency locks, **zero new/pending migrations**, verified backup and existing guarded Staging helper. Default mode is read-only; `-Deploy` is Owner-only after review. PR #296's already-applied migration must not be rerun as a new requirement for this candidate.
