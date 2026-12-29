<?php
/**
 * The member's direct sponsor is shown separately on their dashboard and
 * profile. Other upline relationships remain private. Sponsorship and
 * placement are independent, so follow both chains. A person may even be an
 * upline in one chain and a downline in the other after a relationship change;
 * never expose that relationship as a team or tree member merely because they
 * also appear below the viewer.
 *
 * @return array<int,bool> current upline IDs as a membership set
 */
function member_upline_users(array $member)
{
    static $cache = [];
    $memberId = (int)$member['id'];
    if (isset($cache[$memberId])) { return $cache[$memberId]; }

    // Most placement ancestors are already in the path; fetch them in
    // batches instead of issuing one query per level of a deep tree. Include
    // these IDs even if imported placement links and paths are inconsistent.
    $pathIds = [];
    foreach (explode('/', (string)($member['path'] ?? '')) as $part) {
        if ($part !== '' && ctype_digit($part) && (int)$part > 0 && (int)$part !== $memberId) {
            $pathIds[(int)$part] = true;
        }
    }
    $users = [];
    foreach (array_chunk(array_keys($pathIds), 500) as $ids) {
        $placeholders = implode(',', array_fill(0, count($ids), '?'));
        foreach (q_all("SELECT id, sponsor_id, placement_id FROM users WHERE id IN ($placeholders)", $ids) as $row) {
            $users[(int)$row['id']] = $row;
        }
    }
    $missing = [];
    $load = function ($id) use (&$users, &$missing, $memberId) {
        $id = (int)$id;
        if ($id <= 0 || $id === $memberId || isset($missing[$id])) { return null; }
        if (!isset($users[$id])) {
            $row = q_row('SELECT id, sponsor_id, placement_id FROM users WHERE id = ?', [$id]);
            if (!$row) { $missing[$id] = true; return null; }
            $users[$id] = $row;
        }
        return $users[$id];
    };

    foreach (['placement_id', 'sponsor_id'] as $link) {
        $next = (int)($member[$link] ?? 0);
        $seen = [$memberId => true];
        while ($next > 0 && !isset($seen[$next])) {
            $seen[$next] = true;
            $row = $load($next);
            if (!$row) { break; }
            $next = (int)$row[$link];
        }
    }

    return $cache[$memberId] = array_fill_keys(array_keys($users), true);
}

/**
 * Return only the current direct sponsor's member ID and name for the
 * supplied member row. Callers must authenticate the member first. A missing
 * sponsor record is distinct from a member without a sponsor; the caller can
 * use sponsor_id to distinguish them. Blocked sponsors remain current sponsors.
 */
function member_current_sponsor(array $member)
{
    $sponsorId = (int)($member['sponsor_id'] ?? 0);
    return $sponsorId > 0
        ? q_row('SELECT username, full_name FROM users WHERE id = ?', [$sponsorId])
        : null;
}

/**
 * Free text can contain historic uplines or old names/contact details. The
 * application does not retain a complete relationship/identity history, so
 * matching against today's users cannot reliably redact it. Return only
 * fixed, non-identifying messages: never copy variable text into the member
 * panel. The stored note remains unchanged and is available to superadmins.
 */
function member_private_text($text)
{
    $text = trim((string)$text);
    if ($text === '') { return ''; }

    // Exact system-generated payout reasons remain actionable for members.
    static $safeMessages = [
        'Account is not active; income remains unpaid.',
        'Eligible income is below the payout minimum; it carries forward.',
        'Available wallet balance is below the payout minimum; income remains unpaid.',
        'KYC or bank details are incomplete; income remains unpaid.',
        'Unpaid: reservation released for statement regeneration; no wallet refund or debit.',
        'Unpaid: reservation released by superadmin; income can carry forward.',
        'Not paid: eligibility, minimum, bank details or income changed; reservation released.',
        'Rejected by admin',
        'Manual adjustment by admin',
    ];
    if (in_array($text, $safeMessages, true)) { return $text; }

    // Wallet commission notes wrap the same system-generated description.
    $note = preg_replace('~^(?:Sponsor|Binary|Level|Rank|Sponsor_matching|Car_fund|Award|Retail|Other) income — ~', '', $text);
    $summaries = [
        '~^Personally sponsored member .+ completed joining BV$~u' => 'A personally sponsored member completed joining BV.',
        '~^Pending personally sponsored member .+ completed joining BV$~u' => 'A pending personally sponsored member completed joining BV.',
        '~^Personally sponsored immediate placement child .+ completed their first matching pair$~u' => 'A personally sponsored immediate placement child completed their first matching pair.',
        '~^Matching income for [0-9]+ pair\(s\), including any carried pending pairs$~u' => 'Matching income, including any carried pending pairs.',
        '~^Rank achievement: .+ \([0-9]+ points\)$~u' => 'Rank achievement.',
        '~^Historical income reconciliation #[0-9]+ \(.+\)$~u' => 'Historical income reconciliation.',
        '~^Purchase payment for order .+$~u' => 'Purchase payment.',
        '~^Refund for rejected order .+$~u' => 'Refund for a rejected order.',
        '~^Payout request .+ rejected — amount refunded to wallet$~u' => 'Payout request rejected; amount refunded to wallet.',
        '~^Payout request .+$~u' => 'Payout request.',
        '~^Weekly payout report #[0-9]+ marked paid$~u' => 'Weekly payout report marked paid.',
    ];
    if (is_string($note)) {
        foreach ($summaries as $pattern => $summary) {
            if (preg_match($pattern, $note) === 1) { return $summary; }
        }
    }
    return 'Details available from support.';
}
