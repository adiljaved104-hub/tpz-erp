-- Read-only reconciliation for MRV-2026-000002 / TPZ-000216.
-- The guarded PowerShell runner verifies srv1952424, the Main branch UAT app,
-- and tpz_erp_uat, then runs only SELECT statements in a read-only transaction.
-- Never use this file directly with a database client on an unverified target.

-- Header identity, lifecycle, requested-by/dispatched-by/received-by user IDs,
-- and creation/update timestamps. No notes or credentials are selected.
SELECT mrr.id, mrr.reference, mrr.status, mrr.marketplace_platform_id,
       mrr.source_warehouse_id, mrr.destination_warehouse_id,
       mrr.external_removal_reference, mrr.requested_at, mrr.requested_by_user_id,
       mrr.dispatched_at, mrr.dispatched_by_user_id,
       mrr.received_at, mrr.received_by_user_id, mrr.created_at, mrr.updated_at
FROM marketplace_return_removals AS mrr
WHERE mrr.reference = 'MRV-2026-000002';

-- Original/current line data, product specs and physical warehouse buckets.
SELECT item.id AS removal_item_id, item.marketplace_return_removal_id,
       item.customer_return_item_id, item.product_id, product.sku,
       product.name AS product_name, product.model, product.processor,
       product.processor_model, product.ram, product.storage, product.screen_size,
       item.quantity AS requested_quantity, item.dispatched_quantity,
       item.received_quantity, item.source_stock_type,
       item.source_product_inventory_id, item.destination_product_inventory_id,
       item.created_at AS line_created_at, item.updated_at AS line_updated_at,
       source_inventory.warehouse_id AS source_warehouse_id,
       source_inventory.available_quantity AS source_available_quantity,
       source_inventory.reserved_quantity AS source_reserved_quantity,
       source_inventory.marketplace_non_sellable_quantity AS source_non_sellable_quantity,
       destination_inventory.warehouse_id AS destination_warehouse_id,
       destination_inventory.available_quantity AS destination_available_quantity,
       destination_inventory.reserved_quantity AS destination_reserved_quantity,
       destination_inventory.damaged_quantity AS destination_damaged_quantity,
       destination_inventory.qc_pending_quantity AS destination_qc_pending_quantity
FROM marketplace_return_removal_items AS item
JOIN marketplace_return_removals AS mrr ON mrr.id = item.marketplace_return_removal_id
JOIN products AS product ON product.id = item.product_id
LEFT JOIN product_inventories AS source_inventory ON source_inventory.id = item.source_product_inventory_id
LEFT JOIN product_inventories AS destination_inventory ON destination_inventory.id = item.destination_product_inventory_id
WHERE mrr.reference = 'MRV-2026-000002' AND product.sku = 'TPZ-000216';

-- Original creation and available header audit history (actor IDs only).
SELECT event.id, event.marketplace_return_removal_id, event.from_status,
       event.to_status, event.actor_user_id, event.created_at
FROM marketplace_return_removal_events AS event
JOIN marketplace_return_removals AS mrr ON mrr.id = event.marketplace_return_removal_id
WHERE mrr.reference = 'MRV-2026-000002' ORDER BY event.created_at, event.id;

-- Activity audit event names, subject and actor IDs; descriptions/IPs omitted.
SELECT activity.id, activity.event, activity.subject_type, activity.subject_id,
       activity.actor_user_id, activity.properties, activity.created_at
FROM activity_logs AS activity
JOIN marketplace_return_removals AS mrr
  ON (activity.subject_type = 'marketplace_return_removal'
      OR activity.subject_type LIKE '%MarketplaceReturnRemoval%')
 AND activity.subject_id = mrr.id
WHERE mrr.reference = 'MRV-2026-000002' ORDER BY activity.created_at, activity.id;

-- QC inspections linked directly, by customer-return line, or sibling removal.
SELECT inspection.id, inspection.marketplace_return_removal_item_id,
       inspection.customer_return_item_id, inspection.quantity,
       inspection.result, inspection.inspected_by_user_id, inspection.inspected_at,
       item.id AS related_removal_item_id, mrr.reference AS related_removal_reference,
       product.sku
FROM customer_return_inspections AS inspection
JOIN marketplace_return_removal_items AS item
  ON item.id = inspection.marketplace_return_removal_item_id
  OR (inspection.customer_return_item_id IS NOT NULL
      AND item.customer_return_item_id = inspection.customer_return_item_id)
JOIN marketplace_return_removals AS mrr ON mrr.id = item.marketplace_return_removal_id
JOIN products AS product ON product.id = item.product_id
WHERE (mrr.reference = 'MRV-2026-000002' AND product.sku = 'TPZ-000216')
   OR item.id IN (SELECT target.id FROM marketplace_return_removal_items AS target
       JOIN marketplace_return_removals AS target_mrr ON target_mrr.id = target.marketplace_return_removal_id
       JOIN products AS target_product ON target_product.id = target.product_id
       WHERE target_mrr.reference = 'MRV-2026-000002' AND target_product.sku = 'TPZ-000216')
ORDER BY inspection.inspected_at, inspection.id;

-- QC and outstanding quantity reconciliation for the affected line.
SELECT item.id AS removal_item_id, item.quantity AS requested_quantity,
       item.dispatched_quantity, item.received_quantity,
       (item.quantity - item.dispatched_quantity) AS pending_dispatch_quantity,
       (item.dispatched_quantity - item.received_quantity) AS in_transit_quantity,
       COALESCE((SELECT SUM(i.quantity) FROM customer_return_inspections AS i
         WHERE i.marketplace_return_removal_item_id = item.id
            OR (item.customer_return_item_id IS NOT NULL AND (i.customer_return_item_id = item.customer_return_item_id
              OR i.marketplace_return_removal_item_id IN (SELECT sibling.id FROM marketplace_return_removal_items AS sibling
                 WHERE sibling.customer_return_item_id = item.customer_return_item_id)))), 0) AS linked_qc_completed_quantity,
       GREATEST(0, item.received_quantity - COALESCE((SELECT SUM(i.quantity) FROM customer_return_inspections AS i
         WHERE i.marketplace_return_removal_item_id = item.id
            OR (item.customer_return_item_id IS NOT NULL AND (i.customer_return_item_id = item.customer_return_item_id
              OR i.marketplace_return_removal_item_id IN (SELECT sibling.id FROM marketplace_return_removal_items AS sibling
                 WHERE sibling.customer_return_item_id = item.customer_return_item_id)))), 0)) AS pending_qc_quantity
FROM marketplace_return_removal_items AS item
JOIN marketplace_return_removals AS mrr ON mrr.id = item.marketplace_return_removal_id
JOIN products AS product ON product.id = item.product_id
WHERE mrr.reference = 'MRV-2026-000002' AND product.sku = 'TPZ-000216';

-- Dispatch/receipt/QC stock movements and bucket deltas. Monetary values and
-- free-text reasons are omitted; source/destination inventory IDs are retained.
SELECT movement.id, movement.reference, movement.product_inventory_id,
       movement.product_id, movement.warehouse_id, movement.movement_type,
       movement.quantity, movement.available_delta, movement.reserved_delta,
       movement.damaged_delta, movement.source_type, movement.source_id,
       movement.reversal_of_id, movement.actor_user_id, movement.occurred_at,
       bucket_change.bucket, bucket_change.quantity_delta,
       bucket_change.quantity_before, bucket_change.quantity_after
FROM marketplace_return_removal_items AS item
JOIN marketplace_return_removals AS mrr ON mrr.id = item.marketplace_return_removal_id
JOIN products AS product ON product.id = item.product_id
LEFT JOIN customer_return_inspections AS inspection
  ON inspection.marketplace_return_removal_item_id = item.id
  OR (item.customer_return_item_id IS NOT NULL AND inspection.customer_return_item_id = item.customer_return_item_id)
JOIN stock_movements AS movement
  ON (movement.source_type = 'marketplace_return_removal_item' AND movement.source_id = item.id)
  OR (movement.source_type = 'customer_return_inspection' AND movement.source_id = inspection.id)
LEFT JOIN stock_movement_bucket_changes AS bucket_change ON bucket_change.stock_movement_id = movement.id
WHERE mrr.reference = 'MRV-2026-000002' AND product.sku = 'TPZ-000216'
ORDER BY movement.occurred_at, movement.id;

-- Current allocation balances for source and destination inventory locations.
SELECT balance.product_inventory_id, inventory.product_id, inventory.warehouse_id,
       account.id AS account_id, account.type AS account_type,
       balance.allocated_quantity, balance.reserved_quantity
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

-- Immutable allocation ledger events for the same inventory locations.
SELECT allocation_event.id, allocation_event.event_type,
       allocation_event.product_inventory_id, allocation_event.from_account_id,
       allocation_event.to_account_id, allocation_event.quantity,
       allocation_event.source_type, allocation_event.source_id,
       allocation_event.performed_by_user_id, allocation_event.created_at
FROM inventory_allocation_events AS allocation_event
WHERE allocation_event.product_inventory_id IN (SELECT item.source_product_inventory_id FROM marketplace_return_removal_items AS item
  JOIN marketplace_return_removals AS mrr ON mrr.id = item.marketplace_return_removal_id
  JOIN products AS product ON product.id = item.product_id
  WHERE mrr.reference = 'MRV-2026-000002' AND product.sku = 'TPZ-000216'
  UNION SELECT item.destination_product_inventory_id FROM marketplace_return_removal_items AS item
  JOIN marketplace_return_removals AS mrr ON mrr.id = item.marketplace_return_removal_id
  JOIN products AS product ON product.id = item.product_id
  WHERE mrr.reference = 'MRV-2026-000002' AND product.sku = 'TPZ-000216')
ORDER BY allocation_event.created_at, allocation_event.id;

-- Allocation policy context for interpreting any current physical/ledger gap.
SELECT enforcement_mode, default_policy, updated_at
FROM inventory_allocation_settings
WHERE singleton_key = 'inventory_allocation';

-- Similar records for the SKU and outstanding/over-limit counters across all
-- Marketplace Removals. This can find partial states, not prove original edits.
SELECT mrr.reference, mrr.status, item.id AS removal_item_id,
       product.sku, item.quantity AS requested_quantity,
       item.dispatched_quantity, item.received_quantity,
       (item.quantity - item.dispatched_quantity) AS pending_dispatch_quantity,
       (item.dispatched_quantity - item.received_quantity) AS in_transit_quantity,
       item.created_at AS line_created_at, item.updated_at AS line_updated_at
FROM marketplace_return_removal_items AS item
JOIN marketplace_return_removals AS mrr ON mrr.id = item.marketplace_return_removal_id
JOIN products AS product ON product.id = item.product_id
WHERE product.sku = 'TPZ-000216'
   OR (mrr.status = 'requested' AND item.dispatched_quantity <> 0)
   OR (mrr.status = 'dispatched' AND item.dispatched_quantity = 0)
   OR (mrr.status = 'received' AND item.received_quantity <> item.dispatched_quantity)
   OR (mrr.status = 'cancelled' AND item.quantity <> item.dispatched_quantity)
ORDER BY mrr.created_at, mrr.id, item.id;
