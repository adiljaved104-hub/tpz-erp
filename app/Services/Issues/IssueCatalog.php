<?php

namespace App\Services\Issues;

class IssueCatalog
{
    public const MODULES = [
        'inventory' => 'Inventory', 'sales' => 'Sales', 'purchasing' => 'Purchasing',
        'finance' => 'Finance & Accounting', 'access' => 'Access & Permissions',
        'performance' => 'Performance', 'products' => 'Products', 'returns' => 'Returns',
        'repairs' => 'Repairs & Warranty', 'qc' => 'Quality Control', 'hr' => 'HR & Administration',
        'marketplace' => 'Marketplace', 'integrations' => 'Integrations', 'system' => 'System', 'other' => 'Other',
    ];

    public const CATEGORIES = ['unexpected_behavior', 'incorrect_quantity', 'missing_data', 'access_problem', 'performance', 'file_failure', 'other'];
}
