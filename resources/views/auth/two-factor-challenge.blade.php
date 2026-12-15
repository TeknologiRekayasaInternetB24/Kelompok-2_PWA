<x-guest-layout>
    <div class="mb-5">
        <h1 class="text-xl font-bold text-stone-900">Masukkan Kode Verifikasi</h1>
        <p class="mt-1 text-sm text-stone-600">Buka aplikasi authenticator, lalu ketik kode 6 digit untuk akun kamu.</p>
    </div>

    <div x-data="{ recovery: {{ $errors->has('recovery_code') ? 'true' : 'false' }} }">
        <form method="POST" action="{{ route('two-factor.challenge.store') }}" class="space-y-4">
            @csrf

            <div x-show="! recovery">
                <x-input-label for="code" value="Kode 6 digit" />
                <x-text-input
                    id="code"
                    class="mt-1 block w-full tracking-widest"
                    type="text"
                    name="code"
                    inputmode="numeric"
                    pattern="[0-9]*"
                    maxlength="6"
                    autocomplete="one-time-code"
                    autofocus
                    placeholder="123456"
                    x-bind:disabled="recovery"
                />
                <x-input-error :messages="$errors->get('code')" class="mt-1.5" />
            </div>

            <div x-show="recovery" x-cloak>
                <x-input-label for="recovery_code" value="Kode pemulihan" />
                <x-text-input
                    id="recovery_code"
                    class="mt-1 block w-full font-mono"
                    type="text"
                    name="recovery_code"
                    autocomplete="off"
                    spellcheck="false"
                    placeholder="xxxxx-xxxxx"
                    x-bind:disabled="! recovery"
                />
                <x-input-error :messages="$errors->get('recovery_code')" class="mt-1.5" />
            </div>

            <button type="submit" class="h-11 w-full rounded-lg bg-ink px-4 text-sm font-semibold text-white transition hover:bg-ink-deep cursor-pointer">
                Verifikasi
            </button>

            <button type="button" @click="recovery = ! recovery" class="inline-flex min-h-11 w-full items-center justify-center text-sm font-medium text-ink hover:underline cursor-pointer">
                <span x-show="! recovery">Pakai kode pemulihan</span>
                <span x-show="recovery" x-cloak>Pakai kode dari aplikasi authenticator</span>
            </button>
        </form>

        <form method="GET" action="{{ route('login') }}" class="mt-1">
            <button type="submit" class="inline-flex min-h-11 w-full items-center justify-center text-sm text-stone-600 hover:underline cursor-pointer">Kembali ke halaman masuk</button>
        </form>
    </div>
</x-guest-layout>
