<?php

namespace App\Services\Authorization;

use App\Contracts\EmployeePermissionOverrideResolver;
use App\DTOs\Reports\ReportDefinition;
use App\Enums\EmployeeRole;
use App\Models\Employee;
use App\Models\User;
use App\Services\Reports\ReportRegistry;

/** Report grants never grant permission to operate on their source records. */
class ReportAuthorization
{
    public const REPORTS = [
        'orders' => 'Orders Report', 'sales_summary' => 'Sales Summary',
        'product_sales' => 'Product Sales', 'platform_sales' => 'Platform Sales',
        'web_sales' => 'Web Sales Reports', 'returns' => 'Customer Returns',
        'current_inventory' => 'Current Inventory', 'low_stock' => 'Low Stock',
        'out_of_stock' => 'Out of Stock', 'damaged_stock' => 'Damaged Inventory',
        'stock_movements' => 'Stock Movement History', 'claims' => 'Safe-T Claims',
        'refund_exposure' => 'Refund Exposure',
    ];

    public const FINANCIALS = [
        'selling_prices' => 'Selling Prices', 'revenue' => 'Revenue',
        'purchase_costs' => 'Purchase Costs', 'gross_profit' => 'Gross Profit',
        'refund_amounts' => 'Refund Amounts', 'inventory_valuation' => 'Inventory Valuation',
    ];

    public function __construct(private readonly EmployeePermissionOverrideResolver $overrides) {}

    public static function family(string $key): ?string
    {
        $family = str_starts_with($key, 'web_sales.') ? 'web_sales' : $key;

        return isset(self::REPORTS[$family]) ? $family : null;
    }

    public static function definitions(): array
    {
        $items = [];
        foreach (self::REPORTS as $key => $label) {
            foreach (['view' => 'View — Own Responsibility', 'team' => 'Team Responsibility', 'all' => 'All Records', 'export' => 'Export PDF / Excel / CSV'] as $action => $caption) {
                $items[] = ['key' => "reports.{$key}.{$action}", 'label' => "{$label} — {$caption}", 'sensitive' => $action !== 'view', 'financial' => false];
            }
        }
        foreach (self::FINANCIALS as $key => $label) {
            $items[] = ['key' => "reports.financial.{$key}", 'label' => "Reports — {$label} (also requires source financial permission)", 'sensitive' => true, 'financial' => true];
        }

        return $items;
    }

    public function canView(User $user, ReportDefinition $definition): bool
    {
        if ($user->employee?->status !== true) {
            return false;
        }
        $family = self::family($definition->key);
        // This report consists entirely of protected financial data.
        if ($definition->key === 'web_sales.profitability' && ! $definition->canView($user)) {
            return false;
        }
        if ($family === null || $user->employee->role === EmployeeRole::Owner) {
            return $definition->canView($user);
        }

        return $this->overrides->decision($user, "reports.{$family}.view") ?? $definition->canView($user);
    }

    public function canExport(User $user, ReportDefinition $definition, string $format): bool
    {
        if (! $this->canView($user, $definition) || ! in_array($format, $definition->formats, true)) {
            return false;
        }
        $family = self::family($definition->key);
        if ($family === null || $user->employee->role === EmployeeRole::Owner) {
            return $definition->canExport($user, $format);
        }

        // Preserve configured legacy export grants, but a newly granted report
        // does not inherit export merely from its new view permission.
        return $this->overrides->decision($user, "reports.{$family}.export") ?? $definition->canExport($user, $format);
    }

    public function scopes(User $user, string $key): array
    {
        $options = ['own' => 'Own responsibility'];
        $family = self::family($key);
        if ($family === null) {
            return $options;
        }
        if ($user->employee?->team_id !== null && $this->overrides->decision($user, "reports.{$family}.team") === true) {
            $options['team'] = 'Team responsibility';
        }
        $all = in_array($user->employee?->role, [EmployeeRole::Owner, EmployeeRole::Admin], true);
        if ($user->employee?->role === EmployeeRole::Owner || ($this->overrides->decision($user, "reports.{$family}.all") ?? $all)) {
            $options['all'] = 'All records';
        }

        return $options;
    }

    public function financial(User $user, string $key): bool
    {
        return $user->employee?->status === true && ($user->employee->role === EmployeeRole::Owner
            || ($this->overrides->decision($user, 'reports.financial.'.$key) ?? true));
    }

    public function roleDefault(Employee $employee, string $key): bool
    {
        if ($employee->status !== true || ! preg_match('/^reports\.([a-z_]+)\.([a-z_]+)$/', $key, $parts)) {
            return false;
        }
        if ($parts[1] === 'financial') {
            return true; // Additional restriction, never a replacement for source financial authorization.
        }
        if ($parts[2] === 'team') {
            return false;
        }
        if ($parts[2] === 'all') {
            return in_array($employee->role, [EmployeeRole::Owner, EmployeeRole::Admin], true);
        }
        $user = $employee->user;
        if (! $user) {
            return false;
        }
        $user->setRelation('employee', $employee);
        $definitions = collect(app(ReportRegistry::class)->all())->filter(fn (ReportDefinition $d): bool => self::family($d->key) === $parts[1]);

        return $definitions->contains(fn (ReportDefinition $d): bool => $parts[2] === 'view'
            ? $d->canView($user)
            : ($parts[2] === 'export' && $d->canExport($user, 'csv')));
    }
}
