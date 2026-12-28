<?php
/** Bulk sponsor change — select any number of members and change their sponsor. */
require_once __DIR__ . '/../includes/init.php';
$a = require_superadmin();

if (is_post()) {
    verify_csrf();
    $action = post_str('action');
    if ($action === 'change') {
        $ids = array_map('intval', (array)($_POST['user_ids'] ?? []));
        $ids = array_values(array_unique(array_filter($ids)));
        $sponsorName = trim(post_str('sponsor'));
        if (!$ids) {
            flash('error', 'Select at least one member whose sponsor should be changed.');
            redirect('user_sponsor.php');
        }
        if ($sponsorName === '') {
            flash('error', 'Enter the new sponsor (member ID, e.g. YSH100002).');
            redirect('user_sponsor.php');
        }
        $sponsor = find_user($sponsorName);
        if (!$sponsor) {
            flash('error', 'New sponsor "' . $sponsorName . '" was not found.');
            redirect('user_sponsor.php');
        }
        if ($sponsor['status'] !== 'active') {
            flash('error', 'New sponsor ' . $sponsor['username'] . ' is blocked — choose an active member as sponsor.');
            redirect('user_sponsor.php');
        }

        try {
            [$changed, $skipped] = db_tx(function () use ($ids, $sponsor) {
                income_rules_ready(true); // coordinate with orders and reconciliation
                $lockedSponsor = q_row("SELECT * FROM users WHERE id = ? FOR UPDATE", [(int)$sponsor['id']]);
                if (!$lockedSponsor || $lockedSponsor['status'] !== 'active') {
                    throw new RuntimeException('The chosen sponsor is no longer active.');
                }
                $changed = []; $skipped = [];
                foreach ($ids as $id) {
                    $u = q_row("SELECT * FROM users WHERE id = ? FOR UPDATE", [$id]);
                    if (!$u) { $skipped[] = [$id, 'member not found']; continue; }
                    if ((int)$u['id'] === (int)$lockedSponsor['id']) { $skipped[] = [$u['username'], 'the member is the new sponsor']; continue; }
                    if ((int)$u['sponsor_id'] === (int)$lockedSponsor['id']) { $skipped[] = [$u['username'], 'already has this sponsor']; continue; }
                    // Sponsorship is independent of placement, but sponsor cycles are invalid.
                    $sid = (int)$lockedSponsor['id']; $seen = []; $cycle = false;
                    while ($sid > 0) {
                        if ($sid === (int)$u['id'] || isset($seen[$sid])) { $cycle = true; break; }
                        $seen[$sid] = true;
                        $chainRow = q_row("SELECT id, sponsor_id FROM users WHERE id = ?", [$sid]);
                        if (!$chainRow) { $cycle = true; break; }
                        $sid = (int)$chainRow['sponsor_id'];
                    }
                    if ($cycle) { $skipped[] = [$u['username'], 'the change would create or join an invalid sponsor chain']; continue; }
                    q("UPDATE users SET sponsor_id = ? WHERE id = ?", [(int)$lockedSponsor['id'], (int)$u['id']]);
                    $changed[] = $u['username'];
                }
                return [$changed, $skipped];
            });
        } catch (Throwable $ex) {
            error_log('Sponsor change failed: ' . $ex->getMessage());
            flash('error', $ex instanceof PDOException ? 'Sponsor change failed; no changes were saved.' : $ex->getMessage());
            redirect('user_sponsor.php');
        }
        if ($changed) {
            $msg = 'Sponsor changed to ' . $sponsor['username'] . ' for ' . count($changed) . ' member(s): '
                 . implode(', ', $changed) . '. Existing earnings and pending events were not rewritten. '
                 . 'Use the historical income preview if past income should follow the new sponsor.';
            if ($skipped) {
                $parts = [];
                foreach ($skipped as $sk) { $parts[] = $sk[0] . ' (' . $sk[1] . ')'; }
                $msg .= ' Skipped: ' . implode(', ', $parts) . '.';
            }
            flash(count($skipped) ? 'warning' : 'success', $msg);
        } else {
            $parts = [];
            foreach ($skipped as $sk) { $parts[] = $sk[0] . ' (' . $sk[1] . ')'; }
            flash('error', 'No member was changed. ' . ($parts ? 'Skipped: ' . implode(', ', $parts) . '.' : ''));
        }
        redirect('user_sponsor.php');
    }
}

$q = get_str('q');
$where = "u.status != 'deleted'";
$params = [];
if ($q !== '') {
    $where .= " AND (u.username LIKE ? OR u.full_name LIKE ? OR u.mobile LIKE ? OR s.username LIKE ?)";
    array_push($params, "%$q%", "%$q%", "%$q%", "%$q%");
}
$users = q_all(
    "SELECT u.id, u.username, u.full_name, u.mobile, u.status, u.is_active, u.self_bv,
            u.sponsor_id, u.placement_id, u.leg, s.username AS sponsor_name, s.full_name AS sponsor_full
     FROM users u
     LEFT JOIN users s ON s.id = u.sponsor_id
     WHERE $where
     ORDER BY u.id ASC",
    $params
);

$activeKey = 'users';
$pageTitle = 'Change Sponsor';
require __DIR__ . '/_nav.php';
require __DIR__ . '/../includes/dash_header.php';
?>

<form method="post" id="sponsorForm">
    <?= csrf_field() ?>
    <input type="hidden" name="action" value="change">

    <div class="card">
        <div class="card-title">
            🔗 Change Sponsor of Members
            <span class="right"><a class="btn btn-light btn-sm" href="users.php">← All Distributors</a></span>
        </div>
        <p style="font-size:13px;color:var(--ink-soft)">
            Select <b>any number of members</b> below and enter the <b>new sponsor</b> — all selected members will be
            assigned to that sponsor. Their <b>position in the tree does not change</b>.
            Existing earnings and pending events remain with the original sponsor; future qualifying referrals use the sponsor at qualification.
            To change past income using the new sponsor, review the separate <a href="income_recalculate.php">historical income preview</a>.
            For future first pairs, the first-match bonus requires the immediate placement parent to be the direct sponsor at that time.
            Recorded first-match decisions stay with the original relationship; older pending decisions without evidence are held for review.
        </p>
        <div class="filter-form" style="display:flex;gap:10px;align-items:flex-end;flex-wrap:wrap;margin-bottom:14px">
            <div class="form-group" style="margin:0">
                <label>Search member (ID / name / mobile / sponsor)</label>
                <input class="form-control" type="text" name="q" value="<?= e($q) ?>" placeholder="e.g. YSH100002" style="min-width:220px">
            </div>
            <button class="btn btn-light" type="submit" name="search" value="1" onclick="this.form.method='get'">🔍 Search</button>
            <div class="form-group" style="margin:0">
                <label>New sponsor (member ID)</label>
                <input class="form-control" type="text" name="sponsor" value="<?= e(post_str('sponsor')) ?>" placeholder="e.g. YSH100005" required style="min-width:180px">
            </div>
            <button class="btn btn-primary" type="submit"
                    data-confirm="Change the sponsor of ALL selected members? Existing income will not be recalculated automatically.">
                🔗 Change Sponsor of Selected Members
            </button>
        </div>

        <div class="table-wrap">
            <table class="table table-dt">
                <thead>
                    <tr>
                        <th style="width:30px"><input type="checkbox" id="checkAll" title="Select all rows on this page"></th>
                        <th>Member</th><th>Name</th><th>Mobile</th><th>Current Sponsor</th><th>Position</th><th>Status</th><th>Self BV</th>
                    </tr>
                </thead>
                <tbody>
                    <?php foreach ($users as $u): ?>
                    <tr>
                        <td><input type="checkbox" class="row-check" name="user_ids[]" value="<?= (int)$u['id'] ?>"></td>
                        <td><b><?= e($u['username']) ?></b></td>
                        <td><?= e($u['full_name']) ?></td>
                        <td><?= e($u['mobile']) ?></td>
                        <td><?= $u['sponsor_name'] ? '<b>' . e($u['sponsor_name']) . '</b> · ' . e($u['sponsor_full']) : '—' ?></td>
                        <td><?= $u['placement_id'] ? 'under ' . e(q_val("SELECT username FROM users WHERE id = ?", [$u['placement_id']])) . ' (' . ($u['leg'] === 'R' ? 'Right' : 'Left') . ')' : 'root' ?></td>
                        <td><?= $u['status'] === 'active' ? badge('Active', 'success') : badge('Blocked', 'danger') ?>
                            <?= (int)$u['is_active'] ? badge('Joined', 'success') : '' ?></td>
                        <td><?= bv((float)$u['self_bv']) ?></td>
                    </tr>
                    <?php endforeach; ?>
                </tbody>
            </table>
        </div>
        <p class="form-hint" style="margin-top:10px">
            Selected members: <b id="selCount">0</b>. The header checkbox selects all rows on the current page.
        </p>
    </div>
</form>

<script>
document.addEventListener('DOMContentLoaded', function () {
    var checkAll = document.getElementById('checkAll');
    if (checkAll) {
        checkAll.addEventListener('change', function () {
            document.querySelectorAll('.row-check').forEach(function (c) { c.checked = checkAll.checked; });
            updateCount();
        });
    }
    function updateCount() {
        var n = document.querySelectorAll('.row-check:checked').length;
        var el = document.getElementById('selCount');
        if (el) { el.textContent = n; }
    }
    document.querySelectorAll('.row-check').forEach(function (c) { c.addEventListener('change', updateCount); });

    var form = document.getElementById('sponsorForm');
    form.addEventListener('submit', function (ev) {
        if (ev.submitter && ev.submitter.name === 'search') { return; } /* search stays a GET */
        if (!form.method || form.method.toLowerCase() === 'get') { return; }
        if (!document.querySelectorAll('.row-check:checked').length) {
            ev.preventDefault();
            alert('Select at least one member first.');
        }
    });
});
</script>

<?php require __DIR__ . '/../includes/dash_footer.php'; ?>
