# Order and return quantity KPIs

Staging candidate for the consolidated B9 workstream. No Main promotion or
deployment is authorized by this document. Preserve accepted Sales Reservations,
PR323 stock requests, issued invoices and historical financial calculations.

Counts remain the primary figure; units are secondary. Shared read-only
aggregates accept the existing authorized and filtered queries, remove list
pagination, and reduce child rows before joining them. No schema, permission,
inventory, return workflow, refund or accounting writer changes are required.

## Definitions

- Sales counts are distinct orders. Total, pending/reserved and cancelled units
  sum ordered quantities; they are not net sales. Fulfilled/shipped/delivered
  units use the existing shipment snapshots, including supplier-direct lines.
  Supplier delivery ledgers are not added to those snapshots again.
- Orders with Returns count affected orders once, retaining historical cancelled
  return references; secondary returned units exclude cancelled return records.
- Return counts are distinct return records. Total Returns retains all records,
  including cancellations; units exclude cancelled returns and use declared
  return-line quantities, never original order quantities.
- Received units use actual removal receipts for marketplace returns and the
  existing full-receipt marker only for direct returns. A sibling marketplace
  receipt never receives another line. Identity exceptions use recorded actual
  custody quantities (unknown excluded); quarantined expected SKUs do not enter
  ordinary Pending Receipt or QC Pending quantities. Pending Returns shows units
  awaiting physical receipt; terminal marketplace sellable units are excluded.
- QC Pending is received quantity awaiting inspection. QC Completed and Damaged
  use actual inspection quantities. Sellable includes inspected sellable units
  and terminal sellable marketplace dispositions, which remain at marketplace.
  A non-sellable marketplace disposition is not itself a company damaged receipt.
- Completed Returns retains the existing completed status. A partially received
  return can appear in Pending and Received, and mixed results in Sellable and
  Damaged. These overlapping card counts must not be summed as unique returns.
  Generic device QC Inspection Records remains record-only: it has no quantity
  field and is a separate domain from customer-return inspections.

Dates retain current screen contracts: orders use recorded order date; return
cards use the return-created cohort in the selected local-time period, with
current receipt/QC progress for that cohort. They are not daily movement totals.
Existing warehouse, product/responsibility, platform and record restrictions are
inherited from each screen's query. Financial visibility remains independent.

## Validation and release

Focused coverage includes multiline/multiunit orders, actual shipment evidence,
duplicate joins and pagination, cancellations, partial receipt and mixed QC,
return/removal inspection identities, employee/manager scope, restricted revenue,
date filters and read-only invariants. The existing workspace CI owns this suite;
all mandatory protected gates remain required.

Coordinate shared Dashboard/Sales/Returns files with B9.1–B9.3 owners before
protected integration. Validate both workspaces and Dashboard on Staging in the
same release. Existing styles, colors and responsive grids are retained. More
return cards increase page length; bounded aggregates avoid per-card queries.

After guarded Staging deployment, compare a known multiunit order and a partial
mixed-QC return against authorized detail records, switch dates and employee
accounts, and confirm ordinary order/stock-request actions remain available.
If counts, scope, rendering or query latency regress, stop promotion and retain
evidence. Use the existing guarded code recovery procedure; there is no schema
or data rollback for this read-only change. Main requires separate Owner approval.
