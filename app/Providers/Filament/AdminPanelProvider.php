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
use Filament\Support\Enums\Width;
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
            ->sidebarWidth('16rem')
            ->maxContentWidth(Width::ScreenTwoExtraLarge)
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
                    /* Smaller text and spacing on computers, so that the lists fit without scrolling sideways. */
                    @media (min-width: 64rem) { html { font-size: 14px; } }
                    .fi-ta-table .fi-ta-cell .fi-ta-text:not(.fi-inline), .fi-ta-table .fi-ta-cell .fi-ta-select { padding: .625rem .5rem; }
                    .fi-ta-table .fi-ta-header-cell { padding: .625rem .5rem; }
                    .fi-ta-table .fi-ta-cell:has(.fi-ta-actions, .fi-ta-record-checkbox) { padding-block: .5rem; padding-inline: .5rem; }
                    .fi-ta-table :is(.fi-ta-header-cell, .fi-ta-cell:has(.fi-ta-actions, .fi-ta-record-checkbox)):first-of-type { padding-inline-start: 1.25rem; }
                    .fi-ta-table :is(.fi-ta-header-cell, .fi-ta-cell:has(.fi-ta-actions, .fi-ta-record-checkbox)):last-of-type { padding-inline-end: 1.25rem; }
                    .fi-ta-content-ctn, .fi-sidebar-nav { scrollbar-width: thin; scrollbar-color: var(--gray-300) transparent; }
                    .dark :is(.fi-ta-content-ctn, .fi-sidebar-nav) { scrollbar-color: var(--gray-700) transparent; }
                    /* The sidebar: grouped links, with the current page in the main color. */
                    .fi-body .fi-sidebar.fi-main-sidebar { background: #fff; border-inline-end: 1px solid var(--gray-200); }
                    .dark .fi-body .fi-sidebar.fi-main-sidebar, .dark.fi-body .fi-sidebar.fi-main-sidebar { background: var(--gray-900); border-color: rgb(255 255 255 / .1); }
                    .fi-main-sidebar .fi-sidebar-nav { padding: 1rem .75rem; scrollbar-gutter: auto; }
                    .fi-main-sidebar .fi-sidebar-nav-groups { margin-inline: 0; gap: 1.25rem; }
                    .fi-main-sidebar .fi-sidebar-group, .fi-main-sidebar .fi-sidebar-group-items { gap: .125rem; }
                    .fi-main-sidebar .fi-sidebar-group-btn { padding: .25rem .75rem; }
                    .fi-main-sidebar .fi-sidebar-group-label { font-size: .75rem; line-height: 1.25rem; font-weight: 600; letter-spacing: .06em; text-transform: uppercase; }
                    .fi-main-sidebar .fi-sidebar-item-btn { gap: .625rem; padding: .5rem .75rem; }
                    .fi-main-sidebar .fi-sidebar-item-btn > .fi-icon { width: 1.25rem; height: 1.25rem; }
                    .fi-main-sidebar .fi-sidebar-item.fi-active > .fi-sidebar-item-btn { background: var(--primary-600); box-shadow: 0 1px 3px rgb(0 0 0 / .2); }
                    .fi-main-sidebar .fi-sidebar-item.fi-active > .fi-sidebar-item-btn > :is(.fi-icon, .fi-sidebar-item-label) { color: #fff; }
                    /* Cards: a soft shadow on a slightly darker page, instead of a line around them. */
                    .fi-body { --card-shadow: 0 1px 2px rgb(15 23 42 / .05), 0 6px 20px -4px rgb(15 23 42 / .1); background: var(--gray-100); }
                    .dark .fi-body, .dark.fi-body { --card-shadow: inset 0 1px 0 rgb(255 255 255 / .06), 0 6px 20px -4px rgb(0 0 0 / .6); background: var(--gray-950); }
                    .fi-section:not(.fi-section-not-contained, .fi-aside), .fi-section.fi-aside > .fi-section-content-ctn, .fi-ta-ctn, .fi-sc-tabs.fi-contained,
                    .fi-tabs:not(.fi-contained), .fi-wi-stats-overview-stat:not(:focus-visible),
                    .fi-ta-content-grid .fi-ta-record, .meeting-card { box-shadow: var(--card-shadow); }
                    /* A card inside a card is a shade, not another shadow. */
                    .fi-section .fi-in-repeatable .fi-in-repeatable-item { box-shadow: none; background: var(--gray-50); }
                    .dark .fi-section .fi-in-repeatable .fi-in-repeatable-item { background: rgb(255 255 255 / .05); }
                    a.fi-wi-stats-overview-stat { transition: box-shadow .15s, transform .15s; }
                    a.fi-wi-stats-overview-stat:hover { transform: translateY(-2px); }
                    /* Meetings: a card each, with a bar on top that says how, with who and when. */
                    .fi-ta-content:has(> .meeting-card) { background: var(--gray-50); }
                    .dark .fi-ta-content:has(> .meeting-card) { background: transparent; }
                    .meeting-card { --bar: var(--gray-100); --line: var(--gray-200); --mark: #fff; overflow: hidden; }
                    .dark .meeting-card { --bar: rgb(255 255 255 / .06); --line: rgb(255 255 255 / .1); --mark: rgb(255 255 255 / .1); }
                    .meeting-planned { --bar: var(--info-100); --line: var(--info-200); --mark: var(--info-600); box-shadow: 0 1px 2px rgb(15 23 42 / .05), 0 6px 20px -4px color-mix(in srgb, var(--info-500) 35%, transparent) !important; }
                    .dark .meeting-planned { --bar: color-mix(in srgb, var(--info-500) 18%, transparent); --line: color-mix(in srgb, var(--info-500) 35%, transparent);
                        --mark: var(--info-600); }
                    .meeting-card .fi-ta-record-content-ctn { gap: 0 !important; padding: 0 !important; }
                    .meeting-card .fi-ta-record-content { padding: 0 !important; }
                    .meeting-card .fi-ta-col:not(:has(.fi-ta-text-item, .fi-ta-placeholder, .fi-icon)) { display: none; }
                    .meeting-head { flex-direction: row !important; align-items: center !important; gap: .75rem; padding: .75rem 1rem;
                        background: var(--bar); border-bottom: 1px solid var(--line); }
                    .meeting-head > .fi-grid-col, .meeting-when > .fi-grid-col { flex: 0 1 auto !important; width: auto !important; min-width: 0; }
                    .meeting-head > .fi-ta-col { flex-shrink: 0 !important; }
                    .meeting-head .fi-ta-icon { display: grid; place-items: center; width: 2.5rem; height: 2.5rem; padding: 0; border-radius: 50%; background: var(--mark); }
                    .meeting-planned .meeting-head .fi-icon { color: #fff; }
                    .meeting-who { gap: .125rem; }
                    .meeting-when { flex-flow: row wrap !important; align-items: center !important; gap: .125rem .75rem; }
                    .meeting-body { padding: .75rem 1rem; }
                    .meeting-planned .meeting-head { justify-content: center; }
                    .meeting-planned .meeting-body .fi-ta-text { text-align: center; }
                    .meeting-card .fi-ta-actions { padding: .5rem 1rem !important; border-top: 1px solid var(--line); justify-content: flex-end; }
                    @media (min-width: 48rem) {
                        .meeting-card .fi-ta-actions { position: absolute; top: 0; inset-inline-end: 0; height: 4.75rem; border: 0; }
                        .meeting-head { min-height: 4.75rem; padding-inline-end: 13rem; }
                        .meeting-planned .meeting-head { padding-inline-start: 13rem; }
                    }
                    /* Below a table: how many there are and the page numbers, on every screen size. */
                    .fi-pagination:not(.fi-simple) { display: flex; flex-wrap: wrap; justify-content: space-between; gap: .5rem .75rem; }
                    .fi-pagination:not(.fi-simple) :is(.fi-pagination-previous-btn, .fi-pagination-next-btn) { display: none; }
                    .fi-pagination .fi-pagination-overview { display: inline; }
                    .fi-pagination .fi-pagination-items { display: flex; margin-inline-start: auto; }
                    .fi-ta-header-toolbar > :nth-child(2) { flex-wrap: wrap; justify-content: flex-end; row-gap: .5rem; }
                    @media (max-width: 40rem) { .fi-ta-header-toolbar .fi-ta-search-field { flex: 1 1 8rem; min-width: 0; } }
                    /* Loading: a turning ring, with what is about to be replaced faded out behind it. #nprogress is the bar
                       that Livewire shows on top while it opens a page that takes longer than a moment. */
                    @keyframes loading-turn { to { transform: rotate(1turn); } }
                    @keyframes loading-appear { from { opacity: 0; } }
                    body:has(> #nprogress)::after, .table-loading::after { content: ''; box-sizing: border-box; width: 2.75rem; height: 2.75rem;
                        border: .25rem solid color-mix(in srgb, var(--primary-500) 22%, transparent); border-top-color: var(--primary-600); border-radius: 50%;
                        animation: loading-turn .7s linear infinite, loading-appear .2s ease-out; pointer-events: none; }
                    body:has(> #nprogress)::after { position: fixed; inset: 0; margin: auto; z-index: 50; }
                    .table-loading { display: none; position: relative; z-index: 10; height: 0; justify-content: center; }
                    .table-loading::after { position: absolute; top: 5rem; }
                    .fi-main, .fi-ta-content-ctn { transition: opacity .15s; }
                    body:has(> #nprogress) .fi-main, .table-loading[style*="flex"] ~ .fi-ta-content-ctn { opacity: .4; }
                    @media (prefers-reduced-motion: reduce) { body:has(> #nprogress)::after, .table-loading::after { animation-duration: 2.5s, .01s; } }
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
