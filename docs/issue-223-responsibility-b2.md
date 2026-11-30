# Issue 223 — B2 inventory operational access

## Foundation and release boundary

Based on approved PR225 B1 commit `588dc0179f5f1af8ce26308316ec410537cb70a4` (original Staging foundation `4cf37d1d9f75d966635e3635cb5edf55d52d3fc0`). PR225 was subsequently merged as Staging `121353c4cd773b58401b502c38ceae18d4271b17`; its application tree is identical to the approved B1 foundation. B2 is a separate Staging candidate, not a replacement version of PR221 or parallel PR222. Main remained `961c2e5d8095472a156f42e7320a3919e8f5a0d5` at the final baseline check. No deployment, live audit/correction, migrations, dependency changes or posting activation is part of B2.

## Access is not custody

- Active, effective Responsibility Assignments bound inventory visibility. Populated product/brand/category/condition/warehouse dimensions match together, with actual marketplace matching for marketplace stock and records.
- A neutral physical warehouse remains one pool. A marketplace assignment with an applicable product/warehouse boundary may inspect matching physical stock; this does not authorize orders or transfers for a different marketplace.
- A retained allocation balance proves custody, not operational authority. Ended holders lose lists, details, reservation operations and consumption through that scope. Independent still-active assignments remain valid.
- The successor sees matching physical inventory and scoped obligations without receiving another account's units. My-owned quantities stay distinct from physical totals. Existing authorized handoff is still required to transfer custody.
- Explicit shared-warehouse grants remain condition/location/capability bounded and effective-dated. Read/holder grants do not become consume, source approval or general product permissions. Existing module/action permissions and financial redaction remain mandatory.

## Reservations and transfers

Manual reservation visibility/release follows current inventory responsibility plus separate permissions, not creator identity. Release returns reserved units to the original ledger accounts; it never allocates stock to the successor. Order and upgrade reservations additionally require whole-order scope and actual marketplace. Transfer holds require whole-transfer scope; the generic manual release action never releases them.

The embedded `WorkspaceReservations` Livewire reader, resource/policy and Mobile API all use `InventoryReadService::reservations()`. Two older Workspace209 tests were updated to the approved B2 rule (no allocation-only access; scoped manual release is not creator-bound). Their inventory-only hunks do not overlap PR222's separate Sales creation/reservation tests or application changes.

Stock transfer lists and direct actions share the central conjunctive order matcher. Every item must match; an unrelated item cannot expose a mixed transfer. Original handlers/creators and dispatched holds stay unchanged. Existing cancellation, dispatch, reconciliation and handoff services remain the mutation paths.

## Outstanding Stock Requests

Current responsibility governs request visibility, with existing narrowly scoped source-holder projections. Successors may view applicable request summaries but do not inherit the original source account's approval rights; other holders' details are redacted. Original source holders still need their current scope and source-decision permission. Owner override remains the existing explicit Decide All permission, not a successor shortcut.

Approval/execution rechecks the requester's current eligibility. A stale request is blocked, not automatically rerouted. An active authorized Owner can **Close Outstanding** with a reason. The action locks the request and sources, records `stock_request.outstanding_closed`, and marks outstanding work rejected. It does not edit source approvals, transferred quantities, execution records, allocations or physical stock. The UI explicitly distinguishes a closed remainder from previous transfers. Repeated close is idempotent. A replacement request must be created in the successor's current scope and obtain fresh source-holder approvals. This intentionally does not rewrite historical requester attribution or automate handoff.

## Read-only mismatch report

Owner-run command (use the actual active Owner user ID):

```text
php artisan responsibilities:obligations --actor=<owner-user-id> --employee=<optional-employee-id>
```

The service uses reads only. It lists ended assignment IDs, retained allocated/reserved/available quantities, active reservations, pending requests/approvals, draft/in-transit transfers and active holds, alongside current access/eligibility. Output is capped at 200 employees and 200 rows per section per employee, with explicit truncation flags. Repeat with an employee filter for review; it is not a complete bulk export if truncated.

Balances often lack assignment-level provenance. These are conservative review candidates, not a claim that an ended assignment created a particular balance or that displayed available stock is safe to transfer. Reserved, held, consumed, relocated, QC, damaged and marketplace stock need an individually reviewed handoff/closure plan. The report contains no prices, customer data or permission modifications. It has not been run on live employee records.

## Review and Owner UAT

Use synthetic employees and disposable data: HP + Accessories + Amazon predecessor/successor; mismatched category/brand/condition/location/marketplace; overlapping grants; SKU access and direct reservation URLs; unchanged allocations; manual release to original account; mixed transfer denial; stale requester blocked; partial-transfer closure/history; new request with fresh approval. Recheck Owner/Admin and explicit shared capabilities. Existing Web/Mobile server reservation routes use the same query; a separate native mobile client release is outside this batch. B3/B4 remain separate.

Security review: no creator/handler/allocation-only operational fallback; no automatic stock transfer; whole-order/transfer context preserved; source approval remains account-bound; partial request details are projected in both workspace and resource lists; no financial fields added. Existing mutation transaction locks, ledger validation and idempotency remain intact. No historical records are rewritten on assignment changes.
