# Responsibility workspace and remaining allocation reconciliation

The existing Responsibility Assignments workspace groups assignments by employee with collapsible groups, newest records first, compact actions, column controls, expanded filters and authorized Dashboard-style KPI cards. New / Bulk Assignment reuses the existing multiple-scope creation form. Shared Warehouse Visibility and the existing scope/history actions remain available.

Bulk reassignment is atomic. Scope-only mode reuses normal responsibility transfers and preserves existing allocations. Optional scope-and-stock mode retains the existing Owner-only brand/product handoff restrictions. Bulk deactivation uses the existing all-or-nothing service.

Inactive employees with outstanding allocations/reservations/holds remain visible in an Owner-authorized workspace warning and reconciliation source selection. The existing Employee edit form warns before saving deactivation, with custody counts only for authorized Owners. Deactivation still revokes access/tokens immediately and preserves stock/history; no extra permission, reactivation, automatic transfer or new offboarding workflow is introduced. Stock Adjustment read labels/filters reuse the existing inactive-holder label convention, including inactive accounts, while its posting options remain unchanged. Physical KPI quantities require both inventory-view and location-balance permissions.

## Remaining stock after a scope change

Owner uses **Stock ownership / Reconciliation** on the same page. This reviews existing custody without reviving an ended assignment, creating duplicate successors or changing defaults. The preview never creates accounts or repairs stock. It lists current source allocation, warehouse, blocked reasons and operationally eligible active destination accounts. A destination must be explicitly selected for each row; blank means exclude. All selected rows move their full unreserved allocation together, with a required reason and review acknowledgement.

Execution reauthorizes Owner and allocation permissions, serializes against scope changes, locks employees/accounts/inventory/balances, and compares current selected rows with the reviewed snapshot. It uses the existing exact allocation transfer ledger and appends one operation audit linking each ledger event and before/after custody. An unchanged operation-key retry returns its original audit; changed input cannot reuse the key. A failed line or audit rolls back the entire batch.

Marketplace/external custody, any reserved inventory, damaged/QC/non-sellable/transition-held stock, pending Stock Request sources, pending recorded Order sources, inactive stock/accounts, scope gaps and ledger/physical mismatches remain blocked. Shared visibility, default receipt routing and simple brand overlap do not independently authorize a successor. Existing marketplace and Stock Request controls remain applicable.

An inactive Employee with an active recorded allocation account can be reviewed without reactivating the Employee. The existing scoped-successor Permanent Transfer Stock Request with Owner approval also supports exact same-location marketplace custody; a disposable regression verifies this route and retry safety. Creating/executing such requests against existing records still needs separate Owner approval. Inactive source accounts and missing target scope remain exceptions; visibility never grants consumption or posting permission.

Physical quantities, reservations, costs, invoices, payments, commissions, original handlers and existing audit/history are preserved. No schema, dependency, asset or environment changes. No historical stock correction is included in application deployment.

## Acceptance and release

Focused disposable regressions cover ended assignments, retries/payload mismatch, authorization, stale snapshots, restrictions, atomic ledger failure, scope-only batch retries and rollback, pending obligations, grouped listing/actions and actual KPI rendering. Current-base consolidated CI and Pint are mandatory.

After the separately coordinated guarded Staging deployment, verify the approved navy layout at normal desktop widths and on mobile: no default horizontal scrolling, employee expand/collapse, newest-first order, filters/search/columns, bulk forms and Shared Warehouse Visibility. Preview existing records read-only. Perform stock-moving acceptance only with explicit Owner authorization and approved disposable Staging fixtures. Confirm restricted rows cannot be submitted and audit/physical/reservation integrity holds. Main promotion waits for Staging browser acceptance and separate Owner approval.

Deployment is code-only through the existing guarded mechanism, with fresh baseline/lock/window checks and backup/recovery safeguards. Do not replay historical bound operators or include unrelated feature/dependency changes. On integrity or authorization failure, stop and preserve evidence; no automatic stock replay or historical correction.
