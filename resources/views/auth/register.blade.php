<x-guest-layout>
    <div class="mb-5">
        <h1 class="text-xl font-bold text-stone-900">Buat Akun Pelanggan</h1>
        <p class="mt-1 text-sm text-stone-600">Daftar untuk mengelola pesanan cetak Anda.</p>
    </div>

    <form method="POST" action="{{ route('register') }}" class="space-y-4">
        @csrf

        <div>
            <x-input-label for="name" value="Nama Lengkap" />
            <x-text-input
                id="name"
                class="mt-1 block w-full"
                type="text"
                name="name"
                :value="old('name')"
                required
                autofocus
                autocomplete="name"
                enterkeyhint="next"
                placeholder="Budi Santoso"
            />
            <x-input-error :messages="$errors->get('name')" class="mt-1.5" />
        </div>

        <div>
            <x-input-label for="email" value="Email" />
            <x-text-input
                id="email"
                class="mt-1 block w-full"
                type="email"
                name="email"
                :value="old('email')"
                required
                autocomplete="username"
                spellcheck="false"
                enterkeyhint="next"
                placeholder="nama@email.com"
            />
            <x-input-error :messages="$errors->get('email')" class="mt-1.5" />
        </div>

        <div x-data="{ show: false }">
            <x-input-label for="password" value="Kata Sandi" />
            <div class="relative mt-1">
                <x-text-input
                    id="password"
                    class="block w-full pr-16"
                    x-bind:type="show ? 'text' : 'password'"
                    name="password"
                    required
                    autocomplete="new-password"
                    enterkeyhint="next"
                />
                <button
                    type="button"
                    @click="show = !show"
                    class="absolute inset-y-0 right-0 h-11 rounded-r-lg px-3 text-xs font-medium text-stone-600 hover:bg-stone-100 cursor-pointer"
                    x-bind:aria-pressed="show.toString()"
                ><span x-text="show ? 'Tutup' : 'Lihat'">Lihat</span><span class="sr-only"> kata sandi</span></button>
            </div>
            <x-password-hint />
            <x-input-error :messages="$errors->get('password')" class="mt-1.5" />
        </div>

        <div x-data="{ show: false }">
            <x-input-label for="password_confirmation" value="Konfirmasi Kata Sandi" />
            <div class="relative mt-1">
                <x-text-input
                    id="password_confirmation"
                    class="block w-full pr-16"
                    x-bind:type="show ? 'text' : 'password'"
                    name="password_confirmation"
                    required
                    autocomplete="new-password"
                    enterkeyhint="done"
                />
                <button
                    type="button"
                    @click="show = !show"
                    class="absolute inset-y-0 right-0 h-11 rounded-r-lg px-3 text-xs font-medium text-stone-600 hover:bg-stone-100 cursor-pointer"
                    x-bind:aria-pressed="show.toString()"
                ><span x-text="show ? 'Tutup' : 'Lihat'">Lihat</span><span class="sr-only"> konfirmasi kata sandi</span></button>
            </div>
            <x-input-error :messages="$errors->get('password_confirmation')" class="mt-1.5" />
        </div>

        <button type="submit" class="h-11 w-full rounded-lg bg-magenta px-4 text-sm font-semibold text-white transition hover:bg-magenta-deep cursor-pointer">
            Buat Akun
        </button>

        <p class="pt-2 text-center text-sm text-stone-600">
            Sudah memiliki akun?
            <a href="{{ route('login') }}" class="inline-flex min-h-11 items-center font-semibold text-ink hover:underline">Masuk di sini</a>
        </p>
    </form>
</x-guest-layout>
