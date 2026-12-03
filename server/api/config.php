<?php
// server/api/config.php
if (php_sapi_name() !== 'cli') {
    header("Access-Control-Allow-Origin: *");
    header("Access-Control-Allow-Headers: *");
    header("Access-Control-Allow-Methods: *");
    if (!defined('HTML_RESPONSE')) {
        header("Content-Type: application/json");
    }

    if (isset($_SERVER['REQUEST_METHOD']) && $_SERVER['REQUEST_METHOD'] === 'OPTIONS') {
        http_response_code(200);
        exit;
    }
}

$host = 'localhost';
$db   = 'bee_chat';
$user = 'root';
$pass = ''; // Default XAMPP password is empty
$charset = 'utf8mb4';

$dsn = "mysql:host=$host;dbname=$db;charset=$charset";
$options = [
    PDO::ATTR_ERRMODE            => PDO::ERRMODE_EXCEPTION,
    PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
    PDO::ATTR_EMULATE_PREPARES   => false,
];

try {
     $pdo = new PDO($dsn, $user, $pass, $options);
} catch (\PDOException $e) {
     http_response_code(500);
     echo json_encode(["error" => "Database connection failed: " . $e->getMessage()]);
     exit;
}

// ─── Shared Auth Helpers (available to ALL API files) ──────────────────────
require_once __DIR__ . '/auth_token.php';

if (!function_exists('getAuthHeaders')) {
    function getAuthHeaders() {
        if (function_exists('getallheaders')) return getallheaders();
        $headers = [];
        foreach ($_SERVER as $name => $value) {
            if (substr($name, 0, 5) === 'HTTP_') {
                $key = str_replace(' ', '-', ucwords(strtolower(str_replace('_', ' ', substr($name, 5)))));
                $headers[$key] = $value;
            }
        }
        return $headers;
    }
}

if (!function_exists('getBearerToken')) {
    function getBearerToken() {
        $headers = getAuthHeaders();
        $auth = $headers['Authorization'] ?? $headers['authorization'] ?? $_SERVER['HTTP_AUTHORIZATION'] ?? $_SERVER['REDIRECT_HTTP_AUTHORIZATION'] ?? '';
        if (preg_match('/Bearer\s+(.*)$/i', $auth, $m)) return $m[1];
        return null;
    }
}

if (!function_exists('decodeJwt')) {
    function decodeJwt($input) {
        if (!$input) return null;
        
        $token = $input;
        if (is_array($input)) {
            $auth = $input['Authorization'] ?? $input['authorization'] ?? $_SERVER['HTTP_AUTHORIZATION'] ?? $_SERVER['REDIRECT_HTTP_AUTHORIZATION'] ?? '';
            if (preg_match('/Bearer\s+(.*)$/i', $auth, $m)) {
                $token = $m[1];
            } else {
                // If no Bearer, it might be the raw token in the header or just invalid
                return null;
            }
        }

        // Only signed, unexpired tokens are accepted (see auth_token.php).
        return verifyAuthToken(trim($token));
    }
}

if (!function_exists('getFrontendBaseUrl')) {
    function getFrontendBaseUrl() {
        global $pdo;
        
        // 1. Try from HTTP Referer first (dynamic and accurate for dev vs prod)
        $referer = $_SERVER['HTTP_REFERER'] ?? '';
        if (!empty($referer)) {
            $parts = parse_url($referer);
            if ($parts && !empty($parts['scheme']) && !empty($parts['host'])) {
                $port = !empty($parts['port']) ? ':' . $parts['port'] : '';
                return $parts['scheme'] . '://' . $parts['host'] . $port;
            }
        }
        
        // 2. Fallback to canonical URL from database
        try {
            $stmt = $pdo->prepare("SELECT setting_value FROM platform_settings WHERE setting_key = 'seo_canonical_url'");
            $stmt->execute();
            $canonical = $stmt->fetchColumn();
            if (!empty($canonical)) {
                return rtrim($canonical, '/');
            }
        } catch (Exception $e) {
            // Ignore DB errors
        }
        
        // 3. Ultimate fallback
        return 'http://localhost:5173';
    }
}

if (!function_exists('getServerBaseUrl')) {
    function getServerBaseUrl() {
        $scriptName = $_SERVER['SCRIPT_NAME'] ?? '';
        $apiDir = dirname($scriptName);
        $serverDir = dirname($apiDir);
        // Normalize backslashes (Windows) to forward slashes
        $serverDir = str_replace('\\', '/', $serverDir);
        $serverDir = rtrim($serverDir, '/');
        
        $protocol = (isset($_SERVER['HTTPS']) && $_SERVER['HTTPS'] === 'on' || 
                     (isset($_SERVER['HTTP_X_FORWARDED_PROTO']) && $_SERVER['HTTP_X_FORWARDED_PROTO'] === 'https')) ? "https" : "http";
        
        $host = $_SERVER['HTTP_HOST'] ?? 'localhost';
        return $protocol . "://" . $host . $serverDir;
    }
}

if (!function_exists('triggerNotification')) {
    // $pushMeta: which chat/ticket this is about, for phone notifications (see web_push.php)
    function triggerNotification($tenantId, $type, $title, $message, $link = '', $pushMeta = []) {
        global $pdo;
        // Phone/desktop push for agents who turned it on (sent after the response)
        try {
            require_once __DIR__ . '/web_push.php';
            queueWebPush($tenantId, $type, $title, $message, $link, is_array($pushMeta) ? $pushMeta : []);
        } catch (Throwable $e) {
            error_log("Failed to queue push: " . $e->getMessage());
        }
        try {
            // 1. Insert into database
            $stmt = $pdo->prepare("INSERT INTO notifications (tenant_id, type, title, message, link, is_read, created_at) VALUES (?, ?, ?, ?, ?, 0, NOW())");
            $stmt->execute([$tenantId, $type, $title, $message, $link]);
            $notifId = $pdo->lastInsertId();

            // Fetch the inserted notification to get full object
            $stmt = $pdo->prepare("SELECT * FROM notifications WHERE id = ?");
            $stmt->execute([$notifId]);
            $notification = $stmt->fetch();

            // 2. Broadcast via Socket.IO server REST endpoint
            $payload = json_encode([
                'tenantId' => (int)$tenantId,
                'type' => 'notification',
                'data' => $notification
            ]);

            $ch = curl_init("http://localhost:3000/notify");
            curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
            curl_setopt($ch, CURLOPT_POST, true);
            curl_setopt($ch, CURLOPT_POSTFIELDS, $payload);
            curl_setopt($ch, CURLOPT_HTTPHEADER, ['Content-Type: application/json']);
            curl_setopt($ch, CURLOPT_TIMEOUT, 2); // Fast timeout to avoid blocking
            curl_exec($ch);
            curl_close($ch);
            
            return $notification;
        } catch (Exception $e) {
            error_log("Failed to trigger notification: " . $e->getMessage());
        }
        return false;
    }
}
?>
