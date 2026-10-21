<div style="display:flex;flex-wrap:wrap;gap:8px">
    @foreach ($getState() ?? [] as $url)
        <a href="{{ $url }}" target="_blank" rel="noopener">
            <img src="{{ $url }}" alt="photo" loading="lazy" style="height:110px;border-radius:6px;object-fit:cover">
        </a>
    @endforeach
</div>
