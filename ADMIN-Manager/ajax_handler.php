<?php
require_once 'includes/Config.php';
require_once 'includes/Auth.php';
require_once 'includes/FileManager.php';
require_once 'includes/DatabaseManager.php';
require_once 'includes/EmailManager.php';

// Initialize classes
$config = Config::getInstance();
$auth = new Auth();
$fileManager = new FileManager();
$dbManager = new DatabaseManager();
$emailManager = new EmailManager();

// Check authentication
if (!$auth->isLoggedIn()) {
    http_response_code(401);
    echo json_encode(['success' => false, 'message' => 'Authentication required']);
    exit;
}

// Set content type
header('Content-Type: application/json');

// Sanitize action
$action = isset($_GET['action']) ? preg_replace('/[^a-zA-Z0-9_]/', '', $_GET['action']) : (isset($_POST['action']) ? preg_replace('/[^a-zA-Z0-9_]/', '', $_POST['action']) : '');

function logAudit($action, $details = '') {
    $logFile = __DIR__ . '/admin_audit.log';
    $username = $_SESSION['username'] ?? 'unknown';
    $ip = $_SERVER['REMOTE_ADDR'] ?? 'unknown';
    $entry = date('Y-m-d H:i:s') . " | $action | $username | $ip | $details\n";
    file_put_contents($logFile, $entry, FILE_APPEND);
}

try {
    switch ($action) {
        // File Manager Actions
        case 'get_directory_contents':
            $path = isset($_GET['path']) ? realpath($_GET['path']) : $_SERVER['DOCUMENT_ROOT'];
            if ($path === false || strpos($path, $_SERVER['DOCUMENT_ROOT']) !== 0) {
                $path = $_SERVER['DOCUMENT_ROOT'];
            }
            $showHidden = isset($_GET['show_hidden']) ? (bool)filter_var($_GET['show_hidden'], FILTER_VALIDATE_BOOLEAN) : false;
            $result = $fileManager->getDirectoryContents($path, $showHidden);
            echo json_encode($result);
            break;
            
        case 'create_folder':
            $path = isset($_POST['path']) ? realpath($_POST['path']) : '';
            $name = isset($_POST['name']) ? basename($_POST['name']) : '';
            if ($path === false || strpos($path, $_SERVER['DOCUMENT_ROOT']) !== 0) {
                $path = $_SERVER['DOCUMENT_ROOT'];
            }
            $result = $fileManager->createFolder($path, $name);
            echo json_encode($result);
            logAudit('create_folder', $name . ' in ' . $path);
            break;
            
        case 'rename_folder':
            $oldPath = isset($_POST['old_path']) ? realpath($_POST['old_path']) : '';
            $newName = isset($_POST['new_name']) ? basename($_POST['new_name']) : '';
            if ($oldPath === false || strpos($oldPath, $_SERVER['DOCUMENT_ROOT']) !== 0) {
                $oldPath = $_SERVER['DOCUMENT_ROOT'];
            }
            $result = $fileManager->renameFolder($oldPath, $newName);
            echo json_encode($result);
            logAudit('rename_folder', $oldPath . ' to ' . $newName);
            break;
            
        case 'delete_folder':
            $path = isset($_POST['path']) ? realpath($_POST['path']) : '';
            if ($path === false || strpos($path, $_SERVER['DOCUMENT_ROOT']) !== 0) {
                $path = $_SERVER['DOCUMENT_ROOT'];
            }
            $result = $fileManager->deleteFolder($path);
            echo json_encode($result);
            logAudit('delete_folder', $path);
            break;
            
        case 'delete_file':
            $path = isset($_POST['path']) ? realpath($_POST['path']) : '';
            if ($path === false || strpos($path, $_SERVER['DOCUMENT_ROOT']) !== 0) {
                $path = $_SERVER['DOCUMENT_ROOT'];
            }
            $result = $fileManager->deleteFile($path);
            echo json_encode($result);
            logAudit('delete_file', $path);
            break;
            
        case 'change_permissions':
            $path = $_POST['path'] ?? '';
            $permissions = $_POST['permissions'] ?? '';
            $result = $fileManager->changePermissions($path, $permissions);
            echo json_encode($result);
            break;
            
        case 'read_file':
            $filePath = isset($_GET['file']) ? realpath($_GET['file']) : '';
            $startLine = isset($_GET['start_line']) ? (int)$_GET['start_line'] : 0;
            $lines = isset($_GET['lines']) ? (int)$_GET['lines'] : 1000;
            if ($filePath === false || strpos($filePath, $_SERVER['DOCUMENT_ROOT']) !== 0) {
                $filePath = '';
            }
            $result = $fileManager->readFile($filePath, $startLine, $lines);
            // Convert content array to string for frontend compatibility
            if (isset($result['content']) && is_array($result['content'])) {
                $result['content'] = implode("\n", $result['content']);
            }
            echo json_encode($result);
            break;
            
        case 'download_file':
            $filePath = isset($_GET['file']) ? realpath($_GET['file']) : '';
            if ($filePath === false || strpos($filePath, $_SERVER['DOCUMENT_ROOT']) !== 0 || !file_exists($filePath) || !is_readable($filePath)) {
                http_response_code(404);
                echo 'File not found or not accessible.';
                exit;
            }
            $fileName = basename($filePath);
            header('Content-Description: File Transfer');
            header('Content-Type: application/octet-stream');
            header('Content-Disposition: attachment; filename="' . $fileName . '"');
            header('Expires: 0');
            header('Cache-Control: must-revalidate');
            header('Pragma: public');
            header('Content-Length: ' . filesize($filePath));
            readfile($filePath);
            exit;
            
        case 'write_file':
            $filePath = isset($_POST['file']) ? realpath($_POST['file']) : '';
            $content = $_POST['content'] ?? '';
            if ($filePath === false || strpos($filePath, $_SERVER['DOCUMENT_ROOT']) !== 0) {
                $filePath = '';
            }
            $result = $fileManager->writeFile($filePath, $content);
            echo json_encode($result);
            logAudit('write_file', $filePath);
            break;
            
        case 'upload_file':
            if (isset($_FILES['file']) && isset($_POST['path'])) {
                $uploadPath = realpath($_POST['path']);
                if ($uploadPath === false || strpos($uploadPath, $_SERVER['DOCUMENT_ROOT']) !== 0) {
                    $uploadPath = $_SERVER['DOCUMENT_ROOT'];
                }
                $result = $fileManager->uploadFile($uploadPath, $_FILES['file']);
                echo json_encode($result);
                logAudit('upload_file', $_FILES['file']['name'] ?? 'unknown');
            } else {
                echo json_encode(['success' => false, 'message' => 'No file uploaded']);
            }
            break;
            
        case 'search_files':
            $path = isset($_GET['path']) ? realpath($_GET['path']) : $_SERVER['DOCUMENT_ROOT'];
            $query = isset($_GET['query']) ? preg_replace('/[^a-zA-Z0-9_\-\.]/', '', $_GET['query']) : '';
            $maxResults = isset($_GET['max_results']) ? (int)$_GET['max_results'] : 100;
            if ($path === false || strpos($path, $_SERVER['DOCUMENT_ROOT']) !== 0) {
                $path = $_SERVER['DOCUMENT_ROOT'];
            }
            $result = $fileManager->searchFiles($path, $query, $maxResults);
            echo json_encode($result);
            break;
            
        case 'rename_file':
            $oldPath = isset($_POST['old_path']) ? realpath($_POST['old_path']) : '';
            $newName = isset($_POST['new_name']) ? basename($_POST['new_name']) : '';
            if ($oldPath === false || strpos($oldPath, $_SERVER['DOCUMENT_ROOT']) !== 0) {
                $oldPath = $_SERVER['DOCUMENT_ROOT'];
            }
            $result = $fileManager->renameFile($oldPath, $newName);
            echo json_encode($result);
            logAudit('rename_file', $oldPath . ' to ' . $newName);
            break;
            
        // Zip/Unzip Actions
        case 'create_zip':
            $sourcePath = isset($_POST['source_path']) ? realpath($_POST['source_path']) : '';
            $zipName = isset($_POST['zip_name']) ? basename($_POST['zip_name']) : '';
            $includeHidden = isset($_POST['include_hidden']) ? (bool)filter_var($_POST['include_hidden'], FILTER_VALIDATE_BOOLEAN) : false;
            
            if ($sourcePath === false || strpos($sourcePath, $_SERVER['DOCUMENT_ROOT']) !== 0) {
                echo json_encode(['success' => false, 'message' => 'Invalid source path']);
                break;
            }
            
            $zipPath = dirname($sourcePath) . '/' . $zipName;
            if (!preg_match('/\.zip$/i', $zipName)) {
                $zipPath .= '.zip';
            }
            
            $result = $fileManager->createZip($sourcePath, $zipPath, $includeHidden);
            echo json_encode($result);
            logAudit('create_zip', $sourcePath . ' to ' . $zipPath);
            break;
            
        case 'extract_zip':
            $zipPath = isset($_POST['zip_path']) ? realpath($_POST['zip_path']) : '';
            $extractPath = isset($_POST['extract_path']) ? realpath($_POST['extract_path']) : '';
            
            if ($zipPath === false || strpos($zipPath, $_SERVER['DOCUMENT_ROOT']) !== 0) {
                echo json_encode(['success' => false, 'message' => 'Invalid zip file path']);
                break;
            }
            
            if ($extractPath === false || strpos($extractPath, $_SERVER['DOCUMENT_ROOT']) !== 0) {
                $extractPath = dirname($zipPath);
            }
            
            $result = $fileManager->extractZip($zipPath, $extractPath);
            echo json_encode($result);
            logAudit('extract_zip', $zipPath . ' to ' . $extractPath);
            break;
            
        case 'get_zip_contents':
            $zipPath = isset($_GET['zip_path']) ? realpath($_GET['zip_path']) : '';
            
            if ($zipPath === false || strpos($zipPath, $_SERVER['DOCUMENT_ROOT']) !== 0) {
                echo json_encode(['success' => false, 'message' => 'Invalid zip file path']);
                break;
            }
            
            $result = $fileManager->getZipContents($zipPath);
            echo json_encode($result);
            break;
            
        // Database Actions
        case 'get_db_config':
            $result = $dbManager->getConfig();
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
            $result = $dbManager->testConnection($dbConfig);
            echo json_encode($result);
            break;
            
        case 'get_db_tables':
            $result = $dbManager->getTables();
            echo json_encode($result);
            break;
            
        case 'get_table_structure':
            $tableName = $_GET['table'] ?? '';
            $result = $dbManager->getTableStructure($tableName);
            echo json_encode($result);
            break;
            
        case 'get_table_data':
            $tableName = $_GET['table'] ?? '';
            $limit = (int)($_GET['limit'] ?? 100);
            $offset = (int)($_GET['offset'] ?? 0);
            $search = $_GET['search'] ?? '';
            $orderBy = $_GET['order_by'] ?? '';
            $orderDir = $_GET['order_dir'] ?? 'ASC';
            $result = $dbManager->getTableData($tableName, $limit, $offset, $search, $orderBy, $orderDir);
            echo json_encode($result);
            break;
            
        case 'execute_query':
            $query = $_POST['query'] ?? '';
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
            $tableName = $_POST['table'] ?? '';
            $primaryKey = $_POST['primary_key'] ?? '';
            $primaryValue = $_POST['primary_value'] ?? '';
            $result = $dbManager->deleteRecord($tableName, $primaryKey, $primaryValue);
            echo json_encode($result);
            logAudit('delete_db_record', $tableName . ' ' . $primaryKey . '=' . $primaryValue);
            break;
            
        case 'get_table_primary_key':
            $tableName = $_GET['table'] ?? '';
            $result = $dbManager->getPrimaryKey($tableName);
            echo json_encode($result);
            break;
            
        // Email Actions
        case 'get_email_accounts':
            $accounts = $emailManager->getEmailAccounts();
            echo json_encode(['success' => true, 'accounts' => $accounts]);
            break;
            
        case 'get_email_account':
            $id = $_GET['id'] ?? '';
            $account = $emailManager->getEmailAccount($id);
            if ($account) {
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
            $email = $_POST['email'] ?? '';
            $data = $_POST['data'] ?? '';
            
            if (is_string($data)) {
                $data = json_decode($data, true);
            }
            
            if ($data && is_array($data)) {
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
            $filePath = isset($_POST['file']) ? realpath($_POST['file']) : '';
            $ids = isset($_POST['ids']) ? json_decode($_POST['ids'], true) : [];
            if ($filePath === false || strpos($filePath, $_SERVER['DOCUMENT_ROOT']) !== 0 || !file_exists($filePath) || !is_writable($filePath)) {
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
            $filePath = isset($_POST['file']) ? realpath($_POST['file']) : '';
            $ids = isset($_POST['ids']) ? json_decode($_POST['ids'], true) : [];
            $email = isset($_POST['email']) ? filter_var($_POST['email'], FILTER_VALIDATE_EMAIL) : '';
            if ($filePath === false || strpos($filePath, $_SERVER['DOCUMENT_ROOT']) !== 0 || !file_exists($filePath)) {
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
            $watchlistFile = __DIR__ . '/data/watchlist.json';
            $watchlist = file_exists($watchlistFile) ? json_decode(file_get_contents($watchlistFile), true) : [];
            echo json_encode(['success' => true, 'watchlist' => $watchlist]);
            break;
        case 'add_watchlist_url':
            $watchlistFile = __DIR__ . '/data/watchlist.json';
            $watchlist = file_exists($watchlistFile) ? json_decode(file_get_contents($watchlistFile), true) : [];
            $url = filter_var($_POST['url'] ?? '', FILTER_SANITIZE_URL);
            $label = strip_tags($_POST['label'] ?? '');
            if (!$url) {
                echo json_encode(['success' => false, 'message' => 'Invalid URL']);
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
            $watchlistFile = __DIR__ . '/data/watchlist.json';
            $watchlist = file_exists($watchlistFile) ? json_decode(file_get_contents($watchlistFile), true) : [];
            $url = filter_var($_POST['url'] ?? '', FILTER_SANITIZE_URL);
            $watchlist = array_filter($watchlist, function($entry) use ($url) {
                return $entry['url'] !== $url;
            });
            file_put_contents($watchlistFile, json_encode(array_values($watchlist), JSON_PRETTY_PRINT));
            echo json_encode(['success' => true, 'message' => 'URL removed from watch list']);
            break;
        case 'rescan_watchlist_url':
            $watchlistFile = __DIR__ . '/data/watchlist.json';
            $watchlist = file_exists($watchlistFile) ? json_decode(file_get_contents($watchlistFile), true) : [];
            $url = filter_var($_POST['url'] ?? '', FILTER_SANITIZE_URL);
            $found = false;
            foreach ($watchlist as &$entry) {
                if ($entry['url'] === $url) {
                    // Simulate API call (replace with real API integration)
                    $isPhishing = (stripos($url, 'phish') !== false || stripos($url, 'malware') !== false);
                    $entry['status'] = $isPhishing ? 'phishing' : 'safe';
                    $entry['last_scan'] = date('Y-m-d H:i:s');
                    $found = true;
                    break;
                }
            }
            unset($entry);
            if ($found) {
                file_put_contents($watchlistFile, json_encode($watchlist, JSON_PRETTY_PRINT));
                echo json_encode(['success' => true, 'message' => 'URL rescanned.', 'watchlist' => $watchlist]);
            } else {
                echo json_encode(['success' => false, 'message' => 'URL not found in watch list.']);
            }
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
            $config->set('tools', $tools);
            logAudit('rename_tool', $folder . ' to ' . $newName);
            echo json_encode(['success' => true]);
            exit;
            
        default:
            echo json_encode(['success' => false, 'message' => 'Invalid action']);
            break;
    }
} catch (Exception $e) {
    // Error logging
    $logFile = __DIR__ . '/admin_error.log';
    $errorMsg = date('Y-m-d H:i:s') . ' | ' . $e->getMessage() . "\n" . $e->getTraceAsString() . "\n";
    file_put_contents($logFile, $errorMsg, FILE_APPEND);
    // Show generic error message to user
    $isDebug = $config->get('app.debug', false);
    $userMsg = $isDebug ? $e->getMessage() : 'An internal error occurred. Please contact the administrator.';
    echo json_encode(['success' => false, 'message' => 'Error: ' . $userMsg]);
} 