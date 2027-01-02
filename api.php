<?php
/** Small public AJAX endpoints (sponsor lookup). */
require_once __DIR__ . '/includes/init.php';

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: private, no-store, max-age=0');
header('Vary: Cookie');

$action = get_str('action');

if ($action === 'sponsor') {
    $sid = strtoupper(get_str('sid'));
    $user = find_user($sid);
    if ($user && $user['status'] === 'active') {
        // Public referral forms can validate an ID without disclosing a
        // member's name (or turning a numeric ID/email into a username).
        // Only an active superadmin may receive relationship identities.
        $result = ['found' => true];
        $superadmin = current_admin('superadmin');
        if ($superadmin && $superadmin['status'] === 'active') {
            $result['name'] = $user['full_name'] . ' (' . $user['username'] . ')';
        }
        echo json_encode($result);
    } else {
        echo json_encode(['found' => false]);
    }
    exit;
}

http_response_code(404);
echo json_encode(['error' => 'Unknown action']);
