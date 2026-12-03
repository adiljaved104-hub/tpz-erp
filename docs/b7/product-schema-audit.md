# B7 product display schema audit

## Existing catalog storage to reuse

`Product` already stores original `name`, SKU, brand/category relationships and compatibility text, model, condition, processor, processor_class, processor_model, processor_generation, ram, storage, screen_size, graphics and color. `touch_screen` is nullable: null means unknown; explicit false can display Non-Touch. Never infer false from an absent value.

The storage and graphics fields are free-form. Preserve verified compound values (SSD/HDD, VRAM and all GPU manufacturers) rather than replacing them with NVIDIA-specific logic. Screen size may already contain resolution. Do not infer refresh rate, panel type, year, processor generation or screen capabilities from category or model alone.

`ProductHardwareProfile` and its slots describe upgradeability, installed hardware and profile version. `SalesConfiguration` describes target RAM/storage and upgrade recipes; these are not necessarily the base product's installed specifications. Do not substitute an optional sale upgrade into a base inventory product cell.

`ProductMarketplaceListing` stores platform listing title, marketplace_identifier and listing_sku. None is a verified manufacturer part number or UPC. Keep platform listing identities unchanged.

Existing product migrations, model and product-intelligence sources checked do not define dedicated manufacturer part number, UPC or internal display override fields. `accounting_title_override` and `website_title_override` are official-channel title controls and must not be repurposed.

## Existing document boundary

`ProductTitleService` participates in accounting/website/marketplace selection and order-item document descriptions. The B7 `OperationalProductDisplay` is deliberately separate. Original names, B6 invoice descriptions and issued snapshots remain unchanged. Never use the operational formatter when writing an invoice, quotation, proforma or historical item snapshot.

## Approved minimum persistent change

One additive migration with nullable `products.internal_display_title` (255), `products.manufacturer_part_number` (255) and `products.upc` (64). No backfill, default claim or inferred identifier. No uniqueness constraint without an approved product-identity decision: existing product variants may share manufacturer identifiers.

Owner explicitly approved these three nullable fields and locked dependency installation in B7. Migration: `2026_12_02_230000_add_operational_display_metadata_to_products.php`. Applied only to disposable local QA databases, never to Staging or Main/UAT.

Reuse existing product create/update authorization, validation, responsibility services and activity logging. Add preview to existing ProductForm; do not add another product service. Retain raw identifiers and validate length/format conservatively (UPC may include leading zeroes; store as text). New values must not change SKU generation or duplicate-identity rules without a separate approved decision.

Additional typed specifications are not proposed yet: existing processor/storage/graphics/screen fields cover initial presentation. Category-specific missing/ambiguous reports should distinguish not-applicable from missing. Conservative title extraction must produce review suggestions rather than silently persisting guesses.

## Initial implementation boundary (historical)

The remaining selector, module and screenshot work listed below has since been implemented. See `module-completion-matrix.md` and `staging-candidate.md` for the current scope, evidence and authenticated UAT limitations. This section retains the initial audit history.

- Formatter reads attributes and already-loaded brand relation only; no relation queries.
- Unknown fields omitted; original full title fallback and hover retained.
- Rendering and dry-run generation do not write. Existing authorized CreateProduct/UpdateProduct actions now validate and save explicitly submitted metadata; their existing audit logging remains in place. Older update/import callers preserve metadata by default.
- Shared product cell integrated into consolidated stock product rows, Purchasing Products, the Product resource list/details and shared Product Create/Edit preview. Other modules remain on checklist.
- Sales and Web Sales now share a snapshot-safe cell using saved OrderItem descriptions and SKU. It never substitutes the current catalog model/specifications. Verified historical snapshots can use the same four-line renderer; absent a recorded model, retain the original full title instead of guessing or duplicating specifications already in that title.
- Product Create/Edit receives a read-only preview from current form values.
- Product list toolbar provides a filtered, responsibility-scoped dry run of up to 50 products, missing-attribute information and review-only RAM/storage candidates extracted from explicit title wording. Multiple candidates are flagged. No bulk write/backfill action exists; authorized Product Edit is the explicit review path.
- Product, Purchasing and Inventory search now includes internal title and identifiers through existing scoped queries. Intelligent selector integration, richer category-specific review, remaining module rollout and visual QA are still required.

## Initial focused validation

- PHP syntax: formatter, ProductForm and formatter tests passed.
- Pint: passed for those three files.
- Pure formatter tests: 6 tests / 38 assertions passed before the final missing-specification classification refinement; final slice rerun is recorded separately.
- Runtime was reused read-only from the existing B6 checkout after verifying identical Composer lock SHA-256 `386eaa9cea6c6c05525ee3c9fbd5a0dbd14cc7fe5acbe823ae834b9cd9c690c3`. No dependencies were installed or changed.
- Locked Composer/npm dependencies were subsequently installed in B7 with approval; no lockfile changes. Frontend build and Blade compilation passed for the initial slice. Full SQLite chain + metadata tests passed (3 tests / 13 assertions). Focused MySQL metadata, existing title/import, workspace, responsibility and reservation tests have passed; see the validation checkpoint for the final combined results.
- Automated browser screenshots remain unavailable: the updated browser skill's advertised SKILL.md file is absent. This does not constitute visual Owner approval.
