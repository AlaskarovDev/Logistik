<?php

namespace App\Filament\App\Pages;

use App\Models\FinaxConnection;
use App\Services\Finax\FinaxLinkService;
use App\Support\Tenancy\CurrentTenant;
use BackedEnum;
use Filament\Actions\Action;
use Filament\Notifications\Notification;
use Filament\Pages\Page;
use Filament\Support\Icons\Heroicon;
use Illuminate\Support\Facades\Gate;
use UnitEnum;

/** Connects the company to its Finax firm. */
class FinaxLink extends Page
{
    protected string $view = 'filament.app.pages.finax-link';

    protected static ?string $slug = 'finax';

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedLink;

    protected static string|UnitEnum|null $navigationGroup = 'İnteqrasiya';

    protected static ?int $navigationSort = 5;

    /** Shown once, right after it is created; only its hash is stored. */
    public ?string $code = null;

    public static function getNavigationLabel(): string
    {
        return 'Finax';
    }

    public function getTitle(): string
    {
        return 'Finax';
    }

    public static function canAccess(): bool
    {
        return Gate::allows('integrations.manage');
    }

    /** Whoever holds the pairing keys can sign in as an administrator, so only an administrator may hand them out. */
    public static function canCreateCode(): bool
    {
        return static::canAccess() && (bool) auth()->user()?->hasRole('admin');
    }

    public function connection(): ?FinaxConnection
    {
        return FinaxConnection::query()->with(['apiClient', 'webhookEndpoint'])->first();
    }

    protected function getHeaderActions(): array
    {
        $linked = (bool) $this->connection()?->is_active;

        return [
            Action::make('createCode')->label($linked ? __('Yenidən qoş') : __('Kod yarat'))->icon(Heroicon::OutlinedKey)
                ->color($linked ? 'gray' : 'primary')
                ->visible(fn () => static::canCreateCode())
                ->requiresConfirmation($linked)
                ->modalDescription($linked ? __('Yeni kod Finax-da istifadə olunanda köhnə əlaqə yenisi ilə əvəz olunacaq.') : null)
                ->action(function () {
                    $this->code = app(FinaxLinkService::class)->issueCode();
                }),
            Action::make('unlink')->label(__('Əlaqəni bağla'))->icon(Heroicon::OutlinedLinkSlash)->color('danger')
                ->visible(fn () => static::canAccess() && $this->connection()?->is_active)
                ->requiresConfirmation()
                ->modalDescription(__('Finax-dan giriş və məlumat mübadiləsi dayanacaq. Sifarişlər və hesablar silinmir.'))
                ->action(function () {
                    $connection = $this->connection();
                    if ($connection?->is_active) {
                        app(FinaxLinkService::class)->unlink($connection);
                    }
                    $this->code = null;
                    Notification::make()->success()->title(__('Əlaqə bağlandı'))->send();
                }),
        ];
    }

    protected function getViewData(): array
    {
        $connection = $this->connection();
        $pending = (bool) $connection?->hasPendingCode();

        return [
            'connection' => $connection,
            'canCreateCode' => static::canCreateCode(),
            'pending' => $pending,
            'shownCode' => $pending ? $this->code : null,
            'timezone' => app(CurrentTenant::class)->getOrFail()->timezone ?? config('app.timezone'),
        ];
    }
}
