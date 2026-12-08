# KPI line presentation correction

Staging baseline and deployed source verified: `199b8471859505501ebc434ced689019684d2a59`.

The read-only Staging browser showed all six charts at **32 x 32 CSS px**, with **6.72px padding** and a white background. Generic `.tpz-home-kpi svg` icon rules were styling the data charts as icons. Icon selectors now explicitly exclude the sparkline, and Dashboard charts have a full-width bottom grid row.

The shared SVG now has a light color-matched gradient area and cubic segments that pass through every real sample. Both control points stay inside the pair's X/Y bounds, preventing invented overshooting peaks. Genuine zero stays flat, one-point date-only history is not expanded into invented hourly data, and missing history remains unavailable. No database query, calculation, permission, date filtering or percentage rule changed.

The Today/Week/Month/Custom selected ranges continue to feed the existing real ERP history service. No illustrative reference values are used in application data. The local visual review fixture is synthetic and explicitly labeled; it is ignored and not deployed.

Owner requested inventory historical reporting as a separate follow-up, with actual ledger history according to selected dates. Current inventory totals cannot safely be drawn as historical flat lines: canonical totals include physical and transit stock, QC/non-sellable buckets, reservations, valuation and employee allocation scopes. This visual patch does not invent that missing time series or label it 0%.

Changes: two scoped CSS files, shared Blade chart, focused presentation tests and the existing B7.7 CI test list. No migrations/dependencies, business services or Main/UAT changes. No merge or deployment is included in this follow-up without release approval.

Local browser presentation verification: chart width 243 CSS px inside a 266 CSS px card, height 29px, zero padding; the six curves occupy the full bottom row with restrained fills. This is a synthetic presentation fixture, not a live ERP history verification. Desktop light mode verified; narrow/dark and post-deployment browser acceptance remain pending.

Selected dates are authoritative for historical series. Current snapshots must not be substituted for past inventory balances; the follow-up must reconstruct real history within the user's authorized scope and selected range.
