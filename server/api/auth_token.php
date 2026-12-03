<?php
// server/api/auth_token.php
// Signed login tokens (JWT, HS256).
//
// A token is three base64url parts: header.payload.signature. The signature is an
// HMAC-SHA256 of "header.payload" made with a server-only secret, so nobody can
// change the payload (user id, workspace, SuperAdmin flag) or invent a token
// without the secret. Tokens also expire (AUTH_TOKEN_TTL).
//
// Where the secret comes from, in order:
//   1. the BEECHAT_JWT_SECRET environment variable, if the host sets one;
//   2. a file .beechat_jwt_secret.php kept OUTSIDE the website folder
//      (one level above public_html on Hostinger), so deploys never touch it;
//   3. if neither exists yet, a random secret is created in that file on first use
//      (falling back to server/api/ if the folder above is not writable; the file is
//      PHP, so requesting it over the web prints nothing).
// Changing or deleting the secret logs everyone out (they just log in again).

if (!defined('AUTH_TOKEN_TTL')) {
    define('AUTH_TOKEN_TTL', 7 * 24 * 3600); // 7 days
}

if (!function_exists('authB64UrlEncode')) {
    function authB64UrlEncode($data) {
        return rtrim(strtr(base64_encode($data), '+/', '-_'), '=');
    }
}

if (!function_exists('authB64UrlDecode')) {
    function authB64UrlDecode($data) {
        if (!is_string($data) || !preg_match('/^[A-Za-z0-9_-]*$/', $data)) return false;
        $pad = strlen($data) % 4;
        if ($pad) $data .= str_repeat('=', 4 - $pad);
        return base64_decode(strtr($data, '-_', '+/'), true);
    }
}

if (!function_exists('authSecretFileCandidates')) {
    function authSecretFileCandidates() {
        return [
            dirname(__DIR__, 3) . DIRECTORY_SEPARATOR . '.beechat_jwt_secret.php', // outside public_html
            __DIR__ . DIRECTORY_SEPARATOR . '.beechat_jwt_secret.php',             // fallback
        ];
    }
}

if (!function_exists('authReadSecretFile')) {
    function authReadSecretFile($file) {
        if (!@is_file($file)) return null;
        $s = @include $file;
        return (is_string($s) && strlen($s) >= 32) ? $s : null;
    }
}

if (!function_exists('getAuthSecret')) {
    function getAuthSecret() {
        static $secret = null;
        if ($secret !== null) return $secret;

        $env = getenv('BEECHAT_JWT_SECRET');
        if (is_string($env) && strlen($env) >= 32) return $secret = $env;

        $files = authSecretFileCandidates();
        foreach ($files as $f) {
            $s = authReadSecretFile($f);
            if ($s !== null) return $secret = $s;
        }

        // First run: create one. 'x' mode only succeeds if the file does not exist,
        // so two requests racing here end up sharing whichever file won.
        $new = bin2hex(random_bytes(32));
        $body = "<?php\n// BeeChat login-token secret. Keep private. Deleting it logs everyone out.\nreturn '" . $new . "';\n";
        foreach ($files as $f) {
            $dir = dirname($f);
            if (!@is_dir($dir) || !@is_writable($dir)) continue;
            $h = @fopen($f, 'x');
            if ($h) {
                fwrite($h, $body);
                fclose($h);
                @chmod($f, 0600);
            }
            $s = authReadSecretFile($f); // ours, or the one another request just wrote
            if ($s !== null) return $secret = $s;
        }

        error_log('BeeChat: no login-token secret available (set BEECHAT_JWT_SECRET or make a secret file writable)');
        return null;
    }
}

if (!function_exists('createAuthToken')) {
    /**
     * Make a signed token for a user row (needs id, tenant_id, role; is_superadmin optional).
     * $extra adds claims (e.g. impersonated_by).
     */
    function createAuthToken(array $user, array $extra = []) {
        $secret = getAuthSecret();
        if ($secret === null) {
            throw new Exception('Login is temporarily unavailable (server token secret missing).');
        }
        $now = time();
        $payload = array_merge([
            'id'            => (int)$user['id'],
            'tenant_id'     => (int)$user['tenant_id'],
            'role'          => $user['role'],
            'is_superadmin' => (int)($user['is_superadmin'] ?? 0),
            'iat'           => $now,
            'exp'           => $now + AUTH_TOKEN_TTL,
        ], $extra);

        $header = authB64UrlEncode(json_encode(['alg' => 'HS256', 'typ' => 'JWT']));
        $body   = authB64UrlEncode(json_encode($payload));
        $sig    = authB64UrlEncode(hash_hmac('sha256', "$header.$body", $secret, true));
        return "$header.$body.$sig";
    }
}

if (!function_exists('verifyAuthToken')) {
    /** Returns the payload array for a valid, unexpired, correctly signed token; otherwise null. */
    function verifyAuthToken($token) {
        if (!is_string($token) || $token === '' || strlen($token) > 4096) return null;
        $parts = explode('.', trim($token));
        if (count($parts) !== 3) return null; // old unsigned tokens land here
        [$h, $p, $s] = $parts;

        $header = json_decode((string)authB64UrlDecode($h), true);
        if (!is_array($header) || ($header['alg'] ?? '') !== 'HS256') return null; // no "alg: none"

        $secret = getAuthSecret();
        if ($secret === null) return null;

        $expected = hash_hmac('sha256', "$h.$p", $secret, true);
        $given = authB64UrlDecode($s);
        if ($given === false || !hash_equals($expected, $given)) return null;

        $payload = json_decode((string)authB64UrlDecode($p), true);
        if (!is_array($payload) || !isset($payload['id'], $payload['exp'])) return null;
        if (time() >= (int)$payload['exp']) return null;

        return $payload;
    }
}
