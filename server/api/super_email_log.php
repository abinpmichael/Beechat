<?php
// server/api/super_email_log.php
// SuperAdmin only: see which emails in email_queue were sent, are waiting, or failed (and why),
// and put failed ones back in the queue so the worker (worker.php) tries them again.
//
// GET  ?status=failed|pending|sent|all&limit=100  -> { counts, emails }   (no email body)
// GET  ?action=body&id=123                         -> { id, body }        (one body, on request)
// POST { action: 'retry', id: 123 }                -> { success, retried }
// POST { action: 'retry_all' }                     -> { success, retried }
require_once 'config.php';

$decoded = decodeJwt(getAuthHeaders());
if (!$decoded || !isset($decoded['id']) || empty($decoded['is_superadmin'])) {
    http_response_code(401);
    echo json_encode(["error" => "Unauthorized access."]);
    exit;
}

try {
    // The token is signed, but also confirm the account is still a SuperAdmin right now.
    $check = $pdo->prepare("SELECT is_superadmin FROM users WHERE id = ?");
    $check->execute([$decoded['id']]);
    $me = $check->fetch();
    if (!$me || (int)$me['is_superadmin'] !== 1) {
        http_response_code(403);
        echo json_encode(["error" => "Access denied."]);
        exit;
    }

    $method = $_SERVER['REQUEST_METHOD'] ?? 'GET';

    if ($method === 'POST') {
        $data = json_decode(file_get_contents('php://input'), true) ?: [];
        $action = $data['action'] ?? '';

        if ($action === 'retry') {
            $id = (int)($data['id'] ?? 0);
            if ($id <= 0) {
                http_response_code(400);
                echo json_encode(["error" => "Missing email id."]);
                exit;
            }
            $stmt = $pdo->prepare("UPDATE email_queue SET status = 'pending' WHERE id = ? AND status = 'failed'");
            $stmt->execute([$id]);
            echo json_encode(["success" => true, "retried" => $stmt->rowCount()]);
            exit;
        }

        if ($action === 'retry_all') {
            $retried = $pdo->exec("UPDATE email_queue SET status = 'pending' WHERE status = 'failed'");
            echo json_encode(["success" => true, "retried" => (int)$retried]);
            exit;
        }

        http_response_code(400);
        echo json_encode(["error" => "Unknown action."]);
        exit;
    }

    $action = $_GET['action'] ?? 'list';

    if ($action === 'body') {
        $stmt = $pdo->prepare("SELECT id, body FROM email_queue WHERE id = ?");
        $stmt->execute([(int)($_GET['id'] ?? 0)]);
        $row = $stmt->fetch();
        if (!$row) {
            http_response_code(404);
            echo json_encode(["error" => "Email not found."]);
            exit;
        }
        echo json_encode(["id" => (int)$row['id'], "body" => $row['body']]);
        exit;
    }

    // Counts per status
    $counts = ['pending' => 0, 'sent' => 0, 'failed' => 0];
    foreach ($pdo->query("SELECT status, COUNT(*) AS c FROM email_queue GROUP BY status") as $r) {
        $counts[$r['status']] = (int)$r['c'];
    }

    $status = $_GET['status'] ?? 'failed';
    $limit = max(1, min(500, (int)($_GET['limit'] ?? 100)));

    $sql = "SELECT id, recipient, subject, status, attempts, error_log, created_at, sent_at FROM email_queue";
    $params = [];
    if (in_array($status, ['pending', 'sent', 'failed'], true)) {
        $sql .= " WHERE status = ?";
        $params[] = $status;
    }
    $sql .= " ORDER BY id DESC LIMIT $limit";
    $stmt = $pdo->prepare($sql);
    $stmt->execute($params);
    $emails = $stmt->fetchAll();
    foreach ($emails as &$e) {
        $e['id'] = (int)$e['id'];
        $e['attempts'] = (int)$e['attempts'];
    }
    unset($e);

    echo json_encode(["counts" => $counts, "emails" => $emails]);
} catch (Exception $e) {
    http_response_code(500);
    echo json_encode(["error" => "Could not read the email log."]);
}
