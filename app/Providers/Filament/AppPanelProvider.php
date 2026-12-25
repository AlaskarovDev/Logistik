<?php

namespace App\Providers\Filament;

use App\Http\Middleware\ResolveTenant;
use App\Support\Finax;
use Filament\Http\Middleware\Authenticate;
use Filament\Pages\Dashboard;
use Filament\Panel;
use Filament\PanelProvider;
use Filament\Support\Colors\Color;
use Filament\View\PanelsRenderHook;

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
            ->brandName(fn (): string => Finax::brandName())
            ->colors([
                'primary' => Color::Blue,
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
            ->font('Inter')
            // The redesign is a light UI: don't follow the operating system's dark mode.
            ->darkMode(false)
            ->topNavigation()
            ->renderHook(PanelsRenderHook::HEAD_END, fn (): string => implode('', [
                '<link rel="stylesheet" href="'.asset('css/qsl-ui.css').'?v=13">',
                '<link rel="stylesheet" href="'.asset('vendor/leaflet/leaflet.css').'">',
                '<link rel="stylesheet" href="'.asset('vendor/geoman/leaflet-geoman.css').'">',
                // Leaflet panes use z-index 400-1000; contain them so Filament modals/dropdowns stay on top.
                '<style>.leaflet-container{position:relative;z-index:0;isolation:isolate}</style>',
                '<script src="'.asset('vendor/leaflet/leaflet.js').'"></script>',
                '<script src="'.asset('vendor/geoman/leaflet-geoman.js').'"></script>',
                '<script src="'.asset('js/qsl-maps.js').'?v=8"></script>',
                '<script src="'.asset('js/qsl-group-builder.js').'?v=10"></script>',
                '<script src="'.asset('js/qsl-daterange.js').'?v=1"></script>',
                '<script src="'.asset('js/qsl-zone-wizard.js').'?v=2"></script>',
            ]))
            ->renderHook(PanelsRenderHook::GLOBAL_SEARCH_BEFORE, fn (): string => ($url = Finax::returnUrl()) === null ? ''
                : '<a href="'.e($url).'" style="white-space:nowrap;font-size:14px;font-weight:600;color:#1d4ed8;padding:8px 4px">← '.e(__('Finax-a qayıt')).'</a>')
            ->authMiddleware([
                Authenticate::class,
                ResolveTenant::class,
            ], isPersistent: true);
    }
}
