@extends('layouts.storefront')

@section('title', 'Profil - '.($siteSettings['site_name'] ?? 'Cipta Jaya Printing'))

@section('content')
    <div class="mx-auto max-w-3xl px-4 pt-8">
        <h1 class="text-3xl font-black text-ink">Profil</h1>
        <p class="mt-1 text-sm text-stone-700">Atur nama, email, kata sandi, dan verifikasi dua langkah akun kamu.</p>

        <div class="mt-6 space-y-5">
            <section class="rounded-xl bg-white p-5 ring-1 ring-stone-300 sm:p-8">
                <div class="max-w-xl">
                    @include('profile.partials.update-profile-information-form')
                </div>
            </section>

            <section class="rounded-xl bg-white p-5 ring-1 ring-stone-300 sm:p-8">
                <div class="max-w-xl">
                    @include('profile.partials.update-password-form')
                </div>
            </section>

            <section class="rounded-xl bg-white p-5 ring-1 ring-stone-300 sm:p-8">
                <div class="max-w-xl">
                    @include('profile.partials.two-factor-form')
                </div>
            </section>

            <section class="rounded-xl bg-white p-5 ring-1 ring-magenta sm:p-8">
                <div class="max-w-xl">
                    @include('profile.partials.delete-user-form')
                </div>
            </section>
        </div>
    </div>
@endsection
