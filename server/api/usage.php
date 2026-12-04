<?php
// server/api/usage.php — monthly AI conversation usage per tenant
//
// An "AI conversation" is a chat (lead) that received at least one AI reply
// during the current calendar month. The limit comes from
// plans.max_chats_per_month; 0 or NULL means unlimited.

if (!function_exists('getAiConversationUsage')) {
    function getAiConversationUsage(PDO $pdo, $tenantId) {
        $limit = 0;
        try {
            $stmt = $pdo->prepare("SELECT p.max_chats_per_month FROM tenants t JOIN plans p ON t.plan_id = p.id WHERE t.id = ?");
            $stmt->execute([$tenantId]);
            $limit = (int)$stmt->fetchColumn();
        } catch (Exception $e) {
            $limit = 0; // column/plan missing: treat as unlimited rather than blocking chats
        }

        $stmt = $pdo->prepare("
            SELECT COUNT(DISTINCT m.lead_id)
            FROM messages m
            JOIN leads l ON l.id = m.lead_id
            WHERE l.tenant_id = ?
              AND m.agent_name = 'AI Bot'
              AND m.created_at >= DATE_FORMAT(NOW(), '%Y-%m-01')
        ");
        $stmt->execute([$tenantId]);
        $used = (int)$stmt->fetchColumn();

        return ['used' => $used, 'limit' => $limit];
    }
}

if (!function_exists('tenantPlanAllowsAi')) {
    // True when the tenant's plan includes AI replies (plans.ai_enabled = 1).
    // The platform owner's own tenant (has a superadmin user) always has AI.
    // No plan assigned = Free tier = no AI.
    function tenantPlanAllowsAi(PDO $pdo, $tenantId) {
        $stmt = $pdo->prepare("SELECT 1 FROM users WHERE tenant_id = ? AND is_superadmin = 1 LIMIT 1");
        $stmt->execute([$tenantId]);
        if ($stmt->fetchColumn()) {
            return true;
        }
        $stmt = $pdo->prepare("SELECT p.ai_enabled FROM tenants t JOIN plans p ON t.plan_id = p.id WHERE t.id = ?");
        $stmt->execute([$tenantId]);
        if ((int)$stmt->fetchColumn() === 1) {
            return true;
        }
        // Free plan: AI only while the account's AI trial is running.
        $trial = getAiTrialStatus($pdo, $tenantId);
        return $trial !== null && $trial['active'];
    }
}

// ── AI trial for new Free accounts ───────────────────────────────────────
// New accounts get AI replies for N days or N AI replies, whichever ends first.
// SuperAdmin settings (platform_settings): ai_trial_enabled (1/0, default 1),
// ai_trial_days (default 14), ai_trial_replies (default 50). Turning the switch
// off stops all running trials at once. Accounts created before this feature
// have no trial start date, so nothing changes for them.

if (!function_exists('ensureAiTrialColumn')) {
    function ensureAiTrialColumn(PDO $pdo) {
        static $done = false;
        if ($done) return;
        $done = true;
        try {
            $cols = $pdo->query("SHOW COLUMNS FROM tenants LIKE 'ai_trial_started_at'")->fetchAll();
            if (empty($cols)) {
                $pdo->exec("ALTER TABLE tenants ADD COLUMN ai_trial_started_at DATETIME NULL");
            }
        } catch (Exception $e) {
            error_log('ai trial column: ' . $e->getMessage());
        }
    }
}

if (!function_exists('getAiTrialSettings')) {
    function getAiTrialSettings(PDO $pdo) {
        $cfg = ['enabled' => true, 'days' => 14, 'replies' => 50];
        try {
            $rows = $pdo->query("SELECT setting_key, setting_value FROM platform_settings
                                 WHERE setting_key IN ('ai_trial_enabled','ai_trial_days','ai_trial_replies')")
                        ->fetchAll(PDO::FETCH_KEY_PAIR);
            if (isset($rows['ai_trial_enabled']) && $rows['ai_trial_enabled'] !== '') $cfg['enabled'] = (int)$rows['ai_trial_enabled'] === 1;
            if (isset($rows['ai_trial_days']) && $rows['ai_trial_days'] !== '') $cfg['days'] = max(0, (int)$rows['ai_trial_days']);
            if (isset($rows['ai_trial_replies']) && $rows['ai_trial_replies'] !== '') $cfg['replies'] = max(0, (int)$rows['ai_trial_replies']);
        } catch (Exception $e) {
            // no settings table yet: defaults
        }
        return $cfg;
    }
}

if (!function_exists('startAiTrialForTenant')) {
    // Call right after a new account (tenant) is created.
    function startAiTrialForTenant(PDO $pdo, $tenantId) {
        $cfg = getAiTrialSettings($pdo);
        if (!$cfg['enabled'] || $cfg['days'] <= 0 || $cfg['replies'] <= 0) return;
        ensureAiTrialColumn($pdo);
        try {
            $pdo->prepare("UPDATE tenants SET ai_trial_started_at = NOW() WHERE id = ? AND ai_trial_started_at IS NULL")
                ->execute([$tenantId]);
        } catch (Exception $e) {
            error_log('start ai trial: ' . $e->getMessage());
        }
    }
}

if (!function_exists('getAiTrialStatus')) {
    // null = this account never had a trial; otherwise the trial's state.
    function getAiTrialStatus(PDO $pdo, $tenantId) {
        ensureAiTrialColumn($pdo);
        try {
            $stmt = $pdo->prepare("SELECT ai_trial_started_at FROM tenants WHERE id = ?");
            $stmt->execute([$tenantId]);
            $started = $stmt->fetchColumn();
        } catch (Exception $e) {
            return null;
        }
        if (!$started) return null;

        $cfg = getAiTrialSettings($pdo);
        // Use the database clock for both ends (PHP and MySQL time zones can differ).
        $t = $pdo->prepare("SELECT TIMESTAMPDIFF(SECOND, NOW(), ? + INTERVAL ? DAY)");
        $t->execute([$started, $cfg['days']]);
        $secondsLeft = (int)$t->fetchColumn();
        $endsTs = time() + $secondsLeft;
        $stmt = $pdo->prepare("SELECT COUNT(*) FROM messages m JOIN leads l ON l.id = m.lead_id
                               WHERE l.tenant_id = ? AND m.agent_name = 'AI Bot' AND m.created_at >= ?");
        $stmt->execute([$tenantId, $started]);
        $used = (int)$stmt->fetchColumn();

        $active = $cfg['enabled'] && $secondsLeft > 0 && $used < $cfg['replies'];
        return [
            'active' => $active,
            'ends_at' => date('c', $endsTs),
            'days_left' => max(0, (int)ceil($secondsLeft / 86400)),
            'replies_used' => $used,
            'replies_limit' => $cfg['replies'],
            'reason_ended' => $active ? null : (!$cfg['enabled'] ? 'disabled' : ($used >= $cfg['replies'] ? 'replies' : 'time')),
        ];
    }
}

if (!function_exists('aiLimitAllowsLead')) {
    // True when the AI may answer this lead: unlimited plan, under the limit,
    // or the lead already had an AI reply this month (never cut a chat mid-way).
    function aiLimitAllowsLead(PDO $pdo, $tenantId, $leadId) {
        $usage = getAiConversationUsage($pdo, $tenantId);
        if ($usage['limit'] <= 0 || $usage['used'] < $usage['limit']) {
            return true;
        }
        $stmt = $pdo->prepare("SELECT 1 FROM messages WHERE lead_id = ? AND agent_name = 'AI Bot' AND created_at >= DATE_FORMAT(NOW(), '%Y-%m-01') LIMIT 1");
        $stmt->execute([$leadId]);
        return (bool)$stmt->fetchColumn();
    }
}
?>
