<?php
/**
 * Superadmin-confirmed delivery records for point rewards. These records do
 * not create commissions, debit/credit wallets, or transfer cash. A change to
 * the current status and its immutable history row commit in one transaction.
 */
require_once __DIR__ . '/reward_delivery_upgrade.php';

/** Human-readable labels shared by the member and superadmin panels. */
function reward_delivery_label($status)
{
    $labels = ['delivered' => 'Delivered', 'in_process' => 'In process', 'not_delivered' => 'Not delivered'];
    return $labels[$status] ?? 'Status unavailable';
}

/** Fail closed if storage is missing, incompatible, or nontransactional. */
function reward_delivery_storage_ready()
{
    static $ready = null;
    if ($ready !== null) { return $ready; }
    $ready = false;
    $required = [
        'users' => ['id', 'username', 'full_name', 'reward_points'],
        'award_rewards' => ['id', 'points', 'reward_title', 'reward_type', 'amount', 'status'],
        'reward_delivery_events' => ['id', 'user_id', 'reward_id', 'status', 'member_username', 'member_name',
            'reward_title', 'required_points', 'member_points', 'admin_id', 'admin_username', 'admin_name', 'created_at'],
        'reward_delivery_status' => ['user_id', 'reward_id', 'status', 'updated_by', 'updated_at', 'last_event_id'],
    ];
    $names = array_keys($required);
    $engines = q_all("SELECT TABLE_NAME, ENGINE FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE()
                      AND TABLE_NAME IN ('users','award_rewards','reward_delivery_events','reward_delivery_status')");
    $engineMap = [];
    foreach ($engines as $row) { $engineMap[$row['TABLE_NAME']] = strtoupper((string)$row['ENGINE']); }
    foreach ($names as $name) {
        if (($engineMap[$name] ?? '') !== 'INNODB') { return false; }
    }
    $columns = q_all("SELECT TABLE_NAME,COLUMN_NAME FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=DATABASE()
                      AND TABLE_NAME IN ('users','award_rewards','reward_delivery_events','reward_delivery_status')");
    $columnMap = [];
    foreach ($columns as $row) { $columnMap[$row['TABLE_NAME']][$row['COLUMN_NAME']] = true; }
    foreach ($required as $table => $fields) {
        foreach ($fields as $field) {
            if (empty($columnMap[$table][$field])) { return false; }
        }
    }
    // An old or partially upgraded enum cannot safely record all three states.
    if (reward_delivery_1858_needs_upgrade()) { return false; }
    $primary = q_all("SELECT COLUMN_NAME FROM information_schema.STATISTICS
                      WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='reward_delivery_status' AND INDEX_NAME='PRIMARY'
                      ORDER BY SEQ_IN_INDEX");
    if (array_column($primary, 'COLUMN_NAME') !== ['user_id', 'reward_id']) { return false; }
    $eventPrimary = q_all("SELECT COLUMN_NAME FROM information_schema.STATISTICS
                           WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='reward_delivery_events' AND INDEX_NAME='PRIMARY'
                           ORDER BY SEQ_IN_INDEX");
    if (array_column($eventPrimary, 'COLUMN_NAME') !== ['id']) { return false; }
    // The event retains references to both objects. The current status must
    // reference an event for the same member and reward, not an arbitrary ID.
    $foreign = q_all("SELECT TABLE_NAME,COLUMN_NAME,REFERENCED_TABLE_NAME,REFERENCED_COLUMN_NAME
                      FROM information_schema.KEY_COLUMN_USAGE WHERE TABLE_SCHEMA=DATABASE()
                      AND TABLE_NAME IN ('reward_delivery_events','reward_delivery_status')
                      AND REFERENCED_TABLE_NAME IS NOT NULL");
    $links = [];
    foreach ($foreign as $row) {
        $links[$row['TABLE_NAME'] . '.' . $row['COLUMN_NAME'] . '>' . $row['REFERENCED_TABLE_NAME'] . '.' . $row['REFERENCED_COLUMN_NAME']] = true;
    }
    foreach (['reward_delivery_events.user_id>users.id', 'reward_delivery_events.reward_id>award_rewards.id',
              'reward_delivery_status.user_id>reward_delivery_events.user_id',
              'reward_delivery_status.reward_id>reward_delivery_events.reward_id',
              'reward_delivery_status.last_event_id>reward_delivery_events.id'] as $link) {
        if (empty($links[$link])) { return false; }
    }
    return $ready = true;
}

/**
 * Guard deletion/identity changes. An entirely absent feature has no history;
 * a partially installed feature is unknown and must be repaired first.
 */
function reward_delivery_has_history($field, $id)
{
    if (!in_array($field, ['user_id', 'reward_id'], true)) { throw new InvalidArgumentException('Invalid history field.'); }
    if (!reward_delivery_storage_ready()) {
        $tables = (int)q_val("SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE()
                               AND TABLE_NAME IN ('reward_delivery_events','reward_delivery_status')");
        if (!$tables) { return false; }
        throw new RuntimeException('Reward delivery storage is incomplete or incompatible. Repair it before deleting or changing recorded items.');
    }
    return (int)q_val("SELECT COUNT(*) FROM reward_delivery_events WHERE $field=?", [(int)$id]) > 0;
}

/**
 * Change a single member/reward pair. Eligibility is rechecked under locks
 * before delivery or starting processing. A previous delivery may be corrected
 * to in process or not delivered even after eligibility changes; in-process
 * records can likewise be corrected to not delivered. Duplicates are no-ops.
 */
function reward_delivery_set_status($userId, $rewardId, $status, $adminId)
{
    if (!reward_delivery_storage_ready()) {
        return [false, 'Reward delivery storage is unavailable. Review DATABASE_CHANGES_1.8.57.md and DATABASE_CHANGES_1.8.58.md.'];
    }
    $userId = (int)$userId; $rewardId = (int)$rewardId; $adminId = (int)$adminId;
    if ($userId < 1 || $rewardId < 1 || $adminId < 1 || !in_array($status, ['delivered', 'in_process', 'not_delivered'], true)) {
        return [false, 'Invalid reward delivery request.'];
    }
    return db_tx(function () use ($userId, $rewardId, $status, $adminId) {
        // A member lock serializes duplicate and concurrent updates for this pair.
        $member = q_row('SELECT id,username,full_name,reward_points FROM users WHERE id=? FOR UPDATE', [$userId]);
        $reward = q_row('SELECT id,points,reward_title,status FROM award_rewards WHERE id=? FOR UPDATE', [$rewardId]);
        $admin = q_row("SELECT id,username,name FROM admins WHERE id=? AND role='superadmin' AND status='active' FOR UPDATE", [$adminId]);
        if (!$member || !$reward || !$admin) { return [false, 'Member, reward or active superadmin not found.']; }
        $current = q_row('SELECT status FROM reward_delivery_status WHERE user_id=? AND reward_id=? FOR UPDATE', [$userId, $rewardId]);
        $oldStatus = $current ? $current['status'] : 'not_delivered';
        if (!in_array($oldStatus, ['delivered', 'in_process', 'not_delivered'], true)) {
            return [false, 'The recorded reward status is invalid. Inspect delivery storage before making a change.'];
        }
        if ($oldStatus === $status) { return [true, 'The reward is already marked ' . strtolower(reward_delivery_label($status)) . '.']; }
        $eligible = $reward['status'] === 'active' && (int)$reward['points'] > 0
            && (int)$member['reward_points'] >= (int)$reward['points'];
        // Moving an existing delivered record back to processing is a correction,
        // not a new eligibility claim. Starting processing still requires eligibility.
        if (!$eligible && ($status === 'delivered' || ($status === 'in_process' && $oldStatus !== 'delivered'))) {
            return [false, 'This member is no longer eligible for this active reward. No status was changed.'];
        }
        $time = now();
        q('INSERT INTO reward_delivery_events (user_id,reward_id,status,member_username,member_name,reward_title,
              required_points,member_points,admin_id,admin_username,admin_name,created_at) VALUES (?,?,?,?,?,?,?,?,?,?,?,?)',
            [$userId, $rewardId, $status, $member['username'], $member['full_name'], $reward['reward_title'],
             $reward['points'], $member['reward_points'], $adminId, $admin['username'], $admin['name'], $time]);
        $eventId = (int)db()->lastInsertId();
        if ($current) {
            q('UPDATE reward_delivery_status SET status=?,updated_by=?,updated_at=?,last_event_id=? WHERE user_id=? AND reward_id=?',
                [$status, $adminId, $time, $eventId, $userId, $rewardId]);
        } else {
            q('INSERT INTO reward_delivery_status (user_id,reward_id,status,updated_by,updated_at,last_event_id) VALUES (?,?,?,?,?,?)',
                [$userId, $rewardId, $status, $adminId, $time, $eventId]);
        }
        return [true, 'Reward marked ' . strtolower(reward_delivery_label($status)) . '. The change was added to the delivery history.'];
    });
}
