<?php
/**
 * Read-only, server-paginated reward-delivery table helpers. The caller must
 * enforce superadmin access and CSRF for DataTables requests. Sort expressions
 * are selected exclusively from the fixed lists below, never from request text.
 */
function reward_delivery_table_status_sql($value)
{
    return "CASE $value WHEN 'delivered' THEN 'Delivered' WHEN 'in_process' THEN 'In process' "
        . "WHEN 'not_delivered' THEN 'Not delivered' ELSE 'Status unavailable' END";
}

function reward_delivery_table_columns($view, $ready)
{
    if ($view === 'history') {
        return [
            ['changed', 'Changed at', 'e.created_at'],
            ['member', 'Member', 'e.member_username'],
            ['reward', 'Reward', 'e.reward_title'],
            ['member_points', 'Points at change', 'e.member_points'],
            ['delivery', 'Recorded status', reward_delivery_table_status_sql('e.status')],
            ['admin', 'Superadmin', 'e.admin_name'],
            ['action', 'Correction', null],
        ];
    }
    $delivery = $ready ? "COALESCE(d.status,'not_delivered')" : "'unavailable'";
    return [
        ['member_id', 'Member ID', 'u.username'],
        ['member', 'Member', 'u.full_name'],
        ['reward', 'Reward', 'r.reward_title'],
        ['member_points', 'Matching points', 'u.reward_points'],
        ['required_points', 'Required', 'r.points'],
        ['delivery', 'Delivery', reward_delivery_table_status_sql($delivery)],
        ['updated', 'Last updated', $ready ? 'd.updated_at' : null],
        ['action', 'Action', null],
    ];
}

/** Returns an approved column key or an empty string for the default order. */
function reward_delivery_table_sort_key($columns, $key)
{
    foreach ($columns as $column) {
        if ($column[0] === $key && $column[2] !== null) { return $key; }
    }
    return '';
}

/** Query both total counts and a bounded page without loading all pairs. */
function reward_delivery_table_query($view, $ready, $search, $rewardFilter, $statusFilter, $globalSearch, $sortKey, $direction, $offset, $limit, $clampPage = false)
{
    $limit = max(1, min(100, (int)$limit));
    $offset = max(0, min(2147483647, (int)$offset));
    if (!$ready) { $statusFilter = 'all'; }
    if ($view === 'history' && !$ready) {
        return ['total' => 0, 'filtered' => 0, 'rows' => [], 'offset' => 0];
    }
    $params = [];
    if ($view === 'eligible') {
        $from = ' FROM award_rewards r JOIN users u ON u.reward_points >= r.points';
        if ($ready) { $from .= ' LEFT JOIN reward_delivery_status d ON d.reward_id=r.id AND d.user_id=u.id'; }
        $where = " WHERE r.status='active' AND r.points>0";
        if ($rewardFilter) { $where .= ' AND r.id=?'; $params[] = (int)$rewardFilter; }
        if ($search !== '') {
            $where .= ' AND (u.username LIKE ? OR u.full_name LIKE ? OR r.reward_title LIKE ?)';
            for ($i = 0; $i < 3; $i++) { $params[] = '%' . $search . '%'; }
        }
        if ($statusFilter === 'delivered') { $where .= " AND d.status='delivered'"; }
        if ($statusFilter === 'in_process') { $where .= " AND d.status='in_process'"; }
        if ($statusFilter === 'not_delivered') { $where .= " AND (d.status IS NULL OR d.status='not_delivered')"; }
        $fields = 'u.id AS user_id,u.username,u.full_name,u.status AS account_status,u.reward_points,
                   r.id AS reward_id,r.reward_title,r.points,r.reward_type,r.amount';
        $fields .= $ready ? ",COALESCE(d.status,'not_delivered') AS delivery_status,d.updated_at"
                          : ",'unavailable' AS delivery_status,NULL AS updated_at";
        $statusText = reward_delivery_table_status_sql($ready ? "COALESCE(d.status,'not_delivered')" : "'unavailable'");
        $cashAmount = "CASE WHEN r.reward_type='cash' AND r.amount>0 THEN CAST(r.amount AS CHAR) ELSE '' END";
        $numericSearchFields = ['CAST(u.reward_points AS CHAR)', 'CAST(r.points AS CHAR)', $cashAmount];
        $currencySearchField = $cashAmount;
        $searchFields = ['u.username', 'u.full_name', "CASE WHEN u.status='blocked' THEN 'Blocked' ELSE '' END",
            'r.reward_title', "CASE WHEN r.reward_type='cash' AND r.amount>0 THEN CONCAT('Fund: ₹',FORMAT(r.amount,2)) ELSE '' END",
            'CAST(u.reward_points AS CHAR)', "CONCAT(FORMAT(u.reward_points,0),' pts')", 'CAST(r.points AS CHAR)',
            "CONCAT(FORMAT(r.points,0),' pts')", $cashAmount, $statusText];
        if ($ready) { $searchFields[] = "COALESCE(DATE_FORMAT(d.updated_at,'%d %b %Y, %h:%i %p'),'')"; }
    } else {
        $from = ' FROM reward_delivery_events e LEFT JOIN reward_delivery_status d ON d.last_event_id=e.id';
        $where = ' WHERE 1=1';
        if ($search !== '') {
            $where .= ' AND (e.member_username LIKE ? OR e.member_name LIKE ? OR e.reward_title LIKE ? OR e.admin_username LIKE ?)';
            for ($i = 0; $i < 4; $i++) { $params[] = '%' . $search . '%'; }
        }
        if ($statusFilter !== 'all') { $where .= ' AND e.status=?'; $params[] = $statusFilter; }
        $fields = 'e.*,d.last_event_id AS current_event_id';
        $numericSearchFields = ['CAST(e.member_points AS CHAR)', 'CAST(e.required_points AS CHAR)'];
        $currencySearchField = null;
        $searchFields = ['e.member_username', 'e.member_name', 'e.reward_title', 'e.admin_username', 'e.admin_name',
            'CAST(e.member_points AS CHAR)', "CONCAT(FORMAT(e.member_points,0),' pts')", 'CAST(e.required_points AS CHAR)',
            "CONCAT(FORMAT(e.required_points,0),' pts required')", reward_delivery_table_status_sql('e.status'),
            "DATE_FORMAT(e.created_at,'%d %b %Y, %h:%i %p')"];
    }
    $total = (int)q_val('SELECT COUNT(*)' . $from . $where, $params);
    $globalSearch = trim((string)$globalSearch);
    if ($globalSearch !== '') {
        // DataTables' global search matches each word, but treats SQL wildcard
        // characters as literal input. Bound parameters prevent SQL injection.
        $terms = preg_split('/\s+/u', $globalSearch, 6);
        if ($terms === false) { $terms = [$globalSearch]; }
        foreach ($terms as $term) {
            if ($term === '') { continue; }
            $pattern = '%' . str_replace(['!', '%', '_'], ['!!', '!%', '!_'], $term) . '%';
            $parts = [];
            foreach ($searchFields as $field) { $parts[] = "$field LIKE ? ESCAPE '!'"; $params[] = $pattern; }
            // Match the displayed Indian-grouped amounts (e.g. ₹1,23,456.78)
            // against their unformatted numeric values as well. A currency
            // symbol limits this alternative to the visible cash-fund column.
            $number = str_replace([',', '₹'], '', $term);
            if ($number !== $term && preg_match('/^\d+(?:\.\d+)?$/D', $number)) {
                $numberFields = strpos($term, '₹') !== false ? ($currencySearchField ? [$currencySearchField] : []) : $numericSearchFields;
                foreach ($numberFields as $field) { $parts[] = "$field LIKE ? ESCAPE '!'"; $params[] = '%' . $number . '%'; }
            }
            $where .= ' AND (' . implode(' OR ', $parts) . ')';
        }
    }
    $filtered = $globalSearch === '' ? $total : (int)q_val('SELECT COUNT(*)' . $from . $where, $params);
    if ($clampPage) { $offset = min($offset, max(0, (int)(ceil($filtered / $limit) - 1)) * $limit); }
    $columns = reward_delivery_table_columns($view, $ready);
    $sortKey = reward_delivery_table_sort_key($columns, $sortKey);
    $direction = strtolower((string)$direction) === 'desc' ? 'DESC' : 'ASC';
    $order = $view === 'history' ? 'e.id DESC' : 'u.reward_points DESC,u.id ASC,r.points ASC,r.sort_order ASC,r.id ASC';
    if ($sortKey !== '') {
        foreach ($columns as $column) {
            if ($column[0] === $sortKey) {
                $order = $column[2] . ' ' . $direction . ($view === 'history' ? ',e.id DESC' : ',u.id ASC,r.id ASC');
                break;
            }
        }
    }
    $rows = q_all('SELECT ' . $fields . $from . $where . " ORDER BY $order LIMIT $limit OFFSET $offset", $params);
    return ['total' => $total, 'filtered' => $filtered, 'rows' => $rows, 'offset' => $offset];
}

/** Compact, explicit-submit action control; still works without JavaScript. */
function reward_delivery_table_action($view, $row, $ready, $returnUrl)
{
    if (!$ready) { return '—'; }
    $status = $view === 'history' ? $row['status'] : $row['delivery_status'];
    if (!in_array($status, ['delivered', 'in_process', 'not_delivered'], true)) { return '—'; }
    if ($view === 'history' && (empty($row['current_event_id']) || $status === 'not_delivered')) { return '—'; }
    $userId = (int)$row['user_id'];
    $rewardId = (int)$row['reward_id'];
    $member = $view === 'history' ? $row['member_username'] : $row['username'];
    $title = $row['reward_title'];
    $choices = $view === 'eligible' || $status === 'delivered'
        ? ['delivered', 'in_process', 'not_delivered'] : ['in_process', 'not_delivered'];
    $name = $member . ', ' . $title;
    $html = '<form class="reward-delivery-actions" method="post" action="' . e($returnUrl)
        . '" onsubmit="return confirm(\'Record this delivery status change? This does not make or reverse a payment.\')">'
        . csrf_field() . '<input type="hidden" name="action" value="set_delivery">'
        . '<input type="hidden" name="user_id" value="' . $userId . '">'
        . '<input type="hidden" name="reward_id" value="' . $rewardId . '">'
        . '<select class="form-control reward-delivery-select" name="delivery_status" required aria-label="' . e('Delivery action for ' . $name) . '">'
        . '<option value="" selected>Select action</option>';
    foreach ($choices as $choice) {
        $current = $choice === $status;
        $label = reward_delivery_label($choice) . ($current ? ' (current)' : '');
        $html .= '<option value="' . e($choice) . '"' . ($current ? ' disabled' : '') . '>' . e($label) . '</option>';
    }
    return $html . '</select><button class="btn btn-primary btn-sm" type="submit" aria-label="'
        . e('Save delivery action for ' . $name) . '">Save</button></form>';
}

/** Render escaped HTML for both the initial page and DataTables JSON. */
function reward_delivery_table_render_row($view, $row, $ready, $returnUrl)
{
    $types = ['delivered' => 'success', 'in_process' => 'warning', 'not_delivered' => 'danger'];
    if ($view === 'history') {
        $status = $row['status'];
        return [
            'DT_RowAttr' => ['data-delivery-event' => (string)(int)$row['id']],
            'changed' => e(dmy($row['created_at'], true)),
            'member' => e($row['member_username']) . '<br><small>' . e($row['member_name']) . '</small>',
            'reward' => e($row['reward_title']) . ' <small>(' . number_format((int)$row['required_points']) . ' pts required)</small>',
            'member_points' => number_format((int)$row['member_points']) . ' pts',
            'delivery' => badge(reward_delivery_label($status), $types[$status] ?? 'secondary'),
            'admin' => e($row['admin_name']) . '<br><small>' . e($row['admin_username']) . '</small>',
            'action' => reward_delivery_table_action($view, $row, $ready, $returnUrl),
        ];
    }
    $status = $row['delivery_status'];
    $title = e($row['reward_title']);
    if ($row['reward_type'] === 'cash' && (float)$row['amount'] > 0) {
        $title .= '<br><small>Fund: ' . e(money_txt($row['amount'])) . '</small>';
    }
    return [
        'DT_RowAttr' => ['data-delivery-user' => (string)(int)$row['user_id'], 'data-delivery-reward' => (string)(int)$row['reward_id']],
        'member_id' => '<a href="user_view.php?id=' . (int)$row['user_id'] . '">' . e($row['username']) . '</a>',
        'member' => e($row['full_name']) . ($row['account_status'] === 'blocked' ? ' ' . badge('Blocked', 'danger') : ''),
        'reward' => $title,
        'member_points' => number_format((int)$row['reward_points']) . ' pts',
        'required_points' => number_format((int)$row['points']) . ' pts',
        'delivery' => badge(reward_delivery_label($status), $types[$status] ?? 'secondary'),
        'updated' => e(dmy($row['updated_at'], true)),
        'action' => reward_delivery_table_action($view, $row, $ready, $returnUrl),
    ];
}
