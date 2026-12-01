<?php

namespace App\Enums;

enum WebSalesPermission: string
{
    case View = 'web_sales.view';
    case Dashboard = 'web_sales.dashboard';
    case Create = 'web_sales.create';
    case Update = 'web_sales.update';
    case SupplierDirectShip = 'web_sales.supplier_direct_ship';
    case RenewedDirectShip = 'web_sales.renewed_direct_ship_without_qc';
    case ViewAll = 'web_sales.view_all';
    case ViewRevenue = 'web_sales.view_revenue';
    case ViewCost = 'web_sales.view_cost';
    case ViewGrossProfit = 'web_sales.view_gross_profit';
    case Cancel = 'web_sales.cancel';
}
