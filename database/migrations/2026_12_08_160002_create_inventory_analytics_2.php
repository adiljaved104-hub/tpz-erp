<?php

use App\Services\InventoryAnalytics\AnalyticsSchema;
use Illuminate\Database\Migrations\Migration;

return new class extends Migration
{
    public function up(): void
    {
        AnalyticsSchema::create('positions', [
            'capture_id BIGINT UNSIGNED NOT NULL',
            'inventory_id BIGINT UNSIGNED NOT NULL',
            'product_id BIGINT UNSIGNED NOT NULL',
            'warehouse_id BIGINT UNSIGNED NOT NULL',
            'available_qty BIGINT UNSIGNED NULL CHECK (available_qty>=0)',
            'available_coverage TINYINT UNSIGNED NOT NULL CHECK (available_coverage IN (0,1,2))',
            'CHECK ((available_coverage=0 AND available_qty IS NULL) OR (available_coverage>0 AND available_qty IS NOT NULL))',
            'reserved_qty BIGINT UNSIGNED NULL CHECK (reserved_qty>=0)',
            'reserved_coverage TINYINT UNSIGNED NOT NULL CHECK (reserved_coverage IN (0,1,2))',
            'CHECK ((reserved_coverage=0 AND reserved_qty IS NULL) OR (reserved_coverage>0 AND reserved_qty IS NOT NULL))',
            'damaged_qty BIGINT UNSIGNED NULL CHECK (damaged_qty>=0)',
            'damaged_coverage TINYINT UNSIGNED NOT NULL CHECK (damaged_coverage IN (0,1,2))',
            'CHECK ((damaged_coverage=0 AND damaged_qty IS NULL) OR (damaged_coverage>0 AND damaged_qty IS NOT NULL))',
            'qc_qty BIGINT UNSIGNED NULL CHECK (qc_qty>=0)',
            'qc_coverage TINYINT UNSIGNED NOT NULL CHECK (qc_coverage IN (0,1,2))',
            'CHECK ((qc_coverage=0 AND qc_qty IS NULL) OR (qc_coverage>0 AND qc_qty IS NOT NULL))',
            'non_sellable_qty BIGINT UNSIGNED NULL CHECK (non_sellable_qty>=0)',
            'non_sellable_coverage TINYINT UNSIGNED NOT NULL CHECK (non_sellable_coverage IN (0,1,2))',
            'CHECK ((non_sellable_coverage=0 AND non_sellable_qty IS NULL) OR (non_sellable_coverage>0 AND non_sellable_qty IS NOT NULL))',
            'PRIMARY KEY(capture_id,inventory_id)',
            'UNIQUE(capture_id,product_id,warehouse_id)',
            'CHECK (reserved_qty IS NULL OR available_qty IS NULL OR reserved_qty<=available_qty)',
            'CONSTRAINT ia_positions_product FOREIGN KEY (capture_id,product_id) REFERENCES inventory_analytics_products(capture_id,product_id) ON DELETE RESTRICT ON UPDATE RESTRICT',
            'CONSTRAINT ia_positions_warehouse FOREIGN KEY (capture_id,warehouse_id) REFERENCES inventory_analytics_warehouses(capture_id,warehouse_id) ON DELETE RESTRICT ON UPDATE RESTRICT',
        ], ['ia_positions_product_range' => 'product_id,capture_id,warehouse_id', 'ia_positions_location_range' => 'warehouse_id,capture_id,product_id']);
        AnalyticsSchema::create('position_values', [
            'capture_id BIGINT UNSIGNED NOT NULL',
            'inventory_id BIGINT UNSIGNED NOT NULL',
            'average_cost DECIMAL(20,4) NULL CHECK (average_cost>=0)',
            'cost_coverage TINYINT UNSIGNED NOT NULL CHECK (cost_coverage IN (0,1,2))',
            'CHECK ((cost_coverage=0 AND average_cost IS NULL) OR (cost_coverage>0 AND average_cost IS NOT NULL))',
            'qc_value DECIMAL(20,4) NULL CHECK (qc_value>=0)',
            'qc_value_coverage TINYINT UNSIGNED NOT NULL CHECK (qc_value_coverage IN (0,1,2))',
            'CHECK ((qc_value_coverage=0 AND qc_value IS NULL) OR (qc_value_coverage>0 AND qc_value IS NOT NULL))',
            'non_sellable_value DECIMAL(20,4) NULL CHECK (non_sellable_value>=0)',
            'non_sellable_value_coverage TINYINT UNSIGNED NOT NULL CHECK (non_sellable_value_coverage IN (0,1,2))',
            'CHECK ((non_sellable_value_coverage=0 AND non_sellable_value IS NULL) OR (non_sellable_value_coverage>0 AND non_sellable_value IS NOT NULL))',
            'PRIMARY KEY(capture_id,inventory_id)',
            'CONSTRAINT ia_values_position FOREIGN KEY (capture_id,inventory_id) REFERENCES inventory_analytics_positions(capture_id,inventory_id) ON DELETE RESTRICT ON UPDATE RESTRICT',
        ], []);
        AnalyticsSchema::create('transit_positions', [
            'capture_id BIGINT UNSIGNED NOT NULL',
            "source_kind VARCHAR(16) NOT NULL CHECK (source_kind IN ('transfer','removal'))",
            'source_item_id BIGINT UNSIGNED NOT NULL',
            'source_inventory_id BIGINT UNSIGNED NULL',
            'destination_warehouse_id BIGINT UNSIGNED NULL',
            'outstanding_qty BIGINT UNSIGNED NULL CHECK (outstanding_qty>=0)',
            'quantity_coverage TINYINT UNSIGNED NOT NULL CHECK (quantity_coverage IN (0,1,2))',
            'CHECK ((quantity_coverage=0 AND outstanding_qty IS NULL) OR (quantity_coverage>0 AND outstanding_qty IS NOT NULL))',
            'lineage_coverage TINYINT UNSIGNED NOT NULL CHECK (lineage_coverage IN (0,1,2))',
            'PRIMARY KEY(capture_id,source_kind,source_item_id)',
            'CONSTRAINT ia_transit_capture FOREIGN KEY (capture_id) REFERENCES inventory_analytics_captures(id) ON DELETE RESTRICT ON UPDATE RESTRICT',
            'CONSTRAINT ia_transit_source FOREIGN KEY (capture_id,source_inventory_id) REFERENCES inventory_analytics_positions(capture_id,inventory_id) ON DELETE RESTRICT ON UPDATE RESTRICT',
            'CONSTRAINT ia_transit_destination FOREIGN KEY (capture_id,destination_warehouse_id) REFERENCES inventory_analytics_warehouses(capture_id,warehouse_id) ON DELETE RESTRICT ON UPDATE RESTRICT',
        ], ['ia_transit_source_range' => 'source_inventory_id,capture_id']);
        AnalyticsSchema::create('transit_values', [
            'capture_id BIGINT UNSIGNED NOT NULL',
            'source_kind VARCHAR(16) NOT NULL',
            'source_item_id BIGINT UNSIGNED NOT NULL',
            'dispatch_unit_cost DECIMAL(20,4) NULL CHECK (dispatch_unit_cost>=0)',
            'cost_coverage TINYINT UNSIGNED NOT NULL CHECK (cost_coverage IN (0,1,2))',
            'CHECK ((cost_coverage=0 AND dispatch_unit_cost IS NULL) OR (cost_coverage>0 AND dispatch_unit_cost IS NOT NULL))',
            'PRIMARY KEY(capture_id,source_kind,source_item_id)',
            'CONSTRAINT ia_transit_value_position FOREIGN KEY (capture_id,source_kind,source_item_id) REFERENCES inventory_analytics_transit_positions(capture_id,source_kind,source_item_id) ON DELETE RESTRICT ON UPDATE RESTRICT',
        ], []);
    }

    public function down(): void
    {
        AnalyticsSchema::dropEmpty(['transit_values', 'transit_positions', 'position_values', 'positions']);
    }
};
