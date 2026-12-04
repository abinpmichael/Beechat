<?php
// server/api/websites.php
require_once 'config.php';

$headers = getAuthHeaders();
$decoded = decodeJwt($headers);

if (!$decoded || !isset($decoded['tenant_id'])) {
    http_response_code(401);
    echo json_encode(["message" => "Unauthorized or Invalid token"]);
    exit;
}

$tenantId = $decoded['tenant_id'];

$method = $_SERVER['REQUEST_METHOD'];

try {
    // Dynamic column check to ensure websites schema matches code expectations
    try {
        $colsToCheck = [
            'survey_priority' => 'INT DEFAULT 1',
            'survey_config' => 'LONGTEXT',
            'form_config' => 'LONGTEXT',
            'header_bg_gradient' => 'VARCHAR(255)',
            'notification_sound' => 'TEXT',
            'widget_icon' => 'TEXT',
            // New column to enable/disable video call link per website
            'video_call_allowed' => 'BOOLEAN DEFAULT 0',
            'widget_position' => "VARCHAR(20) DEFAULT 'right'",
            'widget_offset_x' => 'INT DEFAULT 20',
            'widget_offset_y' => 'INT DEFAULT 20'
        ];
        foreach ($colsToCheck as $colName => $colDef) {
            $cols = $pdo->query("SHOW COLUMNS FROM websites LIKE '$colName'")->fetchAll();
            if (empty($cols)) {
                $pdo->exec("ALTER TABLE websites ADD COLUMN $colName $colDef");
            }
        }
    } catch (Exception $schemaEx) {
        error_log("Websites schema check failed: " . $schemaEx->getMessage());
    }

    if ($method === 'GET') {
        $stmt = $pdo->prepare("SELECT * FROM websites WHERE tenant_id = ? AND deleted_at IS NULL");
        $stmt->execute([$tenantId]);
        echo json_encode($stmt->fetchAll());
    } 
    elseif ($method === 'POST') {
        $data = json_decode(file_get_contents("php://input"), true);
        
        if (isset($_GET['action']) && $_GET['action'] === 'toggle_ai') {
            $id = $data['id'] ?? 0;
            $enabled = $data['enabled'] ? 1 : 0;
            if ($enabled) {
                require_once 'usage.php';
                if (!tenantPlanAllowsAi($pdo, $tenantId)) {
                    http_response_code(403);
                    echo json_encode(["message" => "AI replies are not included in your plan. Please upgrade to turn them on."]);
                    exit;
                }
            }
            $stmt = $pdo->prepare("UPDATE websites SET ai_enabled = ? WHERE id = ? AND tenant_id = ?");
            $stmt->execute([$enabled, $id, $tenantId]);
            echo json_encode(["message" => "AI status updated"]);
            exit;
        }
        // New endpoint to toggle video call permission per website
        if (isset($_GET['action']) && $_GET['action'] === 'toggle_video_call') {
            $id = $data['id'] ?? 0;
            $allowed = $data['allowed'] ? 1 : 0;
            $stmt = $pdo->prepare("UPDATE websites SET video_call_allowed = ? WHERE id = ? AND tenant_id = ?");
            $stmt->execute([$allowed, $id, $tenantId]);
            echo json_encode(["message" => "Video call permission updated"]);
            exit;
        }

        if (isset($_GET['action']) && $_GET['action'] === 'update_branding') {
            $id = $data['id'] ?? 0;
            $botName = $data['bot_name'] ?? 'Bee Bot';
            $botImage = $data['bot_image'] ?? '';
            $themeColor = $data['theme_color'] ?? '#6366f1';
            $welcomeMessage = $data['welcome_message'] ?? 'Hello! How can we help you today?';
            $botSubtitle = $data['bot_subtitle'] ?? 'Support Assistant';
            $successMessage = $data['success_message'] ?? 'Thank you! We will be in touch soon.';
            $surveyConfig = json_encode($data['survey_config'] ?? []);
            $formConfig   = json_encode($data['form_config'] ?? []);
            
            $headerBg = $data['header_bg_gradient'] ?? null;
            $sound    = $data['notification_sound'] ?? null;
            $icon     = $data['widget_icon'] ?? null;
            
            $surveyPriority = $data['survey_priority'] ?? 1;

            $widgetPosition = $data['widget_position'] ?? 'right';
            $widgetOffsetX = (int)($data['widget_offset_x'] ?? 20);
            $widgetOffsetY = (int)($data['widget_offset_y'] ?? 20);
            
            $stmt = $pdo->prepare("UPDATE websites SET 
                bot_name = ?, bot_image = ?, theme_color = ?, 
                welcome_message = ?, bot_subtitle = ?, success_message = ?, 
                survey_config = ?, form_config = ?, header_bg_gradient = ?, 
                notification_sound = ?, widget_icon = ?, survey_priority = ?,
                widget_position = ?, widget_offset_x = ?, widget_offset_y = ?
                WHERE id = ? AND tenant_id = ?");
            $stmt->execute([
                $botName, $botImage, $themeColor, $welcomeMessage, $botSubtitle, $successMessage, 
                $surveyConfig, $formConfig, $headerBg, $sound, $icon, $surveyPriority,
                $widgetPosition, $widgetOffsetX, $widgetOffsetY, $id, $tenantId
            ]);
            
            echo json_encode(["message" => "Settings updated"]);
            exit;
        }

        // Delete (the dashboard sends POST ?action=delete). Before this existed, the request
        // fell through to "add website" below and created a blank copy on every Delete click.
        if (isset($_GET['action']) && $_GET['action'] === 'delete') {
            $id = (int)($data['id'] ?? 0);
            $stmt = $pdo->prepare("UPDATE websites SET deleted_at = NOW() WHERE id = ? AND tenant_id = ? AND deleted_at IS NULL");
            $stmt->execute([$id, $tenantId]);
            if ($stmt->rowCount() === 0) {
                http_response_code(404);
                echo json_encode(["message" => "Website not found"]);
                exit;
            }
            echo json_encode(["message" => "Website deleted"]);
            exit;
        }

        // Any other action we don't know must never create a website.
        if (isset($_GET['action']) && $_GET['action'] !== '') {
            http_response_code(400);
            echo json_encode(["message" => "Unknown action"]);
            exit;
        }

        $domain = trim((string)($data['domain'] ?? ''));
        $normalize = function ($d) {
            $d = strtolower(trim((string)$d));
            $d = preg_replace('#^[a-z]+://#', '', $d);
            $d = preg_replace('#^www\.#', '', $d);
            return rtrim(explode('/', $d)[0], '.');
        };
        $normDomain = $normalize($domain);
        if ($normDomain === '' || !preg_match('/^[a-z0-9.-]+(:\d+)?$/', $normDomain)) {
            http_response_code(400);
            echo json_encode(["message" => "Please enter a valid website address, e.g. example.com"]);
            exit;
        }

        // One widget per domain per account (stops double-clicks and repeats).
        $existingStmt = $pdo->prepare("SELECT domain FROM websites WHERE tenant_id = ? AND deleted_at IS NULL");
        $existingStmt->execute([$tenantId]);
        foreach ($existingStmt->fetchAll(PDO::FETCH_COLUMN) as $existingDomain) {
            if ($normalize($existingDomain) === $normDomain) {
                http_response_code(409);
                echo json_encode(["message" => "This website is already added."]);
                exit;
            }
        }

        // --- Improved Plan Limit Check ---
        // 1. Get current website count
        $countStmt = $pdo->prepare("SELECT COUNT(*) FROM websites WHERE tenant_id = ? AND deleted_at IS NULL");
        $countStmt->execute([$tenantId]);
        $currentCount = $countStmt->fetchColumn();

        // 2. Get plan limit
        $planStmt = $pdo->prepare("
            SELECT p.max_websites 
            FROM tenants t 
            JOIN plans p ON t.plan_id = p.id 
            WHERE t.id = ?
        ");
        $planStmt->execute([$tenantId]);
        $maxWebsites = $planStmt->fetchColumn() ?: 1; // Default to 1 if no plan found

        $isSuperAdmin = isset($decoded['is_superadmin']) && (int)$decoded['is_superadmin'] === 1;

        if ($currentCount >= $maxWebsites && !$isSuperAdmin) {
            http_response_code(403);
            echo json_encode(["message" => "Plan limit reached ($maxWebsites). Please upgrade to add more websites."]);
            exit;
        }
        // -------------------------

        require_once 'usage.php';
        $newSiteAi = tenantPlanAllowsAi($pdo, $tenantId) ? 1 : 0;
        $apiKey = bin2hex(random_bytes(16));
        $stmt = $pdo->prepare("INSERT INTO websites (tenant_id, domain, api_key, ai_enabled, settings) VALUES (?, ?, ?, ?, ?)");
        $stmt->execute([$tenantId, $domain, $apiKey, $newSiteAi, json_encode(['theme' => 'default'])]);
        
        echo json_encode([
            "message" => "Website added successfully",
            "website" => ["domain" => $domain, "api_key" => $apiKey]
        ]);
    } 
    elseif ($method === 'DELETE') {
        $id = $_GET['id'] ?? 0;
        $stmt = $pdo->prepare("UPDATE websites SET deleted_at = NOW() WHERE id = ? AND tenant_id = ? AND deleted_at IS NULL");
        $stmt->execute([(int)$id, $tenantId]);
        if ($stmt->rowCount() === 0) {
            http_response_code(404);
            echo json_encode(["message" => "Website not found"]);
            exit;
        }
        echo json_encode(["message" => "Website deleted"]);
    }
} catch (Exception $e) {
    http_response_code(500);
    echo json_encode(["error" => $e->getMessage()]);
}
?>
