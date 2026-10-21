<x-dynamic-component :component="$getFieldWrapperView()" :field="$field">
    <div
        wire:ignore
        x-data="qslZoneEditor({
            state: $wire.$entangle(@js($getStatePath())),
            others: @js($others ?? []),
            customers: @js($customers ?? []),
            color: @js($getRecord()?->color),
            readonly: @js($isDisabled()),
        })"
        style="height:560px;border-radius:12px;overflow:hidden"
    >
        <div x-ref="map" style="height:100%;width:100%"></div>
    </div>
</x-dynamic-component>
