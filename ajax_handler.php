<?php
require_once 'includes/Config.php';
require_once 'includes/Auth.php';
require_once 'includes/FileManager.php';
require_once 'includes/DatabaseManager.php';
require_once 'includes/EmailManager.php';
require_once 'includes/UploadManager.php';
require_once 'includes/BackupManager.php';

// Initialize classes
$config = Config::getInstance();
$auth = new Auth();

// Check authentication
if (!$auth->isLoggedIn()) {
    http_response_code(401);
    echo json_encode(['success' => false, 'message' => 'Authentication required']);
    exit;
}

// Set content type
header('Content-Type: application/json');
header('Cache-Control: no-store');

$requestMethod = $_SERVER['REQUEST_METHOD'] ?? 'GET';
if (!in_array($requestMethod, ['GET', 'POST'], true)) {
    http_response_code(405);
    header('Allow: GET, POST');
    echo json_encode(['success' => false, 'message' => 'Method not allowed']);
    exit;
}

if ($requestMethod === 'POST') {
    $csrfToken = $_SERVER['HTTP_X_CSRF_TOKEN'] ?? ($_POST['csrf_token'] ?? null);
    if (!$auth->validateCsrfToken($csrfToken)) {
        http_response_code(403);
        echo json_encode(['success' => false, 'message' => 'Invalid CSRF token']);
        exit;
    }
}

$fileManager = new FileManager();
$dbManager = new DatabaseManager();
$emailManager = new EmailManager();
$uploadManager = new UploadManager();
$backupManager = new BackupManager();

// Sanitize action
$actionInput = requestString($_GET, 'action') ?: requestString($_POST, 'action');
$action = preg_replace('/[^a-zA-Z0-9_]/', '', $actionInput);
$getActions = [
    'get_directory_contents', 'read_file', 'download_file', 'get_staged_uploads', 'search_files',
    'get_zip_contents', 'get_db_config', 'get_db_tables', 'get_table_structure', 'get_table_data',
    'get_table_primary_key', 'get_email_accounts', 'get_email_account', 'get_email_messages',
    'get_email_message', 'get_full_email_message', 'list_imap_folders', 'get_smtp_config',
    'get_smtp_status', 'read_admin_log', 'download_admin_log', 'get_current_user', 'get_watchlist',
    'get_backup_config', 'get_backups'
];
if ($requestMethod === 'GET' && !in_array($action, $getActions, true)) {
    http_response_code(405);
    header('Allow: POST');
    echo json_encode(['success' => false, 'message' => 'This action requires POST']);
    exit;
}

function logAudit($action, $details = '') {
    $logFile = Config::getInstance()->getConfigPath() . 'admin_audit.log';
    $username = $_SESSION['username'] ?? 'unknown';
    $ip = $_SERVER['REMOTE_ADDR'] ?? 'unknown';
    $entry = json_encode([
        'timestamp' => gmdate('c'),
        'action' => str_replace(["\r", "\n"], ' ', (string)$action),
        'username' => str_replace(["\r", "\n"], ' ', (string)$username),
        'ip' => str_replace(["\r", "\n"], ' ', (string)$ip),
        'details' => str_replace(["\r", "\n"], ' ', (string)$details)
    ], JSON_UNESCAPED_SLASHES) . "\n";
    if (file_put_contents($logFile, $entry, FILE_APPEND | LOCK_EX) === false) {
        error_log('Unable to write administrator audit event');
    }
}

function managedRoot() {
    $root = $_SERVER['DOCUMENT_ROOT'] ?? '';
    if ($root === '') {
        $root = __DIR__;
    }
    return realpath($root);
}

function isWithinManagedRoot($path, $root) {
    $root = rtrim($root, DIRECTORY_SEPARATOR);
    return $path === $root || strpos($path, $root . DIRECTORY_SEPARATOR) === 0;
}

function resolveManagedPath($requestedPath) {
    $root = managedRoot();
    $resolved = is_string($requestedPath) ? realpath($requestedPath) : false;
    if ($root === false || $resolved === false || !isWithinManagedRoot($resolved, $root)) {
        return false;
    }
    return $resolved;
}

function requestString($source, $key) {
    return isset($source[$key]) && is_string($source[$key]) ? $source[$key] : '';
}

function requestInteger($source, $key, $default) {
    if (!isset($source[$key]) || (!is_string($source[$key]) && !is_int($source[$key]))) {
        return $default;
    }

    $value = filter_var($source[$key], FILTER_VALIDATE_INT);
    return $value === false ? $default : $value;
}

try {
    switch ($action) {
        // File Manager Actions
        case 'get_directory_contents':
            $path = isset($_GET['path']) ? resolveManagedPath(requestString($_GET, 'path')) : managedRoot();
            if ($path === false) {
                http_response_code(400);
                echo json_encode(['success' => false, 'message' => 'Invalid directory path']);
                break;
            }
            $showHidden = isset($_GET['show_hidden']) ? (bool)filter_var($_GET['show_hidden'], FILTER_VALIDATE_BOOLEAN) : false;
            $result = $fileManager->getDirectoryContents($path, $showHidden);
            echo json_encode($result);
            break;
            
        case 'create_folder':
            $path = isset($_POST['path']) ? resolveManagedPath(requestString($_POST, 'path')) : false;
            $nameInput = requestString($_POST, 'name');
            $name = basename($nameInput);
            if ($path === false || $name === '' || $name === '.' || $name === '..' || $name !== $nameInput) {
                http_response_code(400);
                echo json_encode(['success' => false, 'message' => 'Invalid folder path or name']);
                break;
            }
            $result = $fileManager->createFolder($path, $name);
            echo json_encode($result);
            logAudit('create_folder', $name . ' in ' . $path);
            break;
            
        case 'rename_folder':
            $oldPath = isset($_POST['old_path']) ? resolveManagedPath(requestString($_POST, 'old_path')) : false;
            $newNameInput = requestString($_POST, 'new_name');
            $newName = basename($newNameInput);
            if ($oldPath === false || $oldPath === managedRoot() || $newName === '' || $newName === '.' || $newName === '..' || $newName !== $newNameInput) {
                http_response_code(400);
                echo json_encode(['success' => false, 'message' => 'Invalid folder path or name']);
                break;
            }
            $result = $fileManager->renameFolder($oldPath, $newName);
            echo json_encode($result);
            logAudit('rename_folder', $oldPath . ' to ' . $newName);
            break;
            
        case 'delete_folder':
            $path = isset($_POST['path']) ? resolveManagedPath(requestString($_POST, 'path')) : false;
            if ($path === false || $path === managedRoot()) {
                http_response_code(400);
                echo json_encode(['success' => false, 'message' => 'Invalid folder path']);
                break;
            }
            $result = $fileManager->deleteFolder($path);
            echo json_encode($result);
            logAudit('delete_folder', $path);
            break;
            
        case 'delete_file':
            $path = isset($_POST['path']) ? resolveManagedPath(requestString($_POST, 'path')) : false;
            if ($path === false || $path === managedRoot()) {
                http_response_code(400);
                echo json_encode(['success' => false, 'message' => 'Invalid file path']);
                break;
            }
            $result = $fileManager->deleteFile($path);
            echo json_encode($result);
            logAudit('delete_file', $path);
            break;
            
        case 'change_permissions':
            $path = resolveManagedPath(requestString($_POST, 'path'));
            $permissions = $_POST['permissions'] ?? '';
            if ($path === false || $path === managedRoot() || !preg_match('/^[0-7]{3,4}$/', (string)$permissions)) {
                http_response_code(400);
                echo json_encode(['success' => false, 'message' => 'Invalid path or permission mode']);
                break;
            }
            $result = $fileManager->changePermissions($path, $permissions);
            echo json_encode($result);
            break;
            
        case 'read_file':
            $filePath = isset($_GET['file']) ? resolveManagedPath(requestString($_GET, 'file')) : false;
            $startLine = isset($_GET['start_line']) ? (int)$_GET['start_line'] : 0;
            $lines = isset($_GET['lines']) ? (int)$_GET['lines'] : 1000;
            if ($filePath === false) {
                http_response_code(400);
                echo json_encode(['success' => false, 'message' => 'Invalid file path']);
                break;
            }
            $result = $fileManager->readFile($filePath, $startLine, $lines);
            // Convert content array to string for frontend compatibility
            if (isset($result['content']) && is_array($result['content'])) {
                $result['content'] = implode("\n", $result['content']);
            }
            echo json_encode($result);
            break;
            
        case 'download_file':
            $filePath = isset($_GET['file']) ? resolveManagedPath(requestString($_GET, 'file')) : false;
            if ($filePath === false || !is_file($filePath) || !is_readable($filePath)) {
                http_response_code(404);
                echo 'File not found or not accessible.';
                exit;
            }
            $fileName = basename($filePath);
            $safeFileName = preg_replace('/[^a-zA-Z0-9._-]/', '_', $fileName);
            header('Content-Description: File Transfer');
            header('Content-Type: application/octet-stream');
            header("Content-Disposition: attachment; filename=\"{$safeFileName}\"; filename*=UTF-8''" . rawurlencode($fileName));
            header('Expires: 0');
            header('Cache-Control: must-revalidate');
            header('Pragma: public');
            header('Content-Length: ' . filesize($filePath));
            readfile($filePath);
            exit;
            
        case 'write_file':
            $filePath = isset($_POST['file']) ? resolveManagedPath(requestString($_POST, 'file')) : false;
            $content = $_POST['content'] ?? '';
            if ($filePath === false || !is_file($filePath)) {
                http_response_code(400);
                echo json_encode(['success' => false, 'message' => 'Invalid file path']);
                break;
            }
            $result = $fileManager->writeFile($filePath, $content);
            echo json_encode($result);
            logAudit('write_file', $filePath);
            break;
            
        case 'upload_file':
            if (isset($_FILES['file'])) {
                $result = $uploadManager->stageUpload($_FILES['file']);
                echo json_encode($result);
                logAudit('upload_file_staged', $_FILES['file']['name'] ?? 'unknown');
            } else {
                echo json_encode(['success' => false, 'message' => 'No file uploaded']);
            }
            break;

        case 'get_staged_uploads':
            echo json_encode($uploadManager->getStagedUploads());
            break;

        case 'deploy_staged_upload':
            $result = $uploadManager->deploy($_POST['upload_id'] ?? '', $_POST['directory'] ?? '');
            echo json_encode($result);
            logAudit('deploy_staged_upload', ($_POST['upload_id'] ?? '') . ' to ' . ($_POST['directory'] ?? ''));
            break;

        case 'delete_staged_upload':
            $result = $uploadManager->deleteStagedUpload($_POST['upload_id'] ?? '');
            echo json_encode($result);
            logAudit('delete_staged_upload', $_POST['upload_id'] ?? '');
            break;

        case 'get_backup_config':
            echo json_encode(['success' => true, 'config' => $backupManager->getPublicConfig()]);
            break;

        case 'get_backups':
            echo json_encode($backupManager->listBackups());
            break;

        case 'save_backup_config':
            $result = $backupManager->saveConfig($_POST);
            echo json_encode($result);
            if ($result['success']) {
                logAudit('save_backup_config', 'SFTP and schedule settings updated');
            }
            break;

        case 'create_backup':
            $result = $backupManager->createBackup(false);
            echo json_encode($result);
            if (!empty($result['backup']['id'])) {
                logAudit('create_backup', $result['backup']['id'] . ' status=' . ($result['backup']['remote_status'] ?? 'unknown'));
            }
            break;

        case 'verify_backup':
            $result = $backupManager->verifyBackup(requestString($_POST, 'backup_id'));
            echo json_encode($result);
            logAudit('verify_backup', requestString($_POST, 'backup_id'));
            break;

        case 'delete_backup':
            $backupId = requestString($_POST, 'backup_id');
            $result = $backupManager->deleteBackup($backupId);
            echo json_encode($result);
            if ($result['success']) {
                logAudit('delete_backup', $backupId);
            }
            break;
            
        case 'search_files':
            $path = isset($_GET['path']) ? resolveManagedPath(requestString($_GET, 'path')) : managedRoot();
            $query = preg_replace('/[^a-zA-Z0-9_\-\.]/', '', requestString($_GET, 'query'));
            $maxResults = isset($_GET['max_results']) ? (int)$_GET['max_results'] : 100;
            if ($path === false) {
                http_response_code(400);
                echo json_encode(['success' => false, 'message' => 'Invalid directory path']);
                break;
            }
            $result = $fileManager->searchFiles($path, $query, $maxResults);
            echo json_encode($result);
            break;
            
        case 'rename_file':
            $oldPath = isset($_POST['old_path']) ? resolveManagedPath(requestString($_POST, 'old_path')) : false;
            $newNameInput = requestString($_POST, 'new_name');
            $newName = basename($newNameInput);
            if ($oldPath === false || $newName === '' || $newName === '.' || $newName === '..' || $newName !== $newNameInput) {
                http_response_code(400);
                echo json_encode(['success' => false, 'message' => 'Invalid file path or name']);
                break;
            }
            $result = $fileManager->renameFile($oldPath, $newName);
            echo json_encode($result);
            logAudit('rename_file', $oldPath . ' to ' . $newName);
            break;
            
        // Zip/Unzip Actions
        case 'create_zip':
            $sourcePath = isset($_POST['source_path']) ? resolveManagedPath($_POST['source_path']) : false;
            $zipNameInput = $_POST['zip_name'] ?? '';
            $zipName = is_string($zipNameInput) ? basename($zipNameInput) : '';
            $includeHidden = isset($_POST['include_hidden']) ? (bool)filter_var($_POST['include_hidden'], FILTER_VALIDATE_BOOLEAN) : false;
            
            if ($sourcePath === false || $sourcePath === managedRoot() || $zipName === '' || $zipName === '.' || $zipName === '..' || $zipName !== $zipNameInput) {
                echo json_encode(['success' => false, 'message' => 'Invalid source path']);
                break;
            }
            
            $zipPath = dirname($sourcePath) . '/' . $zipName;
            if (!preg_match('/\.zip$/i', $zipName)) {
                $zipPath .= '.zip';
            }
            if (file_exists($zipPath) || is_link($zipPath)) {
                echo json_encode(['success' => false, 'message' => 'Zip destination already exists']);
                break;
            }
            
            $result = $fileManager->createZip($sourcePath, $zipPath, $includeHidden);
            echo json_encode($result);
            logAudit('create_zip', $sourcePath . ' to ' . $zipPath);
            break;
            
        case 'extract_zip':
            $zipPath = isset($_POST['zip_path']) ? resolveManagedPath($_POST['zip_path']) : false;
            $extractPath = isset($_POST['extract_path']) ? resolveManagedPath($_POST['extract_path']) : false;
            
            if ($zipPath === false || !is_file($zipPath)) {
                echo json_encode(['success' => false, 'message' => 'Invalid zip file path']);
                break;
            }
            
            if ($extractPath === false || !is_dir($extractPath)) {
                echo json_encode(['success' => false, 'message' => 'Invalid extraction directory']);
                break;
            }
            
            $result = $fileManager->extractZip($zipPath, $extractPath);
            echo json_encode($result);
            logAudit('extract_zip', $zipPath . ' to ' . $extractPath);
            break;
            
        case 'get_zip_contents':
            $zipPath = isset($_GET['zip_path']) ? resolveManagedPath($_GET['zip_path']) : false;
            
            if ($zipPath === false || !is_file($zipPath)) {
                echo json_encode(['success' => false, 'message' => 'Invalid zip file path']);
                break;
            }
            
            $result = $fileManager->getZipContents($zipPath);
            echo json_encode($result);
            break;
            
        // Database Actions
        case 'get_db_config':
            $result = $dbManager->getPublicConfig();
            echo json_encode(['success' => true, 'config' => $result]);
            break;
            
        case 'save_db_config':
            $dbConfig = $_POST['db_config'] ?? [];
            if (is_string($dbConfig)) {
                $dbConfig = json_decode($dbConfig, true);
            }
            $result = $dbManager->saveConfig($dbConfig);
            echo json_encode(['success' => $result, 'message' => $result ? 'Configuration saved' : 'Failed to save configuration']);
            break;
            
        case 'test_db_connection':
            $dbConfig = $_POST['db_config'] ?? [];
            if (is_string($dbConfig)) {
                $dbConfig = json_decode($dbConfig, true);
            }
            if (!is_array($dbConfig)) {
                echo json_encode(['success' => false, 'message' => 'Invalid database configuration']);
                break;
            }
            $result = $dbManager->testConnection($dbConfig);
            echo json_encode($result);
            break;
            
        case 'get_db_tables':
            $result = $dbManager->getTables();
            echo json_encode($result);
            break;
            
        case 'get_table_structure':
            $tableName = requestString($_GET, 'table');
            $result = $dbManager->getTableStructure($tableName);
            echo json_encode($result);
            break;
            
        case 'get_table_data':
            $tableName = requestString($_GET, 'table');
            $limit = requestInteger($_GET, 'limit', 100);
            $offset = requestInteger($_GET, 'offset', 0);
            $search = requestString($_GET, 'search');
            $orderBy = requestString($_GET, 'order_by');
            $orderDir = requestString($_GET, 'order_dir') ?: 'ASC';
            $result = $dbManager->getTableData($tableName, $limit, $offset, $search, $orderBy, $orderDir);
            echo json_encode($result);
            break;
            
        case 'execute_query':
            $query = requestString($_POST, 'query');
            // Only allow SELECT or SHOW queries for safety
            if (!preg_match('/^\s*(SELECT|SHOW)\s/i', $query)) {
                echo json_encode(['success' => false, 'message' => 'Only SELECT and SHOW queries are allowed.']);
                break;
            }
            $result = $dbManager->executeQuery($query);
            echo json_encode($result);
            logAudit('execute_query', $query);
            break;
            
        case 'delete_db_record':
            $tableName = requestString($_POST, 'table');
            $primaryKey = requestString($_POST, 'primary_key');
            $primaryValue = requestString($_POST, 'primary_value');
            $result = $dbManager->deleteRecord($tableName, $primaryKey, $primaryValue);
            echo json_encode($result);
            logAudit('delete_db_record', $tableName . ' ' . $primaryKey . '=' . $primaryValue);
            break;
            
        case 'get_table_primary_key':
            $tableName = requestString($_GET, 'table');
            $result = $dbManager->getPrimaryKey($tableName);
            echo json_encode($result);
            break;
            
        // Email Actions
        case 'get_email_accounts':
            $accounts = $emailManager->getEmailAccounts();
            echo json_encode(['success' => true, 'accounts' => $accounts]);
            break;
            
        case 'get_email_account':
            $id = requestString($_GET, 'id');
            $account = $emailManager->getEmailAccount($id);
            if ($account) {
                unset($account['password'], $account['imap_pass']);
                echo json_encode(['success' => true, 'account' => $account]);
            } else {
                echo json_encode(['success' => false, 'message' => 'Email account not found']);
            }
            break;
            
        case 'save_email_account':
            // Sanitize email account data
            $sanitized = array_map('strip_tags', $_POST);
            if (isset($sanitized['email'])) {
                $sanitized['email'] = filter_var($sanitized['email'], FILTER_SANITIZE_EMAIL);
            }
            $result = $emailManager->saveEmailAccount($sanitized);
            echo json_encode($result);
            break;
            
        case 'delete_email_account':
            $accountId = $_POST['account_id'] ?? '';
            $result = $emailManager->deleteEmailAccount($accountId);
            echo json_encode($result);
            break;
            
        case 'get_email_messages':
            $accountId = $_GET['account_id'] ?? '';
            $result = $emailManager->getEmailMessages($accountId);
            echo json_encode($result);
            break;
            
        case 'get_email_message':
            $messageId = $_GET['message_id'] ?? '';
            $result = $emailManager->getEmailMessage($messageId);
            echo json_encode($result);
            break;
            
        case 'mark_email_read_status':
            $accountId = $_POST['account_id'] ?? '';
            $emailId = $_POST['email_id'] ?? '';
            $read = isset($_POST['read']) ? (bool)$_POST['read'] : true;
            $result = $emailManager->markEmailReadStatus($accountId, $emailId, $read);
            echo json_encode($result);
            break;
        case 'delete_email':
            $accountId = $_POST['account_id'] ?? '';
            $emailId = $_POST['email_id'] ?? '';
            $result = $emailManager->deleteEmail($accountId, $emailId);
            echo json_encode($result);
            break;
            
        case 'get_full_email_message':
            $accountId = $_GET['account_id'] ?? '';
            $emailId = $_GET['email_id'] ?? '';
            $result = $emailManager->getFullEmailMessage($accountId, $emailId);
            echo json_encode($result);
            break;
            
        case 'move_email_to_folder':
            $accountId = $_POST['account_id'] ?? '';
            $emailId = $_POST['email_id'] ?? '';
            $folder = $_POST['folder'] ?? '';
            $result = $emailManager->moveEmailToFolder($accountId, $emailId, $folder);
            echo json_encode($result);
            break;
        case 'list_imap_folders':
            $accountId = $_GET['account_id'] ?? '';
            $result = $emailManager->listImapFolders($accountId);
            echo json_encode($result);
            break;
            
        // SMTP Actions
        case 'get_smtp_config':
            $config = $emailManager->getSmtpConfig();
            echo json_encode(['success' => true, 'config' => $config]);
            break;
            
        case 'save_smtp_config':
            $result = $emailManager->saveSmtpConfig($_POST);
            echo json_encode($result);
            break;
            
        case 'test_smtp_connection':
            $result = $emailManager->testSmtpConnection($_POST);
            echo json_encode($result);
            break;
            
        case 'get_smtp_status':
            $result = $emailManager->getSmtpStatus();
            echo json_encode($result);
            break;
            
        case 'send_smtp_message':
            // Sanitize SMTP message data
            $sanitized = array_map('strip_tags', $_POST);
            if (isset($sanitized['to'])) {
                $sanitized['to'] = filter_var($sanitized['to'], FILTER_SANITIZE_EMAIL);
            }
            $result = $emailManager->sendSmtpMessage($sanitized);
            echo json_encode($result);
            break;
            
        // Log Analysis Actions
        case 'forward_email':
            $email = filter_var(requestString($_POST, 'email'), FILTER_VALIDATE_EMAIL);
            $data = $_POST['data'] ?? '';
            
            if (is_string($data)) {
                $data = json_decode($data, true);
            }
            
            if (!$email) {
                echo json_encode(['success' => false, 'message' => 'Invalid email address']);
            } elseif ($data && is_array($data)) {
                $subject = '🔍 LOG ANALYSIS REPORT';
                $htmlContent = $emailManager->generateEmailTemplate($data);
                
                $headers = 'From: Log Center <admin@yourdomain.com>' . "\r\n" .
                          'Reply-To: admin@yourdomain.com' . "\r\n" .
                          'Content-Type: text/html; charset=UTF-8' . "\r\n" .
                          'X-Mailer: Log Report' . "\r\n";
                
                if (mail($email, $subject, $htmlContent, $headers)) {
                    echo json_encode(['success' => true, 'message' => 'Email sent successfully']);
                } else {
                    echo json_encode(['success' => false, 'message' => 'Failed to send email']);
                }
            } else {
                echo json_encode(['success' => false, 'message' => 'Invalid data format']);
            }
            break;
            
        case 'delete_log_records':
            $filePath = isset($_POST['file']) ? resolveManagedPath($_POST['file']) : false;
            $ids = isset($_POST['ids']) ? json_decode($_POST['ids'], true) : [];
            if ($filePath === false || !is_file($filePath) || !is_writable($filePath) || !is_array($ids)) {
                echo json_encode(['success' => false, 'message' => 'File not found or not writable.']);
                break;
            }
            $ext = strtolower(pathinfo($filePath, PATHINFO_EXTENSION));
            $lines = file($filePath, FILE_IGNORE_NEW_LINES);
            $newLines = [];
            foreach ($lines as $i => $line) {
                if (!in_array($i, $ids)) $newLines[] = $line;
            }
            if (file_put_contents($filePath, implode("\n", $newLines)) !== false) {
                echo json_encode(['success' => true, 'message' => 'Selected records deleted.']);
            } else {
                echo json_encode(['success' => false, 'message' => 'Failed to delete records.']);
            }
            break;
        case 'forward_log_records':
            $filePath = isset($_POST['file']) ? resolveManagedPath($_POST['file']) : false;
            $ids = isset($_POST['ids']) ? json_decode($_POST['ids'], true) : [];
            $emailInput = $_POST['email'] ?? '';
            $email = is_string($emailInput) ? filter_var($emailInput, FILTER_VALIDATE_EMAIL) : false;
            if ($filePath === false || !is_file($filePath) || !is_array($ids)) {
                echo json_encode(['success' => false, 'message' => 'File not found.']);
                break;
            }
            if (!$email) {
                echo json_encode(['success' => false, 'message' => 'Invalid email address.']);
                break;
            }
            $lines = file($filePath, FILE_IGNORE_NEW_LINES);
            $selected = [];
            foreach ($ids as $i) {
                if (isset($lines[$i])) $selected[] = $lines[$i];
            }
            $ext = strtolower(pathinfo($filePath, PATHINFO_EXTENSION));
            $subject = 'Forwarded Log Records';
            $body = '';
            $headers = 'From: Admin Panel <admin@yourdomain.com>' . "\r\n" .
                       'Content-Type: text/plain; charset=UTF-8' . "\r\n";
            if ($ext === 'csv') {
                $body = implode("\n", $selected);
            } else if ($ext === 'log' || $ext === 'txt' || $ext === 'json') {
                $body = implode("\n", $selected);
            } else {
                $body = implode("\n", $selected);
            }
            if (mail($email, $subject, $body, $headers)) {
                echo json_encode(['success' => true, 'message' => 'Records forwarded to email.']);
            } else {
                echo json_encode(['success' => false, 'message' => 'Failed to send email.']);
            }
            break;

        case 'read_admin_log':
            $logName = requestString($_GET, 'name');
            $logFiles = [
                'admin_error' => Config::getInstance()->getConfigPath() . 'admin_error.log',
                'admin_audit' => Config::getInstance()->getConfigPath() . 'admin_audit.log'
            ];
            if (!isset($logFiles[$logName])) {
                http_response_code(400);
                echo json_encode(['success' => false, 'message' => 'Invalid log selection']);
                break;
            }
            $contents = '';
            if (is_file($logFiles[$logName])) {
                $size = filesize($logFiles[$logName]);
                $handle = fopen($logFiles[$logName], 'rb');
                if ($handle === false) {
                    echo json_encode(['success' => false, 'message' => 'Unable to read selected log']);
                    break;
                }
                $offset = max(0, $size - 2097152);
                if ($offset > 0) {
                    fseek($handle, $offset);
                    fgets($handle);
                }
                $contents = stream_get_contents($handle);
                fclose($handle);
            }
            if ($contents === false) {
                echo json_encode(['success' => false, 'message' => 'Unable to read selected log']);
                break;
            }
            echo json_encode(['success' => true, 'content' => $contents]);
            break;

        case 'download_admin_log':
            $logName = requestString($_GET, 'name');
            $logFiles = [
                'admin_error' => Config::getInstance()->getConfigPath() . 'admin_error.log',
                'admin_audit' => Config::getInstance()->getConfigPath() . 'admin_audit.log'
            ];
            if (!isset($logFiles[$logName]) || !is_file($logFiles[$logName]) || !is_readable($logFiles[$logName])) {
                http_response_code(404);
                echo 'Log not found.';
                exit;
            }
            header('Content-Type: text/plain; charset=UTF-8');
            header('Content-Disposition: attachment; filename="' . $logName . '.log"');
            header('Content-Length: ' . filesize($logFiles[$logName]));
            readfile($logFiles[$logName]);
            exit;
            
        // Authentication Actions
        case 'logout':
            $result = $auth->logout();
            echo json_encode($result);
            break;
            
        case 'get_current_user':
            $user = $auth->getCurrentUser();
            echo json_encode(['success' => true, 'user' => $user]);
            break;
            
        // Watch List Actions
        case 'get_watchlist':
            $watchlistFile = $config->getConfigPath() . 'watchlist.json';
            $watchlist = file_exists($watchlistFile) ? json_decode(file_get_contents($watchlistFile), true) : [];
            if (!is_array($watchlist)) {
                http_response_code(500);
                echo json_encode(['success' => false, 'message' => 'Watch list data is invalid']);
                break;
            }
            foreach ($watchlist as &$entry) {
                if (is_array($entry) && in_array($entry['status'] ?? '', ['safe', 'phishing'], true)) {
                    $entry['status'] = 'unknown';
                    $entry['last_scan'] = null;
                }
            }
            unset($entry);
            echo json_encode(['success' => true, 'watchlist' => $watchlist]);
            break;
        case 'add_watchlist_url':
            $watchlistFile = $config->getConfigPath() . 'watchlist.json';
            $watchlist = file_exists($watchlistFile) ? json_decode(file_get_contents($watchlistFile), true) : [];
            $url = requestString($_POST, 'url');
            $urlParts = parse_url($url);
            $label = strip_tags($_POST['label'] ?? '');
            if (!is_array($watchlist) || filter_var($url, FILTER_VALIDATE_URL) === false
                || !is_array($urlParts) || !in_array(strtolower($urlParts['scheme'] ?? ''), ['http', 'https'], true)) {
                echo json_encode(['success' => false, 'message' => 'A valid HTTP or HTTPS URL is required']);
                break;
            }
            $entry = [
                'url' => $url,
                'label' => $label,
                'status' => 'unknown',
                'last_scan' => null,
                'notes' => ''
            ];
            $watchlist[] = $entry;
            file_put_contents($watchlistFile, json_encode($watchlist, JSON_PRETTY_PRINT));
            echo json_encode(['success' => true, 'message' => 'URL added to watch list', 'entry' => $entry]);
            break;
        case 'remove_watchlist_url':
            $watchlistFile = $config->getConfigPath() . 'watchlist.json';
            $watchlist = file_exists($watchlistFile) ? json_decode(file_get_contents($watchlistFile), true) : [];
            $url = requestString($_POST, 'url');
            if (!is_array($watchlist)) {
                echo json_encode(['success' => false, 'message' => 'Watch list data is invalid']);
                break;
            }
            $watchlist = array_filter($watchlist, function($entry) use ($url) {
                return !is_array($entry) || ($entry['url'] ?? null) !== $url;
            });
            file_put_contents($watchlistFile, json_encode(array_values($watchlist), JSON_PRETTY_PRINT));
            echo json_encode(['success' => true, 'message' => 'URL removed from watch list']);
            break;
        case 'rescan_watchlist_url':
            echo json_encode(['success' => false, 'message' => 'Threat-intelligence scanning is not configured; no safety verdict was produced']);
            break;
            
        case 'rename_tool':
            $input = json_decode(file_get_contents('php://input'), true);
            $folder = isset($input['folder']) ? $input['folder'] : '';
            $newName = isset($input['newName']) ? trim($input['newName']) : '';
            if (!$folder || !$newName) {
                echo json_encode(['success' => false, 'error' => 'Missing folder or new name']);
                exit;
            }
            $tools = $config->get('tools', []);
            if (!isset($tools[$folder])) {
                echo json_encode(['success' => false, 'error' => 'Tool not found']);
                exit;
            }
            $tools[$folder]['name'] = $newName;
            if (!$config->set('tools', $tools)) {
                echo json_encode(['success' => false, 'error' => 'Unable to save tool configuration']);
                exit;
            }
            logAudit('rename_tool', $folder . ' to ' . $newName);
            echo json_encode(['success' => true]);
            exit;
            
        default:
            echo json_encode(['success' => false, 'message' => 'Invalid action']);
            break;
    }
} catch (Throwable $e) {
    // Error logging
    $logFile = $config->getConfigPath() . 'admin_error.log';
    $errorMsg = date('Y-m-d H:i:s') . ' | ' . $e->getMessage() . "\n" . $e->getTraceAsString() . "\n";
    file_put_contents($logFile, $errorMsg, FILE_APPEND | LOCK_EX);
    // Show generic error message to user
    $isDebug = $config->get('app.debug', false);
    $userMsg = $isDebug ? $e->getMessage() : 'An internal error occurred. Please contact the administrator.';
    echo json_encode(['success' => false, 'message' => 'Error: ' . $userMsg]);
} 