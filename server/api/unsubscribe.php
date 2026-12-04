<?php
// server/api/unsubscribe.php — one-click unsubscribe from onboarding emails (signed link).
require_once 'config.php';
require_once 'install_reminder.php';

header('Content-Type: text/html; charset=utf-8');
$tenantId = (int)($_GET['t'] ?? 0);
$sig = (string)($_GET['s'] ?? '');

$ok = $tenantId > 0 && hash_equals(installReminderSignature($tenantId), $sig);
if ($ok) {
    ensureInstallReminderColumns($pdo);
    $pdo->prepare("UPDATE tenants SET onboarding_emails_opt_out = 1 WHERE id = ?")->execute([$tenantId]);
}
http_response_code($ok ? 200 : 400);
echo '<!doctype html><meta name="viewport" content="width=device-width,initial-scale=1"><title>Unsubscribe</title>'
   . '<p style="font-family:sans-serif;padding:40px;max-width:520px">'
   . ($ok ? "You're unsubscribed. We won't send you any more setup emails."
          : 'This unsubscribe link is not valid. Please reply to the email and we will remove you.')
   . '</p>';
