-- v1.8.58: add In process to reward delivery status and audit history.
-- Rehearse on a restored staging backup, select the intended database, and
-- pause delivery writes during the upgrade. Apply earlier migrations including
-- 1.8.57 first. Read DATABASE_CHANGES_1.8.58.md before running this file.
--
-- Both columns must be the unmodified 1.8.57 enum or the exact 1.8.58 enum,
-- NOT NULL without a default, in InnoDB tables. An unknown schema or invalid
-- stored status blocks BOTH changes rather than narrowing a custom enum.
-- MySQL DDL autocommits: if interrupted after one ALTER, repair the cause and
-- rerun. The application disables delivery writes until both are upgraded.

SET @yash_1858_schema_ok = (
    SELECT COUNT(*) = 2
    FROM information_schema.COLUMNS c
    JOIN information_schema.TABLES t ON t.TABLE_SCHEMA=c.TABLE_SCHEMA AND t.TABLE_NAME=c.TABLE_NAME
    WHERE c.TABLE_SCHEMA=DATABASE() AND c.COLUMN_NAME='status'
      AND c.TABLE_NAME IN ('reward_delivery_events','reward_delivery_status')
      AND UPPER(t.ENGINE)='INNODB' AND c.IS_NULLABLE='NO' AND c.COLUMN_DEFAULT IS NULL
      AND LOWER(c.COLUMN_TYPE) IN (
          'enum(''not_delivered'',''delivered'')',
          'enum(''not_delivered'',''delivered'',''in_process'')'
      )
);

SET @yash_1858_invalid = 1;
SET @yash_1858_probe = IF(@yash_1858_schema_ok,
    'SELECT (SELECT COUNT(*) FROM reward_delivery_events WHERE status='''' OR status NOT IN (''not_delivered'',''delivered'',''in_process'')) + (SELECT COUNT(*) FROM reward_delivery_status WHERE status='''' OR status NOT IN (''not_delivered'',''delivered'',''in_process'')) INTO @yash_1858_invalid',
    'SELECT 1 INTO @yash_1858_invalid');
PREPARE yash_1858_probe_stmt FROM @yash_1858_probe;
EXECUTE yash_1858_probe_stmt;
DEALLOCATE PREPARE yash_1858_probe_stmt;
SET @yash_1858_safe = @yash_1858_schema_ok AND @yash_1858_invalid = 0;

SET @yash_1858_events_new = (
    SELECT COUNT(*) = 1 FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=DATABASE()
    AND TABLE_NAME='reward_delivery_events' AND COLUMN_NAME='status'
    AND LOWER(COLUMN_TYPE)='enum(''not_delivered'',''delivered'',''in_process'')'
);
SET @yash_1858_events_sql = IF(@yash_1858_safe,
    IF(@yash_1858_events_new, 'SELECT 1',
        'ALTER TABLE reward_delivery_events MODIFY status ENUM(''not_delivered'',''delivered'',''in_process'') NOT NULL'),
    'SELECT `ERROR_1858_check_reward_delivery_schema_and_statuses` FROM information_schema.TABLES');
PREPARE yash_1858_events_stmt FROM @yash_1858_events_sql;
EXECUTE yash_1858_events_stmt;
DEALLOCATE PREPARE yash_1858_events_stmt;

SET @yash_1858_status_new = (
    SELECT COUNT(*) = 1 FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=DATABASE()
    AND TABLE_NAME='reward_delivery_status' AND COLUMN_NAME='status'
    AND LOWER(COLUMN_TYPE)='enum(''not_delivered'',''delivered'',''in_process'')'
);
SET @yash_1858_status_sql = IF(@yash_1858_safe,
    IF(@yash_1858_status_new, 'SELECT 1',
        'ALTER TABLE reward_delivery_status MODIFY status ENUM(''not_delivered'',''delivered'',''in_process'') NOT NULL'),
    'SELECT `ERROR_1858_check_reward_delivery_schema_and_statuses` FROM information_schema.TABLES');
PREPARE yash_1858_status_stmt FROM @yash_1858_status_sql;
EXECUTE yash_1858_status_stmt;
DEALLOCATE PREPARE yash_1858_status_stmt;
