# H3.1 consolidated visual refinement — Staging only

Target baseline: `e41cc78459281f3189542d6136d73143fd87e7c2` (PR306).
Functionality is generally Owner-accepted; final visual acceptance is not.
No Main operations or H3.2 work are authorized by this batch.

## Supplied comparison / shared corrections

| Area | Observed Staging gap | Consolidated correction |
| --- | --- | --- |
| Sales/Web details (actual9/12) | Tall customer/order cards before products; tiny reference; unused width | Prominent reference/status/channel, compact horizontal context, items first beneath tabs, summary/information side by side, recorded timeline/payment sections |
| Editors (actual11/13) | Full-width stacked inputs and two footers; correction reason obscured | Existing mounted schema arranged as responsive grids, bounded repeater spans, one contextual footer with no overlay on reason/notice |
| Invoice (actual10) | Vertically stacked labels, identity wraps, weak totals/products | Six-column desktop identity, compact billing rows, shared snapshot thumbnail, inline totals and light-blue final total |
| Reservation (actual14) | Sparse stretched cards and displayed ineligible conversion | Compact customer rows, identity emphasis, shared card spacing; render cached header actions only when their existing visibility predicates permit |
| Marketplace (actual15/16) | Small KPIs, wide search gaps, stretched empty account cards | Stronger numbers, responsive filter grid, compact recorded-status banner, actual-name brand marks and non-stretched account cards |
| Quotation/Proforma (approved detail/editor refs) | Generic totals/description and inconsistent emphasis | Shared document-snapshot presentation, inline totals, notes/summary paired, preserved per-line discount and VAT arithmetic |
| All native records | Heavy dimming, launcher obscuring actions, inconsistent cards/tabs | Shared native-only styling, lighter overlay, visible-modal-only assistant suppression, compact headers/cards/badges, responsive content width |

References contain illustrative values and some duplicate images. No reference
names, counts, amounts, status events or monitoring observations are imported.
The eight actual before screenshots are preserved locally outside Git under the
chat workspace's `h31-visual-evidence/before` directory; they contain ERP personal
data and must not be published in this public repository.

## Existing workflow/privacy safeguards

All mounted action callbacks, validators, idempotency keys, disabled quantities,
required reasons and immutable shipment/invoice/stock records are retained.
Native header rendering now respects the original `isVisible()` predicates;
this hides ineligible controls rather than granting a new permission.
Existing canonical Web Sales stock-source presentation is reused, including its
recorded snapshot fallback and account-visibility checks, not a new stock engine.
Product titles/descriptions remain saved document snapshots. Current catalog
descriptions are not substituted; missing saved product images use a neutral icon.
No new reservation editing/conversion path is introduced. Fulfilled or already
converted reservations stay ineligible under the existing service predicate.
Conversion Rate stays omitted; existing scoped export and financial guards stay.

## Validation / acceptance

- Initial focused native runtime: 9 tests passed; sole failure was the old
  customer-before-items visual assertion, updated to the approved hierarchy.
- Updated layout/document checks: 2 tests, 109 assertions passed.
- Added shipped-editor validation/history check: 1 test, 16 assertions passed.
  Synthetic fixture only, no real shipment or Staging business-record write.
- Blade compilation, frontend build and locked Pint passed locally. Mandatory
  current-candidate consolidated ERP CI and formatting remain release gates.
- Browser initialization still fails before UI access after reset/retry, with
  the sandbox helper setup-refresh error. No after screenshots or visual pass
  are fabricated. Actual Staging review remains required after deployment.

One coordinated Staging release only after required gates and baseline/window
reverification. Use existing guarded helper, exact clean checkout, fresh verified
backup, zero migrations and health/permissions/worktree/maintenance checks.
Do not alter existing CI/deployment safeguards, server configuration or Main.
Retain all nullable TRN/source-snapshot columns during forward code-only recovery.
H3.2 remains blocked on final Owner acceptance of these visual refinements.
