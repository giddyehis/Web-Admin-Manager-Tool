<?php
class Auth {
    private $config;
    private $usersFile;
    private $loginAttemptsFile;
    
    public function __construct() {
        $this->config = Config::getInstance();
        $this->usersFile = $this->config->getConfigPath() . 'users.json';
        $this->loginAttemptsFile = $this->config->getConfigPath() . 'login_attempts.json';
        $this->initSession();
    }
    
    private function initSession() {
        if (session_status() === PHP_SESSION_NONE) {
            ini_set('session.use_strict_mode', '1');
            ini_set('session.cookie_httponly', 1);
            ini_set('session.use_only_cookies', 1);
            ini_set('session.cookie_secure', isset($_SERVER['HTTPS']) && $_SERVER['HTTPS'] === 'on' ? 1 : 0);
            ini_set('session.cookie_samesite', 'Strict');
            
            $cookieParams = session_get_cookie_params();
            session_set_cookie_params([
                'lifetime' => $cookieParams['lifetime'],
                'path' => $cookieParams['path'],
                'domain' => $cookieParams['domain'],
                'secure' => isset($_SERVER['HTTPS']) && $_SERVER['HTTPS'] === 'on',
                'httponly' => true,
                'samesite' => 'Strict',
            ]);
            session_start();
        }

        header('X-Content-Type-Options: nosniff');
        header('X-Frame-Options: DENY');
        header('Referrer-Policy: no-referrer');
        header('Permissions-Policy: camera=(), microphone=(), geolocation=()');
        header('Cross-Origin-Opener-Policy: same-origin');
        header('Cross-Origin-Resource-Policy: same-origin');
        header('X-Permitted-Cross-Domain-Policies: none');
        header('Cache-Control: no-store');
        if (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') {
            header('Strict-Transport-Security: max-age=31536000; includeSubDomains');
        }
    }

    public function getCsrfToken() {
        if (empty($_SESSION['csrf_token'])) {
            $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
        }

        return $_SESSION['csrf_token'];
    }

    public function validateCsrfToken($token) {
        return is_string($token)
            && isset($_SESSION['csrf_token'])
            && hash_equals($_SESSION['csrf_token'], $token);
    }
    
    public function isLoggedIn() {
        if (!isset($_SESSION['admin_logged_in']) || $_SESSION['admin_logged_in'] !== true) {
            return false;
        }
        
        // Check session timeout
        $timeout = $this->config->get('security.session_timeout', 3600);
        if (isset($_SESSION['login_time']) && (time() - $_SESSION['login_time']) > $timeout) {
            $this->logout();
            return false;
        }
        
        return true;
    }
    
    public function login($username, $password) {
        $username = is_string($username) ? trim($username) : '';
        $password = is_string($password) ? $password : '';
        $attemptKey = hash('sha256', strtolower($username) . '|' . ($_SERVER['REMOTE_ADDR'] ?? 'unknown'));
        $maxAttempts = max(1, (int)$this->config->get('security.max_login_attempts', 5));

        if ($this->loginAttemptCount($attemptKey) >= $maxAttempts) {
            $this->logAudit('login_rate_limited', $username);
            return ['success' => false, 'message' => 'Invalid credentials. Please wait before trying again.'];
        }

        $users = $this->getUsers();
        
        foreach ($users as $user) {
            if (($user['username'] ?? null) === $username && isset($user['password']) && password_verify($password, $user['password'])) {
                // Regenerate session ID to prevent session fixation
                session_regenerate_id(true);
                $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
                
                $_SESSION['admin_logged_in'] = true;
                $_SESSION['login_time'] = time();
                $_SESSION['username'] = $username;
                $_SESSION['user_id'] = $user['id'];
                $_SESSION['ip_address'] = $_SERVER['REMOTE_ADDR'] ?? 'unknown';
                $_SESSION['user_agent'] = $_SERVER['HTTP_USER_AGENT'] ?? 'unknown';
                $this->clearLoginAttempts($attemptKey);
                
                // Update last login
                $this->updateLastLogin($user['id']);
                $this->logAudit('login', $username);
                
                return ['success' => true, 'message' => 'Login successful'];
            }
        }
        
        $this->recordLoginFailure($attemptKey);
        $this->logAudit('login_failed', $username);
        return ['success' => false, 'message' => 'Invalid credentials'];
    }
    
    public function logout() {
        $this->logAudit('logout');
        
        // Clear all session variables
        $_SESSION = array();
        
        // Destroy the session cookie
        if (ini_get("session.use_cookies")) {
            $params = session_get_cookie_params();
            setcookie(session_name(), '', time() - 42000,
                $params["path"], $params["domain"],
                $params["secure"], $params["httponly"]
            );
        }
        
        // Destroy the session
        session_destroy();
        
        // Start a new session to prevent session fixation
        session_start();
        session_regenerate_id(true);
        
        return ['success' => true, 'message' => 'Logged out successfully'];
    }
    
    public function createUser($username, $password, $confirmPassword = '', $email = '') {
        $users = $this->getUsers();
        
        // Check if user already exists
        foreach ($users as $user) {
            if ($user['username'] === $username) {
                return ['success' => false, 'message' => 'Username already exists'];
            }
        }
        
        // Validate input
        $minUsername = $this->config->get('security.username_min_length', 3);
        $minPassword = $this->config->get('security.password_min_length', 12);
        
        if (strlen($username) < $minUsername) {
            return ['success' => false, 'message' => "Username must be at least {$minUsername} characters"];
        }

        if (!preg_match('/^[a-zA-Z0-9._-]+$/', $username)) {
            return ['success' => false, 'message' => 'Username may contain only letters, numbers, dots, underscores, and hyphens'];
        }
        
        if (strlen($password) < $minPassword) {
            return ['success' => false, 'message' => "Password must be at least {$minPassword} characters"];
        }

        if ($password !== $confirmPassword) {
            return ['success' => false, 'message' => 'Passwords do not match'];
        }
        
        $newUser = [
            'id' => bin2hex(random_bytes(16)),
            'username' => $username,
            'password' => password_hash($password, PASSWORD_DEFAULT),
            'email' => $email,
            'created' => date('Y-m-d H:i:s'),
            'last_login' => null,
            'status' => 'active'
        ];
        
        $users[] = $newUser;
        
        if ($this->saveUsers($users)) {
            return ['success' => true, 'message' => 'User created successfully'];
        } else {
            return ['success' => false, 'message' => 'Failed to create user'];
        }
    }
    
    private function getUsers() {
        if (file_exists($this->usersFile)) {
            $users = json_decode(file_get_contents($this->usersFile), true);
            return is_array($users) ? $users : [];
        }
        return [];
    }
    
    private function saveUsers($users) {
        $json = json_encode($users, JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR);
        $temporaryFile = $this->usersFile . '.' . bin2hex(random_bytes(8)) . '.tmp';

        if (file_put_contents($temporaryFile, $json, LOCK_EX) === false) {
            return false;
        }

        chmod($temporaryFile, 0600);
        if (!rename($temporaryFile, $this->usersFile)) {
            unlink($temporaryFile);
            return false;
        }

        chmod($this->usersFile, 0600);
        return true;
    }
    
    private function updateLastLogin($userId) {
        $users = $this->getUsers();
        
        foreach ($users as &$user) {
            if ($user['id'] === $userId) {
                $user['last_login'] = date('Y-m-d H:i:s');
                break;
            }
        }
        
        $this->saveUsers($users);
    }

    private function loginAttemptCount($key) {
        return $this->updateLoginAttempts($key, 'count');
    }

    private function recordLoginFailure($key) {
        $this->updateLoginAttempts($key, 'failure');
    }

    private function clearLoginAttempts($key) {
        $this->updateLoginAttempts($key, 'clear');
    }

    private function updateLoginAttempts($key, $operation) {
        $lock = fopen($this->loginAttemptsFile . '.lock', 'c');
        if ($lock === false) {
            error_log('Unable to access login rate-limit storage');
            return $operation === 'count' ? (int)$this->config->get('security.max_login_attempts', 5) : false;
        }

        flock($lock, LOCK_EX);
        $state = is_file($this->loginAttemptsFile)
            ? json_decode(file_get_contents($this->loginAttemptsFile), true)
            : [];
        if (!is_array($state)) {
            $state = [];
        }

        $record = $state[$key] ?? null;
        if (!is_array($record) || (time() - ($record['started_at'] ?? 0)) > 900) {
            $record = ['count' => 0, 'started_at' => time()];
        }

        if ($operation === 'count') {
            $result = (int)$record['count'];
        } elseif ($operation === 'clear') {
            unset($state[$key]);
            $result = true;
        } else {
            $record['count']++;
            $state[$key] = $record;
            $result = true;
        }

        $written = true;
        if ($operation !== 'count') {
            $temporaryFile = $this->loginAttemptsFile . '.' . bin2hex(random_bytes(8)) . '.tmp';
            $json = json_encode($state, JSON_PRETTY_PRINT);
            $written = $json !== false && file_put_contents($temporaryFile, $json, LOCK_EX) !== false;
            if ($written) {
                chmod($temporaryFile, 0600);
                $written = rename($temporaryFile, $this->loginAttemptsFile);
            }
            if (!$written && file_exists($temporaryFile)) {
                unlink($temporaryFile);
            }
        }

        flock($lock, LOCK_UN);
        fclose($lock);

        if (!$written) {
            error_log('Unable to persist login rate-limit state');
            return false;
        }
        return $result;
    }
    
    private function logAudit($action, $username = null) {
        $logFile = $this->config->getConfigPath() . 'admin_audit.log';
        $username = $username ?? ($_SESSION['username'] ?? 'unknown');
        $ip = $_SERVER['REMOTE_ADDR'] ?? 'unknown';
        $entry = json_encode([
            'timestamp' => gmdate('c'),
            'action' => str_replace(["\r", "\n"], ' ', (string)$action),
            'username' => str_replace(["\r", "\n"], ' ', (string)$username),
            'ip' => str_replace(["\r", "\n"], ' ', (string)$ip)
        ], JSON_UNESCAPED_SLASHES) . "\n";
        file_put_contents($logFile, $entry, FILE_APPEND | LOCK_EX);
    }
    
    public function getCurrentUser() {
        if (!$this->isLoggedIn()) {
            return null;
        }
        
        $users = $this->getUsers();
        foreach ($users as $user) {
            if ($user['id'] === $_SESSION['user_id']) {
                unset($user['password']);
                return $user;
            }
        }
        
        return null;
    }
    
    public function requireAuth() {
        if (!$this->isLoggedIn()) {
            header('Location: index.php');
            exit;
        }
    }
} 
