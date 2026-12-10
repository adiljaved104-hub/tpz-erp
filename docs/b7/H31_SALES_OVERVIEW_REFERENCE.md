# H3.1 Sales Overview reference correction

Staging-only candidate based on `0c2be6de7f0554437c85690eed1bc7756d119128` (merged PR #291). Main remains `98eede6d7acb102504eae920ef3b11fb74d362c5`; no merge or deployment is authorized by this candidate.

## Reference comparison

| Section | Candidate |
| --- | --- |
| Header and navigation | Sales Overview heading, compact date dropdown, native Sales tabs; navy shell and green active Sales accent. Original creation shortcuts retained in More Actions. |
| KPI row | Six readable pastel cards using current authorized counts and actual period comparisons. Conversion Rate omitted at Owner request. Reservations explicitly remain a current active snapshot. |
| Charts | Native SVG Sales/Orders trend and channel donut, sourced from the complete existing filtered authorization scopes, not the current table page. Zero-filled dates and truthful empty states; no invented values. |
| Recent orders | Five newest-created authorized orders; thumbnails, saved product description, SKU, Handled By, date, units, authorized amount and status. Native View retains workspace state. |
| Operational queues | Existing Needs Attention and Recent Activity retained in a compact expandable section below the recent table; no large blank queue area. |
| Order View | One native drawer with compact identity header and tabbed original sections. Products precede secondary order metadata. Recorded totals are shown only with the existing selling-price grant. Original document, QC, timeline, activity and amendment actions remain authorized. |

## Data and safety

- Revenue is the existing fulfilled standard-order plus Web Sales grand total, by recorded order date and before refunds. It is not a new accounting balance.
- Revenue charts use the existing strict Overview amount grant. Restricted users receive count charts; the chart queries do not select `grand_total`.
- At most 31 chart buckets, with aggregate queries per source and grouped channels. Decimal additions preserve stored currency precision; floats are presentation coordinates only.
- Historical item descriptions and configurations remain order snapshots. No catalog descriptions replace them.
- Zero migration, dependency, original-title, inventory/allocation, invoice calculation or business-service changes. No backfill.

## Evidence and acceptance

- Final focused disposable MySQL 8.4 dashboard and native-dialog tests: **7 tests / 127 assertions passed**. Locked Pint, the staged formatting gate, Blade compilation and the production asset build are required locally; release CI status is recorded on the PR.
- Real Staging baseline browser inspection verified native order opening and Back to Workspace without changing records.
- Candidate browser layout checked on a loopback Laravel server using explicitly synthetic disposable fixtures and the normal password/OTP flow. These are visual examples, not copied operational data.
- Browser screenshots displayed during review confirmed the overview chart pair and compact native order drawer. The final re-capture after the last spacing adjustment was interrupted by a browser debugger disconnection; no final screenshot bundle or full responsive/device certification is claimed. The five synthetic preview orders were removed from the disposable database after review; the loopback server was stopped.
- Owner must verify the candidate after Staging deployment with actual authorized data, including populated multi-channel graphs and restricted employee access.

## Individual deviations / limits

- Reference sample numbers, people, product images and trends are never copied. Missing catalog images use the existing placeholder.
- The illustrations show unrestricted editing/payment controls for shipped orders. This candidate retains existing canonical amendment/correction controls and their restrictions; it does not add an unrestricted row Edit action or rewrite shipped orders.
- This is a Sales Overview correction, not a declaration that every earlier H3.1 reference or module has passed final Owner visual acceptance.

## Guarded Staging command

After Owner review, successful release CI and an approved Staging integration commit whose tree exactly matches the reviewed candidate, use the existing guarded script with the exact full SHAs. Omit `-Deploy` for read-only preflight:

```powershell
powershell -NoProfile -ExecutionPolicy Bypass -File scripts/deployment/Prepare-TpzH31Staging.ps1 -ApprovedStagingCommit '<approved-staging-integration-sha>' -ReviewedCandidate '<reviewed-full-candidate-sha>'
```

Only the Owner may add `-Deploy`. The script pins the deployed baseline above, verifies Staging/database identity, requires zero pending/new migrations and unchanged dependency locks, verifies a full backup and calls the established Staging-only helper. No deployment was run during development.
