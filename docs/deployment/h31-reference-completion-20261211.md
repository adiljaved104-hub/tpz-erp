# H3.1 reference completion — Staging only

Baseline: protected Staging `b78bf3567d4d0e8a4928d980312eed82ed7ba50f`.
Preserves deployed Sales Overview/native panels, PR296 retries/performance,
PR305 stock-source snapshots and invoice-date corrections. No new migrations,
dependencies, domain-service changes or Main operations.

## Reference changes

- Quotations: paired detail/customer editor sections, native headers/actions,
  line items/totals, scoped history and related records, customer filter and CSV.
- Reservations: full-width identity/items, quantity/status cards, customer and
  delivery columns, native linked orders, date filters and product thumbnails.
- Tax Invoices: immutable snapshot descriptions/prices, billing/items/totals,
  status/history/related records, Export-gated clipboard summary and page CSV.
- Marketplace: card/table styling, scoped recorded exposure/responsibility,
  native listing details, connection Configuration/Health/Attachments tabs.
- Sales/Web Sales: responsive contextual native drawers, existing amendment
  controls, filtered-page CSV under existing Export and price/revenue permissions.
- Native Return handoff reuses the original form/service and fulfilled-order
  authorization; opening it does not create, receive or inspect a return.

## Safeguard differences from illustrative references

Conversion Rate remains omitted. No reservation expiry field or canonical
fulfilled-reservation amendment workflow exists: no fabricated counts or unlocked
stock editing. Quotation VAT-inclusive per-line discount/tax rules remain intact.
Missing customer/history information remains unavailable, not sample content.
Marketplace secrets remain hidden; unsupported driver tests/attachments are not
invented. Existing supported Noon operations retain canonical authorization.
Exports explicitly cover the current authorized filtered page and sanitize CSV
formula prefixes; they do not silently export all records or financial costs.

## Gates and acceptance

Prior focused evidence: 12 tests / 207 assertions, Blade compilation and frontend
build. Reuse unchanged evidence; verify additions/integration with focused tests
and required consolidated ERP CI. No check disabling or historical waivers.
The declaration preserves accepted baseline evidence separately; current files
must match the exact target-to-candidate policy, not stale prior-release entries.

Local browser initialization failed in both supported control interfaces.
Owner permits Staging visual acceptance after authorized guarded deployment.
Coordinate the exact Staging window before promotion; do not interfere with Main.
Existing prepare helper changes only the expected baseline. Retain checksum-
verified fresh backup, strict identities/tree/permissions, asset build/health,
clean worktree, zero pending migrations and zero H3 migration execution.
Do not activate separate deployment automation or alter server configuration.

Forward code-only recovery must retain accepted nullable columns and recorded
stock/invoice evidence. No reset, historical backfill or database restoration.
H3.1 is not accepted until actual Staging visual validation and Owner acceptance;
H3.2 Inventory must not begin before that acceptance.
