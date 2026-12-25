<?php

namespace App\Services\Finax;

use App\Models\FinaxConnection;
use Illuminate\Support\Facades\Cache;
use SensitiveParameter;

/** Verifies the one-time sign-in token issued by Finax. */
final class FinaxToken
{
    private const LIFETIME = 60;

    private const CLOCK_SKEW = 30;

    /** The active link whose secret signed the token, with the decoded payload. Freshness is not checked yet. */
    public static function open(#[SensitiveParameter] mixed $token): array
    {
        if (! is_string($token) || strlen($token) > 4096 || ! preg_match('/^([A-Za-z0-9_-]+)\.([0-9a-f]{64})$/D', $token, $m)) {
            throw self::invalid();
        }
        $data = json_decode((string) base64_decode(strtr($m[1], '-_', '+/'), true), true);
        $cid = is_array($data) ? ($data['cid'] ?? null) : null;
        $connection = is_string($cid) && $cid !== ''
            ? FinaxConnection::query()->withoutGlobalScopes()->where('cid', $cid)->where('is_active', true)->first()
            : null;

        if ($connection === null || blank($connection->sso_secret)
            || ! hash_equals(hash_hmac('sha256', $m[1], $connection->sso_secret), $m[2])) {
            throw self::invalid();
        }

        return [$connection, $data];
    }

    /**
     * Checks the claims of a correctly signed token and uses it up.
     *
     * @param  array<string, mixed>  $data
     * @return array{sub: int, email: string, name: string, role: string|null, admin: bool, locale: string|null, mfa: bool, to: string}
     */
    public static function claim(FinaxConnection $connection, array $data): array
    {
        $iat = $data['iat'] ?? null;
        $exp = $data['exp'] ?? null;
        $nonce = $data['nonce'] ?? null;
        $sub = filter_var($data['sub'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
        $email = is_string($data['email'] ?? null) ? trim($data['email']) : '';
        $name = is_string($data['name'] ?? null) ? trim($data['name']) : '';

        if (($data['v'] ?? null) !== 1 || ($data['aud'] ?? null) !== 'logistic' || ! is_int($iat) || ! is_int($exp)
            || $exp <= $iat || $exp - $iat > self::LIFETIME
            || ! is_string($nonce) || ! preg_match('/^[0-9a-f]{32}$/D', $nonce)
            || $sub === false || strlen($email) > 190 || filter_var($email, FILTER_VALIDATE_EMAIL) === false) {
            throw self::invalid();
        }

        $now = now()->getTimestamp();
        if ($now > $exp + self::CLOCK_SKEW || $iat > $now + self::CLOCK_SKEW) {
            throw new FinaxDenied('expired', __('Keçidin vaxtı bitib. Finax-a qayıdıb yenidən daxil olun.'));
        }

        $to = self::checkedPath($data['to'] ?? null);

        // add() is atomic. The key outlives every moment at which the token could still be accepted.
        if (! Cache::add("finax-sso:{$connection->id}:{$nonce}", 1, self::LIFETIME + 4 * self::CLOCK_SKEW)) {
            throw new FinaxDenied('replayed', __('Bu keçid artıq istifadə olunub. Finax-a qayıdıb yenidən daxil olun.'));
        }

        return [
            'sub' => $sub,
            'email' => $email,
            'name' => mb_substr($name !== '' ? $name : $email, 0, 120),
            'role' => is_string($data['role'] ?? null) ? $data['role'] : null,
            'admin' => ($data['admin'] ?? null) === true,
            'locale' => in_array($data['locale'] ?? null, ['az', 'ru', 'en'], true) ? $data['locale'] : null,
            'mfa' => ($data['mfa'] ?? null) === true,
            'to' => $to,
        ];
    }

    /** Only a path inside /app; anything a browser could read as another site or another panel is refused. */
    private static function checkedPath(mixed $to): string
    {
        if ($to === null || $to === '') {
            return '/app';
        }
        if (! is_string($to) || strlen($to) > 500 || ! preg_match('#^/app(?:[/?\#][\x21-\x7e]*)?$#D', $to)
            || str_contains($to, '//') || str_contains($to, '\\')
            || preg_match('#(?:^|/)(?:\.|%2e){1,2}(?:[/?\#]|$)#i', $to)) {
            throw new FinaxDenied('bad_target', __('Keçidin ünvanı yanlışdır. Finax-a qayıdıb yenidən yoxlayın.'));
        }

        return $to;
    }

    private static function invalid(): FinaxDenied
    {
        return new FinaxDenied('invalid_token', __('Keçid etibarsızdır. Finax-a qayıdıb yenidən daxil olun.'));
    }
}
