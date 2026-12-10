<?php

use App\Services\InventoryAnalytics\AnalyticsSchema;
use Illuminate\Database\Migrations\Migration;

return new class extends Migration
{
    public function up(): void
    {
        AnalyticsSchema::create('captures', [
            'id {identity}',
            'capture_key VARCHAR(96) NOT NULL UNIQUE',
            'scheduled_for DATETIME(6) NOT NULL',
            'observed_at DATETIME(6) NOT NULL',
            'read_started_at DATETIME(6) NOT NULL',
            'read_completed_at DATETIME(6) NOT NULL',
            'published_at DATETIME(6) NULL',
            'schema_version SMALLINT UNSIGNED NOT NULL',
            'calculation_version SMALLINT UNSIGNED NOT NULL',
            "basis VARCHAR(24) NOT NULL CHECK (basis IN ('observed','verified_ledger'))",
            'environment_tag VARCHAR(16) NOT NULL',
            'low_stock_threshold INT UNSIGNED NOT NULL CHECK (low_stock_threshold>=1)',
            "valuation_currency CHAR(3) NOT NULL CHECK (valuation_currency='AED')",
            'CHECK (read_started_at<=observed_at AND observed_at<=read_completed_at)',
            'CHECK (published_at IS NULL OR read_completed_at<=published_at)',
        ], ['ia_captures_range' => 'published_at,observed_at,id']);
        AnalyticsSchema::create('products', [
            'capture_id BIGINT UNSIGNED NOT NULL',
            'product_id BIGINT UNSIGNED NOT NULL',
            'status_code VARCHAR(24) NOT NULL',
            'inventory_item_type VARCHAR(24) NOT NULL',
            'source_created_at DATETIME(6) NULL',
            'facts_coverage TINYINT UNSIGNED NOT NULL CHECK (facts_coverage IN (0,1,2))',
            'PRIMARY KEY(capture_id,product_id)',
            'CONSTRAINT ia_products_capture FOREIGN KEY (capture_id) REFERENCES inventory_analytics_captures(id) ON DELETE RESTRICT ON UPDATE RESTRICT',
        ], []);
        AnalyticsSchema::create('warehouses', [
            'capture_id BIGINT UNSIGNED NOT NULL',
            'warehouse_id BIGINT UNSIGNED NOT NULL',
            'code VARCHAR(64) NOT NULL',
            'location_type VARCHAR(32) NOT NULL',
            'marketplace_platform_id BIGINT UNSIGNED NULL',
            'is_active BOOLEAN NOT NULL',
            'facts_coverage TINYINT UNSIGNED NOT NULL CHECK (facts_coverage IN (0,1,2))',
            'PRIMARY KEY(capture_id,warehouse_id)',
            'UNIQUE(capture_id,code)',
            'CONSTRAINT ia_warehouses_capture FOREIGN KEY (capture_id) REFERENCES inventory_analytics_captures(id) ON DELETE RESTRICT ON UPDATE RESTRICT',
        ], []);
        AnalyticsSchema::create('source_watermarks', [
            'capture_id BIGINT UNSIGNED NOT NULL',
            'source_code VARCHAR(48) NOT NULL',
            'source_row_count BIGINT UNSIGNED NOT NULL CHECK (source_row_count>=0)',
            'max_id BIGINT UNSIGNED NULL',
            'max_effective_at DATETIME(6) NULL',
            'max_recorded_at DATETIME(6) NULL',
            'validation_code TINYINT UNSIGNED NOT NULL CHECK (validation_code IN (0,1,2))',
            'reason_code VARCHAR(48) NULL',
            'PRIMARY KEY(capture_id,source_code)',
            'CONSTRAINT ia_watermarks_capture FOREIGN KEY (capture_id) REFERENCES inventory_analytics_captures(id) ON DELETE RESTRICT ON UPDATE RESTRICT',
        ], []);
    }

    public function down(): void
    {
        AnalyticsSchema::dropEmpty(['source_watermarks', 'warehouses', 'products', 'captures']);
    }
};
