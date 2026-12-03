-- Read-only reconciliation for MRV-2026-000002 / TPZ-000216.
-- Run only through approved Main/UAT access after explicitly selecting the
-- intended database. This script does not correct data; store output securely.
SET TRANSACTION READ ONLY;
START TRANSACTION;

-- Header and warehouse locations.
SELECT mrr.*, platform.name AS platform_name,
       source.name AS source_warehouse_name, source.location_type AS source_location_type,
       destination.name AS destination_warehouse_name, destination.location_type AS destination_location_type
FROM marketplace_return_removals AS mrr
LEFT JOIN marketplace_platforms AS platform ON platform.id = mrr.marketplace_platform_id
LEFT JOIN warehouses AS source ON source.id = mrr.source_warehouse_id
LEFT JOIN warehouses AS destination ON destination.id = mrr.destination_warehouse_id
WHERE mrr.reference = 'MRV-2026-000002';

-- Current line fields, provenance, product detail, and physical inventory.
SELECT item.*, product.sku, product.name AS product_name, product.model,
       product.processor, product.processor_model, product.ram, product.storage, product.screen_size,
       return_item.return_quantity AS linked_return_quantity,
       src.warehouse_id AS source_warehouse_id, src.available_quantity AS source_available,
       src.reserved_quantity AS source_reserved, src.marketplace_non_sellable_quantity AS source_non_sellable,
       dst.warehouse_id AS destination_warehouse_id, dst.qc_pending_quantity AS destination_qc_pending,
       dst.available_quantity AS destination_available, dst.damaged_quantity AS destination_damaged
FROM marketplace_return_removal_items AS item
JOIN marketplace_return_removals AS mrr ON mrr.id = item.marketplace_return_removal_id
JOIN products AS product ON product.id = item.product_id
LEFT JOIN customer_return_items AS return_item ON return_item.id = item.customer_return_item_id
LEFT JOIN product_inventories AS src ON src.id = item.source_product_inventory_id
LEFT JOIN product_inventories AS dst ON dst.id = item.destination_product_inventory_id
WHERE mrr.reference = 'MRV-2026-000002' AND product.sku = 'TPZ-000216';

-- Header lifecycle and actors.
SELECT event.*, actor.name AS actor_name
FROM marketplace_return_removal_events AS event
JOIN marketplace_return_removals AS mrr ON mrr.id = event.marketplace_return_removal_id
LEFT JOIN users AS actor ON actor.id = event.actor_user_id
WHERE mrr.reference = 'MRV-2026-000002' ORDER BY event.created_at, event.id;

-- Inspections directly attached or linked through the same customer return item.
SELECT inspection.*, item.id AS removal_item_id, mrr.reference, product.sku, product.name AS product_name
FROM customer_return_inspections AS inspection
LEFT JOIN marketplace_return_removal_items AS item
  ON item.id = inspection.marketplace_return_removal_item_id
  OR item.customer_return_item_id = inspection.customer_return_item_id
LEFT JOIN marketplace_return_removals AS mrr ON mrr.id = item.marketplace_return_removal_id
LEFT JOIN products AS product ON product.id = item.product_id
WHERE mrr.reference = 'MRV-2026-000002'
   OR item.id IN (SELECT target.id FROM marketplace_return_removal_items AS target
       JOIN marketplace_return_removals AS target_mrr ON target_mrr.id = target.marketplace_return_removal_id
       JOIN products AS target_product ON target_product.id = target.product_id
       WHERE target_mrr.reference = 'MRV-2026-000002' AND target_product.sku = 'TPZ-000216')
ORDER BY inspection.inspected_at, inspection.id;

-- Reconcile requested, dispatched, received, QC complete, and pending QC.
SELECT item.id, item.quantity AS requested_quantity, item.dispatched_quantity, item.received_quantity,
       COALESCE((SELECT SUM(i.quantity) FROM customer_return_inspections AS i
         WHERE i.marketplace_return_removal_item_id = item.id
            OR (item.customer_return_item_id IS NOT NULL AND (i.customer_return_item_id = item.customer_return_item_id
              OR i.marketplace_return_removal_item_id IN (SELECT sibling.id FROM marketplace_return_removal_items AS sibling
                 WHERE sibling.customer_return_item_id = item.customer_return_item_id)))), 0) AS linked_qc_completed,
       GREATEST(0, item.received_quantity - COALESCE((SELECT SUM(i.quantity) FROM customer_return_inspections AS i
         WHERE i.marketplace_return_removal_item_id = item.id
            OR (item.customer_return_item_id IS NOT NULL AND (i.customer_return_item_id = item.customer_return_item_id
              OR i.marketplace_return_removal_item_id IN (SELECT sibling.id FROM marketplace_return_removal_items AS sibling
                 WHERE sibling.customer_return_item_id = item.customer_return_item_id)))), 0)) AS pending_qc
FROM marketplace_return_removal_items AS item
JOIN marketplace_return_removals AS mrr ON mrr.id = item.marketplace_return_removal_id
JOIN products AS product ON product.id = item.product_id
WHERE mrr.reference = 'MRV-2026-000002' AND product.sku = 'TPZ-000216';

-- Stock movements and bucket changes for target item(s).
SELECT movement.*, bucket_change.*
FROM stock_movements AS movement
JOIN marketplace_return_removal_items AS item
  ON movement.source_type = 'marketplace_return_removal_item' AND movement.source_id = item.id
JOIN marketplace_return_removals AS mrr ON mrr.id = item.marketplace_return_removal_id
JOIN products AS product ON product.id = item.product_id
LEFT JOIN stock_movement_bucket_changes AS bucket_change ON bucket_change.stock_movement_id = movement.id
WHERE mrr.reference = 'MRV-2026-000002' AND product.sku = 'TPZ-000216'
ORDER BY movement.created_at, movement.id;

-- Current allocation balances and immutable allocation events for both inventories.
SELECT balance.*, account.identity_key, account.type AS account_type, account.name AS account_name,
       inventory.product_id, inventory.warehouse_id
FROM inventory_allocation_balances AS balance
JOIN inventory_allocation_accounts AS account ON account.id = balance.account_id
JOIN product_inventories AS inventory ON inventory.id = balance.product_inventory_id
WHERE inventory.id IN (SELECT item.source_product_inventory_id FROM marketplace_return_removal_items AS item
  JOIN marketplace_return_removals AS mrr ON mrr.id = item.marketplace_return_removal_id
  JOIN products AS product ON product.id = item.product_id
  WHERE mrr.reference = 'MRV-2026-000002' AND product.sku = 'TPZ-000216'
  UNION SELECT item.destination_product_inventory_id FROM marketplace_return_removal_items AS item
  JOIN marketplace_return_removals AS mrr ON mrr.id = item.marketplace_return_removal_id
  JOIN products AS product ON product.id = item.product_id
  WHERE mrr.reference = 'MRV-2026-000002' AND product.sku = 'TPZ-000216');

SELECT allocation_event.* FROM inventory_allocation_events AS allocation_event
WHERE allocation_event.product_inventory_id IN (SELECT item.source_product_inventory_id FROM marketplace_return_removal_items AS item
  JOIN marketplace_return_removals AS mrr ON mrr.id = item.marketplace_return_removal_id
  JOIN products AS product ON product.id = item.product_id
  WHERE mrr.reference = 'MRV-2026-000002' AND product.sku = 'TPZ-000216'
  UNION SELECT item.destination_product_inventory_id FROM marketplace_return_removal_items AS item
  JOIN marketplace_return_removals AS mrr ON mrr.id = item.marketplace_return_removal_id
  JOIN products AS product ON product.id = item.product_id
  WHERE mrr.reference = 'MRV-2026-000002' AND product.sku = 'TPZ-000216')
ORDER BY allocation_event.created_at, allocation_event.id;

-- Other records for the SKU, useful for detecting whether the pattern recurs.
SELECT mrr.reference, mrr.status, item.id AS removal_item_id, item.quantity,
       item.dispatched_quantity, item.received_quantity, mrr.created_at, mrr.updated_at
FROM marketplace_return_removal_items AS item
JOIN marketplace_return_removals AS mrr ON mrr.id = item.marketplace_return_removal_id
JOIN products AS product ON product.id = item.product_id
WHERE product.sku = 'TPZ-000216' ORDER BY mrr.created_at, mrr.id, item.id;

-- Activity history for the target removal.
SELECT activity.* FROM activity_logs AS activity
JOIN marketplace_return_removals AS mrr
  ON (activity.subject_type = 'marketplace_return_removal' OR activity.subject_type LIKE '%MarketplaceReturnRemoval%') AND activity.subject_id = mrr.id
WHERE mrr.reference = 'MRV-2026-000002' ORDER BY activity.created_at, activity.id;

-- Full SKU ledger, including QC inspection-sourced movements and other removals.
-- These are evidence only; never infer a corrective quantity from one UI value.
SELECT movement.* FROM stock_movements AS movement
JOIN products AS product ON product.id = movement.product_id
WHERE product.sku = 'TPZ-000216' ORDER BY movement.occurred_at, movement.id;

COMMIT;
