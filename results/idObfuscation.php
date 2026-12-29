<?php
declare(strict_types=1);

// Losing this file changes every obfuscated ID, so keep it on persistent storage
define('ID_OBFUSCATION_SALT_FILE', getenv('ID_OBFUSCATION_SALT_FILE') ?: __DIR__ . '/idObfuscation_salt.php');

function getObfuscationSalt(): int
{
    if (!file_exists(ID_OBFUSCATION_SALT_FILE)) {
        $bytes = random_bytes(4);
        $saltData = "<?php\n\n\$OBFUSCATION_SALT = 0x" . bin2hex($bytes) . ";\n";
        // 'x' fails if a parallel request created the file first, so an existing salt is never replaced
        $handle = @fopen(ID_OBFUSCATION_SALT_FILE, 'x');
        if ($handle !== false) {
            fwrite($handle, $saltData);
            fclose($handle);
        }
    }

    $OBFUSCATION_SALT = 0;
    if (file_exists(ID_OBFUSCATION_SALT_FILE) && is_readable(ID_OBFUSCATION_SALT_FILE)) {
        require ID_OBFUSCATION_SALT_FILE;
    }

    return isset($OBFUSCATION_SALT) ? (int) $OBFUSCATION_SALT : 0;
}

function obfdeobf(int $id, bool $dec): int
{
    $salt = getObfuscationSalt() & 0xFFFFFFFF;
    $id &= 0xFFFFFFFF;
    if ($dec) {
        $id ^= $salt;
        $id = (($id & 0xAAAAAAAA) >> 1) | (($id & 0x55555555) << 1);
        $id = (($id & 0x0000FFFF) << 16) | (($id & 0xFFFF0000) >> 16);

        return $id;
    }

    $id = (($id & 0x0000FFFF) << 16) | (($id & 0xFFFF0000) >> 16);
    $id = (($id & 0xAAAAAAAA) >> 1) | (($id & 0x55555555) << 1);

    return $id ^ $salt;
}

/**
 * @param int|string $id
 */
function obfuscateId($id): string
{
    return str_pad(base_convert((string) obfdeobf(((int) $id) + 1, false), 10, 36), 7, '0', STR_PAD_LEFT);
}

/**
 * @param int|string $id
 */
function deobfuscateId($id): int
{
    $clean = strtolower(trim((string) $id));
    if (!preg_match('/^[0-9a-z]{1,10}$/', $clean)) {
        return -1;
    }

    return obfdeobf((int) base_convert($clean, 36, 10), true) - 1;
}
