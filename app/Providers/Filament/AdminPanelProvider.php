<?php

namespace App\Providers\Filament;

use App\Auth\EmailOtpAuthenticationProvider;
use App\Enums\EmployeeRole;
use App\Filament\Auth\Login;
use App\Filament\Pages\Qc\RecordedRenewedStockQueue;
use App\Filament\Resources\QcInspections\QcInspectionResource;
use App\Filament\Widgets\ErpDashboardOverview;
use App\Http\Middleware\EnforceWebSecurityPolicy;
use App\Http\Middleware\EnsureRolePortal;
use App\Http\Middleware\EnsureTechnicianQcOnlyWeb;
use App\Services\Branding\ApplicationBranding;
use Filament\Http\Middleware\Authenticate;
use Filament\Http\Middleware\AuthenticateSession;
use Filament\Http\Middleware\DisableBladeIconComponents;
use Filament\Http\Middleware\DispatchServingFilamentEvent;
use Filament\Navigation\NavigationBuilder;
use Filament\Navigation\NavigationItem;
use Filament\Pages\Dashboard;
use Filament\Panel;
use Filament\PanelProvider;
use Filament\Support\Assets\Css;
use Filament\Support\Colors\Color;
use Filament\View\PanelsRenderHook;
use Illuminate\Cookie\Middleware\AddQueuedCookiesToResponse;
use Illuminate\Cookie\Middleware\EncryptCookies;
use Illuminate\Foundation\Http\Middleware\PreventRequestForgery;
use Illuminate\Routing\Middleware\SubstituteBindings;
use Illuminate\Session\Middleware\StartSession;
use Illuminate\View\Middleware\ShareErrorsFromSession;

class AdminPanelProvider extends PanelProvider
{
    protected function portalId(): string
    {
        return 'admin';
    }

    public function panel(Panel $panel): Panel
    {
        return $panel
            ->default($this->portalId() === 'admin')
            ->id($this->portalId())
            ->path($this->portalId())
            ->sidebarFullyCollapsibleOnDesktop()
            ->navigationGroups([
                'Workspace', 'Sales', 'Purchasing', 'Inventory', 'Marketplace', 'Returns & Service',
                'Products', 'People', 'HR', 'Finance', 'Accounting', 'Reports', 'Administration',
            ])
            ->navigation(function (NavigationBuilder $builder): NavigationBuilder|bool {
                if (auth()->user()?->employee?->role !== EmployeeRole::Technician) {
                    return true;
                }

                return $builder->group('Quality Control', [
                    NavigationItem::make('Quality Control')
                        ->url(QcInspectionResource::getUrl('index'))
                        ->icon('heroicon-o-clipboard-document-check')
                        ->isActiveWhen(fn (): bool => request()->routeIs('filament.*.resources.qc-inspections.*')),
                    NavigationItem::make('Purchase Stock QC')
                        ->url(RecordedRenewedStockQueue::getUrl())
                        ->icon('heroicon-o-clipboard-document-check')
                        ->isActiveWhen(fn (): bool => request()->routeIs('filament.*.pages.recorded-renewed-stock-awaiting-qc')),
                ]);
            })
            ->assets([
                Css::make('access-control', resource_path('css/filament/access-control.css')),
            ])
            ->viteTheme('resources/css/filament/admin/theme.css')
            ->login(Login::class)
            ->brandName(fn (): string => app(ApplicationBranding::class)->fullName())
            ->favicon(asset('branding/tech-point-zone-logo.png'))
            ->multiFactorAuthentication([
                app(EmailOtpAuthenticationProvider::class),
            ], isRequired: false)
            ->colors([
                'primary' => Color::hex('#176B87'),
            ])
            ->globalSearch(false)
            ->renderHook(PanelsRenderHook::TOPBAR_END, fn () => view('filament.hooks.header-weather'))
            ->renderHook(PanelsRenderHook::TOPBAR_END, fn () => view('filament.hooks.issue-report-link'))
            ->discoverResources(in: app_path('Filament/Resources'), for: 'App\Filament\Resources')
            ->discoverPages(in: app_path('Filament/Pages'), for: 'App\Filament\Pages')
            ->discoverLivewireComponents(in: app_path('Filament/Widgets'), for: 'App\Filament\Widgets')
            ->pages([
                Dashboard::class,
            ])
            ->widgets([
                ErpDashboardOverview::class,
            ])
            ->renderHook(
                PanelsRenderHook::GLOBAL_SEARCH_BEFORE,
                fn () => view('filament.hooks.global-erp-search'),
            )
            ->renderHook(
                PanelsRenderHook::BODY_START,
                fn () => view('filament.hooks.native-workspace-shell'),
            )
            ->renderHook(
                PanelsRenderHook::GLOBAL_SEARCH_AFTER,
                fn () => view('filament.hooks.notification-bell'),
            )
            ->renderHook(
                PanelsRenderHook::BODY_END,
                fn () => view('filament.hooks.ai-assistant'),
            )
            ->renderHook(
                PanelsRenderHook::AUTH_LOGIN_FORM_BEFORE,
                fn () => view('filament.auth.login-branding'),
            )
            ->renderHook(
                PanelsRenderHook::AUTH_LOGIN_FORM_AFTER,
                fn () => view('filament.auth.login-alternatives'),
            )
            ->renderHook(
                PanelsRenderHook::BODY_END,
                fn () => view('filament.hooks.web-inactivity-timeout'),
            )
            ->renderHook(
                PanelsRenderHook::BODY_END,
                fn () => view('filament.hooks.user-timezone'),
            )
            ->middleware([
                EncryptCookies::class,
                AddQueuedCookiesToResponse::class,
                StartSession::class,
                AuthenticateSession::class,
                ShareErrorsFromSession::class,
                PreventRequestForgery::class,
                SubstituteBindings::class,
                DisableBladeIconComponents::class,
                DispatchServingFilamentEvent::class,
            ])
            ->authMiddleware([
                Authenticate::class,
                EnsureRolePortal::class,
                EnforceWebSecurityPolicy::class,
                EnsureTechnicianQcOnlyWeb::class,
            ], isPersistent: true);
    }
}
