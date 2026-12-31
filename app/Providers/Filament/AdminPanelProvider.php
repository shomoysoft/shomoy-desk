<?php

namespace App\Providers\Filament;

use Filament\Http\Middleware\Authenticate;
use Filament\Http\Middleware\AuthenticateSession;
use Filament\Http\Middleware\DisableBladeIconComponents;
use Filament\Http\Middleware\DispatchServingFilamentEvent;
use Filament\Navigation\NavigationGroup;
use Filament\Pages\Dashboard;
use Filament\Panel;
use Filament\PanelProvider;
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
    public function panel(Panel $panel): Panel
    {
        return $panel
            ->default()
            ->id('admin')
            ->path('')
            // Links and saved forms swap only the page content (Livewire wire:navigate) instead of reloading everything.
            // Files are opened and downloaded by the browser itself.
            ->spa()
            ->spaUrlExceptions(fn (): array => [url('/files/*')])
            ->login()
            ->passwordReset()
            ->profile()
            // The bell with the meeting reminders; it looks for new ones every 30 seconds.
            ->databaseNotifications()
            ->brandName('Shomoysoft Manager')
            ->colors([
                'primary' => Color::Indigo,
                'gray' => Color::Slate,
                // For the lead statuses.
                'orange' => Color::Orange,
                'cyan' => Color::Cyan,
                'violet' => Color::Violet,
                'pink' => Color::Pink,
                'yellow' => Color::Yellow,
                'brown' => Color::hex('#8b5a2b'),
                'zinc' => Color::Zinc,
            ])
            ->sidebarCollapsibleOnDesktop()
            ->globalSearchKeyBindings(['command+k', 'ctrl+k'])
            ->renderHook(PanelsRenderHook::HEAD_END, fn (): string => <<<'HTML'
                <style>
                    button, [role="button"], a.fi-btn, .fi-link, .fi-icon-btn, .fi-dropdown-list-item,
                    .fi-tabs-item, .fi-sidebar-item-btn, .fi-ta-record[wire\:click], select,
                    input[type="checkbox"], input[type="radio"], summary { cursor: pointer; }
                    .status-option { display: inline-block; padding: .125rem .5rem; border-radius: .375rem; font-size: .75rem; line-height: 1.25rem;
                        font-weight: 600; white-space: nowrap; color: #fff; background: var(--status-color); }
                    .per-page-menu { width: 7rem !important; }
                    .fi-ta-select .fi-dropdown-panel { min-width: 14rem; max-height: min(28rem, 55vh) !important; }
                    .planned-row { box-shadow: inset 3px 0 0 var(--info-500); }
                    .meeting-entry .fi-ta-col:not(:has(.fi-ta-text-item, .fi-ta-placeholder)) { display: none; }
                    .meeting-head { flex-flow: row wrap !important; align-items: center !important; gap: .25rem 1.25rem; }
                    .meeting-head > .fi-ta-col { flex: 0 1 auto !important; width: auto !important; }
                    .planned-row .meeting-head { justify-content: center; }
                    .planned-row .meeting-entry .fi-ta-text { text-align: center; }
                    :disabled, [aria-disabled="true"], .fi-disabled { cursor: not-allowed; }
                </style>
                <script>
                    // Opening a lead from the bell leaves the page in place, so close the list of notifications.
                    document.addEventListener('livewire:navigated', () => window.dispatchEvent(
                        new CustomEvent('close-modal', { detail: { id: 'database-notifications' } }),
                    ));
                </script>
                HTML)
            ->navigationGroups([
                NavigationGroup::make('CRM'),
                NavigationGroup::make('Billing'),
                NavigationGroup::make('Files'),
                NavigationGroup::make('System'),
            ])
            ->discoverResources(in: app_path('Filament/Resources'), for: 'App\Filament\Resources')
            ->discoverPages(in: app_path('Filament/Pages'), for: 'App\Filament\Pages')
            ->pages([
                Dashboard::class,
            ])
            ->discoverWidgets(in: app_path('Filament/Widgets'), for: 'App\Filament\Widgets')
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
            ]);
    }
}
