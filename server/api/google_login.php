<?php
// server/api/google_login.php
require_once 'config.php';

header("Content-Type: application/json");
header("Access-Control-Allow-Origin: *");
header("Access-Control-Allow-Methods: GET, POST, OPTIONS");
header("Access-Control-Allow-Headers: Content-Type, Authorization");

if ($_SERVER['REQUEST_METHOD'] === 'OPTIONS') {
    exit;
}

$data = json_decode(file_get_contents("php://input"), true);
$credential = $data['credential'] ?? '';

if (empty($credential)) {
    http_response_code(400);
    echo json_encode(["message" => "Missing Google credentials"]);
    exit;
}

// Verify the Google sign-in credential with Google itself. Before this, the server just
// read the email out of whatever was sent, so anyone could sign in as any email address.
function verifyGoogleCredential($pdo, $credential) {
    $stmt = $pdo->prepare("SELECT setting_value FROM platform_settings WHERE setting_key = 'google_client_id'");
    $stmt->execute();
    $clientId = trim((string)$stmt->fetchColumn());
    if ($clientId === '') throw new Exception("Google sign-in is not configured");

    $ch = curl_init('https://oauth2.googleapis.com/tokeninfo?id_token=' . urlencode($credential));
    curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
    curl_setopt($ch, CURLOPT_TIMEOUT, 8);
    $body = curl_exec($ch);
    $status = curl_getinfo($ch, CURLINFO_HTTP_CODE);
    curl_close($ch);

    $info = json_decode((string)$body, true);
    if ($status !== 200 || !is_array($info)) throw new Exception("Invalid Google credential");
    if (($info['aud'] ?? '') !== $clientId) throw new Exception("Google credential is for a different app");
    if (!in_array($info['iss'] ?? '', ['accounts.google.com', 'https://accounts.google.com'], true)) throw new Exception("Invalid Google credential issuer");
    if ((int)($info['exp'] ?? 0) < time()) throw new Exception("Google credential expired");
    $verified = $info['email_verified'] ?? false;
    if (!($verified === true || $verified === 'true')) throw new Exception("Google email is not verified");
    if (empty($info['email'])) throw new Exception("Google credential has no email");
    return $info;
}

try {
    if (strlen($credential) > 8192) throw new Exception("Invalid token");
    try {
        $payload = verifyGoogleCredential($pdo, $credential);
    } catch (Exception $e) {
        http_response_code(401);
        echo json_encode(["message" => "Google Login failed: " . $e->getMessage()]);
        exit;
    }

    $email = $payload['email'];
    $name = $payload['name'] ?? explode("@", $email)[0];
    $picture = $payload['picture'] ?? '';
    
    // 1. Check if user exists
    $stmt = $pdo->prepare("SELECT * FROM users WHERE email = ?");
    $stmt->execute([$email]);
    $user = $stmt->fetch();
    
    if (!$user) {
        // AUTO-REGISTER if user doesn't exist
        // 1. Create Tenant
        $tenantName = explode("@", $email)[0] . "'s Space";
        $slug = strtolower(preg_replace('/[^a-zA-Z0-9]/', '', explode("@", $email)[0])) . rand(100, 999);
        
        $pdo->prepare("INSERT INTO tenants (name, slug, plan_id, status) VALUES (?, ?, 1, 'active')")->execute([$tenantName, $slug]);
        $tenantId = $pdo->lastInsertId();
        require_once 'usage.php';
        startAiTrialForTenant($pdo, $tenantId);
        require_once 'install_reminder.php';
        markInstallReminderEligible($pdo, $tenantId);
        
        // 2. Create User
        $pdo->prepare("INSERT INTO users (tenant_id, name, email, password, role) VALUES (?, ?, ?, ?, 'admin')")
            ->execute([$tenantId, $name, $email, password_hash(bin2hex(random_bytes(16)), PASSWORD_DEFAULT)]);
        
        $stmt = $pdo->prepare("SELECT * FROM users WHERE email = ?");
        $stmt->execute([$email]);
        $user = $stmt->fetch();
    }
    
    // Signed, expiring token (see auth_token.php)
    $token = createAuthToken($user);
    
    echo json_encode([
        "token" => $token,
        "user" => [
            "id" => (int)$user['id'],
            "name" => $user['name'],
            "email" => $user['email'],
            "role" => $user['role'],
            "is_superadmin" => (int)$user['is_superadmin'],
            "status" => "active"
        ]
    ]);

} catch (Exception $e) {
    http_response_code(500);
    echo json_encode(["message" => "Google Login failed: " . $e->getMessage()]);
}
