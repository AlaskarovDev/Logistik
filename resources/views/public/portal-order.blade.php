@extends('public.portal-layout', ['title' => __('Yeni sifariş')])
@section('body')
    <header>
        <div><h1>{{ __('Yeni sifariş') }}</h1><div class="muted">{{ $customer->name }} · {{ $company }}</div></div>
        <a class="link" href="{{ route('portal', $token) }}">{{ __('Sifarişlərim') }}</a>
    </header>
    @if ($errors->any())<div class="note err" role="alert">@foreach ($errors->all() as $e)<div>{{ $e }}</div>@endforeach</div>@endif
    <form method="post" action="{{ route('portal.order.store', $token) }}">
        @csrf
        <div class="card" style="display:grid;gap:12px">
            <div><label for="date">{{ __('Çatdırılma tarixi') }}</label><input id="date" type="date" name="delivery_date" value="{{ old('delivery_date', $date) }}" min="{{ $minDate }}" required></div>
            <div><label for="notes">{{ __('Qeyd') }}</label><textarea id="notes" name="notes" rows="2" maxlength="500">{{ old('notes') }}</textarea></div>
        </div>
        <div class="card" style="position:sticky;top:8px;z-index:1"><label for="q">{{ __('Məhsul axtar') }}</label><input id="q" type="search" autocomplete="off"></div>
        @forelse ($items as $item)
            <div class="card row item" data-name="{{ mb_strtolower($item->name.' '.$item->sku.' '.$item->category) }}">
                <label for="i{{ $item->id }}" style="margin:0;flex:1;min-width:0">{{ $item->name }}
                    <span class="muted" style="display:block;font-weight:400">{{ $item->sku }}@if ($showPrices && $item->price) · {{ number_format((float) $item->price, 2) }} / {{ $item->unit }}@endif</span></label>
                <input id="i{{ $item->id }}" type="number" inputmode="decimal" min="0" step="any" name="items[{{ $item->id }}]" value="{{ old('items.'.$item->id) }}" placeholder="0" style="width:92px;text-align:right">
                <span class="muted" style="width:44px">{{ $item->unit }}</span>
            </div>
        @empty
            <p class="muted">{{ __('Kataloq boşdur.') }}</p>
        @endforelse
        <div style="position:fixed;left:0;right:0;bottom:0;background:#fff;border-top:1px solid var(--line);padding:12px 16px">
            <div style="max-width:688px;margin:0 auto" class="row"><span class="muted" id="count" aria-live="polite"></span><button class="btn">{{ __('Sifarişi göndər') }}</button></div>
        </div>
    </form>
    <script>
        (() => {
            const items = [...document.querySelectorAll('.item')], q = document.getElementById('q'), count = document.getElementById('count');
            const label = @js(__('məhsul seçilib'));
            const update = () => { const n = items.filter((i) => parseFloat(i.querySelector('input').value) > 0).length; count.textContent = n + ' ' + label; };
            q.addEventListener('input', () => { const t = q.value.trim().toLocaleLowerCase('az'); items.forEach((i) => { i.hidden = t !== '' && !i.dataset.name.includes(t); i.style.display = i.hidden ? 'none' : ''; }); });
            // Enter in the search box must not send the order; empty rows are not sent.
            q.addEventListener('keydown', (e) => { if (e.key === 'Enter') e.preventDefault(); });
            document.querySelector('form').addEventListener('input', update);
            document.querySelector('form').addEventListener('submit', (e) => {
                items.forEach((i) => { const f = i.querySelector('input'); if (!(parseFloat(f.value) > 0)) f.disabled = true; });
                if (e.submitter) setTimeout(() => { e.submitter.disabled = true; });
            });
            window.addEventListener('pageshow', () => { items.forEach((i) => { i.querySelector('input').disabled = false; }); document.querySelector('button.btn').disabled = false; update(); });
        })();
    </script>
@endsection
