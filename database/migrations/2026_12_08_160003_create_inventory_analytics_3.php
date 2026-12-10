<?php

use App\Services\InventoryAnalytics\AnalyticsSchema;
use Illuminate\Database\Migrations\Migration;

return new class extends Migration
{
    public function up(): void
    {
        AnalyticsSchema::create('accounts', [
            'capture_id BIGINT UNSIGNED NOT NULL',
            'account_id BIGINT UNSIGNED NOT NULL',
            'account_type VARCHAR(24) NOT NULL',
            'employee_id BIGINT UNSIGNED NULL',
            'team_id BIGINT UNSIGNED NULL',
            'is_system BOOLEAN NOT NULL',
            'is_active BOOLEAN NOT NULL',
            'facts_coverage TINYINT UNSIGNED NOT NULL CHECK (facts_coverage IN (0,1,2))',
            'PRIMARY KEY(capture_id,account_id)',
            'CONSTRAINT ia_accounts_capture FOREIGN KEY (capture_id) REFERENCES inventory_analytics_captures(id) ON DELETE RESTRICT ON UPDATE RESTRICT',
        ], ['ia_accounts_employee_range' => 'employee_id,capture_id,account_id']);
        AnalyticsSchema::create('allocations', [
            'capture_id BIGINT UNSIGNED NOT NULL',
            'inventory_id BIGINT UNSIGNED NOT NULL',
            'account_id BIGINT UNSIGNED NOT NULL',
            'allocated_qty BIGINT UNSIGNED NULL CHECK (allocated_qty>=0)',
            'allocated_coverage TINYINT UNSIGNED NOT NULL CHECK (allocated_coverage IN (0,1,2))',
            'CHECK ((allocated_coverage=0 AND allocated_qty IS NULL) OR (allocated_coverage>0 AND allocated_qty IS NOT NULL))',
            'reserved_qty BIGINT UNSIGNED NULL CHECK (reserved_qty>=0)',
            'reserved_coverage TINYINT UNSIGNED NOT NULL CHECK (reserved_coverage IN (0,1,2))',
            'CHECK ((reserved_coverage=0 AND reserved_qty IS NULL) OR (reserved_coverage>0 AND reserved_qty IS NOT NULL))',
            'physical_reconciliation_code TINYINT UNSIGNED NOT NULL CHECK (physical_reconciliation_code IN (0,1,2))',
            'PRIMARY KEY(capture_id,inventory_id,account_id)',
            'CHECK (reserved_qty IS NULL OR allocated_qty IS NULL OR reserved_qty<=allocated_qty)',
            'CONSTRAINT ia_allocations_position FOREIGN KEY (capture_id,inventory_id) REFERENCES inventory_analytics_positions(capture_id,inventory_id) ON DELETE RESTRICT ON UPDATE RESTRICT',
            'CONSTRAINT ia_allocations_account FOREIGN KEY (capture_id,account_id) REFERENCES inventory_analytics_accounts(capture_id,account_id) ON DELETE RESTRICT ON UPDATE RESTRICT',
        ], ['ia_allocations_account_range' => 'account_id,capture_id,inventory_id']);
    }

    public function down(): void
    {
        AnalyticsSchema::dropEmpty(['allocations', 'accounts']);
    }
};
