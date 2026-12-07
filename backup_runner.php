<?php
if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

require_once __DIR__ . '/includes/Config.php';
require_once __DIR__ . '/includes/SecretStore.php';
require_once __DIR__ . '/includes/DatabaseManager.php';
require_once __DIR__ . '/includes/BackupManager.php';

try {
    $backupManager = new BackupManager();
    if ($argc === 5 && $argv[1] === '--decrypt' && $argv[3] === '--output') {
        $result = $backupManager->decryptBackupToFile($argv[2], $argv[4]);
    } elseif ($argc === 1 || ($argc === 2 && $argv[1] === '--scheduled')) {
        $result = $backupManager->runScheduledBackup();
    } else {
        fwrite(STDERR, "Usage: php backup_runner.php [--scheduled] | --decrypt BACKUP_ID --output /absolute/path/archive.tar.gz\n");
        exit(2);
    }
    fwrite(STDOUT, json_encode($result, JSON_UNESCAPED_SLASHES) . PHP_EOL);
    exit(!empty($result['success']) ? 0 : 1);
} catch (Throwable $e) {
    error_log('Scheduled backup runner failed: ' . $e->getMessage());
    fwrite(STDERR, 'Scheduled backup failed; inspect the private application error log.' . PHP_EOL);
    exit(1);
}
