<?php

namespace App\Providers\Filament;

use App\Http\Middleware\EnsureRequiredMultiFactor;
use Filament\Auth\MultiFactor\App\AppAuthentication;
use Filament\Http\Middleware\AuthenticateSession;
use Filament\Http\Middleware\DisableBladeIconComponents;
use Filament\Http\Middleware\DispatchServingFilamentEvent;
use Filament\Panel;
use Filament\Support\Enums\Width;
use Filament\View\PanelsRenderHook;
use Illuminate\Cookie\Middleware\AddQueuedCookiesToResponse;
use Illuminate\Cookie\Middleware\EncryptCookies;
use Illuminate\Foundation\Http\Middleware\PreventRequestForgery;
use Illuminate\Routing\Middleware\SubstituteBindings;
use Illuminate\Session\Middleware\StartSession;
use Illuminate\View\Middleware\ShareErrorsFromSession;

trait ConfiguresPanel
{
    protected function baseConfiguration(Panel $panel): Panel
    {
        return $panel
            ->login()
            ->passwordReset()
            ->profile(isSimple: false)
            ->multiFactorAuthentication(
                [AppAuthentication::make()->recoverable()->brandName(config('app.name'))],
                isRequired: true, // registers the route and the middleware; who really needs it is decided there
            )
            ->multiFactorAuthenticationRequiredMiddlewareName(EnsureRequiredMultiFactor::class)
            ->brandName(config('app.name'))
            ->favicon(asset('favicon.ico'))
            ->sidebarCollapsibleOnDesktop()
            // Use the whole screen: with the default 7xl cap, pages looked narrow and centred when the sidebar was collapsed.
            ->maxContentWidth(Width::Full)
            ->unsavedChangesAlerts()
            ->databaseNotifications()
            // Styled in-app modal instead of the browser's native "Leave site?" dialog.
            ->renderHook(PanelsRenderHook::SCRIPTS_AFTER, fn (): string => '<script type="application/json" id="qsl-unsaved-i18n">'
                .json_encode([
                    'title' => __('Saxlanılmamış dəyişikliklər'),
                    'body' => __('filament-panels::unsaved-changes-alert.body'),
                    'stay' => __('Səhifədə qal'),
                    'leave' => __('Çıx'),
                ], JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP)
                .'</script><script src="'.asset('js/qsl-unsaved.js').'?v=2"></script>')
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
            ]);
    }
}
