<?php

// Type of db: "mysql", "sqlite" or "postgresql"
$db_type = getenv('DB_TYPE') ?: 'sqlite';
// Password to login to stats.php. Change this or set PASSWORD env variable!
$stats_password = getenv('PASSWORD') ?: 'PASSWORD';
// If set to true, test IDs will be obfuscated to prevent users from guessing URLs of other tests
$enable_id_obfuscation = strtolower((string) getenv('ENABLE_ID_OBFUSCATION')) === 'true';
// If set to true, IP addresses will be redacted from IP and ISP info fields, as well as the log
$redact_ip_addresses = strtolower((string) getenv('REDACT_IP_ADDRESSES')) === 'true';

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
