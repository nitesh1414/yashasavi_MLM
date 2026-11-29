<?php
/** Safe, idempotent v1.8.58 widening of the two delivery status enums. */
function reward_delivery_1858_columns()
{
    $rows = q_all("SELECT c.TABLE_NAME,c.COLUMN_TYPE,c.IS_NULLABLE,c.COLUMN_DEFAULT,t.ENGINE
                   FROM information_schema.COLUMNS c JOIN information_schema.TABLES t
                   ON t.TABLE_SCHEMA=c.TABLE_SCHEMA AND t.TABLE_NAME=c.TABLE_NAME
                   WHERE c.TABLE_SCHEMA=DATABASE() AND c.COLUMN_NAME='status'
                   AND c.TABLE_NAME IN ('reward_delivery_events','reward_delivery_status')");
    $out = [];
    foreach ($rows as $row) { $out[$row['TABLE_NAME']] = $row; }
    return $out;
}

function reward_delivery_1858_needs_upgrade()
{
    $columns = reward_delivery_1858_columns();
    foreach (['reward_delivery_events', 'reward_delivery_status'] as $table) {
        $row = $columns[$table] ?? null;
        if (!$row || strtoupper((string)$row['ENGINE']) !== 'INNODB' || $row['IS_NULLABLE'] !== 'NO'
            || $row['COLUMN_DEFAULT'] !== null
            || strtolower((string)$row['COLUMN_TYPE']) !== "enum('not_delivered','delivered','in_process')") { return true; }
    }
    return false;
}

/**
 * Check BOTH columns and their data before any DDL. MySQL DDL autocommits;
 * a partially completed run can be safely rerun. Never narrow an unknown enum.
 * Caller must arrange a backup and maintenance window before invoking this.
 */
function reward_delivery_1858_upgrade()
{
    $columns = reward_delivery_1858_columns();
    $old = "enum('not_delivered','delivered')";
    $new = "enum('not_delivered','delivered','in_process')";
    $tables = ['reward_delivery_events', 'reward_delivery_status'];
    foreach ($tables as $table) {
        $row = $columns[$table] ?? null;
        $type = strtolower((string)($row['COLUMN_TYPE'] ?? ''));
        if (!$row || strtoupper((string)$row['ENGINE']) !== 'INNODB' || $row['IS_NULLABLE'] !== 'NO'
            || $row['COLUMN_DEFAULT'] !== null || !in_array($type, [$old, $new], true)) {
            throw new RuntimeException('Reward delivery status columns are missing or incompatible. Inspect them before applying DATABASE_CHANGES_1.8.58.sql.');
        }
    }
    foreach ($tables as $table) {
        if ((int)q_val("SELECT COUNT(*) FROM `$table` WHERE status='' OR status NOT IN ('not_delivered','delivered','in_process')") > 0) {
            throw new RuntimeException('Reward delivery history contains invalid statuses. Resolve them before upgrading.');
        }
    }
    $changed = 0;
    foreach ($tables as $table) {
        if (strtolower((string)$columns[$table]['COLUMN_TYPE']) === $old) {
            db()->exec("ALTER TABLE `$table` MODIFY `status` ENUM('not_delivered','delivered','in_process') NOT NULL");
            $changed++;
        }
    }
    return $changed;
}
