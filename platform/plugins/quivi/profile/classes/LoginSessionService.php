<?php namespace Quivi\Profile\Classes;

use Db;
use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Support\Facades\Crypt;
use Winter\User\Models\Settings as UserSettings;
use Winter\User\Models\User;

/**
 * Every login opens a server session that lasts one year from the login, without renewals.
 * The access JWTs carry the session id ("sid") and expire with the session; JwtMiddleware checks
 * the session at every call, so logout, a password change or a ban end it at once.
 * The table keeps the name of the first version, used only by the mobile apps.
 */
class LoginSessionService
{
    private const LIFETIME_SECONDS = 365 * 86400;

    private const TABLE = 'quivi_profile_mobile_sessions';
    private const TOKEN_PREFIX = 'livemuseum-mobile-refresh-v1:';

    public function start(User $user): array
    {
        $now = time();
        $id = bin2hex(random_bytes(16));
        $secret = bin2hex(random_bytes(32));
        $expiresAt = $now + self::LIFETIME_SECONDS;
        $tokens = $this->tokens($user, $id, $secret, $expiresAt, $now);

        Db::table(self::TABLE)->where('user_id', $user->getKey())->where('expires_at', '<=', $now)->delete();
        Db::table(self::TABLE)->insert([
            'id' => $id,
            'user_id' => $user->getKey(),
            'refresh_hash' => hash('sha256', $secret),
            'password_fingerprint' => $this->passwordFingerprint($user),
            'expires_at' => $expiresAt,
            'max_expires_at' => $expiresAt,
        ]);

        return $tokens;
    }

    /**
     * A new access JWT for a session that JwtMiddleware has already found active.
     * It expires with the session: the refresh does not extend it.
     */
    public function accessForSession(string $id, User $user): ?array
    {
        $session = Db::table(self::TABLE)->where('id', $id)->where('user_id', $user->getKey())->first();
        if (!$session) {
            return null;
        }

        return (new JwtService())->accessResponseForUser($user, $id, (int) $session->max_expires_at);
    }

    public function refresh(string $token): ?array
    {
        $credential = $this->readCredential($token);
        if ($credential === null) {
            return null;
        }

        [$id, $secret] = $credential;

        return Db::transaction(function () use ($id, $secret) {
            $query = Db::table(self::TABLE)->where('id', $id);
            $session = $query->lockForUpdate()->first();
            if (!$session) {
                return null;
            }

            $now = time();
            if ($session->expires_at <= $now || $session->max_expires_at <= $now) {
                $query->delete();
                return null;
            }

            // Only authentic refresh tokens reach this point. A replaced token signals reuse.
            if (!hash_equals($session->refresh_hash, hash('sha256', $secret))) {
                $query->delete();
                return null;
            }

            $user = User::find($session->user_id);
            if (!$user || $user->is_guest || (UserSettings::get('require_activation', true) && !$user->is_activated)
                || !hash_equals($session->password_fingerprint, $this->passwordFingerprint($user)) || $user->isBanned()) {
                $query->delete();
                return null;
            }

            $nextSecret = bin2hex(random_bytes(32));
            $expiresAt = (int) $session->max_expires_at;
            $tokens = $this->tokens($user, $id, $nextSecret, $expiresAt, $now);

            $query->update([
                'refresh_hash' => hash('sha256', $nextSecret),
                'expires_at' => $expiresAt,
            ]);

            return $tokens;
        }, 3);
    }

    public function isActive(string $id, User $user): bool
    {
        $now = time();
        $active = Db::table(self::TABLE)
            ->where('id', $id)
            ->where('user_id', $user->getKey())
            ->where('password_fingerprint', $this->passwordFingerprint($user))
            ->where('expires_at', '>', $now)
            ->where('max_expires_at', '>', $now)
            ->exists();

        return $active && !$user->isBanned();
    }

    public function revoke(string $id, User $user): void
    {
        Db::table(self::TABLE)->where('id', $id)->where('user_id', $user->getKey())->delete();
    }

    public function revokeWithRefreshToken(string $token): bool
    {
        $credential = $this->readCredential($token);
        if ($credential === null) {
            return false;
        }

        // An authenticated token can close its session even if its JWT has expired.
        Db::table(self::TABLE)->where('id', $credential[0])->delete();

        return true;
    }

    private function tokens(User $user, string $id, string $secret, int $expiresAt, int $now): array
    {
        return (new JwtService())->accessResponseForUser($user, $id, $expiresAt) + [
            'refresh_token' => Crypt::encryptString(self::TOKEN_PREFIX . $id . ':' . $secret),
            'refresh_expires_in' => $expiresAt - $now,
        ];
    }

    private function readCredential(string $token): ?array
    {
        try {
            $payload = Crypt::decryptString($token);
        } catch (DecryptException $exception) {
            return null;
        }

        if (!str_starts_with($payload, self::TOKEN_PREFIX)) {
            return null;
        }

        $credential = substr($payload, strlen(self::TOKEN_PREFIX));
        if (!preg_match('/\A([a-f0-9]{32}):([a-f0-9]{64})\z/', $credential, $parts)) {
            return null;
        }

        return [$parts[1], $parts[2]];
    }

    private function passwordFingerprint(User $user): string
    {
        // Auth::register() blanks the password of the model after saving it: read the stored hash.
        $password = $user->getAuthPassword() ?? User::whereKey($user->getKey())->value('password');

        return hash('sha256', (string) $password);
    }
}
