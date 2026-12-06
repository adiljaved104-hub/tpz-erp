# B7.4 Dashboard and operational popup review

## Baseline and scope

Read AGENTS.md before editing. Isolated branch `feature/b74-dashboard-20261206` starts at verified GitHub Staging `80ad89af709155408f7adb9cbd4db273dd9aa645`. GitHub Main separately verified `9a84cb2c566e4e2537c737acb7732c60c4791cce`. Both remained unchanged at pre-PR recheck on 2026-12-06. Existing root checkout and other tasks were left untouched.

The three owner-approved references guide only Dashboard, Sales Workspace Overview and Inventory & Warehouse Overview. Existing branding, navigation, operational tabs, record pages and tables remain. Live data and existing calculation services supply the cards; reference figures and employee names are never seeded in application code. Existing features absent from the pictures remain accessible. Date filtering retains existing behaviour; no new financial/KPI definitions are inferred from the illustrations.

Dashboard actions embed the original create-page classes behind the existing resource/workspace allowlist and authorization. Their original writers, validation and save options remain authoritative. Successful original redirects become close/refresh events in the adapter only. Stock Adjustment reuses the existing grid and its grants. No Sales Order draft action is added.

The Sales dropdown ancestor `overflow:hidden` was the clipping root; native select positioning/flip and keyboard behaviour remain. Scoped operational ancestor overflow and bounded scroll correction applies only to those dialogs. No global z-index increase. Product search keeps the original responsibility matcher and category-aware display, adds a batched image-presence lookup, and separates quantities from specifications. Selected text no longer repeats the stock helper.

Holdings are a read-only allocation-ledger projection at warehouse code MAIN. One grouped query produces employee cards. Regular employees retain their own balances; colleague balances are restricted to current responsibility/explicit existing holder scope. Ended responsibility never exposes predecessor/successor colleagues. This does not grant consumption or transfer access. Physical totals/valuation never add allocations a second time.

Inventory by Location opens an independent selected-location Quick View instead of rebinding the parent Product Details ID. Both locations and holder components reauthorize on render. Overview Quick View also reuses this summary while retaining its existing authorized reservation/movement details. No financial fields are added.

## Validation

All data writes for validation used disposable SQLite demo/test data, never Main or Staging databases. Existing locked PHP/Node runtime copies were reused; no package or environment-file changes. Asset build and Blade compilation passed.

- Final entry-point batch: 13 tests, 103 assertions passed (five real original save paths, no redirects, authorization, scoped holders, reconciliation, independent Quick View, KPI refresh). Includes the one-query employee-card regression. Hosted results are reported on the PR.
- Existing embedded adapters and category/product display: 23 tests, 746 assertions passed.
- Existing Sales selector and stock detail/Quick View subset: 4 tests, 40 assertions passed.
- Five failures and one error in the wider Dashboard/LocationBalances suite also reproduce on a separate clean untouched Staging checkout at the exact base: missing historical marketplace inventory card; missing reserved_quantity column metadata; physical/holder/filter/discrepancy expectations in LocationBalancesVisibilityTest. No assertions or guards for these inherited failures were relaxed. The separate baseline checkout remains tracked-clean.
- An introduced label encoding regression found during comparison was corrected and its existing owner holder-label regression passed (1 test, 5 assertions).

A dedicated non-deploying QA workflow runs the focused paths against disposable MySQL and SQLite, syntax/Pint, Blade and locked assets. It rejects migrations, dependency changes and protected transaction-writer/PDF paths. All existing workflows and branch protections remain unchanged.

## Browser evidence and limits

Signed-in Chrome local demo at http://127.0.0.1:8764/admin using synthetic users/products/ledger balances and fake stored ERP images. Normal email MFA completed through the local log mail sink; authentication was not disabled. No real customer or catalog data copied.

Observed desktop Dashboard with three balanced top panels, two action columns (computed 184.812px each), 4-column warehouse metrics, dynamic employee cards and all remaining attention/service/HR/intelligence sections. Opened Sales Order in place at 60vw, searched Demo, observed SKU/specification/available/reserved/OOS rows, selected by Down/Enter, and verified the platform list and Cancel without navigation. Opened all-employee holdings with product photos, quantities and search/filter. Overview Quick View showed Main Warehouse on hand 10, reserved 2, available 8 and scoped allocation lines. Sales and Inventory overview screenshots were captured. At 390x844 Sales overview stacks its panels and scrolls existing navigation/tables; Dashboard actions remain two-column and the operational form expands to viewport width. Dark Dashboard was checked via the existing theme control, then system theme restored. Viewport reset.

Screenshots are actual browser captures in the task activity, not reconstructed mockups. Export to persistent screenshot files is currently blocked by the computer-use runtime's read-only filesystem (EPERM); no alternate browser-control or filesystem bypass was used. Downloadable screenshot artifacts and final pixel-level Owner acceptance remain required if that restriction persists. Browser checks are local synthetic acceptance, not Staging deployment acceptance.

No merge or deployment is authorized by this PR. Zero migrations and zero dependency changes. No production photos, inventory, settings or permissions were changed.

## Hosted follow-up

The first MySQL run correctly rejected an invalid synthetic ended-assignment fixture that retained active_fingerprint. The fixture now calls the original deactivation service; no database constraint was altered. Three existing stock workflows also reached the same two Staff/Manager assertions expecting all current-product holder names to be hidden. Those expectations are explicitly superseded by B7.4 shared-product read visibility: the test now asserts the precise scoped holder and quantities while retaining all own-only balances, approval/execution and stock invariance checks. Unrelated/ended-scope and mutation denials remain independently covered. No workflow was disabled or relaxed.

## Reference comparison follow-up

All 13 hosted workflows passed on 839266cd34e77f4d845ace922a7769454d338c77 after the two focused test corrections. The latest presentation polish uses reference blue for Overview primary actions/date selection, separate Allocated/Reserved/Available employee-card cells with green availability, and retains the Inventory attention panel in its authorized empty state. This is limited to the approved three surfaces. The scoped navy, pastel blue/green/violet/amber/rose cards, borders and 3-panel alignment follow the supplied pictures; existing ERP branding/sidebar/navigation and every existing metric/table remain. Necessary differences: actual authorized KPI counts and warehouse/employee counts vary, existing extra operational sections remain, and existing table schemas are retained rather than copied from illustrative rows. No new Sales Value definition or workspace date calculation was invented from sample figures.

After Windows reconnected the former demo tab lost its debugger attachment. A supported fresh tab in the same Chrome recovered signed-in read-only content; subsequent navigation/control timed out without confirmed completion. No alternate browser automation was used. Thus final post-polish side-by-side render acceptance, the interrupted nested Stock Inventory Quick View browser capture, and downloadable screenshot artifacts remain unverified. Earlier actual desktop/narrow/dark captures and Livewire regression evidence are retained; they are not represented as final pixel acceptance.

## Owner follow-up: New ERP only

The Owner superseded the earlier Dashboard-only mode-removal request with a single New ERP presentation for all eligible employees. The existing B7.4 reference layout, CSS, Sales and Inventory views, module definitions, resource policies, scoped reads and transaction writers remain unchanged. Saved Classic navigation mode values are ignored, not rewritten. The obsolete topbar switch and opt-in invitation are no longer registered; Customize Navigation retains its item visibility and group ordering controls but no presentation switch. Old interface-mode submissions cannot restore Classic, and `/admin/dashboard` redirects to the canonical Dashboard. Technicians retain the existing QC-only restriction. Dedicated resource routes remain available under their existing permissions. New regressions cover old links/preferences, the five Dashboard popups without opt-in, and restricted roles. Hosted CI and post-change browser screenshot acceptance remain pending at this commit.

## New ERP-only CI follow-up

On the first New ERP-only candidate, 6 checks passed and 7 failed. Five stopped on a Pint style issue in NavigationPreferenceService; the remaining two repeated four obsolete opt-in tests. The staff failure was at the Sales workspace assertion, not the Purchasing assertion. Existing role defaults permit staff to view/create sales but not fulfill shipments; Purchasing create and quick receive remain denied. The stock adjustment failure concerned an Owner after a legacy mode toggle. Regression coverage now checks default authorized workspace access, Technician exclusion, denied staff purchase adapters, and denied manager stock-adjustment writes, rather than treating a presentation preference as an access-control permission. Production authorization and UI designs are not modified in this follow-up. Final CI is required.
