<?php
class BackupManager {
    private $config;
    private $secretStore;
    private $backupDirectory;
    private $backupConfigFile;

    public function __construct() {
        $this->config = Config::getInstance();
        require_once __DIR__ . '/SecretStore.php';
        $this->secretStore = new SecretStore();
        $privateRoot = realpath($this->config->getConfigPath());
        if ($privateRoot === false) {
            throw new RuntimeException('Private application data directory is unavailable');
        }

        $this->backupDirectory = $privateRoot . DIRECTORY_SEPARATOR . 'backups';
        if (!is_dir($this->backupDirectory)
            && !mkdir($this->backupDirectory, 0700, true)
            && !is_dir($this->backupDirectory)) {
            throw new RuntimeException('Unable to create the private backup directory');
        }

        $backupRealPath = realpath($this->backupDirectory);
        if (is_link($this->backupDirectory)
            || $backupRealPath === false
            || !$this->isWithinRoot($backupRealPath, $privateRoot)
            || !chmod($backupRealPath, 0700)) {
            throw new RuntimeException('Backup directory must remain private and inside application data');
        }

        $this->backupDirectory = $backupRealPath;
        $this->backupConfigFile = $privateRoot . DIRECTORY_SEPARATOR . 'backup_config.json';
    }

    public function getPublicConfig() {
        $stored = $this->readConfig();
        return [
            'enabled' => (bool)($stored['enabled'] ?? false),
            'host' => $stored['host'] ?? '',
            'port' => (int)($stored['port'] ?? 22),
            'username' => $stored['username'] ?? '',
            'remote_directory' => $stored['remote_directory'] ?? '',
            'host_fingerprint' => $stored['host_fingerprint'] ?? '',
            'auth_method' => $stored['auth_method'] ?? 'password',
            'password_configured' => !empty($stored['password']),
            'private_key_configured' => !empty($stored['private_key']),
            'schedule_enabled' => (bool)($stored['schedule_enabled'] ?? $this->config->get('backup.schedule_enabled', true)),
            'schedule_time_utc' => $stored['schedule_time_utc'] ?? $this->config->get('backup.schedule_time_utc', '02:00'),
            'retention_days' => (int)($stored['retention_days'] ?? $this->config->get('backup.retention_days', 14)),
            'local_directory' => $this->backupDirectory,
            'cron_command' => 'ADMIN_MANAGER_PRIVATE_DIR=' . escapeshellarg(rtrim($this->config->getConfigPath(), DIRECTORY_SEPARATOR))
                . ' ' . escapeshellarg(PHP_BINARY)
                . ' ' . escapeshellarg(dirname(__DIR__) . '/backup_runner.php')
                . ' --scheduled'
        ];
    }

    public function saveConfig($input) {
        if (!is_array($input)) {
            return ['success' => false, 'message' => 'Invalid backup configuration'];
        }

        $enabled = filter_var($input['enabled'] ?? false, FILTER_VALIDATE_BOOLEAN);
        $authMethod = $input['auth_method'] ?? 'password';
        $host = trim(is_string($input['host'] ?? null) ? $input['host'] : '');
        $username = trim(is_string($input['username'] ?? null) ? $input['username'] : '');
        $remoteDirectory = trim(is_string($input['remote_directory'] ?? null) ? $input['remote_directory'] : '');
        $fingerprint = trim(is_string($input['host_fingerprint'] ?? null) ? $input['host_fingerprint'] : '');
        $fingerprint = rtrim($fingerprint, '=');
        $port = filter_var($input['port'] ?? 22, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1, 'max_range' => 65535]]);
        $scheduleTime = is_string($input['schedule_time_utc'] ?? null) ? $input['schedule_time_utc'] : '';
        $retentionDays = filter_var($input['retention_days'] ?? 14, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1, 'max_range' => 3650]]);
        $validHost = filter_var($host, FILTER_VALIDATE_IP) !== false
            || preg_match('/^(?=.{1,253}$)(?:[a-zA-Z0-9](?:[a-zA-Z0-9-]{0,61}[a-zA-Z0-9])?)(?:\.(?:[a-zA-Z0-9](?:[a-zA-Z0-9-]{0,61}[a-zA-Z0-9])?))*$/D', $host) === 1;

        if (!in_array($authMethod, ['password', 'private_key'], true)
            || $port === false
            || $retentionDays === false
            || !$validHost
            || !preg_match('/^[a-zA-Z0-9._-]{1,128}$/', $username)
            || $remoteDirectory === ''
            || $remoteDirectory[0] !== '/'
            || strpbrk($remoteDirectory, "\0\r\n\\") !== false
            || preg_match('#(?:^|/)\.\.(?:/|$)|//+#', $remoteDirectory)
            || !preg_match('/^SHA256:[A-Za-z0-9+\/]{43}=?$/', $fingerprint)
            || !preg_match('/^(?:[01]\d|2[0-3]):[0-5]\d$/', $scheduleTime)) {
            return ['success' => false, 'message' => 'Check the SFTP host, credentials, pinned fingerprint, directory, schedule, and retention values'];
        }

        $existing = $this->readConfig();
        $password = is_string($input['password'] ?? null) ? $input['password'] : '';
        $privateKey = is_string($input['private_key'] ?? null) ? $input['private_key'] : '';
        $keyPassphrase = is_string($input['private_key_passphrase'] ?? null) ? $input['private_key_passphrase'] : '';

        if ($authMethod === 'password' && $password === '') {
            $password = $this->decryptStoredSecret($existing['password'] ?? '');
        }
        if ($authMethod === 'private_key' && $privateKey === '') {
            $privateKey = $this->decryptStoredSecret($existing['private_key'] ?? '');
            $keyPassphrase = $keyPassphrase !== ''
                ? $keyPassphrase
                : $this->decryptStoredSecret($existing['private_key_passphrase'] ?? '');
        }

        if ($enabled && (($authMethod === 'password' && $password === '')
            || ($authMethod === 'private_key' && $privateKey === ''))) {
            return ['success' => false, 'message' => 'An SFTP password or private key is required when remote backups are enabled'];
        }

        $documentRoot = realpath($_SERVER['DOCUMENT_ROOT'] ?? '');
        if ($documentRoot === false) {
            return ['success' => false, 'message' => 'Unable to resolve the managed sites directory'];
        }

        $stored = [
            'enabled' => $enabled,
            'host' => $host,
            'port' => $port,
            'username' => $username,
            'remote_directory' => $remoteDirectory,
            'host_fingerprint' => $fingerprint,
            'auth_method' => $authMethod,
            'password' => $password === '' ? '' : $this->secretStore->encrypt($password),
            'private_key' => $privateKey === '' ? '' : $this->secretStore->encrypt($privateKey),
            'private_key_passphrase' => $keyPassphrase === '' ? '' : $this->secretStore->encrypt($keyPassphrase),
            'schedule_enabled' => filter_var($input['schedule_enabled'] ?? true, FILTER_VALIDATE_BOOLEAN),
            'schedule_time_utc' => $scheduleTime,
            'retention_days' => $retentionDays,
            'document_root' => $documentRoot
        ];

        if (!$this->writeJsonFile($this->backupConfigFile, $stored)) {
            return ['success' => false, 'message' => 'Unable to save private backup configuration'];
        }

        return ['success' => true, 'message' => 'Backup settings saved'];
    }

    public function createBackup($scheduled = false) {
        $lock = fopen($this->backupDirectory . DIRECTORY_SEPARATOR . 'backup.lock', 'c');
        if ($lock === false || !flock($lock, LOCK_EX | LOCK_NB)) {
            if (is_resource($lock)) {
                fclose($lock);
            }
            return ['success' => false, 'message' => 'Another backup is already running'];
        }

        $id = 'backup-' . gmdate('Ymd\THis\Z') . '-' . bin2hex(random_bytes(6));
        $workDirectory = $this->backupDirectory . DIRECTORY_SEPARATOR . '.work-' . bin2hex(random_bytes(8));
        $archivePath = $workDirectory . DIRECTORY_SEPARATOR . 'managed-data.tar';
        $compressedPath = $archivePath . '.gz';
        $backupPath = $this->backupDirectory . DIRECTORY_SEPARATOR . $id . '.ambackup';
        $metadataPath = $this->backupDirectory . DIRECTORY_SEPARATOR . $id . '.json';
        $metadataWritten = false;

        try {
            if (!mkdir($workDirectory, 0700)) {
                throw new RuntimeException('Unable to create private backup workspace');
            }
            $manifest = $this->buildArchive($workDirectory, $archivePath);
            $tar = new PharData($archivePath);
            $tar->compress(Phar::GZ);
            unset($tar);
            if (!is_file($compressedPath)) {
                throw new RuntimeException('Unable to compress backup archive');
            }
            chmod($compressedPath, 0600);
            $this->encryptFile($compressedPath, $backupPath);
            $backupSize = filesize($backupPath);
            $backupHash = hash_file('sha256', $backupPath);
            if ($backupSize === false || $backupHash === false) {
                throw new RuntimeException('Unable to verify the completed backup file');
            }

            $metadata = [
                'id' => $id,
                'created_at' => gmdate('c'),
                'size' => $backupSize,
                'sha256' => $backupHash,
                'scheduled' => (bool)$scheduled,
                'remote_status' => 'not_configured',
                'manifest' => $manifest
            ];
            if (!$this->writeJsonFile($metadataPath, $metadata)) {
                throw new RuntimeException('Unable to save backup metadata');
            }
            $metadataWritten = true;

            $remoteConfig = $this->readConfig();
            if (!empty($remoteConfig['enabled'])) {
                try {
                    $this->uploadRemote($backupPath, $remoteConfig);
                    $metadata['remote_status'] = 'uploaded';
                } catch (Throwable $e) {
                    $metadata['remote_status'] = 'failed';
                    $metadata['remote_error'] = $e->getMessage();
                    $this->writeJsonFile($metadataPath, $metadata);
                    error_log('SFTP backup upload failed: ' . $e->getMessage());
                    $this->pruneExpiredBackups(false);
                    return [
                        'success' => false,
                        'message' => 'Encrypted local backup was saved, but SFTP upload failed: ' . $e->getMessage(),
                        'backup' => $metadata
                    ];
                }
                if (!$this->writeJsonFile($metadataPath, $metadata)) {
                    throw new RuntimeException('Backup was uploaded, but its metadata update failed');
                }
            }

            $retentionWarning = '';
            try {
                $this->pruneExpiredBackups();
            } catch (Throwable $e) {
                $retentionWarning = $e->getMessage();
                $metadata['retention_status'] = 'failed';
                $metadata['retention_error'] = $retentionWarning;
                $this->writeJsonFile($metadataPath, $metadata);
                error_log('Backup retention cleanup failed: ' . $retentionWarning);
            }
            if ($scheduled) {
                $lastScheduledPath = $this->backupDirectory . DIRECTORY_SEPARATOR . 'last_scheduled_date';
                if (file_put_contents($lastScheduledPath, gmdate('Y-m-d'), LOCK_EX) === false) {
                    error_log('Unable to persist scheduled backup completion date');
                } else {
                    chmod($lastScheduledPath, 0600);
                }
            }

            return [
                'success' => true,
                'message' => $retentionWarning !== ''
                    ? 'Backup was saved, but retention cleanup failed: ' . $retentionWarning
                    : ($metadata['remote_status'] === 'uploaded'
                    ? 'Encrypted backup saved locally and uploaded to SFTP'
                    : 'Encrypted local backup created; SFTP is not configured'),
                'backup' => $metadata
            ];
        } catch (Throwable $e) {
            if (!$metadataWritten && is_file($backupPath)) {
                unlink($backupPath);
            }
            error_log('Backup failed: ' . $e->getMessage());
            return ['success' => false, 'message' => 'Backup failed: ' . $e->getMessage()];
        } finally {
            $this->removeDirectory($workDirectory);
            flock($lock, LOCK_UN);
            fclose($lock);
        }
    }

    public function runScheduledBackup() {
        $backupConfig = $this->readConfig();
        if (!($backupConfig['schedule_enabled'] ?? $this->config->get('backup.schedule_enabled', true))) {
            return ['success' => true, 'skipped' => true, 'message' => 'Scheduled backups are disabled'];
        }

        $now = new DateTimeImmutable('now', new DateTimeZone('UTC'));
        $scheduledTime = $backupConfig['schedule_time_utc'] ?? $this->config->get('backup.schedule_time_utc', '02:00');
        if ($now->format('H:i') < $scheduledTime) {
            return ['success' => true, 'skipped' => true, 'message' => 'Scheduled backup time has not arrived'];
        }
        $lastScheduledDate = is_file($this->backupDirectory . DIRECTORY_SEPARATOR . 'last_scheduled_date')
            ? trim(file_get_contents($this->backupDirectory . DIRECTORY_SEPARATOR . 'last_scheduled_date'))
            : '';
        if ($lastScheduledDate === $now->format('Y-m-d')) {
            return ['success' => true, 'skipped' => true, 'message' => 'Today’s scheduled backup already completed'];
        }

        return $this->createBackup(true);
    }

    public function listBackups() {
        $backups = [];
        foreach (glob($this->backupDirectory . DIRECTORY_SEPARATOR . 'backup-*.json') ?: [] as $metadataPath) {
            $metadata = json_decode(file_get_contents($metadataPath), true);
            if (!is_array($metadata)
                || !preg_match('/^backup-\d{8}T\d{6}Z-[a-f0-9]{12}$/', $metadata['id'] ?? '')
                || !is_file($this->backupPath($metadata['id']))) {
                continue;
            }
            unset($metadata['manifest']);
            $backups[] = $metadata;
        }

        usort($backups, function($left, $right) {
            return strcmp($right['created_at'] ?? '', $left['created_at'] ?? '');
        });
        return ['success' => true, 'backups' => $backups];
    }

    public function verifyBackup($id) {
        if (!$this->isValidId($id)) {
            return ['success' => false, 'message' => 'Invalid backup identifier'];
        }

        $path = $this->backupPath($id);
        $metadataPath = $this->metadataPath($id);
        $metadata = is_file($metadataPath) ? json_decode(file_get_contents($metadataPath), true) : null;
        if (!is_file($path) || !is_array($metadata)) {
            return ['success' => false, 'message' => 'Backup not found'];
        }
        if (!hash_equals((string)($metadata['sha256'] ?? ''), (string)hash_file('sha256', $path))) {
            return ['success' => false, 'message' => 'Backup checksum does not match'];
        }

        try {
            $this->readEncryptedFile($path, static function($chunk) {
                return true;
            });
        } catch (Throwable $e) {
            return ['success' => false, 'message' => 'Backup authentication failed; the archive may be corrupt'];
        }

        return ['success' => true, 'message' => 'Backup checksum and encrypted chunks are valid'];
    }

    public function decryptBackupToFile($id, $destinationPath) {
        if (!$this->isValidId($id)
            || !is_string($destinationPath)
            || $destinationPath === ''
            || $destinationPath[0] !== DIRECTORY_SEPARATOR
            || substr($destinationPath, -7) !== '.tar.gz') {
            return ['success' => false, 'message' => 'Provide a valid backup identifier and an absolute .tar.gz output path'];
        }

        $sourcePath = $this->backupPath($id);
        $metadataPath = $this->metadataPath($id);
        $metadata = is_file($metadataPath) ? json_decode(file_get_contents($metadataPath), true) : null;
        if (!is_file($sourcePath) || !is_array($metadata)) {
            return ['success' => false, 'message' => 'Backup not found'];
        }
        if (!hash_equals((string)($metadata['sha256'] ?? ''), (string)hash_file('sha256', $sourcePath))) {
            return ['success' => false, 'message' => 'Backup checksum does not match'];
        }

        $destination = fopen($destinationPath, 'xb');
        if ($destination === false) {
            return ['success' => false, 'message' => 'Output file already exists or cannot be created'];
        }
        chmod($destinationPath, 0600);
        if (fileperms($destinationPath) === false || (fileperms($destinationPath) & 0777) !== 0600) {
            fclose($destination);
            unlink($destinationPath);
            return ['success' => false, 'message' => 'Unable to secure decrypted archive permissions'];
        }
        try {
            $this->readEncryptedFile($sourcePath, function($chunk) use ($destination) {
                $this->writeStream($destination, $chunk);
            });
            if (!fflush($destination)) {
                throw new RuntimeException('Unable to flush decrypted archive');
            }
            fclose($destination);
            $destination = null;
            $archive = new PharData($destinationPath);
            if ($archive->count() < 1) {
                throw new RuntimeException('Decrypted archive is empty');
            }
            unset($archive);
        } catch (Throwable $e) {
            if (is_resource($destination)) {
                fclose($destination);
            }
            unlink($destinationPath);
            return ['success' => false, 'message' => 'Unable to decrypt or validate backup archive'];
        }

        return ['success' => true, 'message' => 'Backup decrypted and archive validated', 'path' => $destinationPath];
    }

    public function deleteBackup($id) {
        if (!$this->isValidId($id)) {
            return ['success' => false, 'message' => 'Invalid backup identifier'];
        }
        $backup = $this->backupPath($id);
        $metadata = $this->metadataPath($id);
        if (!is_file($backup) || !is_file($metadata)) {
            return ['success' => false, 'message' => 'Backup not found'];
        }
        if (!unlink($backup) || !unlink($metadata)) {
            return ['success' => false, 'message' => 'Unable to remove backup files'];
        }
        return ['success' => true, 'message' => 'Local backup removed; any remote copy is unchanged'];
    }

    private function buildArchive($workDirectory, $archivePath) {
        $backupConfig = $this->readConfig();
        $documentRoot = realpath($backupConfig['document_root'] ?? $_SERVER['DOCUMENT_ROOT'] ?? '');
        if ($documentRoot === false || !is_dir($documentRoot)) {
            throw new RuntimeException('Web document root is unavailable; configure it before creating backups');
        }

        $archive = new PharData($archivePath);
        $fileCount = 0;
        $totalBytes = 0;
        $maxBytes = (int)$this->config->get('backup.max_source_bytes', 10737418240);
        $this->addDirectoryToArchive($archive, $documentRoot, 'sites', [], $fileCount, $totalBytes, $maxBytes);

        $privateRoot = realpath($this->config->getConfigPath());
        $excluded = [
            $this->backupDirectory,
            $privateRoot . DIRECTORY_SEPARATOR . 'cache',
            $privateRoot . DIRECTORY_SEPARATOR . 'upload_staging'
        ];
        $this->addDirectoryToArchive($archive, $privateRoot, 'panel-private', $excluded, $fileCount, $totalBytes, $maxBytes);

        $databaseIncluded = false;
        $databaseConfigFile = $this->config->getConfigPath() . 'database_config.json';
        $databaseConfig = (new DatabaseManager())->getConfig();
        if (is_array($databaseConfig)) {
            $databaseDump = $workDirectory . DIRECTORY_SEPARATOR . 'database.sql';
            $this->dumpConfiguredDatabase($databaseConfig, $databaseDump, $maxBytes - $totalBytes);
            $databaseSize = filesize($databaseDump);
            if ($databaseSize === false || $totalBytes + $databaseSize > $maxBytes) {
                throw new RuntimeException('Backup source size exceeds the configured maximum');
            }
            $archive->addFile($databaseDump, 'database/database.sql');
            $fileCount++;
            $totalBytes += $databaseSize;
            $databaseIncluded = true;
        } elseif (is_file($databaseConfigFile)) {
            throw new RuntimeException('Database configuration is present but could not be decrypted; database backup was not created');
        }

        $manifest = [
            'format_version' => 1,
            'created_at' => gmdate('c'),
            'sources' => [
                'document_root' => $documentRoot,
                'panel_private_data' => $privateRoot,
                'database_included' => $databaseIncluded
            ],
            'file_count' => $fileCount,
            'source_bytes' => $totalBytes
        ];
        $manifestFile = $workDirectory . DIRECTORY_SEPARATOR . 'manifest.json';
        if (file_put_contents($manifestFile, json_encode($manifest, JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR), LOCK_EX) === false) {
            throw new RuntimeException('Unable to write backup manifest');
        }
        $archive->addFile($manifestFile, 'manifest.json');
        return $manifest;
    }

    private function addDirectoryToArchive($archive, $sourceRoot, $archivePrefix, $excludedPaths, &$fileCount, &$totalBytes, $maxBytes) {
        $sourceRoot = realpath($sourceRoot);
        if ($sourceRoot === false) {
            throw new RuntimeException('Backup source directory is unavailable');
        }

        $directoryIterator = new RecursiveDirectoryIterator($sourceRoot, FilesystemIterator::SKIP_DOTS);
        $filteredIterator = new RecursiveCallbackFilterIterator($directoryIterator, function($item) use ($excludedPaths) {
            $path = $item->getPathname();
            if ($item->isLink()) {
                return false;
            }
            foreach ($excludedPaths as $excludedPath) {
                if ($path === $excludedPath || $this->isWithinRoot($path, $excludedPath)) {
                    return false;
                }
            }
            return true;
        });
        $iterator = new RecursiveIteratorIterator(
            $filteredIterator,
            RecursiveIteratorIterator::SELF_FIRST
        );
        foreach ($iterator as $item) {
            $path = $item->getPathname();

            $relative = substr($path, strlen($sourceRoot) + 1);
            $archiveName = $archivePrefix . '/' . str_replace(DIRECTORY_SEPARATOR, '/', $relative);
            if ($item->isDir()) {
                $archive->addEmptyDir($archiveName);
                continue;
            }
            if (!$item->isFile() || !is_readable($path)) {
                throw new RuntimeException('Unreadable file encountered while backing up: ' . $relative);
            }

            $size = $item->getSize();
            if ($size < 0 || $totalBytes + $size > $maxBytes) {
                throw new RuntimeException('Backup source size exceeds the configured maximum');
            }
            if (!$archive->addFile($path, $archiveName)) {
                throw new RuntimeException('Unable to add a file to the backup archive');
            }
            $fileCount++;
            $totalBytes += $size;
        }
    }

    private function dumpConfiguredDatabase($databaseConfig, $outputPath, $maxBytes) {
        $dsn = sprintf(
            'mysql:host=%s;port=%d;dbname=%s;charset=utf8mb4',
            $databaseConfig['host'],
            (int)($databaseConfig['port'] ?? 3306),
            $databaseConfig['database']
        );
        $options = [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
            PDO::ATTR_EMULATE_PREPARES => false,
            PDO::ATTR_TIMEOUT => 15
        ];
        if (defined('PDO::MYSQL_ATTR_USE_BUFFERED_QUERY')) {
            $options[constant('PDO::MYSQL_ATTR_USE_BUFFERED_QUERY')] = false;
        }
        $pdo = new PDO($dsn, $databaseConfig['username'], $databaseConfig['password'], $options);
        $pdo->exec('SET TRANSACTION ISOLATION LEVEL REPEATABLE READ');
        $pdo->beginTransaction();

        $handle = fopen($outputPath, 'xb');
        if ($handle === false) {
            $pdo->rollBack();
            throw new RuntimeException('Unable to create database dump');
        }
        if (!chmod($outputPath, 0600)) {
            fclose($handle);
            unlink($outputPath);
            $pdo->rollBack();
            throw new RuntimeException('Unable to secure database dump permissions');
        }
        $dumpBytes = 0;

        try {
            $this->writeStream($handle, "-- Managed database backup\nSET NAMES utf8mb4;\nSET FOREIGN_KEY_CHECKS=0;\n", $dumpBytes, $maxBytes);
            $tables = $pdo->query("SHOW FULL TABLES WHERE Table_type = 'BASE TABLE'")->fetchAll(PDO::FETCH_NUM);
            foreach ($tables as $tableRow) {
                $tableName = $tableRow[0];
                $quotedTable = '`' . str_replace('`', '``', $tableName) . '`';
                $createRow = $pdo->query("SHOW CREATE TABLE {$quotedTable}")->fetch(PDO::FETCH_NUM);
                if (!isset($createRow[1])) {
                    throw new RuntimeException('Unable to read database table definition');
                }
                $this->writeStream($handle, "\nDROP TABLE IF EXISTS {$quotedTable};\n{$createRow[1]};\n", $dumpBytes, $maxBytes);
                $rows = $pdo->query("SELECT * FROM {$quotedTable}");
                while (($row = $rows->fetch(PDO::FETCH_NUM)) !== false) {
                    $values = [];
                    foreach ($row as $value) {
                        if ($value === null) {
                            $values[] = 'NULL';
                        } else {
                            $quoted = $pdo->quote((string)$value, PDO::PARAM_STR);
                            if ($quoted === false) {
                                throw new RuntimeException('Unable to encode database value');
                            }
                            $values[] = $quoted;
                        }
                    }
                    $this->writeStream($handle, 'INSERT INTO ' . $quotedTable . ' VALUES (' . implode(',', $values) . ");\n", $dumpBytes, $maxBytes);
                }
            }
            $this->writeStream($handle, "SET FOREIGN_KEY_CHECKS=1;\n", $dumpBytes, $maxBytes);
            if (!fflush($handle)) {
                throw new RuntimeException('Unable to flush database dump');
            }
            $pdo->commit();
        } catch (Throwable $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            fclose($handle);
            unlink($outputPath);
            throw $e;
        }
        fclose($handle);
    }

    private function encryptFile($sourcePath, $destinationPath) {
        $source = fopen($sourcePath, 'rb');
        $destination = fopen($destinationPath, 'xb');
        if ($source === false || $destination === false) {
            if (is_resource($source)) fclose($source);
            if (is_resource($destination)) fclose($destination);
            throw new RuntimeException('Unable to open backup encryption streams');
        }
        if (!chmod($destinationPath, 0600)) {
            fclose($source);
            fclose($destination);
            unlink($destinationPath);
            throw new RuntimeException('Unable to secure backup file permissions');
        }

        try {
            $this->writeStream($destination, "ADMIN-MANAGER-BACKUP-1\n");
            $chunkCount = 0;
            $plainBytes = 0;
            while (!feof($source)) {
                $chunk = fread($source, 1048576);
                if ($chunk === false) {
                    throw new RuntimeException('Unable to read backup archive');
                }
                if ($chunk === '') {
                    continue;
                }
                $this->writeEncryptedChunk($destination, $chunk);
                $chunkCount++;
                $plainBytes += strlen($chunk);
            }
            $endMarker = "\0AM-BACKUP-END:" . json_encode([
                'chunks' => $chunkCount,
                'bytes' => $plainBytes
            ], JSON_THROW_ON_ERROR);
            $this->writeEncryptedChunk($destination, $endMarker);
            $this->writeStream($destination, pack('N', 0));
            if (!fflush($destination)) {
                throw new RuntimeException('Unable to finish encrypted backup');
            }
        } catch (Throwable $e) {
            fclose($source);
            fclose($destination);
            unlink($destinationPath);
            throw $e;
        }
        fclose($source);
        fclose($destination);
    }

    private function writeStream($handle, $data, &$bytesWritten = null, $maximumBytes = null) {
        $length = strlen($data);
        if ($maximumBytes !== null && $bytesWritten + $length > $maximumBytes) {
            throw new RuntimeException('Backup source size exceeds the configured maximum');
        }
        $written = 0;
        while ($written < $length) {
            $result = fwrite($handle, substr($data, $written));
            if ($result === false || $result === 0) {
                throw new RuntimeException('Unable to write backup data');
            }
            $written += $result;
        }
        if ($maximumBytes !== null) {
            $bytesWritten += $length;
        }
    }

    private function readEncryptedFile($path, $callback) {
        $handle = fopen($path, 'rb');
        if ($handle === false) {
            throw new RuntimeException('Unable to open encrypted backup');
        }
        try {
            if (fread($handle, 23) !== "ADMIN-MANAGER-BACKUP-1\n") {
                throw new RuntimeException('Backup format header is invalid');
            }
            $chunks = 0;
            $plainBytes = 0;
            $endMarkerSeen = false;
            while (true) {
                $lengthBytes = fread($handle, 4);
                if (strlen($lengthBytes) !== 4) {
                    throw new RuntimeException('Backup chunk length is truncated');
                }
                $length = unpack('Nlength', $lengthBytes)['length'];
                if ($length === 0) {
                    if (!$endMarkerSeen) {
                        throw new RuntimeException('Backup final authentication marker is missing');
                    }
                    if (!feof($handle) && fread($handle, 1) !== '') {
                        throw new RuntimeException('Unexpected data after backup terminator');
                    }
                    break;
                }
                if ($length > 1500000) {
                    throw new RuntimeException('Backup chunk exceeds the maximum size');
                }
                $encrypted = '';
                while (strlen($encrypted) < $length && !feof($handle)) {
                    $part = fread($handle, $length - strlen($encrypted));
                    if ($part === false || $part === '') {
                        break;
                    }
                    $encrypted .= $part;
                }
                if (strlen($encrypted) !== $length) {
                    throw new RuntimeException('Backup chunk is truncated');
                }
                $plain = $this->secretStore->decrypt($encrypted);
                if ($endMarkerSeen) {
                    throw new RuntimeException('Unexpected encrypted data after backup final marker');
                }
                if (str_starts_with($plain, "\0AM-BACKUP-END:")) {
                    $endInfo = json_decode(substr($plain, strlen("\0AM-BACKUP-END:")), true);
                    if (!is_array($endInfo)
                        || ($endInfo['chunks'] ?? null) !== $chunks
                        || ($endInfo['bytes'] ?? null) !== $plainBytes) {
                        throw new RuntimeException('Backup final authentication marker is invalid');
                    }
                    $endMarkerSeen = true;
                    continue;
                }
                if ($plain === '') {
                    throw new RuntimeException('Backup contains an empty data chunk');
                }
                $callback($plain);
                $chunks++;
                $plainBytes += strlen($plain);
            }
            if ($chunks === 0) {
                throw new RuntimeException('Backup contains no data chunks');
            }
        } finally {
            fclose($handle);
        }
    }

    private function writeEncryptedChunk($destination, $chunk) {
        $encrypted = $this->secretStore->encrypt($chunk);
        $length = strlen($encrypted);
        if ($length > 1500000
            || strlen(pack('N', $length)) !== 4) {
            throw new RuntimeException('Encrypted backup chunk length is invalid');
        }
        $this->writeStream($destination, pack('N', $length));
        $this->writeStream($destination, $encrypted);
    }

    private function uploadRemote($localPath, $remoteConfig) {
        $sftp = $this->connectSftp($remoteConfig);
        $directory = $remoteConfig['remote_directory'];
        if (!$sftp->is_dir($directory) && !$sftp->mkdir($directory, -1, true)) {
            throw new RuntimeException('Unable to create the configured remote backup directory');
        }
        $id = basename($localPath, '.ambackup');
        $remoteName = $this->remoteBackupPrefix() . $id . '.ambackup';
        $remotePath = rtrim($directory, '/') . '/' . $remoteName;
        $temporaryRemotePath = $remotePath . '.partial';
        if (!$sftp->put($temporaryRemotePath, $localPath, \phpseclib3\Net\SFTP::SOURCE_LOCAL_FILE)) {
            throw new RuntimeException('SFTP upload failed');
        }
        if (!$sftp->rename($temporaryRemotePath, $remotePath)) {
            $sftp->delete($temporaryRemotePath);
            throw new RuntimeException('Unable to finalize remote backup upload');
        }
        if (!$sftp->chmod(0600, $remotePath)) {
            $sftp->delete($remotePath);
            throw new RuntimeException('Unable to secure remote backup file permissions');
        }
    }

    private function connectSftp($remoteConfig) {
        $autoload = dirname(__DIR__) . '/vendor/autoload.php';
        if (!is_file($autoload)) {
            throw new RuntimeException('phpseclib is not installed; run composer install before enabling SFTP backups');
        }
        require_once $autoload;
        if (!class_exists('\\phpseclib3\\Net\\SFTP')) {
            throw new RuntimeException('phpseclib SFTP support is unavailable');
        }

        $sftp = new \phpseclib3\Net\SFTP($remoteConfig['host'], (int)$remoteConfig['port'], 20);
        $serverKey = $sftp->getServerPublicHostKey();
        if (!is_string($serverKey) || $serverKey === '') {
            throw new RuntimeException('Unable to read SFTP server host key');
        }
        $actualFingerprint = 'SHA256:' . rtrim(base64_encode(hash('sha256', $serverKey, true)), '=');
        if (!hash_equals($remoteConfig['host_fingerprint'], $actualFingerprint)) {
            throw new RuntimeException('SFTP host fingerprint mismatch; refusing remote connection');
        }

        if ($remoteConfig['auth_method'] === 'private_key') {
            $keyText = $this->decryptStoredSecret($remoteConfig['private_key'] ?? '');
            $passphrase = $this->decryptStoredSecret($remoteConfig['private_key_passphrase'] ?? '');
            $key = \phpseclib3\Crypt\PublicKeyLoader::load($keyText, $passphrase ?: false);
            $loggedIn = $sftp->login($remoteConfig['username'], $key);
        } else {
            $password = $this->decryptStoredSecret($remoteConfig['password'] ?? '');
            $loggedIn = $sftp->login($remoteConfig['username'], $password);
        }
        if (!$loggedIn) {
            throw new RuntimeException('SFTP authentication failed');
        }
        return $sftp;
    }

    private function pruneExpiredBackups($includeRemote = true) {
        $backupConfig = $this->readConfig();
        $retentionDays = max(1, (int)($backupConfig['retention_days'] ?? $this->config->get('backup.retention_days', 14)));
        $cutoff = time() - ($retentionDays * 86400);
        foreach (glob($this->backupDirectory . DIRECTORY_SEPARATOR . 'backup-*.json') ?: [] as $metadataPath) {
            $metadata = json_decode(file_get_contents($metadataPath), true);
            if (!is_array($metadata) || !isset($metadata['created_at'], $metadata['id'])) {
                continue;
            }
            $createdAt = strtotime($metadata['created_at']);
            if ($createdAt !== false && $createdAt < $cutoff && $this->isValidId($metadata['id'])) {
                $backupPath = $this->backupPath($metadata['id']);
                if (is_file($backupPath) && !unlink($backupPath)) {
                    throw new RuntimeException('Unable to remove an expired local backup');
                }
                if (!unlink($metadataPath)) {
                    throw new RuntimeException('Unable to remove expired local backup metadata');
                }
            }
        }

        $remoteConfig = $this->readConfig();
        if ($includeRemote && !empty($remoteConfig['enabled'])) {
            $sftp = $this->connectSftp($remoteConfig);
            $directory = $remoteConfig['remote_directory'];
            $items = $sftp->nlist($directory);
            if (!is_array($items)) {
                throw new RuntimeException('Unable to list remote backups for retention cleanup');
            }
            $cutoffId = gmdate('Ymd\THis\Z', $cutoff);
            $prefix = preg_quote($this->remoteBackupPrefix(), '/');
            foreach ($items as $item) {
                if (!preg_match('/^' . $prefix . 'backup-(\d{8}T\d{6}Z)-[a-f0-9]{12}\.ambackup$/', basename($item), $matches)) {
                    continue;
                }
                if ($matches[1] < $cutoffId && !$sftp->delete(rtrim($directory, '/') . '/' . basename($item))) {
                    throw new RuntimeException('Unable to remove an expired remote backup');
                }
            }
        }
    }

    private function readConfig() {
        if (!is_file($this->backupConfigFile)) {
            return [];
        }
        $config = json_decode(file_get_contents($this->backupConfigFile), true);
        return is_array($config) ? $config : [];
    }

    private function decryptStoredSecret($value) {
        if (!is_string($value) || $value === '') {
            return '';
        }
        return $this->secretStore->decrypt($value);
    }

    private function writeJsonFile($path, $data) {
        $temporary = $path . '.' . bin2hex(random_bytes(8)) . '.tmp';
        $json = json_encode($data, JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR);
        if (file_put_contents($temporary, $json, LOCK_EX) === false) {
            return false;
        }
        chmod($temporary, 0600);
        if (!rename($temporary, $path)) {
            unlink($temporary);
            return false;
        }
        chmod($path, 0600);
        return true;
    }

    private function removeDirectory($directory) {
        if (!is_dir($directory) || is_link($directory)) {
            return;
        }
        $iterator = new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator($directory, FilesystemIterator::SKIP_DOTS),
            RecursiveIteratorIterator::CHILD_FIRST
        );
        foreach ($iterator as $item) {
            if ($item->isLink() || $item->isFile()) {
                unlink($item->getPathname());
            } elseif ($item->isDir()) {
                rmdir($item->getPathname());
            }
        }
        rmdir($directory);
    }

    private function backupPath($id) {
        return $this->backupDirectory . DIRECTORY_SEPARATOR . $id . '.ambackup';
    }

    private function metadataPath($id) {
        return $this->backupDirectory . DIRECTORY_SEPARATOR . $id . '.json';
    }

    private function remoteBackupPrefix() {
        return 'admin-manager-' . substr(hash('sha256', dirname(__DIR__)), 0, 12) . '-';
    }

    private function isValidId($id) {
        return is_string($id) && preg_match('/^backup-\d{8}T\d{6}Z-[a-f0-9]{12}$/', $id) === 1;
    }

    private function isWithinRoot($path, $root) {
        $root = rtrim($root, DIRECTORY_SEPARATOR);
        return $path === $root || strpos($path, $root . DIRECTORY_SEPARATOR) === 0;
    }
}
