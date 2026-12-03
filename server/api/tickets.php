<?php
// server/api/tickets.php
require_once 'config.php';

header("Content-Type: application/json");

$method = $_SERVER['REQUEST_METHOD'];
$data = json_decode(file_get_contents("php://input"), true) ?? [];
$action = $_GET['action'] ?? $data['action'] ?? '';

// HELPER: Generate unique tracking ID
function generateTrackingId() {
    return strtoupper(substr(md5(uniqid(mt_rand(), true)), 0, 10));
}

// HELPER: Generate Jitsi meeting URL dynamically based on platform settings
function getJitsiMeetingUrl($pdo, $trackingId) {
    $jitsiDomain = 'meet.jit.si';
    try {
        $stmt = $pdo->prepare("SELECT setting_value FROM platform_settings WHERE setting_key = 'jitsi_domain'");
        $stmt->execute();
        $customDomain = $stmt->fetchColumn();
        if (!empty($customDomain)) {
            $jitsiDomain = trim($customDomain);
        }
    } catch (Exception $e) {
        // Fallback
    }
    return "https://" . $jitsiDomain . "/BeeChat_Ticket_" . $trackingId;
}

try {
    // Dynamic column check to ensure tickets schema matches video calling expectations
    // (skipped for the lightweight live-polling request, which runs every few seconds)
    $isLivePoll = ($action === 'track' && !empty($_GET['since_id']));
    if (!$isLivePoll) try {
        // Ensure jitsi_domain is seeded in platform_settings
        try {
            $stmt = $pdo->prepare("INSERT IGNORE INTO platform_settings (setting_key, setting_value) VALUES ('jitsi_domain', 'meet.jit.si')");
            $stmt->execute();
        } catch (Exception $settingsEx) {
            // Ignore silently
        }

        $colsToCheck = [
            'video_call_type' => "VARCHAR(50) DEFAULT 'none'",
            'video_call_url' => "TEXT NULL",
            'video_call_allowed' => "TINYINT(1) DEFAULT 1",
            'invite_emails' => "TEXT NULL"
        ];
        foreach ($colsToCheck as $colName => $colDef) {
            $cols = $pdo->query("SHOW COLUMNS FROM tickets LIKE '$colName'")->fetchAll();
            if (empty($cols)) {
                $pdo->exec("ALTER TABLE tickets ADD COLUMN $colName $colDef");
            }
        }
    } catch (Exception $schemaEx) {
        error_log("Tickets schema check failed: " . $schemaEx->getMessage());
    }

    /* ── PUBLIC TRACKING ACCESS ────────────────────────────────── */
    if ($action === 'track') {
        $trackingId = $_GET['id'] ?? '';
        if (empty($trackingId)) exit(json_encode(["error" => "ID required"]));

        // Optional: only return replies newer than this id (used by live polling)
        $sinceId = isset($_GET['since_id']) ? max(0, (int)$_GET['since_id']) : 0;

        // Optional authentication check for agent viewing private notes
        $authTenantId = null;
        try {
            $headers = getAuthHeaders();
            $auth = decodeJwt($headers);
            if ($auth && isset($auth['tenant_id'])) {
                $authTenantId = $auth['tenant_id'];
            }
        } catch (Exception $e) {
            // Ignore
        }

        $stmt = $pdo->prepare("
            SELECT t.*, l.visitor_uid, l.phone, w.domain, w.theme_color, w.bot_name,
                   JSON_UNQUOTE(JSON_EXTRACT(l.details, '$.email')) as email
            FROM tickets t
            LEFT JOIN leads l ON t.lead_id = l.id
            LEFT JOIN websites w ON l.website_id = w.id
            WHERE t.tracking_id = ?
        ");
        $stmt->execute([$trackingId]);
        $ticket = $stmt->fetch();

        if (!$ticket) exit(json_encode(["error" => "Ticket not found"]));

        // Private notes only for an agent of the workspace that owns this ticket
        $isAgent = $authTenantId !== null && (string)$authTenantId === (string)$ticket['tenant_id'];

        $repliesQuery = "
            SELECT r.*, u.name as agent_name, u.avatar_url
            FROM ticket_replies r
            LEFT JOIN users u ON r.user_id = u.id
            WHERE r.ticket_id = ?
        ";
        $params = [$ticket['id']];
        if (!$isAgent) {
            $repliesQuery .= " AND r.is_private = 0";
        }
        if ($sinceId > 0) {
            $repliesQuery .= " AND r.id > ?";
            $params[] = $sinceId;
        }
        $repliesQuery .= " ORDER BY r.created_at ASC, r.id ASC";

        $stmt = $pdo->prepare($repliesQuery);
        $stmt->execute($params);
        $ticket['replies'] = $stmt->fetchAll();
        $ticket['is_delta'] = $sinceId > 0;

        echo json_encode($ticket);
        exit;
    }

    /* ── CREATE TICKET (Public from Widget) ────────────────────── */
    if ($action === 'create') {
        $apiKey  = $data['apiKey'] ?? '';
        $subject = $data['subject'] ?? 'New Support Request';
        $message = $data['message'] ?? '';
        $email   = $data['email'] ?? '';
        $phone   = $data['phone'] ?? '';
        $sessionId = $data['sessionId'] ?? '';
        $videoCallType = $data['videoCallType'] ?? 'none';
        $inviteEmails = $data['inviteEmails'] ?? null; // optional CSV or JSON array

        $originDomain = $data['originDomain'] ?? '';
        if (empty($originDomain) && !empty($_SERVER['HTTP_REFERER'])) {
            $originDomain = parse_url($_SERVER['HTTP_REFERER'], PHP_URL_HOST);
        }

        if (empty($apiKey) || empty($message)) exit(json_encode(["error" => "Missing data"]));

        // 1. Verify Website
        $stmt = $pdo->prepare("SELECT id, tenant_id, domain FROM websites WHERE api_key = ?");
        $stmt->execute([$apiKey]);
        $site = $stmt->fetch();
        if (!$site) exit(json_encode(["error" => "Invalid API Key"]));

        // Prepend domain name to the subject
        $runningDomain = !empty($originDomain) ? $originDomain : ($site['domain'] ?? '');
        if (!empty($runningDomain)) {
            if (strpos($runningDomain, ':') !== false) {
                $runningDomain = explode(':', $runningDomain)[0];
            }
            $subject = "[" . $runningDomain . "] " . $subject;
        }

        // 2. Find or Create Lead
        $stmt = $pdo->prepare("SELECT id FROM leads WHERE session_id = ? AND website_id = ?");
        $stmt->execute([$sessionId, $site['id']]);
        $lead = $stmt->fetch();
        $leadId = $lead ? $lead['id'] : null;

        if (!$leadId) {
            $uid = "V-" . strtoupper(substr(md5($sessionId), 0, 5));
            $stmt = $pdo->prepare("INSERT INTO leads (tenant_id, website_id, session_id, visitor_uid, phone, chat_status, details) VALUES (?, ?, ?, ?, ?, 'ticket', ?)");
            $stmt->execute([$site['tenant_id'], $site['id'], $sessionId, $uid, $phone, json_encode(['email' => $email])]);
            $leadId = $pdo->lastInsertId();
        } else {
            // Update lead info
            $pdo->prepare("UPDATE leads SET phone = ?, chat_status = 'ticket' WHERE id = ?")->execute([$phone, $leadId]);
        }

        // 3. Create Ticket
        $trackingId = generateTrackingId();
        
        $videoCallUrl = null;
        if ($videoCallType === 'instant') {
            $videoCallUrl = getJitsiMeetingUrl($pdo, $trackingId);
        } elseif ($videoCallType === 'scheduled') {
            $videoCallUrl = "https://cal.com/beechat-demo/15min";
        }

        $stmt = $pdo->prepare("INSERT INTO tickets (tenant_id, lead_id, tracking_id, subject, status, video_call_type, video_call_url, invite_emails, video_call_allowed) VALUES (?, ?, ?, ?, 'open', ?, ?, ?, ?)");
        $videoCallAllowed = 1;
        $stmt->execute([$site['tenant_id'], $leadId, $trackingId, $subject, $videoCallType, $videoCallUrl, $inviteEmails, $videoCallAllowed]);
        $ticketId = $pdo->lastInsertId();

        // 4. Save Initial Message as first reply
        $stmt = $pdo->prepare("INSERT INTO ticket_replies (ticket_id, message) VALUES (?, ?)");
        $stmt->execute([$ticketId, $message]);

        // If video call is requested, insert system reply to notify visitor in the replies feed
        if ($videoCallType !== 'none') {
            $sysMsg = $videoCallType === 'instant' 
                ? "🎥 Instant video call requested! Join here: " . $videoCallUrl 
                : "📅 Video call meeting scheduled! Book here: " . $videoCallUrl;
            $stmt = $pdo->prepare("INSERT INTO ticket_replies (ticket_id, message) VALUES (?, ?)");
            $stmt->execute([$ticketId, $sysMsg]);
        }

        // Trigger Notification
        triggerNotification($site['tenant_id'], 'new_ticket', 'New Ticket Raised', "Ticket #$trackingId: $subject", "/dashboard/tickets", ['ticket' => $trackingId]);

        // 5. Send Notification (SMTP Integration)
        require_once 'mail_service.php';
        $mail = new MailService($pdo);
        $trackingLink = getFrontendBaseUrl() . "/ticket/" . $trackingId; // TODO: Use platform setting for URL
        
        if (!empty($email)) {
            $mail->queue($email, 'ticket_created', [
                'subject' => $subject,
                'tracking_id' => $trackingId,
                'tracking_link' => $trackingLink
            ]);
        }

        // Support Team Notification Email
        $supportEmail = null;
        try {
            $tenantSettingsStmt = $pdo->prepare("SELECT support_email FROM tenant_settings WHERE tenant_id = ?");
            $tenantSettingsStmt->execute([$site['tenant_id']]);
            $supportEmail = $tenantSettingsStmt->fetchColumn();
        } catch (Exception $e) {}

        if (!empty($supportEmail)) {
            // Auto-seed template if missing
            $tplStmt = $pdo->prepare("SELECT id FROM email_templates WHERE name = ?");
            $tplStmt->execute(['support_ticket_created_notification']);
            if (!$tplStmt->fetch()) {
                $insertTpl = $pdo->prepare("INSERT IGNORE INTO email_templates (name, subject, body) VALUES (?, ?, ?)");
                $insertTpl->execute([
                    'support_ticket_created_notification',
                    'New Support Ticket Raised: {subject}',
                    "Hello Support Team,\n\nA new support ticket has been created:\n\nSubject: {subject}\nTicket ID: {tracking_id}\nVisitor Email: {visitor_email}\nMessage: {message}\n\nYou can view and manage this ticket in the dashboard at:\n\n{tracking_link}\n\nThank you,\nBee Chat Notification"
                ]);
            }
            $mail->queue($supportEmail, 'support_ticket_created_notification', [
                'subject' => $subject,
                'tracking_id' => $trackingId,
                'visitor_email' => $email ?: 'N/A',
                'message' => $message,
                'tracking_link' => getFrontendBaseUrl() . "/dashboard/tickets"
            ]);
        }

        // Invited Internal Members Notification Emails
        if (!empty($inviteEmails)) {
            $invites = array_map('trim', explode(',', $inviteEmails));
            foreach ($invites as $invEmail) {
                if (filter_var($invEmail, FILTER_VALIDATE_EMAIL)) {
                    // Auto-seed template if missing
                    $tplStmt = $pdo->prepare("SELECT id FROM email_templates WHERE name = ?");
                    $tplStmt->execute(['support_ticket_created_notification']);
                    if (!$tplStmt->fetch()) {
                        $insertTpl = $pdo->prepare("INSERT IGNORE INTO email_templates (name, subject, body) VALUES (?, ?, ?)");
                        $insertTpl->execute([
                            'support_ticket_created_notification',
                            'New Support Ticket Raised: {subject}',
                            "Hello Support Team,\n\nA new support ticket has been created:\n\nSubject: {subject}\nTicket ID: {tracking_id}\nVisitor Email: {visitor_email}\nMessage: {message}\n\nYou can view and manage this ticket in the dashboard at:\n\n{tracking_link}\n\nThank you,\nBee Chat Notification"
                        ]);
                    }
                    $mail->queue($invEmail, 'support_ticket_created_notification', [
                        'subject' => $subject,
                        'tracking_id' => $trackingId,
                        'visitor_email' => $email ?: 'N/A',
                        'message' => $message,
                        'tracking_link' => getFrontendBaseUrl() . "/dashboard/tickets"
                    ]);
                }
            }
        }

        echo json_encode([
            "success" => true,
            "tracking_id" => $trackingId,
            "video_call_url" => $videoCallUrl,
            "invite_emails" => $inviteEmails,
            "message" => "Ticket created successfully. Check your email for the tracking link."
        ]);
        exit;
    }

    /* ── PUBLIC REPLY (customer on the /ticket/{tracking id} page) ── */
    // Must run before the agent auth check below: customers are not logged in.
    // Access is by tracking id only, and a customer reply is never private.
    if ($action === 'create_reply_public') {
        $trackingId = trim((string)($data['tracking_id'] ?? ''));
        $message    = trim((string)($data['message'] ?? ''));
        if ($trackingId === '' || $message === '') exit(json_encode(["error" => "Tracking ID and message required"]));

        $stmt = $pdo->prepare("SELECT id, tenant_id, tracking_id FROM tickets WHERE tracking_id = ?");
        $stmt->execute([$trackingId]);
        $ticket = $stmt->fetch();
        if (!$ticket) exit(json_encode(["error" => "Ticket not found"]));

        $stmt = $pdo->prepare("INSERT INTO ticket_replies (ticket_id, user_id, message, is_private) VALUES (?, NULL, ?, 0)");
        $stmt->execute([$ticket['id'], $message]);
        $replyId = (int)$pdo->lastInsertId();

        // Visitor replied -> notify the agents of that workspace
        triggerNotification($ticket['tenant_id'], 'ticket_reply', 'New Ticket Reply', "Visitor replied to Ticket #{$ticket['tracking_id']}", "/dashboard/tickets", ['ticket' => $ticket['tracking_id']]);

        echo json_encode(["success" => true, "reply_id" => $replyId]);
        exit;
    }

    /* ── AUTHENTICATED ACTIONS (Agents/Admins) ──────────────────── */
    $headers = getAuthHeaders();
    $auth = decodeJwt($headers);
    if (!$auth) exit(json_encode(["error" => "Unauthorized"]));

    $userId = $auth['id'];
    $tenantId = $auth['tenant_id'];

// -------------------------------------------------------------------------
// Assign Agent to Ticket (admin only)
// -------------------------------------------------------------------------
    if ($action === 'assign_agent') {
        // Only admins can assign tickets
        if ($auth['role'] !== 'admin') {
        exit(json_encode(['error' => 'Insufficient permissions']));
    }

    $ticketId   = $data['ticket_id'] ?? null;
    $assignedTo = $data['assigned_to'] ?? null;

    if (!$ticketId) {
        exit(json_encode(['error' => 'Ticket ID required']));
    }

    // Verify ticket belongs to the same tenant
    $stmt = $pdo->prepare('SELECT id FROM tickets WHERE id = ? AND tenant_id = ?');
    $stmt->execute([$ticketId, $tenantId]);
    if (!$stmt->fetch()) {
        exit(json_encode(['error' => 'Ticket not found or unauthorized']));
    }

    // If an agent ID is provided, verify the agent exists and belongs to the tenant
    if ($assignedTo) {
        $stmt = $pdo->prepare('SELECT id FROM users WHERE id = ? AND tenant_id = ? AND role = ?');
        $stmt->execute([$assignedTo, $tenantId, 'agent']);
        if (!$stmt->fetch()) {
            exit(json_encode(['error' => 'Invalid agent selected']));
        }
    }

    // Update assignment (allow NULL for unassigned)
    $stmt = $pdo->prepare('UPDATE tickets SET assigned_to = ? WHERE id = ?');
    $stmt->execute([$assignedTo ?: null, $ticketId]);

    echo json_encode(['success' => true]);
    exit;
}

if ($action === 'list') {
        $stmt = $pdo->prepare("
            SELECT t.*, l.visitor_uid, l.chat_status, w.domain,
                   JSON_UNQUOTE(JSON_EXTRACT(l.details, '$.email')) as email,
                   (SELECT message FROM ticket_replies WHERE ticket_id = t.id ORDER BY created_at DESC LIMIT 1) as last_message
            FROM tickets t
            LEFT JOIN leads l ON t.lead_id = l.id
            LEFT JOIN websites w ON l.website_id = w.id
            WHERE t.tenant_id = ?
            ORDER BY t.created_at DESC
        ");
        $stmt->execute([$tenantId]);
        echo json_encode($stmt->fetchAll());
    }

    if ($action === 'reply') {
        // Agent reply (already authenticated above)
        $message   = trim((string)($data['message'] ?? ''));
        $isPrivate = !empty($data['is_private']) ? 1 : 0;
        $ticketId  = $data['ticket_id'] ?? null;
        if ($message === '' || !$ticketId) exit(json_encode(["error" => "Ticket and message required"]));

        // Verify ownership
        $stmt = $pdo->prepare("SELECT id FROM tickets WHERE id = ? AND tenant_id = ?");
        $stmt->execute([$ticketId, $tenantId]);
        if (!$stmt->fetch()) exit(json_encode(["error" => "Ticket not found"]));

        $stmt = $pdo->prepare("INSERT INTO ticket_replies (ticket_id, user_id, message, is_private) VALUES (?, ?, ?, ?)");
        $stmt->execute([$ticketId, $userId, $message, $isPrivate]);
        $replyId = (int)$pdo->lastInsertId();

        // Agent replied -> Notify Visitor if public reply (isPrivate == 0)
        if ($isPrivate === 0) {
            $stmt = $pdo->prepare("SELECT l.session_id, t.tracking_id FROM tickets t JOIN leads l ON t.lead_id = l.id WHERE t.id = ?");
            $stmt->execute([$ticketId]);
            $tLead = $stmt->fetch();
            if ($tLead) {
                $payload = json_encode([
                    'sessionId' => $tLead['session_id'],
                    'type' => 'ticket_reply',
                    'data' => [
                        'ticketId' => $ticketId,
                        'trackingId' => $tLead['tracking_id'],
                        'message' => $message
                    ]
                ]);
                $ch = curl_init("http://localhost:3000/notify-visitor");
                curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
                curl_setopt($ch, CURLOPT_POST, true);
                curl_setopt($ch, CURLOPT_POSTFIELDS, $payload);
                curl_setopt($ch, CURLOPT_HTTPHEADER, ['Content-Type: application/json']);
                curl_setopt($ch, CURLOPT_TIMEOUT, 2);
                curl_exec($ch);
                curl_close($ch);
            }
        }

        echo json_encode(["success" => true, "reply_id" => $replyId]);
        exit;
    }

    if ($action === 'convert_lead') {
        $leadId     = $data['leadId'];
        $subject    = $data['subject'] ?? 'Chat Escalation';
        $message    = $data['message'] ?? 'Escalated from live chat.';
        $priority   = $data['priority'] ?? 'medium';
        $department = $data['department'] ?? 'Support';
        $email      = $data['email'] ?? '';
        $videoCallType = $data['videoCallType'] ?? 'none';
        $inviteEmails = $data['inviteEmails'] ?? null;

        // 1. Verify lead exists and belongs to tenant
        $stmt = $pdo->prepare("
            SELECT l.id, w.domain 
            FROM leads l 
            LEFT JOIN websites w ON l.website_id = w.id 
            WHERE l.id = ? AND l.tenant_id = ?
        ");
        $stmt->execute([$leadId, $tenantId]);
        $leadInfo = $stmt->fetch();
        if (!$leadInfo) exit(json_encode(["error" => "Lead not found"]));

        $runningDomain = $leadInfo['domain'] ?? '';
        if (!empty($runningDomain)) {
            if (strpos($runningDomain, ':') !== false) {
                $runningDomain = explode(':', $runningDomain)[0];
            }
            $subject = "[" . $runningDomain . "] " . $subject;
        }

        // 2. Create Ticket
        $trackingId = generateTrackingId();
        
        $videoCallUrl = null;
        if ($videoCallType === 'instant') {
            $videoCallUrl = getJitsiMeetingUrl($pdo, $trackingId);
        } elseif ($videoCallType === 'scheduled') {
            $videoCallUrl = "https://cal.com/beechat-demo/15min";
        }

        $stmt = $pdo->prepare("INSERT INTO tickets (tenant_id, lead_id, tracking_id, subject, status, priority, department, video_call_type, video_call_url, invite_emails, video_call_allowed) VALUES (?, ?, ?, ?, 'open', ?, ?, ?, ?, ?, ?)");
        $videoCallAllowed = 1;
        $stmt->execute([$tenantId, $leadId, $trackingId, $subject, $priority, $department, $videoCallType, $videoCallUrl, $inviteEmails, $videoCallAllowed]);
        $ticketId = $pdo->lastInsertId();

        // 3. Add Initial Message
        $stmt = $pdo->prepare("INSERT INTO ticket_replies (ticket_id, user_id, message) VALUES (?, ?, ?)");
        $stmt->execute([$ticketId, $userId, $message]);

        // If video call is requested, insert system reply to notify visitor in the replies feed
        if ($videoCallType !== 'none') {
            $sysMsg = $videoCallType === 'instant' 
                ? "🎥 Instant video call requested! Join here: " . $videoCallUrl 
                : "📅 Video call meeting scheduled! Book here: " . $videoCallUrl;
            $stmt = $pdo->prepare("INSERT INTO ticket_replies (ticket_id, user_id, message) VALUES (?, ?, ?)");
            $stmt->execute([$ticketId, $userId, $sysMsg]);
        }

        // 4. Update lead status
        $pdo->prepare("UPDATE leads SET chat_status = 'ticket' WHERE id = ?")->execute([$leadId]);

        // 5. Create Notification for the tenant
        triggerNotification($tenantId, 'ticket', 'Chat Escalated', "Chat #$leadId was converted to Ticket #$trackingId", "/dashboard/tickets", ['ticket' => $trackingId, 'skip_user' => $userId]);

        // 6. Send Mail (SMTP Integration)
        require_once 'mail_service.php';
        $mail = new MailService($pdo);
        $trackingLink = getFrontendBaseUrl() . "/ticket/" . $trackingId;

        if (!empty($email)) {
            $mail->queue($email, 'ticket_created', [
                'subject' => $subject,
                'tracking_id' => $trackingId,
                'tracking_link' => $trackingLink
            ]);
        }

        // Support Team Notification Email
        $supportEmail = null;
        try {
            $tenantSettingsStmt = $pdo->prepare("SELECT support_email FROM tenant_settings WHERE tenant_id = ?");
            $tenantSettingsStmt->execute([$tenantId]);
            $supportEmail = $tenantSettingsStmt->fetchColumn();
        } catch (Exception $e) {}

        if (!empty($supportEmail)) {
            // Auto-seed template if missing
            $tplStmt = $pdo->prepare("SELECT id FROM email_templates WHERE name = ?");
            $tplStmt->execute(['support_ticket_created_notification']);
            if (!$tplStmt->fetch()) {
                $insertTpl = $pdo->prepare("INSERT IGNORE INTO email_templates (name, subject, body) VALUES (?, ?, ?)");
                $insertTpl->execute([
                    'support_ticket_created_notification',
                    'New Support Ticket Raised: {subject}',
                    "Hello Support Team,\n\nA new support ticket has been created:\n\nSubject: {subject}\nTicket ID: {tracking_id}\nVisitor Email: {visitor_email}\nMessage: {message}\n\nYou can view and manage this ticket in the dashboard at:\n\n{tracking_link}\n\nThank you,\nBee Chat Notification"
                ]);
            }
            $mail->queue($supportEmail, 'support_ticket_created_notification', [
                'subject' => $subject,
                'tracking_id' => $trackingId,
                'visitor_email' => $email ?: 'N/A',
                'message' => $message,
                'tracking_link' => getFrontendBaseUrl() . "/dashboard/tickets"
            ]);
        }

        // Invited Internal Members Notification Emails
        if (!empty($inviteEmails)) {
            $invites = array_map('trim', explode(',', $inviteEmails));
            foreach ($invites as $invEmail) {
                if (filter_var($invEmail, FILTER_VALIDATE_EMAIL)) {
                    // Auto-seed template if missing
                    $tplStmt = $pdo->prepare("SELECT id FROM email_templates WHERE name = ?");
                    $tplStmt->execute(['support_ticket_created_notification']);
                    if (!$tplStmt->fetch()) {
                        $insertTpl = $pdo->prepare("INSERT IGNORE INTO email_templates (name, subject, body) VALUES (?, ?, ?)");
                        $insertTpl->execute([
                            'support_ticket_created_notification',
                            'New Support Ticket Raised: {subject}',
                            "Hello Support Team,\n\nA new support ticket has been created:\n\nSubject: {subject}\nTicket ID: {tracking_id}\nVisitor Email: {visitor_email}\nMessage: {message}\n\nYou can view and manage this ticket in the dashboard at:\n\n{tracking_link}\n\nThank you,\nBee Chat Notification"
                        ]);
                    }
                    $mail->queue($invEmail, 'support_ticket_created_notification', [
                        'subject' => $subject,
                        'tracking_id' => $trackingId,
                        'visitor_email' => $email ?: 'N/A',
                        'message' => $message,
                        'tracking_link' => getFrontendBaseUrl() . "/dashboard/tickets"
                    ]);
                }
            }
        }

        echo json_encode(["success" => true, "tracking_id" => $trackingId]);
        exit;
    }

    if ($action === 'create_internal') {
        $subject = $data['subject'] ?? 'Internal Support Ticket';
        $message = $data['message'] ?? '';
        $visitorEmail = $data['email'] ?? 'unknown@example.com';
        $videoCallType = $data['videoCallType'] ?? 'none';
        
        // Find or create website (fallback)
        $stmt = $pdo->prepare("SELECT id FROM websites WHERE tenant_id = ? LIMIT 1");
        $stmt->execute([$tenantId]);
        $websiteId = $stmt->fetchColumn();

        if (!$websiteId) exit(json_encode(["error" => "No website found to attach lead to."]));

        // Lead + ticket + first messages are saved together: if any step fails, none is kept
        // (the connection closes without commit, so no orphan lead is left behind).
        $pdo->beginTransaction();

        // Create a mock lead for this ticket
        $uid = "V-" . strtoupper(substr(md5(uniqid()), 0, 5));
        $stmt = $pdo->prepare("INSERT INTO leads (tenant_id, website_id, session_id, visitor_uid, chat_status, details) VALUES (?, ?, ?, ?, 'ticket', ?)");
        $stmt->execute([$tenantId, $websiteId, uniqid(), $uid, json_encode(['email' => $visitorEmail])]);
        $leadId = $pdo->lastInsertId();

        // Create Ticket
        $trackingId = generateTrackingId();
        
        $videoCallUrl = null;
        if ($videoCallType === 'instant') {
            $videoCallUrl = getJitsiMeetingUrl($pdo, $trackingId);
        } elseif ($videoCallType === 'scheduled') {
            $videoCallUrl = "https://cal.com/beechat-demo/15min";
        }

        $stmt = $pdo->prepare("INSERT INTO tickets (tenant_id, lead_id, tracking_id, subject, status, video_call_type, video_call_url, video_call_allowed) VALUES (?, ?, ?, ?, 'open', ?, ?, ?)");
        $videoCallAllowed = 1;
        $stmt->execute([$tenantId, $leadId, $trackingId, $subject, $videoCallType, $videoCallUrl, $videoCallAllowed]);
        $ticketId = $pdo->lastInsertId();

        // Add Initial Message
        $stmt = $pdo->prepare("INSERT INTO ticket_replies (ticket_id, user_id, message) VALUES (?, ?, ?)");
        $stmt->execute([$ticketId, $userId, $message]);

        // If video call is requested, insert system reply to notify visitor in the replies feed
        if ($videoCallType !== 'none') {
            $sysMsg = $videoCallType === 'instant' 
                ? "🎥 Instant video call requested! Join here: " . $videoCallUrl 
                : "📅 Video call meeting scheduled! Book here: " . $videoCallUrl;
            $stmt = $pdo->prepare("INSERT INTO ticket_replies (ticket_id, user_id, message) VALUES (?, ?, ?)");
            $stmt->execute([$ticketId, $userId, $sysMsg]);
        }

        $pdo->commit();

        // Trigger Notification
        triggerNotification($tenantId, 'new_ticket', 'New Internal Ticket Raised', "Ticket #$trackingId: $subject", "/dashboard/tickets", ['ticket' => $trackingId, 'skip_user' => $userId]);

        // Send Notification
        require_once 'mail_service.php';
        $mail = new MailService($pdo);
        $trackingLink = getFrontendBaseUrl() . "/ticket/" . $trackingId;
        $mail->queue($visitorEmail, 'ticket_created', [
            'subject' => $subject,
            'tracking_id' => $trackingId,
            'tracking_link' => $trackingLink
        ]);

        echo json_encode(["success" => true, "tracking_id" => $trackingId]);
        exit;
    }

    if ($action === 'update_status') {
        $ticketId = $data['ticket_id'] ?? null;
        $status   = $data['status'] ?? 'open';

        if (!$ticketId) exit(json_encode(["error" => "Ticket ID required"]));

        // Verify ownership and get ticket/lead details
        $stmt = $pdo->prepare("
            SELECT t.id, t.tracking_id, t.subject, t.status, l.details 
            FROM tickets t
            LEFT JOIN leads l ON t.lead_id = l.id
            WHERE t.id = ? AND t.tenant_id = ?
        ");
        $stmt->execute([$ticketId, $tenantId]);
        $ticket = $stmt->fetch();

        if (!$ticket) exit(json_encode(["error" => "Ticket not found"]));

        // Update status
        $stmt = $pdo->prepare("UPDATE tickets SET status = ? WHERE id = ?");
        $stmt->execute([$status, $ticketId]);

        // Get visitor email if exists
        $email = null;
        if (!empty($ticket['details'])) {
            $details = json_decode($ticket['details'], true);
            if (is_array($details) && !empty($details['email'])) {
                $email = $details['email'];
            }
        }

        if (!empty($email)) {
            require_once 'mail_service.php';
            $mail = new MailService($pdo);

            // Auto-seed template if missing
            $tplStmt = $pdo->prepare("SELECT id FROM email_templates WHERE name = ?");
            $tplStmt->execute(['ticket_status_changed']);
            if (!$tplStmt->fetch()) {
                $insertTpl = $pdo->prepare("INSERT IGNORE INTO email_templates (name, subject, body) VALUES (?, ?, ?)");
                $insertTpl->execute([
                    'ticket_status_changed',
                    'Ticket #{tracking_id} Status Updated: {status}',
                    "Hello,\n\nThe status of your support ticket (Subject: \"{subject}\") has been updated to: {status}.\n\nYou can view the ticket details and communicate with our agents at:\n\n{tracking_link}\n\nTicket ID: {tracking_id}\n\nThank you,\nThe Bee Chat Team"
                ]);
            }

            $trackingLink = getFrontendBaseUrl() . "/ticket/" . $ticket['tracking_id'];
            $mail->queue($email, 'ticket_status_changed', [
                'subject' => $ticket['subject'],
                'tracking_id' => $ticket['tracking_id'],
                'tracking_link' => $trackingLink,
                'status' => ucfirst($status)
            ]);
        }

        echo json_encode(["success" => true, "status" => $status]);
        exit;
    }

    if ($action === 'initiate_video') {
        $ticketId = $data['ticket_id'] ?? null;
        $videoCallType = $data['video_call_type'] ?? 'instant';
        
        if (!$ticketId) exit(json_encode(["error" => "Ticket ID required"]));

        // Verify ownership and get ticket details
        $stmt = $pdo->prepare("SELECT tracking_id, subject FROM tickets WHERE id = ? AND tenant_id = ?");
        $stmt->execute([$ticketId, $tenantId]);
        $ticket = $stmt->fetch();
        if (!$ticket) exit(json_encode(["error" => "Ticket not found"]));

        $trackingId = $ticket['tracking_id'];
        
        $videoCallUrl = null;
        $sysMsg = "";
        if ($videoCallType === 'instant') {
            $videoCallUrl = getJitsiMeetingUrl($pdo, $trackingId);
            $sysMsg = "🎥 Instant meeting initiated! Click to join video call: " . $videoCallUrl;
        } else {
            $videoCallUrl = "https://cal.com/beechat-demo/15min";
            $sysMsg = "📅 Video call meeting scheduled! Book here: " . $videoCallUrl;
        }

        // Update ticket
        $stmt = $pdo->prepare("UPDATE tickets SET video_call_type = ?, video_call_url = ? WHERE id = ?");
        $stmt->execute([$videoCallType, $videoCallUrl, $ticketId]);

        // Insert system reply to notify visitor in the replies feed
        $stmt = $pdo->prepare("INSERT INTO ticket_replies (ticket_id, user_id, message, is_private) VALUES (?, ?, ?, 0)");
        $stmt->execute([$ticketId, $userId, $sysMsg]);

        // Notify visitor via Socket.IO if online
        $stmt = $pdo->prepare("SELECT l.session_id FROM tickets t JOIN leads l ON t.lead_id = l.id WHERE t.id = ?");
        $stmt->execute([$ticketId]);
        $tLead = $stmt->fetch();
        if ($tLead) {
            $payload = json_encode([
                'sessionId' => $tLead['session_id'],
                'type' => 'ticket_reply',
                'data' => [
                    'ticketId' => $ticketId,
                    'trackingId' => $trackingId,
                    'message' => $sysMsg
                ]
            ]);
            $ch = curl_init("http://localhost:3000/notify-visitor");
            curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
            curl_setopt($ch, CURLOPT_POST, true);
            curl_setopt($ch, CURLOPT_POSTFIELDS, $payload);
            curl_setopt($ch, CURLOPT_HTTPHEADER, ['Content-Type: application/json']);
            curl_setopt($ch, CURLOPT_TIMEOUT, 2);
            curl_exec($ch);
            curl_close($ch);
        }

        echo json_encode(["success" => true, "video_call_url" => $videoCallUrl]);
        exit;
    }


} catch (Exception $e) {
    http_response_code(500);
    echo json_encode(["error" => $e->getMessage()]);
}
?>
