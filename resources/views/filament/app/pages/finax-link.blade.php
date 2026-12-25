<x-filament-panels::page>
    @php($time = fn ($at, $format) => $at?->copy()->setTimezone($timezone)->format($format))

    @if ($pending)
        <div wire:poll.5s>
            <x-filament::section>
                <x-slot name="heading">{{ __('Qoşulma kodu') }}</x-slot>
                @if ($shownCode)
                    <p style="font:700 28px/1.3 ui-monospace,Menlo,monospace;letter-spacing:.06em;overflow-wrap:anywhere;user-select:all">{{ $shownCode }}</p>
                    <p>{{ __('Bu kodu Finax-da Logistic qoşulması səhifəsinə yazın. Saat :t-dək keçərlidir və bir dəfə işləyir.', ['t' => $time($connection->code_expires_at, 'H:i')]) }}</p>
                @else
                    <p>{{ __('Saat :t-dək keçərli kod var. Kod yalnız yaradılanda göstərilir, itibsə yenisini yaradın.', ['t' => $time($connection->code_expires_at, 'H:i')]) }}</p>
                @endif
            </x-filament::section>
        </div>
    @endif

    <x-filament::section>
        @if ($connection?->is_active)
            <x-slot name="heading">{{ $connection->firm }}</x-slot>
            <x-slot name="afterHeader"><x-filament::badge color="success">{{ __('Qoşulub') }}</x-filament::badge></x-slot>
            <dl style="display:grid;grid-template-columns:max-content 1fr;gap:8px 20px;overflow-wrap:anywhere">
                <dt style="opacity:.7">{{ __('Ünvan') }}</dt>
                <dd><a href="{{ $connection->finax_url }}" target="_blank" rel="noopener noreferrer" style="color:#2563eb">{{ $connection->finax_url }}</a></dd>
                @if ($connection->voen)<dt style="opacity:.7">{{ __('VÖEN') }}</dt><dd>{{ $connection->voen }}</dd>@endif
                <dt style="opacity:.7">{{ __('Qoşulub') }}</dt><dd>{{ $time($connection->linked_at, 'd.m.Y H:i') }}</dd>
                <dt style="opacity:.7">{{ __('Son sorğu') }}</dt><dd>{{ $time($connection->apiClient?->last_used_at, 'd.m.Y H:i') ?? __('hələ olmayıb') }}</dd>
            </dl>
            @if (! $connection->apiClient?->is_active || ! $connection->webhookEndpoint?->is_active)
                <p style="margin-top:12px;color:#b91c1c">{{ __('API açarı və ya webhook söndürülüb, məlumat mübadiləsi tam işləmir. Yenidən qoşun.') }}</p>
            @endif
        @else
            <x-slot name="heading">{{ __('Finax qoşulmayıb') }}</x-slot>
            <p>{{ __('Qoşulandan sonra Finax istifadəçiləri bura birbaşa daxil olur, sifariş və çatdırılma məlumatı iki sistem arasında ötürülür.') }}</p>
            <p style="margin-top:8px">{{ $canCreateCode ? __('"Kod yarat" düyməsini basın və kodu Finax-a yazın.') : __('Kodu yalnız administrator yarada bilər.') }}</p>
        @endif
    </x-filament::section>
</x-filament-panels::page>
