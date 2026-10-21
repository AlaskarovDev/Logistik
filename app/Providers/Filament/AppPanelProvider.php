<?php

namespace App\Providers\Filament;

use App\Http\Middleware\ResolveTenant;
use Filament\Http\Middleware\Authenticate;
use Filament\Pages\Dashboard;
use Filament\Panel;
use Filament\PanelProvider;
use Filament\Support\Colors\Color;

/** The tenant workspace used by each customer company. */
class AppPanelProvider extends PanelProvider
{
    use ConfiguresPanel;

    public function panel(Panel $panel): Panel
    {
        return $this->baseConfiguration($panel)
            ->default()
            ->id('app')
            ->path('app')
            ->colors([
                'primary' => Color::Sky,
                'gray' => Color::Slate,
            ])
            ->navigationGroups([
                __('Əməliyyatlar'),
                __('Anbar (WMS)'),
                __('Avtopark'),
                __('Kataloq'),
                __('İnteqrasiya'),
                __('İdarəetmə'),
            ])
            ->discoverResources(in: app_path('Filament/App/Resources'), for: 'App\Filament\App\Resources')
            ->discoverPages(in: app_path('Filament/App/Pages'), for: 'App\Filament\App\Pages')
            ->discoverWidgets(in: app_path('Filament/App/Widgets'), for: 'App\Filament\App\Widgets')
            ->pages([Dashboard::class])
            ->authMiddleware([
                Authenticate::class,
                ResolveTenant::class,
            ], isPersistent: true);
    }
}
