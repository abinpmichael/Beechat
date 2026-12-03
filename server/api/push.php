<?php
// server/api/push.php
// Lets a logged-in agent turn phone/desktop notifications on or off for one device.
//
//   GET  ?action=public_key                      -> { publicKey }
//   GET  ?action=status&endpoint=...              -> { subscribed, notify_chats, notify_tickets }
//   POST { action:'subscribe', subscription:{endpoint, keys:{p256dh, auth}}, notify_chats?, notify_tickets? }
//   POST { action:'prefs', endpoint, notify_chats, notify_tickets }
//   POST { action:'unsubscribe', endpoint }
//   POST { action:'test', endpoint? }             -> sends a test notification to this user's devices
require_once 'config.php';
require_once __DIR__ . '/web_push.php';

$auth = decodeJwt(getBearerToken());
if (!$auth || empty($auth['id']) || empty($auth['tenant_id'])) {
    http_response_code(401);
    exit(json_encode(["error" => "Unauthorized"]));
}
$userId = (int)$auth['id'];
$tenantId = (int)$auth['tenant_id'];

try {
    ensurePushTable($pdo);
    $method = $_SERVER['REQUEST_METHOD'];
    $data = $method === 'POST' ? (json_decode(file_get_contents('php://input'), true) ?: []) : $_GET;
    $action = $data['action'] ?? '';

    $findSub = function ($endpoint) use ($pdo, $userId) {
        $st = $pdo->prepare("SELECT * FROM push_subscriptions WHERE endpoint_hash = ? AND user_id = ?");
        $st->execute([hash('sha256', (string)$endpoint), $userId]);
        return $st->fetch(PDO::FETCH_ASSOC);
    };

    if ($action === 'public_key') {
        $keys = getVapidKeys();
        if (!$keys) { http_response_code(503); exit(json_encode(["error" => "Notifications are not available on this server yet."])); }
        exit(json_encode(["publicKey" => $keys['public']]));
    }

    if ($action === 'status') {
        $sub = $findSub($data['endpoint'] ?? '');
        exit(json_encode([
            "subscribed" => (bool)$sub,
            "notify_chats" => $sub ? (int)$sub['notify_chats'] === 1 : true,
            "notify_tickets" => $sub ? (int)$sub['notify_tickets'] === 1 : true,
        ]));
    }

    if ($method !== 'POST') { http_response_code(405); exit(json_encode(["error" => "Method not allowed"])); }

    if ($action === 'subscribe') {
        if (!empty($auth['impersonated_by'])) {
            http_response_code(403);
            exit(json_encode(["error" => "Notifications can't be turned on while viewing another account."]));
        }
        $s = $data['subscription'] ?? [];
        $endpoint = (string)($s['endpoint'] ?? '');
        $p256dh = (string)($s['keys']['p256dh'] ?? '');
        $authKey = (string)($s['keys']['auth'] ?? '');
        $raw = pushB64UrlDecode($p256dh);
        if (!pushEndpointAllowed($endpoint) || !$raw || strlen($raw) !== 65 || !pushB64UrlDecode($authKey) || strlen($endpoint) > 2000) {
            http_response_code(400);
            exit(json_encode(["error" => "Invalid push subscription"]));
        }
        $chats = isset($data['notify_chats']) ? (int)(bool)$data['notify_chats'] : 1;
        $tickets = isset($data['notify_tickets']) ? (int)(bool)$data['notify_tickets'] : 1;
        $ua = substr((string)($_SERVER['HTTP_USER_AGENT'] ?? ''), 0, 255);
        // One row per device. If the device was used by another login before, it moves to this one.
        $pdo->prepare("INSERT INTO push_subscriptions (tenant_id, user_id, endpoint, endpoint_hash, p256dh, auth, notify_chats, notify_tickets, user_agent)
                       VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)
                       ON DUPLICATE KEY UPDATE tenant_id = VALUES(tenant_id), user_id = VALUES(user_id), endpoint = VALUES(endpoint),
                         p256dh = VALUES(p256dh), auth = VALUES(auth), user_agent = VALUES(user_agent)")
            ->execute([$tenantId, $userId, $endpoint, hash('sha256', $endpoint), $p256dh, $authKey, $chats, $tickets, $ua]);
        $sub = $findSub($endpoint);
        exit(json_encode(["success" => true, "notify_chats" => (int)$sub['notify_chats'] === 1, "notify_tickets" => (int)$sub['notify_tickets'] === 1]));
    }

    if ($action === 'prefs') {
        $sub = $findSub($data['endpoint'] ?? '');
        if (!$sub) { http_response_code(404); exit(json_encode(["error" => "This device is not subscribed"])); }
        $pdo->prepare("UPDATE push_subscriptions SET notify_chats = ?, notify_tickets = ? WHERE id = ?")
            ->execute([(int)(bool)($data['notify_chats'] ?? 1), (int)(bool)($data['notify_tickets'] ?? 1), $sub['id']]);
        exit(json_encode(["success" => true]));
    }

    if ($action === 'unsubscribe') {
        $pdo->prepare("DELETE FROM push_subscriptions WHERE endpoint_hash = ? AND user_id = ?")
            ->execute([hash('sha256', (string)($data['endpoint'] ?? '')), $userId]);
        exit(json_encode(["success" => true]));
    }

    if ($action === 'test') {
        $sql = "SELECT * FROM push_subscriptions WHERE user_id = ? AND tenant_id = ?";
        $args = [$userId, $tenantId];
        if (!empty($data['endpoint'])) { $sql .= " AND endpoint_hash = ?"; $args[] = hash('sha256', (string)$data['endpoint']); }
        $st = $pdo->prepare($sql);
        $st->execute($args);
        $subs = $st->fetchAll(PDO::FETCH_ASSOC);
        if (!$subs) exit(json_encode(["success" => false, "error" => "No device has notifications turned on yet."]));
        $res = sendPushToSubscriptions($subs, [
            'title' => 'BeeChat notifications are on',
            'body'  => 'You will get new chats and ticket replies here.',
            'url'   => '/dashboard/leads',
            'tag'   => 'test',
            'type'  => 'test',
        ]);
        $ok = count(array_filter($res, function ($c) { return $c >= 200 && $c < 300; }));
        exit(json_encode(["success" => $ok > 0, "sent" => $ok, "devices" => count($subs)]));
    }

    http_response_code(400);
    echo json_encode(["error" => "Unknown action"]);
} catch (Exception $e) {
    error_log('push.php: ' . $e->getMessage());
    http_response_code(500);
    echo json_encode(["error" => "Server error"]);
}
