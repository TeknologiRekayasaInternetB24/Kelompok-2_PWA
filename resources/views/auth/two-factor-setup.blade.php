@extends('layouts.storefront')

@section('title', 'Aktifkan verifikasi dua langkah - '.($siteSettings['site_name'] ?? 'Cipta Jaya Printing'))

@section('content')
    <div class="mx-auto max-w-3xl px-4 pt-8">
        <h1 class="text-3xl font-black text-ink">Aktifkan verifikasi dua langkah</h1>
        @if ($user->isAdmin() && ! $user->hasTwoFactorEnabled())
            <p class="mt-1 text-sm text-stone-700">
                Sebelum membuka panel admin, aktifkan verifikasi dua langkah dulu untuk akun ini.
            </p>
        @endif

        <div class="mt-6">
            <section class="rounded-xl bg-white p-5 ring-1 ring-stone-300 sm:p-8">
                <div class="max-w-xl">
                    @include('profile.partials.two-factor-form')
                </div>
            </section>
        </div>
    </div>
@endsection
