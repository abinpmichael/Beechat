<?php
// server/api/super_funnel.php — read-only signup funnel for the SuperAdmin.
// Counts customer accounts (the platform owner's own account is left out) that
// reached each step, for all time and for accounts created in the last 30 days.
require_once 'config.php';

$decoded = decodeJwt(getAuthHeaders());
if (!$decoded || empty($decoded['id'])) {
    http_response_code(401);
    echo json_encode(["error" => "Unauthorized"]);
    exit;
}
$check = $pdo->prepare("SELECT is_superadmin FROM users WHERE id = ?");
$check->execute([$decoded['id']]);
if ((int)$check->fetchColumn() !== 1) {
    http_response_code(403);
    echo json_encode(["error" => "Forbidden"]);
    exit;
}

function bcFunnel(PDO $pdo, $days) {
    $where = "NOT EXISTS (SELECT 1 FROM users u WHERE u.tenant_id = t.id AND u.is_superadmin = 1)";
    if ($days) {
        $where .= " AND t.created_at >= NOW() - INTERVAL " . (int)$days . " DAY";
    }
    $sql = "
        SELECT
          COUNT(*) AS accounts,
          COALESCE(SUM(EXISTS (SELECT 1 FROM websites w WHERE w.tenant_id = t.id)), 0) AS created_widget,
          COALESCE(SUM(EXISTS (SELECT 1 FROM leads l WHERE l.tenant_id = t.id)), 0) AS got_chat,
          COALESCE(SUM(EXISTS (SELECT 1 FROM messages m JOIN leads l ON l.id = m.lead_id
                               WHERE l.tenant_id = t.id AND m.agent_name = 'AI Bot')), 0) AS used_ai,
          COALESCE(SUM(COALESCE(p.price, 0) > 0), 0) AS paid_plan
        FROM tenants t
        LEFT JOIN plans p ON p.id = t.plan_id
        WHERE $where";
    $row = $pdo->query($sql)->fetch(PDO::FETCH_ASSOC);
    return array_map('intval', $row);
}

try {
    echo json_encode([
        "all_time" => bcFunnel($pdo, 0),
        "last_30_days" => bcFunnel($pdo, 30),
        "note" => "Customer accounts only (the owner's own account is excluded). 'got_chat' = at least one chat (lead) on any of their widgets.",
    ]);
} catch (Exception $e) {
    error_log("super_funnel: " . $e->getMessage());
    http_response_code(500);
    echo json_encode(["error" => "Could not load funnel"]);
}
