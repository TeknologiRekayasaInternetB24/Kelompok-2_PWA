@php
    $twoFactor = app(\App\Services\TwoFactorService::class);
    $recoveryCodes = session('two_factor_recovery_codes');
@endphp

<section id="verifikasi-dua-langkah">
    <header>
        <h2 class="text-lg font-medium text-stone-900">Verifikasi dua langkah</h2>
        <p class="mt-1 text-sm text-stone-600">
            Tambahkan lapisan keamanan: selain kata sandi, kamu perlu kode 6 digit dari aplikasi authenticator
            (misalnya Google Authenticator atau Microsoft Authenticator).
        </p>
    </header>

    @if ($user->isAdmin())
        <p class="mt-4 rounded-lg bg-magenta-tint p-3 text-sm text-stone-900">
            Akun administrator wajib memakai verifikasi dua langkah.
        </p>
    @endif

    @if ($recoveryCodes)
        <div class="mt-6 rounded-lg bg-white p-4 ring-1 ring-ink">
            <p class="text-sm font-semibold text-stone-900">Verifikasi dua langkah sudah aktif.</p>
            <p class="mt-1 text-sm text-stone-700">
                Simpan kode pemulihan ini di tempat aman. Kode hanya ditampilkan sekali dan masing-masing
                bisa dipakai satu kali kalau kamu kehilangan akses ke aplikasi authenticator.
            </p>
            <ul class="mt-3 grid grid-cols-1 gap-2 font-mono text-sm text-stone-900 sm:grid-cols-2">
                @foreach ($recoveryCodes as $recoveryCode)
                    <li class="flex min-h-11 items-center rounded-lg bg-stone-100 px-3">{{ $recoveryCode }}</li>
                @endforeach
            </ul>
            @if ($user->isAdmin())
                <a href="{{ route('admin.dashboard') }}" class="mt-4 inline-flex min-h-11 items-center justify-center rounded-lg bg-ink px-5 text-sm font-semibold text-white hover:bg-ink-deep">
                    Lanjut ke panel admin
                </a>
            @endif
        </div>
    @elseif ($user->hasTwoFactorEnabled())
        <p class="mt-4 text-sm font-semibold text-stone-900">Status: aktif</p>
        <p class="mt-1 text-sm text-stone-700">
            Sisa kode pemulihan: {{ $user->remainingRecoveryCodes() }} dari {{ \App\Services\TwoFactorService::RECOVERY_CODE_COUNT }}.
        </p>
        @if ($user->remainingRecoveryCodes() <= 2)
            <p class="mt-1 text-sm text-magenta-deep">
                Kode pemulihan hampir habis. Matikan lalu aktifkan lagi verifikasi dua langkah untuk mendapat kode baru.
            </p>
        @endif

        @unless ($user->isAdmin())
            <form method="post" action="{{ route('two-factor.disable') }}" class="mt-6 space-y-4">
                @csrf
                @method('delete')

                <div>
                    <x-input-label for="two_factor_disable_password" value="Kata sandi" />
                    <x-text-input id="two_factor_disable_password" name="password" type="password" class="mt-1 block w-full" autocomplete="current-password" required />
                    <x-input-error :messages="$errors->twoFactorDisable->get('password')" class="mt-2" />
                </div>

                <x-danger-button>Matikan verifikasi dua langkah</x-danger-button>
            </form>
        @else
            <x-input-error :messages="$errors->twoFactorDisable->get('password')" class="mt-2" />
        @endunless
    @elseif ($user->hasPendingTwoFactorSetup())
        @php $secret = (string) $user->two_factor_secret; @endphp

        <ol class="mt-4 list-decimal space-y-1 pl-5 text-sm text-stone-700">
            <li>Buka aplikasi authenticator, lalu pilih tambah akun.</li>
            <li>Pindai QR code di bawah, atau masukkan kode manual.</li>
            <li>Ketik kode 6 digit yang muncul di aplikasi, lalu tekan Konfirmasi.</li>
        </ol>

        <div class="mt-4 inline-block rounded-lg bg-white p-3 ring-1 ring-stone-300" aria-label="QR code untuk aplikasi authenticator" role="img">
            <div class="h-48 w-48 [&>svg]:h-full [&>svg]:w-full">{!! $twoFactor->qrCodeSvg($user, $secret) !!}</div>
        </div>

        <p class="mt-3 text-sm text-stone-700">Kode manual (kalau tidak bisa memindai):</p>
        <p class="mt-1 break-all rounded-lg bg-stone-100 px-3 py-2.5 font-mono text-sm text-stone-900">{{ implode(' ', str_split($secret, 4)) }}</p>

        <form method="post" action="{{ route('two-factor.confirm') }}" class="mt-6 space-y-4">
            @csrf

            <div>
                <x-input-label for="two_factor_code" value="Kode 6 digit" />
                <x-text-input id="two_factor_code" name="code" type="text" inputmode="numeric" pattern="[0-9]*" maxlength="6" class="mt-1 block w-full tracking-widest" autocomplete="one-time-code" placeholder="123456" required />
                <x-input-error :messages="$errors->twoFactorConfirm->get('code')" class="mt-2" />
            </div>

            <x-primary-button>Konfirmasi dan aktifkan</x-primary-button>
        </form>

        <form method="post" action="{{ route('two-factor.enable') }}" class="mt-3">
            @csrf
            <x-secondary-button type="submit">Buat QR code baru</x-secondary-button>
        </form>
    @else
        <p class="mt-4 text-sm text-stone-700">Status: belum aktif.</p>

        <form method="post" action="{{ route('two-factor.enable') }}" class="mt-4">
            @csrf
            <x-primary-button>Aktifkan verifikasi dua langkah</x-primary-button>
        </form>
    @endif

    @if (session('status') === 'two-factor-disabled')
        <p class="mt-4 text-sm text-stone-700">Verifikasi dua langkah sudah dimatikan.</p>
    @endif
</section>
