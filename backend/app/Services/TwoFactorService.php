<?php

namespace App\Services;

use App\Models\User;
use BaconQrCode\Renderer\Image\SvgImageBackEnd;
use BaconQrCode\Renderer\ImageRenderer;
use BaconQrCode\Renderer\RendererStyle\RendererStyle;
use BaconQrCode\Writer;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use PragmaRX\Google2FA\Google2FA;

/** TOTP (authenticator app) two-factor authentication with one-time recovery codes. */
class TwoFactorService
{
    public const MAX_SETUP_MINUTES = 15;

    /** Codes anyone would try first (same digit, 234567, 987654, 121212, 123123, 112233); refused as permanent codes. */
    public static function isEasyCode(string $code): bool
    {
        return preg_match('/^(\d)\1{5}$|^(\d\d)\2{2}$|^(\d{3})\3$|^(\d)\4(\d)\5(\d)\6$/', $code) === 1
            || str_contains('01234567890', $code) || str_contains('09876543210', $code);
    }

    public function __construct(private Google2FA $google2fa) {}

    /**
     * Starts setup and returns the QR code to scan. The new key waits in the session until a code proves it works,
     * so an authenticator already in use keeps working if the person gives up half way.
     */
    public function begin(User $user): array
    {
        $secret = $this->google2fa->generateSecretKey(32);
        session()->put('2fa.setup', ['user' => $user->id, 'secret' => Crypt::encryptString($secret), 'at' => now()->timestamp]);
        $label = $user->email;
        $issuer = config('app.name');
        $uri = $this->google2fa->getQRCodeUrl($issuer, $label, $secret);
        $svg = (new Writer(new ImageRenderer(new RendererStyle(220, 1), new SvgImageBackEnd)))->writeString($uri);

        return ['secret' => $secret, 'qr_svg' => $svg];
    }

    /** Confirms setup with a code from the app; returns fresh recovery codes (shown once). */
    public function confirm(User $user, string $code): ?array
    {
        $setup = session('2fa.setup');
        if (! is_array($setup) || $setup['user'] !== $user->id || now()->timestamp - $setup['at'] > self::MAX_SETUP_MINUTES * 60) {
            return null;
        }
        $secret = Crypt::decryptString($setup['secret']);
        if (! $this->verifyTotp($secret, $code)) {
            return null;
        }
        $user->forceFill(['two_factor_secret' => $secret, 'two_factor_confirmed_at' => now()]);
        $codes = $this->newRecoveryCodes($user);
        session()->forget('2fa.setup');
        Cache::add('totp-used:'.$user->id.':'.trim($code), 1, 120);

        return $codes;
    }

    /** Replaces all recovery codes; the plain codes are returned once and only their hashes are kept. */
    public function newRecoveryCodes(User $user): array
    {
        $codes = collect(range(1, 8))->map(fn () => Str::upper(Str::random(5).'-'.Str::random(5)))->all();
        $user->forceFill(['two_factor_recovery_codes' => array_map(fn ($c) => hash('sha256', $c), $codes)])->save();

        return $codes;
    }

    public function disable(User $user): void
    {
        $user->forceFill(['fixed_otp_hash' => null, 'two_factor_secret' => null, 'two_factor_recovery_codes' => null, 'two_factor_confirmed_at' => null])->save();
    }

    /** Accepts either a 6-digit app code or an unused recovery code (which is then consumed). */
    public function verify(User $user, string $code): bool
    {
        $code = trim($code);
        if (preg_match('/^\d{6}$/', $code)) {
            // Permanent code set by the platform owner for this admin.
            if ($user->fixed_otp_hash && Hash::check($code, $user->fixed_otp_hash)) {
                return true;
            }

            // Only a finished authenticator setup counts, and each app code works once (no replay by someone who saw it).
            if (! $user->two_factor_secret || ! $user->two_factor_confirmed_at || ! $this->verifyTotp($user->two_factor_secret, $code)) {
                return false;
            }

            return self::devFixedCode() === $code || Cache::add('totp-used:'.$user->id.':'.$code, 1, 120);
        }

        return $this->useRecoveryCode($user, $code);
    }

    /** Capitals, spaces and the dash do not matter. The row is locked, so one code can never be used twice at once. */
    private function useRecoveryCode(User $user, string $code): bool
    {
        $plain = Str::upper(preg_replace('/[^A-Za-z0-9]/', '', $code));
        if (strlen($plain) !== 10) {
            return false;
        }
        $hash = hash('sha256', substr($plain, 0, 5).'-'.substr($plain, 5));

        return DB::transaction(function () use ($user, $hash) {
            $row = User::query()->whereKey($user->id)->lockForUpdate()->first();
            $codes = $row?->two_factor_recovery_codes ?? [];
            $index = array_search($hash, $codes, true);
            if ($index === false) {
                return false;
            }
            unset($codes[$index]);
            $row->forceFill(['two_factor_recovery_codes' => array_values($codes)])->save();
            $user->refresh();

            return true;
        });
    }

    private function verifyTotp(string $secret, string $code): bool
    {
        if (preg_match('/^\d{6}$/', trim($code)) !== 1) {
            return false;
        }
        if (self::devFixedCode() !== null && hash_equals(self::devFixedCode(), trim($code))) {
            return true;
        }

        return $this->google2fa->verifyKey($secret, trim($code), 1);
    }

    /**
     * DEVELOPMENT ONLY: a fixed 6-digit code (DEV_FIXED_OTP in .env) accepted in place of the authenticator code.
     * Ignored unless the app runs with APP_ENV=local, so it can never work on a deployed server.
     */
    public static function devFixedCode(): ?string
    {
        $code = (string) env('DEV_FIXED_OTP', '');

        return app()->environment('local') && preg_match('/^\d{6}$/', $code) === 1 ? $code : null;
    }
}
