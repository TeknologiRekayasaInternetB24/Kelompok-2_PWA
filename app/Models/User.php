<?php

namespace App\Models;

use Database\Factories\UserFactory;
use Illuminate\Contracts\Auth\MustVerifyEmail;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;
use Illuminate\Support\Str;

#[Fillable(['name', 'email', 'password'])]
#[Hidden(['password', 'remember_token', 'two_factor_secret', 'two_factor_recovery_codes'])]
class User extends Authenticatable implements MustVerifyEmail
{
    /** @use HasFactory<UserFactory> */
    use HasFactory, Notifiable;

    public const ROLE_ADMIN = 'admin';

    public const ROLE_CUSTOMER = 'customer';

    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'email_verified_at' => 'datetime',
            'password' => 'hashed',
            'two_factor_secret' => 'encrypted',
            'two_factor_recovery_codes' => 'array',
            'two_factor_confirmed_at' => 'datetime',
        ];
    }

    public static function normalizeAdminDomain(): string
    {
        return ltrim(strtolower(trim((string) config('auth.admin_email_domain', ''))), '@');
    }

    public static function emailHasAdminDomain(string $email): bool
    {
        $adminDomain = self::normalizeAdminDomain();

        if ($adminDomain === '' || ! str_contains($email, '@')) {
            return false;
        }

        return strtolower(trim(Str::afterLast($email, '@'))) === $adminDomain;
    }

    public function hasAdminDomain(): bool
    {
        return self::emailHasAdminDomain((string) $this->email);
    }

    public function isAdmin(): bool
    {
        return $this->role === self::ROLE_ADMIN && $this->hasAdminDomain();
    }

    /**
     * 2FA dianggap aktif hanya setelah pengguna mengonfirmasi kode 6 digit pertama.
     */
    public function hasTwoFactorEnabled(): bool
    {
        return $this->two_factor_secret !== null && $this->two_factor_confirmed_at !== null;
    }

    /**
     * Pengaturan 2FA sudah dimulai (QR ditampilkan) tetapi belum dikonfirmasi.
     */
    public function hasPendingTwoFactorSetup(): bool
    {
        return $this->two_factor_secret !== null && $this->two_factor_confirmed_at === null;
    }

    public function remainingRecoveryCodes(): int
    {
        return count((array) $this->two_factor_recovery_codes);
    }

    public function cart(): HasOne
    {
        return $this->hasOne(Cart::class);
    }

    public function orders(): HasMany
    {
        return $this->hasMany(Order::class)->orderByDesc('created_at')->orderByDesc('id');
    }
}
