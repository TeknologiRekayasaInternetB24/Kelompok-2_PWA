<?php

namespace App\Services;

use App\Models\User;
use BaconQrCode\Renderer\Image\SvgImageBackEnd;
use BaconQrCode\Renderer\ImageRenderer;
use BaconQrCode\Renderer\RendererStyle\RendererStyle;
use BaconQrCode\Writer;
use PragmaRX\Google2FA\Google2FA;

class TwoFactorService
{
    public const RECOVERY_CODE_COUNT = 8;

    public function __construct(private readonly Google2FA $google2fa) {}

    public function generateSecret(): string
    {
        return $this->google2fa->generateSecretKey(32);
    }

    public function otpauthUrl(User $user, string $secret): string
    {
        return $this->google2fa->getQRCodeUrl(
            (string) config('app.name', 'Cipta Jaya Printing'),
            $user->email,
            $secret,
        );
    }

    /**
     * QR code dalam bentuk SVG inline (dibuat di server, tidak memakai layanan luar).
     */
    public function qrCodeSvg(User $user, string $secret): string
    {
        $writer = new Writer(new ImageRenderer(new RendererStyle(192, 1), new SvgImageBackEnd));
        $svg = $writer->writeString($this->otpauthUrl($user, $secret));

        return (string) preg_replace('/^<\?xml[^>]*\?>\s*/', '', $svg);
    }

    /**
     * Cek kode 6 digit dengan toleransi 1 langkah waktu (30 detik) untuk selisih jam.
     */
    public function verifyCode(string $secret, string $code): bool
    {
        $code = preg_replace('/\s+/', '', $code) ?? '';

        if (! preg_match('/^\d{6}$/', $code)) {
            return false;
        }

        return (bool) $this->google2fa->verifyKey($secret, $code, 1);
    }

    public function currentCode(string $secret): string
    {
        return $this->google2fa->getCurrentOtp($secret);
    }

    /**
     * @return list<string> kode asli (hanya ditampilkan sekali ke pengguna)
     */
    public function generateRecoveryCodes(): array
    {
        $codes = [];

        while (count($codes) < self::RECOVERY_CODE_COUNT) {
            $raw = strtolower(bin2hex(random_bytes(5)));
            $codes[] = substr($raw, 0, 5).'-'.substr($raw, 5, 5);
        }

        return $codes;
    }

    /**
     * Kode pemulihan acak 40 bit, jadi cukup di-hash HMAC-SHA256 dengan kunci aplikasi.
     * Ini cepat dan tetap tidak bisa dikembalikan ke teks asli.
     */
    public function hashRecoveryCode(string $code): string
    {
        return hash_hmac('sha256', $this->normalizeRecoveryCode($code), (string) config('app.key'));
    }

    /**
     * @param  list<string>  $codes
     * @return list<string>
     */
    public function hashRecoveryCodes(array $codes): array
    {
        return array_map(fn (string $code): string => $this->hashRecoveryCode($code), $codes);
    }

    /**
     * Pakai satu kode pemulihan. Kode yang cocok langsung dihapus dari daftar (sekali pakai).
     */
    public function consumeRecoveryCode(User $user, string $code): bool
    {
        $candidate = $this->hashRecoveryCode($code);
        $hashes = array_values((array) $user->two_factor_recovery_codes);

        foreach ($hashes as $index => $hash) {
            if (hash_equals((string) $hash, $candidate)) {
                unset($hashes[$index]);
                $user->forceFill(['two_factor_recovery_codes' => array_values($hashes)])->save();

                return true;
            }
        }

        return false;
    }

    private function normalizeRecoveryCode(string $code): string
    {
        return strtolower(preg_replace('/\s+/', '', $code) ?? '');
    }
}
