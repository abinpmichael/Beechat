<?php
// server/api/install_reminder.php
// One onboarding email to accounts that signed up 24h+ ago and still have no chat
// on any widget (so the widget is probably not installed). Run from worker.php.
//
// OFF by default: SuperAdmin > platform setting install_reminder_enabled = 1.
// CASL: this is an onboarding message about the service the person signed up for,
// sent once, with the sender's name, postal address (platform setting
// company_address) and a one-click unsubscribe. Without an address nothing is sent.
// Only accounts created after this feature went live are eligible (their
// install_reminder_eligible flag is set at sign-up), never existing ones.

if (!function_exists('ensureInstallReminderColumns')) {
    function ensureInstallReminderColumns(PDO $pdo) {
        static $done = false;
        if ($done) return;
        $done = true;
        $cols = [
            'install_reminder_eligible' => 'TINYINT(1) NOT NULL DEFAULT 0',
            'install_reminder_sent_at' => 'DATETIME NULL',
            'onboarding_emails_opt_out' => 'TINYINT(1) NOT NULL DEFAULT 0',
        ];
        foreach ($cols as $name => $def) {
            try {
                if (empty($pdo->query("SHOW COLUMNS FROM tenants LIKE '$name'")->fetchAll())) {
                    $pdo->exec("ALTER TABLE tenants ADD COLUMN $name $def");
                }
            } catch (Exception $e) {
                error_log("install reminder column $name: " . $e->getMessage());
            }
        }
    }
}

if (!function_exists('markInstallReminderEligible')) {
    // Call right after a new account is created (outside any transaction).
    function markInstallReminderEligible(PDO $pdo, $tenantId) {
        ensureInstallReminderColumns($pdo);
        try {
            $pdo->prepare("UPDATE tenants SET install_reminder_eligible = 1 WHERE id = ?")->execute([$tenantId]);
        } catch (Exception $e) {
            error_log('install reminder eligible: ' . $e->getMessage());
        }
    }
}

if (!function_exists('installReminderSignature')) {
    function installReminderSignature($tenantId) {
        $secret = function_exists('getAuthSecret') ? getAuthSecret() : 'beechat';
        return hash_hmac('sha256', 'unsubscribe-onboarding:' . (int)$tenantId, $secret);
    }
}

if (!function_exists('runInstallReminders')) {
    // Returns how many reminders were queued.
    function runInstallReminders(PDO $pdo, $limit = 20) {
        $settings = $pdo->query("SELECT setting_key, setting_value FROM platform_settings
                                 WHERE setting_key IN ('install_reminder_enabled','company_address','platform_name')")
                        ->fetchAll(PDO::FETCH_KEY_PAIR);
        if ((int)($settings['install_reminder_enabled'] ?? 0) !== 1) return 0;
        $address = trim((string)($settings['company_address'] ?? ''));
        if ($address === '') {
            error_log('install reminder: company_address not set, nothing sent (CASL needs a postal address)');
            return 0;
        }
        $brand = trim((string)($settings['platform_name'] ?? '')) ?: 'BeeChat';

        ensureInstallReminderColumns($pdo);
        $stmt = $pdo->prepare("
            SELECT t.id, u.email, u.name
            FROM tenants t
            JOIN users u ON u.tenant_id = t.id AND u.role = 'admin'
            WHERE t.install_reminder_eligible = 1
              AND t.install_reminder_sent_at IS NULL
              AND t.onboarding_emails_opt_out = 0
              AND t.created_at <= NOW() - INTERVAL 24 HOUR
              AND t.created_at >= NOW() - INTERVAL 14 DAY
              AND NOT EXISTS (SELECT 1 FROM leads l WHERE l.tenant_id = t.id)
              AND NOT EXISTS (SELECT 1 FROM users s WHERE s.tenant_id = t.id AND s.is_superadmin = 1)
            GROUP BY t.id
            LIMIT " . (int)$limit);
        $stmt->execute();
        $rows = $stmt->fetchAll();

        $base = function_exists('getFrontendBaseUrl') ? getFrontendBaseUrl() : 'https://www.beechat.online';
        $apiBase = rtrim($base, '/') . '/server/api';
        $queued = 0;
        foreach ($rows as $r) {
            // Mark first so a failure can never send twice.
            $mark = $pdo->prepare("UPDATE tenants SET install_reminder_sent_at = NOW() WHERE id = ? AND install_reminder_sent_at IS NULL");
            $mark->execute([$r['id']]);
            if ($mark->rowCount() === 0) continue;

            $name = htmlspecialchars($r['name'] ?: 'there', ENT_QUOTES, 'UTF-8');
            $unsub = $apiBase . '/unsubscribe.php?t=' . (int)$r['id'] . '&s=' . installReminderSignature($r['id']);
            $dash = rtrim($base, '/') . '/dashboard';
            $b = htmlspecialchars($brand, ENT_QUOTES, 'UTF-8');
            $subject = "Your $brand chat widget isn't live yet";
            $body = "<p>Hi $name,</p>"
                . "<p>You created a $b account yesterday, but no chats have come in yet, so the widget may not be on your website.</p>"
                . "<p>It takes about two minutes: open your dashboard, copy the install code and paste it before &lt;/body&gt; on your site. "
                . "There are step-by-step guides for WordPress, Shopify and Blogger.</p>"
                . "<p><a href=\"$dash\">Open my dashboard</a></p>"
                . "<p>Reply to this email if you get stuck and we'll help.</p>"
                . "<hr><p style=\"font-size:12px;color:#666\">You're getting this one-time setup email because you signed up for $b. "
                . "$b, " . htmlspecialchars($address, ENT_QUOTES, 'UTF-8') . ". "
                . "<a href=\"$unsub\">Unsubscribe from setup emails</a>.</p>";
            $pdo->prepare("INSERT INTO email_queue (recipient, subject, body) VALUES (?, ?, ?)")
                ->execute([$r['email'], $subject, $body]);
            $queued++;
        }
        return $queued;
    }
}
