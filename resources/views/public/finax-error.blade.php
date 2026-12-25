@extends('public.portal-layout', ['title' => __('Giriş alınmadı'), 'company' => \App\Support\Finax::BRAND])

@section('body')
    <header><h1>{{ __('Finax ilə giriş alınmadı') }}</h1></header>
    <div class="note err" role="alert">{{ $reason }}</div>
    <p>
        @if ($finaxUrl)<a class="btn" href="{{ $finaxUrl }}">{{ __('Finax-a qayıt') }}</a>@endif
        <a class="link" href="/app/login" style="display:inline-block;padding:11px 8px">{{ __('E-poçt və şifrə ilə daxil ol') }}</a>
    </p>
@endsection
