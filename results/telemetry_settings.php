<?php

// Type of db: "mysql", "sqlite" or "postgresql"
$db_type = getenv('DB_TYPE') ?: 'sqlite';
// Legacy value, only used once to seed the first admin account when no hash is set below.
// Prefer ADMIN_PASSWORD or $admin_initial_password_hash. Leave empty on production.
$stats_password = getenv('PASSWORD') ?: 'PASSWORD';
// First admin account (created automatically in the database on the first admin panel request)
$admin_initial_username = getenv('ADMIN_USER') ?: 'admin';
// Optional pre-computed hash: password_hash() output or pbkdf2_sha256$600000$<salt_hex>$<hash_hex>
$admin_initial_password_hash = '';
// If set to true, test IDs will be obfuscated to prevent users from guessing URLs of other tests
$enable_id_obfuscation = strtolower((string) getenv('ENABLE_ID_OBFUSCATION')) === 'true';
// If set to true, IP addresses will be redacted from IP and ISP info fields, as well as the log
$redact_ip_addresses = strtolower((string) getenv('REDACT_IP_ADDRESSES')) === 'true';

// Maximum number of results one client may store per hour (0 = unlimited). Many mobile users can share one IP.
$telemetry_rate_limit = (int) (getenv('TELEMETRY_RATE_LIMIT') === false ? 60 : getenv('TELEMETRY_RATE_LIMIT'));

// Sqlite3 settings (stored outside webroot by default)
$Sqlite_db_file = getenv('SQLITE_DB_FILE') ?: (rtrim(sys_get_temp_dir(), '/\\') . '/speedtest_telemetry.sqlite');

// Mysql settings
$MySql_username = getenv('DB_USERNAME') ?: 'USERNAME';
$MySql_password = getenv('DB_PASSWORD') ?: 'PASSWORD';
$MySql_hostname = getenv('DB_HOSTNAME') ?: 'DB_HOSTNAME';
$MySql_databasename = getenv('DB_NAME') ?: 'DB_NAME';
$MySql_port = getenv('DB_PORT') ?: '3306';

// Postgresql settings
$PostgreSql_username = getenv('DB_USERNAME') ?: 'USERNAME';
$PostgreSql_password = getenv('DB_PASSWORD') ?: 'PASSWORD';
$PostgreSql_hostname = getenv('DB_HOSTNAME') ?: 'DB_HOSTNAME';
$PostgreSql_databasename = getenv('DB_NAME') ?: 'DB_NAME';
$PostgreSql_port = getenv('DB_PORT') ?: '5432';

// Written by the setup wizard (install.php); its values replace the ones above unless DB_TYPE is set in the environment
if (getenv('DB_TYPE') === false && is_readable(__DIR__ . '/telemetry_settings.local.php')) {
    require __DIR__ . '/telemetry_settings.local.php';
}
