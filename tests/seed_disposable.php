<?php
/**
 * DESTRUCTIVE: create a fresh seeded site only in a disposable database.
 *   YASH_TEST_DB=yash_test_recalc_ui YASH_TEST_ALLOW_RESET=1 php tests/seed_disposable.php
 * Every application table in the selected database is dropped and reseeded.
 */
if (!defined('YASH_CLI')) { define('YASH_CLI', true); }
if (!defined('DB_NAME')) { define('DB_NAME', (string)getenv('YASH_TEST_DB')); }
$allowReset = defined('YASH_TEST_ALLOW_RESET') ? YASH_TEST_ALLOW_RESET : getenv('YASH_TEST_ALLOW_RESET');
if (!preg_match('/^yash_test_[a-z0-9_]+$/', DB_NAME) || (string)$allowReset !== '1') {
    fwrite(STDERR, "Refusing to seed: select a disposable yash_test_* DB and set YASH_TEST_ALLOW_RESET=1.\n");
    exit(1);
}
require __DIR__ . '/../includes/init.php';
require __DIR__ . '/../install/seed.php';
seed_database(true);
echo "Seeded disposable database " . DB_NAME . ".\n";
