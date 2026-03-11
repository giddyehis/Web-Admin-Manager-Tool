<?php
class EmailManager {
    private $config;
    private $emailConfigFile;
    private $smtpConfigFile;
    
    public function __construct() {
        $this->config = Config::getInstance();
        $this->emailConfigFile = $this->config->getConfigPath() . 'email_accounts.json';
        $this->smtpConfigFile = $this->config->getConfigPath() . 'smtp_config.json';
    }
    
    // Email Account Management
    public function getEmailAccounts() {
        if (file_exists($this->emailConfigFile)) {
            $accounts = json_decode(file_get_contents($this->emailConfigFile), true);
            return is_array($accounts) ? $accounts : [];
        }
        return [];
    }
    
    public function getEmailAccount($id) {
        $accounts = $this->getEmailAccounts();
        
        foreach ($accounts as $account) {
            if ($account['id'] === $id) {
                return $account;
            }
        }
        
        return null;
    }
    
    public function saveEmailAccount($data) {
        $username = trim($data['username'] ?? '');
        $domain = trim($data['domain'] ?? '');
        $password = $data['password'] ?? '';
        $confirmPassword = $data['confirm_password'] ?? '';
        $quota = (int)($data['quota'] ?? 100);
        $status = $data['status'] ?? 'active';
        
        // Validation
        if (empty($username) || empty($domain)) {
            return ['success' => false, 'message' => 'Username and domain are required'];
        }
        
        if (!empty($password) && $password !== $confirmPassword) {
            return ['success' => false, 'message' => 'Passwords do not match'];
        }
        
        if ($quota < 1) {
            return ['success' => false, 'message' => 'Quota must be at least 1MB'];
        }
        
        $accounts = $this->getEmailAccounts();
        
        // Check if account already exists
        $existingAccount = null;
        foreach ($accounts as $account) {
            if ($account['username'] === $username && $account['domain'] === $domain) {
                $existingAccount = $account;
                break;
            }
        }
        
        $accountData = [
            'id' => $existingAccount ? $existingAccount['id'] : uniqid('email_'),
            'username' => $username,
            'domain' => $domain,
            'quota' => $quota,
            'status' => $status,
            'created' => $existingAccount ? $existingAccount['created'] : date('Y-m-d H:i:s'),
            'modified' => date('Y-m-d H:i:s')
        ];
        
        // Update password only if provided
        if (!empty($password)) {
            $accountData['password'] = password_hash($password, PASSWORD_DEFAULT);
        } elseif ($existingAccount) {
            $accountData['password'] = $existingAccount['password'];
        }
        
        if ($existingAccount) {
            // Update existing account
            foreach ($accounts as &$account) {
                if ($account['id'] === $existingAccount['id']) {
                    $account = $accountData;
                    break;
                }
            }
        } else {
            // Add new account
            $accounts[] = $accountData;
        }
        
        if (file_put_contents($this->emailConfigFile, json_encode($accounts, JSON_PRETTY_PRINT))) {
            return ['success' => true, 'message' => 'Email account saved successfully'];
        } else {
            return ['success' => false, 'message' => 'Failed to save email account'];
        }
    }
    
    public function deleteEmailAccount($accountId) {
        $accounts = $this->getEmailAccounts();
        
        $newAccounts = [];
        foreach ($accounts as $account) {
            if ($account['id'] !== $accountId) {
                $newAccounts[] = $account;
            }
        }
        
        if (file_put_contents($this->emailConfigFile, json_encode($newAccounts, JSON_PRETTY_PRINT))) {
            return ['success' => true, 'message' => 'Email account deleted successfully'];
        } else {
            return ['success' => false, 'message' => 'Failed to delete email account'];
        }
    }
    
    public function getEmailMessages($accountId) {
        $account = $this->getEmailAccount($accountId);
        if (!$account) {
            return ['success' => false, 'message' => 'Email account not found'];
        }
        // Check for IMAP config (assume domain-based or global config for now)
        $imapHost = $account['imap_host'] ?? null;
        $imapPort = $account['imap_port'] ?? 993;
        $imapUser = $account['imap_user'] ?? $account['username'];
        $imapPass = $account['imap_pass'] ?? null;
        $imapEncryption = $account['imap_encryption'] ?? 'ssl';
        if ($imapHost && $imapUser && $imapPass) {
            // Try to connect to IMAP
            $mailbox = '{' . $imapHost . ':' . $imapPort . '/' . $imapEncryption . '/novalidate-cert}INBOX';
            $inbox = @imap_open($mailbox, $imapUser, $imapPass);
            if ($inbox) {
                $emails = imap_search($inbox, 'ALL');
                $messages = [];
                if ($emails) {
                    rsort($emails); // newest first
                    foreach (array_slice($emails, 0, 50) as $email_number) { // limit to 50 for performance
                        $overview = imap_fetch_overview($inbox, $email_number, 0)[0];
                        $messages[] = [
                            'id' => $email_number,
                            'from' => $overview->from ?? '',
                            'subject' => $overview->subject ?? '(No Subject)',
                            'date' => $overview->date ?? '',
                            'unread' => !($overview->seen ?? false),
                            'size' => isset($overview->size) ? round($overview->size/1024,1).'KB' : '',
                            'preview' => '' // can fetch body snippet if needed
                        ];
                    }
                }
                imap_close($inbox);
                return ['success' => true, 'messages' => $messages, 'account' => $account, 'real' => true];
            } else {
                // IMAP failed, fall back
                return ['success' => false, 'message' => 'IMAP connection failed: ' . imap_last_error()];
            }
        }
        // Simulate email messages (fallback)
        $messages = [
            [
                'id' => 'msg_1',
                'from' => 'sender@example.com',
                'subject' => 'Welcome to our service',
                'date' => date('Y-m-d H:i:s', strtotime('-1 day')),
                'preview' => 'Thank you for joining our service. We are excited to have you on board...',
                'unread' => true,
                'size' => '2.5KB'
            ],
            [
                'id' => 'msg_2',
                'from' => 'support@example.com',
                'subject' => 'Account verification',
                'date' => date('Y-m-d H:i:s', strtotime('-2 days')),
                'preview' => 'Please verify your email address by clicking the link below...',
                'unread' => false,
                'size' => '1.8KB'
            ]
        ];
        return ['success' => true, 'messages' => $messages, 'account' => $account, 'real' => false];
    }
    
    public function getEmailMessage($messageId) {
        // Simulate getting a specific message
        $message = [
            'id' => $messageId,
            'from' => 'sender@example.com',
            'subject' => 'Welcome to our service',
            'date' => date('Y-m-d H:i:s', strtotime('-1 day')),
            'size' => '2.5KB',
            'content' => '<p>Dear User,</p><p>Thank you for joining our service. We are excited to have you on board!</p><p>Best regards,<br>The Team</p>'
        ];
        
        return ['success' => true, 'message' => $message];
    }
    
    // SMTP Management
    public function getSmtpConfig() {
        if (file_exists($this->smtpConfigFile)) {
            $config = json_decode(file_get_contents($this->smtpConfigFile), true);
            if (isset($config['password'])) {
                try {
                    $config['password'] = $this->decryptSecret($config['password']);
                } catch (\Exception $e) {
                    $config['password'] = '';
                }
            }
            return $config;
        }
        return null;
    }
    
    public function saveSmtpConfig($data) {
        $host = trim($data['host'] ?? '');
        $port = (int)($data['port'] ?? 587);
        $username = trim($data['username'] ?? '');
        $password = $data['password'] ?? '';
        $encryption = $data['encryption'] ?? 'tls';
        $fromName = trim($data['from_name'] ?? '');
        
        if (empty($host) || empty($username)) {
            return ['success' => false, 'message' => 'Host and username are required'];
        }
        
        $config = [
            'host' => $host,
            'port' => $port,
            'username' => $username,
            'encryption' => $encryption,
            'from_name' => $fromName,
            'modified' => date('Y-m-d H:i:s')
        ];
        
        // Update password only if provided
        if (!empty($password)) {
            try {
                $config['password'] = $this->encryptSecret($password);
            } catch (\Exception $e) {
                return ['success' => false, 'message' => 'Encryption error: ' . $e->getMessage()];
            }
        } else {
            $existingConfig = $this->getSmtpConfig();
            if ($existingConfig && isset($existingConfig['password'])) {
                $config['password'] = $existingConfig['password'];
            }
        }
        
        if (file_put_contents($this->smtpConfigFile, json_encode($config, JSON_PRETTY_PRINT))) {
            return ['success' => true, 'message' => 'SMTP configuration saved successfully'];
        } else {
            return ['success' => false, 'message' => 'Failed to save SMTP configuration'];
        }
    }
    
    public function testSmtpConnection($data) {
        $host = trim($data['host'] ?? '');
        $port = (int)($data['port'] ?? 587);
        $username = trim($data['username'] ?? '');
        $password = $data['password'] ?? '';
        $encryption = $data['encryption'] ?? 'tls';
        
        if (empty($host) || empty($username) || empty($password)) {
            return ['success' => false, 'message' => 'Host, username, and password are required'];
        }
        
        // Test SMTP connection
        $timeout = 10;
        $connected = @fsockopen($host, $port, $errno, $errstr, $timeout);
        
        if ($connected) {
            fclose($connected);
            return ['success' => true, 'message' => 'SMTP connection test successful'];
        } else {
            return ['success' => false, 'message' => "SMTP connection failed: $errstr ($errno)"];
        }
    }
    
    public function getSmtpStatus() {
        $config = $this->getSmtpConfig();
        
        if (!$config) {
            return ['success' => true, 'config' => null, 'connected' => false];
        }
        
        // Test connection
        $connected = false;
        if (!empty($config['host']) && !empty($config['username'])) {
            $timeout = 5;
            $connected = @fsockopen($config['host'], $config['port'], $errno, $errstr, $timeout);
            if ($connected) {
                fclose($connected);
                $connected = true;
            }
        }
        
        return ['success' => true, 'config' => $config, 'connected' => $connected];
    }
    
    public function sendSmtpMessage($data) {
        $to = trim($data['to'] ?? '');
        $subject = trim($data['subject'] ?? '');
        $message = $data['message'] ?? '';
        $type = $data['type'] ?? 'text';
        
        if (empty($to) || empty($subject) || empty($message)) {
            return ['success' => false, 'message' => 'To, subject, and message are required'];
        }
        
        if (!filter_var($to, FILTER_VALIDATE_EMAIL)) {
            return ['success' => false, 'message' => 'Invalid email address'];
        }
        
        $config = $this->getSmtpConfig();
        if (!$config) {
            return ['success' => false, 'message' => 'SMTP configuration not found'];
        }
        
        // Use PHPMailer for sending
        try {
            require_once dirname(__DIR__) . '/../vendor/autoload.php';
            $mail = new \PHPMailer\PHPMailer\PHPMailer(true);
            $mail->isSMTP();
            $mail->Host = $config['host'];
            $mail->Port = $config['port'];
            $mail->SMTPAuth = true;
            $mail->Username = $config['username'];
            $mail->Password = $config['password'];
            $mail->SMTPSecure = $config['encryption'] ?? PHPMailer\PHPMailer\PHPMailer::ENCRYPTION_STARTTLS;
            $mail->CharSet = 'UTF-8';
            $mail->setFrom($config['username'], $config['from_name'] ?? 'Admin Panel');
            $mail->addAddress($to);
            $mail->Subject = $subject;
            if ($type === 'html') {
                $mail->isHTML(true);
                $mail->Body = $message;
            } else {
                $mail->isHTML(false);
                $mail->Body = $message;
            }
            $mail->send();
            return ['success' => true, 'message' => 'Message sent successfully (via PHPMailer)'];
        } catch (\Exception $e) {
            // Fallback to mail() if PHPMailer fails
            $fromName = $config['from_name'] ?? 'Admin Panel';
            $fromEmail = $config['username'];
            $headers = [];
            $headers[] = "From: $fromName <$fromEmail>";
            $headers[] = "Reply-To: $fromEmail";
            $headers[] = "X-Mailer: Admin Panel SMTP";
            if ($type === 'html') {
                $headers[] = "Content-Type: text/html; charset=UTF-8";
            } else {
                $headers[] = "Content-Type: text/plain; charset=UTF-8";
            }
            $headersStr = implode("\r\n", $headers);
            if (mail($to, $subject, $message, $headersStr)) {
                return ['success' => true, 'message' => 'Message sent using PHP mail() fallback: ' . $e->getMessage()];
            } else {
                return ['success' => false, 'message' => 'Failed to send message: ' . $e->getMessage()];
            }
        }
    }
    
    public function generateEmailTemplate($logEntries) {
        $html = '
        <!DOCTYPE html>
        <html>
        <head>
            <meta charset="UTF-8">
            <meta name="viewport" content="width=device-width, initial-scale=1.0">
            <title>Log Analysis Report</title>
            <style>
                body {
                    font-family: "Courier New", monospace;
                    background: linear-gradient(135deg, #0a0a0a 0%, #1a1a1a 100%);
                    color: #00ff00;
                    margin: 0;
                    padding: 20px;
                    line-height: 1.6;
                }
                .email-container {
                    max-width: 800px;
                    margin: 0 auto;
                    background: rgba(0, 0, 0, 0.9);
                    border: 2px solid #00ff00;
                    border-radius: 10px;
                    overflow: hidden;
                    box-shadow: 0 0 30px rgba(0, 255, 0, 0.3);
                }
                .email-header {
                    background: linear-gradient(45deg, #00ff00, #008000);
                    color: #000;
                    padding: 30px;
                    text-align: center;
                    border-bottom: 2px solid #00ff00;
                }
                .email-header h1 {
                    margin: 0;
                    font-size: 2em;
                    text-shadow: 0 0 10px rgba(0, 0, 0, 0.5);
                    font-weight: bold;
                }
                .email-content {
                    padding: 30px;
                }
                .stats-bar {
                    background: rgba(0, 255, 0, 0.1);
                    border: 1px solid #00ff00;
                    border-radius: 8px;
                    padding: 20px;
                    margin-bottom: 30px;
                    text-align: center;
                }
                .log-entry {
                    background: rgba(0, 0, 0, 0.7);
                    border: 1px solid #00ff00;
                    border-radius: 8px;
                    margin-bottom: 20px;
                    overflow: hidden;
                }
                .entry-header {
                    background: rgba(0, 255, 0, 0.1);
                    padding: 15px;
                    border-bottom: 1px solid #00ff00;
                    display: flex;
                    justify-content: space-between;
                    align-items: center;
                }
                .entry-type {
                    background: #00ff00;
                    color: #000;
                    padding: 5px 12px;
                    border-radius: 15px;
                    font-size: 0.8em;
                    font-weight: bold;
                    text-transform: uppercase;
                }
                .entry-content {
                    padding: 20px;
                }
                .entry-grid {
                    display: grid;
                    grid-template-columns: repeat(auto-fit, minmax(250px, 1fr));
                    gap: 20px;
                }
                .entry-section h4 {
                    color: #00ff00;
                    margin: 0 0 15px 0;
                    font-size: 1em;
                    border-bottom: 1px solid #00ff00;
                    padding-bottom: 8px;
                }
                .info-item {
                    display: flex;
                    justify-content: space-between;
                    align-items: center;
                    padding: 8px 0;
                    border-bottom: 1px solid rgba(0, 255, 0, 0.2);
                }
                .info-item:last-child {
                    border-bottom: none;
                }
                .label {
                    color: #888;
                    font-weight: bold;
                    font-size: 0.9em;
                }
                .value {
                    color: #00ff00;
                    font-family: "Courier New", monospace;
                    font-size: 0.9em;
                    word-break: break-all;
                    text-align: right;
                    max-width: 200px;
                }
                .value.email {
                    color: #00aaff;
                }
                .value.ip {
                    color: #00ff00;
                }
                .value.password {
                    color: #ff0000;
                    background: rgba(255, 0, 0, 0.1);
                    padding: 2px 6px;
                    border-radius: 3px;
                    border: 1px solid #ff0000;
                }
                .email-footer {
                    background: rgba(0, 0, 0, 0.8);
                    padding: 20px;
                    text-align: center;
                    border-top: 1px solid #00ff00;
                    color: #888;
                    font-size: 0.9em;
                }
            </style>
        </head>
        <body>
            <div class="email-container">
                <div class="email-header">
                    <h1>⚡ ADMIN ANALYSIS REPORT</h1>
                    <p>🎖️ SECURITY & INTELLIGENCE SYSTEM</p>
                </div>
                
                <div class="email-content">
                    <div class="stats-bar">
                        <h3>📊 ANALYSIS SUMMARY</h3>
                        <p>Total Entries: ' . count($logEntries) . '</p>
                        <p>Report Generated: ' . date('Y-m-d H:i:s') . '</p>
                    </div>';

        foreach ($logEntries as $entry) {
            $entryType = '📝 Form Submission';
            if (!empty($entry['password'])) {
                $entryType = '🔐 Login Attempt';
            }
            if (!empty($entry['verified_password'])) {
                $entryType = '✅ Verification';
            }

            $html .= '
                    <div class="log-entry">
                        <div class="entry-header">
                            <span class="entry-type">' . $entryType . '</span>
                            <span class="entry-timestamp">🕒 ' . ($entry['timestamp'] ?? 'N/A') . '</span>
                        </div>
                        <div class="entry-content">
                            <div class="entry-grid">
                                <div class="entry-section">
                                    <h4>👤 User Info</h4>
                                    <div class="info-item">
                                        <span class="label">Email:</span>
                                        <span class="value email">' . ($entry['email'] ?? 'N/A') . '</span>
                                    </div>';
            
            if (!empty($entry['password'])) {
                $html .= '
                                    <div class="info-item">
                                        <span class="label">Password:</span>
                                        <span class="value password">' . $entry['password'] . '</span>
                                    </div>';
            }
            
            if (!empty($entry['verified_password'])) {
                $html .= '
                                    <div class="info-item">
                                        <span class="label">Verified:</span>
                                        <span class="value password">' . $entry['verified_password'] . '</span>
                                    </div>';
            }
            
            $html .= '
                                    <div class="info-item">
                                        <span class="label">Page:</span>
                                        <span class="value">' . ($entry['page'] ?? 'N/A') . '</span>
                                    </div>
                                </div>
                                
                                <div class="entry-section">
                                    <h4>🌍 Location</h4>
                                    <div class="info-item">
                                        <span class="label">IP:</span>
                                        <span class="value ip">' . ($entry['ip'] ?? 'N/A') . '</span>
                                    </div>
                                    <div class="info-item">
                                        <span class="label">Country:</span>
                                        <span class="value">' . ($entry['country'] ?? 'N/A') . '</span>
                                    </div>
                                    <div class="info-item">
                                        <span class="label">City:</span>
                                        <span class="value">' . ($entry['city'] ?? 'N/A') . '</span>
                                    </div>
                                </div>
                            </div>
                        </div>
                    </div>';
        }

        $html .= '
                </div>
                
                <div class="email-footer">
                    <p>🔐 This report was generated by the Log Command Center</p>
                    <p>📧 Generated on ' . date('Y-m-d H:i:s') . ' | ⚡ Secure Transmission</p>
                </div>
            </div>
        </body>
        </html>';

        return $html;
    }

    // --- Encryption Helpers ---
    private function getSecretKey() {
        $keyFile = dirname(__DIR__) . '/config/secret.key';
        if (!file_exists($keyFile)) {
            throw new \Exception('Encryption key not found.');
        }
        $key = trim(file_get_contents($keyFile));
        if (empty($key) || strlen($key) < 32) {
            throw new \Exception('Encryption key is invalid.');
        }
        return substr(hash('sha256', $key, true), 0, 32); // 256-bit key
    }
    private function encryptSecret($plaintext) {
        $key = $this->getSecretKey();
        $iv = random_bytes(16);
        $ciphertext = openssl_encrypt($plaintext, 'AES-256-CBC', $key, OPENSSL_RAW_DATA, $iv);
        return base64_encode($iv . $ciphertext);
    }
    private function decryptSecret($ciphertext) {
        $key = $this->getSecretKey();
        $data = base64_decode($ciphertext);
        $iv = substr($data, 0, 16);
        $ct = substr($data, 16);
        return openssl_decrypt($ct, 'AES-256-CBC', $key, OPENSSL_RAW_DATA, $iv);
    }

    // Mark email as read/unread
    public function markEmailReadStatus($accountId, $emailId, $read = true) {
        $account = $this->getEmailAccount($accountId);
        if (!$account) {
            return ['success' => false, 'message' => 'Email account not found'];
        }
        $imapHost = $account['imap_host'] ?? null;
        $imapPort = $account['imap_port'] ?? 993;
        $imapUser = $account['imap_user'] ?? $account['username'];
        $imapPass = $account['imap_pass'] ?? null;
        $imapEncryption = $account['imap_encryption'] ?? 'ssl';
        if ($imapHost && $imapUser && $imapPass) {
            $mailbox = '{' . $imapHost . ':' . $imapPort . '/' . $imapEncryption . '/novalidate-cert}INBOX';
            $inbox = @imap_open($mailbox, $imapUser, $imapPass);
            if ($inbox) {
                $flag = $read ? "\\Seen" : "-\\Seen";
                $result = imap_setflag_full($inbox, $emailId, $flag, ST_UID);
                imap_close($inbox);
                $this->logAudit('mark_email_' . ($read ? 'read' : 'unread'), $account['username'] . ' emailId=' . $emailId);
                return ['success' => $result, 'message' => $result ? 'Email marked as ' . ($read ? 'read' : 'unread') : 'Failed to update email status'];
            } else {
                return ['success' => false, 'message' => 'IMAP connection failed: ' . imap_last_error()];
            }
        }
        return ['success' => false, 'message' => 'IMAP not configured for this account'];
    }
    // Move email to Trash (delete)
    public function deleteEmail($accountId, $emailId) {
        $account = $this->getEmailAccount($accountId);
        if (!$account) {
            return ['success' => false, 'message' => 'Email account not found'];
        }
        $imapHost = $account['imap_host'] ?? null;
        $imapPort = $account['imap_port'] ?? 993;
        $imapUser = $account['imap_user'] ?? $account['username'];
        $imapPass = $account['imap_pass'] ?? null;
        $imapEncryption = $account['imap_encryption'] ?? 'ssl';
        if ($imapHost && $imapUser && $imapPass) {
            $mailbox = '{' . $imapHost . ':' . $imapPort . '/' . $imapEncryption . '/novalidate-cert}INBOX';
            $inbox = @imap_open($mailbox, $imapUser, $imapPass);
            if ($inbox) {
                // Try to move to Trash
                $trashBox = 'Trash';
                $mailboxes = imap_list($inbox, '{' . $imapHost . ':' . $imapPort . '/' . $imapEncryption . '/novalidate-cert}', '*');
                $hasTrash = false;
                if ($mailboxes) {
                    foreach ($mailboxes as $mb) {
                        if (stripos($mb, 'Trash') !== false) {
                            $trashBox = str_replace('{' . $imapHost . ':' . $imapPort . '/' . $imapEncryption . '/novalidate-cert}', '', $mb);
                            $hasTrash = true;
                            break;
                        }
                    }
                }
                $moveResult = false;
                if ($hasTrash) {
                    $moveResult = imap_mail_move($inbox, $emailId, $trashBox, CP_UID);
                } else {
                    // If no Trash, mark for deletion
                    $moveResult = imap_delete($inbox, $emailId, FT_UID);
                }
                imap_expunge($inbox);
                imap_close($inbox);
                $this->logAudit('delete_email', $account['username'] . ' emailId=' . $emailId . ($hasTrash ? ' (moved to Trash)' : ' (deleted)'));
                return ['success' => $moveResult, 'message' => $moveResult ? ($hasTrash ? 'Email moved to Trash' : 'Email deleted') : 'Failed to delete email'];
            } else {
                return ['success' => false, 'message' => 'IMAP connection failed: ' . imap_last_error()];
            }
        }
        return ['success' => false, 'message' => 'IMAP not configured for this account'];
    }
    // Fetch full message body and attachments
    public function getFullEmailMessage($accountId, $emailId) {
        $account = $this->getEmailAccount($accountId);
        if (!$account) {
            return ['success' => false, 'message' => 'Email account not found'];
        }
        $imapHost = $account['imap_host'] ?? null;
        $imapPort = $account['imap_port'] ?? 993;
        $imapUser = $account['imap_user'] ?? $account['username'];
        $imapPass = $account['imap_pass'] ?? null;
        $imapEncryption = $account['imap_encryption'] ?? 'ssl';
        if ($imapHost && $imapUser && $imapPass) {
            $mailbox = '{' . $imapHost . ':' . $imapPort . '/' . $imapEncryption . '/novalidate-cert}INBOX';
            $inbox = @imap_open($mailbox, $imapUser, $imapPass);
            if ($inbox) {
                $structure = imap_fetchstructure($inbox, $emailId, FT_UID);
                $body = '';
                $attachments = [];
                if (!$structure->parts) {
                    $body = imap_body($inbox, $emailId, FT_UID);
                } else {
                    for ($i = 0; $i < count($structure->parts); $i++) {
                        $part = $structure->parts[$i];
                        $isAttachment = false;
                        $filename = '';
                        if (isset($part->disposition) && strtolower($part->disposition) == 'attachment') {
                            $isAttachment = true;
                            foreach ($part->parameters ?? [] as $param) {
                                if (strtolower($param->attribute) == 'name') {
                                    $filename = $param->value;
                                }
                            }
                        }
                        if ($isAttachment) {
                            $attachments[] = [
                                'filename' => $filename,
                                'part' => $i+1
                            ];
                        } else if ($part->subtype == 'HTML') {
                            $body = imap_fetchbody($inbox, $emailId, $i+1, FT_UID);
                            $body = quoted_printable_decode($body);
                        } else if ($part->subtype == 'PLAIN' && !$body) {
                            $body = imap_fetchbody($inbox, $emailId, $i+1, FT_UID);
                            $body = quoted_printable_decode($body);
                        }
                    }
                }
                $overview = imap_fetch_overview($inbox, $emailId, FT_UID)[0];
                imap_close($inbox);
                return [
                    'success' => true,
                    'message' => [
                        'from' => $overview->from ?? '',
                        'subject' => $overview->subject ?? '',
                        'date' => $overview->date ?? '',
                        'body' => $body,
                        'attachments' => $attachments
                    ]
                ];
            } else {
                return ['success' => false, 'message' => 'IMAP connection failed: ' . imap_last_error()];
            }
        }
        // Simulated fallback
        return [
            'success' => true,
            'message' => [
                'from' => 'sender@example.com',
                'subject' => 'Welcome to our service',
                'date' => date('Y-m-d H:i:s', strtotime('-1 day')),
                'body' => '<p>Dear User,</p><p>This is a simulated message body.</p>',
                'attachments' => []
            ]
        ];
    }
    // Audit log for email actions
    private function logAudit($action, $details = '') {
        $logFile = dirname(__DIR__) . '/admin_audit.log';
        $username = $_SESSION['username'] ?? 'unknown';
        $ip = $_SERVER['REMOTE_ADDR'] ?? 'unknown';
        $entry = date('Y-m-d H:i:s') . " | $action | $username | $ip | $details\n";
        file_put_contents($logFile, $entry, FILE_APPEND);
    }
    // Move email to a specified folder
    public function moveEmailToFolder($accountId, $emailId, $folder) {
        $account = $this->getEmailAccount($accountId);
        if (!$account) {
            return ['success' => false, 'message' => 'Email account not found'];
        }
        $imapHost = $account['imap_host'] ?? null;
        $imapPort = $account['imap_port'] ?? 993;
        $imapUser = $account['imap_user'] ?? $account['username'];
        $imapPass = $account['imap_pass'] ?? null;
        $imapEncryption = $account['imap_encryption'] ?? 'ssl';
        if ($imapHost && $imapUser && $imapPass) {
            $mailbox = '{' . $imapHost . ':' . $imapPort . '/' . $imapEncryption . '/novalidate-cert}INBOX';
            $inbox = @imap_open($mailbox, $imapUser, $imapPass);
            if ($inbox) {
                $result = imap_mail_move($inbox, $emailId, $folder, CP_UID);
                imap_expunge($inbox);
                imap_close($inbox);
                $this->logAudit('move_email', $account['username'] . ' emailId=' . $emailId . ' to ' . $folder);
                return ['success' => $result, 'message' => $result ? 'Email moved to ' . $folder : 'Failed to move email'];
            } else {
                return ['success' => false, 'message' => 'IMAP connection failed: ' . imap_last_error()];
            }
        }
        return ['success' => false, 'message' => 'IMAP not configured for this account'];
    }
    // List available folders for an account
    public function listImapFolders($accountId) {
        $account = $this->getEmailAccount($accountId);
        if (!$account) {
            return ['success' => false, 'message' => 'Email account not found'];
        }
        $imapHost = $account['imap_host'] ?? null;
        $imapPort = $account['imap_port'] ?? 993;
        $imapUser = $account['imap_user'] ?? $account['username'];
        $imapPass = $account['imap_pass'] ?? null;
        $imapEncryption = $account['imap_encryption'] ?? 'ssl';
        if ($imapHost && $imapUser && $imapPass) {
            $mailbox = '{' . $imapHost . ':' . $imapPort . '/' . $imapEncryption . '/novalidate-cert}';
            $folders = @imap_list($mailbox, $mailbox, '*');
            if ($folders === false) {
                return ['success' => false, 'message' => 'Failed to list folders: ' . imap_last_error()];
            }
            // Clean up folder names
            $clean = array_map(function($f) use ($mailbox) {
                return str_replace($mailbox, '', $f);
            }, $folders);
            return ['success' => true, 'folders' => $clean];
        }
        return ['success' => false, 'message' => 'IMAP not configured for this account'];
    }
} 