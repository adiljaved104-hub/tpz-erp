# B9.2 — Historical, currency and rounding contracts

This documents existing semantics and future design gates. It does not change arithmetic or approve a precision migration.

## Historical record contract

- Freeze issued item SKU/name/description, quantities, recorded prices, VAT, seller/customer snapshots and original source references at the point the existing workflow makes them historical.
- Preserve GRN product identity and unit cost, movement before/after/delta/value fields, transfer dispatch costs and effective timestamps. Never replace them with current catalog joins or current product costs.
- Audit old/new payloads, QC certificate/configuration snapshots, import raw records and submitted request intent are versioned evidence. A future relational projection supplements rather than overwrites them.
- Lifecycle state is not indiscriminately frozen. Existing authorized paid/unpaid, cancellation, reversal, receiving and QC actions retain their current rules and append-only evidence. Preserve period locks, journal immutability, source idempotency and duplicate prevention.
- Current balances are projections maintained by authoritative services. An incomplete historical ledger does not justify rewriting current stock, reservations or accounting. Custody is a subset of physical stock; transit is separate.
- A projection insertion timestamp is not the original historical event time. Missing original times remain unavailable. H2 observed snapshots cannot provide invented July balances or costs.

## Current monetary domains

[Exact-decimal inventory](decimal-contract-inventory.csv) lists all **160 DECIMAL columns**, including rates and fractional measurements that must not be mistaken for money. Existing scales differ for a reason; no global widening/narrowing is proposed.

| Domain | Source-backed rule to preserve |
|---|---|
| Inventory costing | `WeightedAverageCostCalculator` requires BCMath, validates up to 4 decimal cost places, uses scaled integers and half-up division for weighted averages |
| AED display | `AedMoney::format` handles sign and adds 0.005 to the absolute value before scale-2 truncation: display rounds ties away from zero; it is not a posting/cost calculator |
| Office finance | `OfficeFinanceService:120-122` multiplies recorded AED by PKR-per-AED at scale 6 then truncates to scale 2 via `bcadd(...,'0',2)`; preserve this existing behavior |
| Issued invoice/VAT | Preserve existing per-line/total rounding and stored amounts; do not recompute issued records using a new universal rule |
| Rates/quantities | Store explicit units/orientation (for example PKR per AED, percentage versus fraction, GB and component quantities); retain domain precision |

The different office FX and display rounding rules are **not automatically classified as a defect**. Any proposed unification is a separately versioned business-policy decision with counterexamples, reconciliation and Owner approval; no historical financial rewrite is allowed.

Use exact-decimal strings/BCMath at financial boundaries. Formatting must not become calculation input. Do not silently coerce unavailable balances/costs to zero. Existing explicit zero-price readiness or zero-cost domain rules remain their own rules; do not globally reinterpret every stored zero as NULL.

AED accounting and PKR office-finance balances remain separate. A recorded converted amount requires its recorded currency, FX direction/rate, effective time and charges. Never apply today's rates retrospectively or sum AED and PKR as one balance.

## Scope and privacy

Apply existing employee responsibility, warehouse and financial authorization before querying sensitive amounts or colleague holdings. A hidden UI cell is not a substitute for scoped SQL. Current predecessor/successor assignments govern present visibility; historical identity is retained without broadening current permissions. Visibility does not grant consumption, sale, adjustment or transfer.

No accounting posting is enabled, no period lock is relaxed, no QuickBooks safeguard is changed and no biometric/mobile/HR processing is modified. The five performance probes used an existing authorized Owner only; restricted-actor performance remains unmeasured, with synthetic scoped regression required before implementation.
