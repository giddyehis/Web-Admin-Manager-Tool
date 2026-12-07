<?php
class Auth {
    private $config;
    private $usersFile;
    
    public function __construct() {
        $this->config = Config::getInstance();
        $this->usersFile = $this->config->getConfigPath() . 'users.json';
        $this->initSession();
    }
    
    private function initSession() {
        if (session_status() === PHP_SESSION_NONE) {
            // Set secure session parameters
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
        
        // Check IP address to prevent session hijacking
        if (isset($_SESSION['ip_address']) && $_SESSION['ip_address'] !== ($_SERVER['REMOTE_ADDR'] ?? 'unknown')) {
            $this->logAudit('session_hijacking_attempt', $_SESSION['username'] ?? 'unknown');
            $this->logout();
            return false;
        }
        
        // Check user agent to prevent session hijacking
        if (isset($_SESSION['user_agent']) && $_SESSION['user_agent'] !== ($_SERVER['HTTP_USER_AGENT'] ?? 'unknown')) {
            $this->logAudit('session_hijacking_attempt', $_SESSION['username'] ?? 'unknown');
            $this->logout();
            return false;
        }
        
        return true;
    }
    
    public function login($username, $password) {
        $users = $this->getUsers();
        
        foreach ($users as $user) {
            if ($user['username'] === $username && password_verify($password, $user['password'])) {
                // Regenerate session ID to prevent session fixation
                session_regenerate_id(true);
                
                $_SESSION['admin_logged_in'] = true;
                $_SESSION['login_time'] = time();
                $_SESSION['username'] = $username;
                $_SESSION['user_id'] = $user['id'];
                $_SESSION['ip_address'] = $_SERVER['REMOTE_ADDR'] ?? 'unknown';
                $_SESSION['user_agent'] = $_SERVER['HTTP_USER_AGENT'] ?? 'unknown';
                
                // Update last login
                $this->updateLastLogin($user['id']);
                $this->logAudit('login', $username);
                
                return ['success' => true, 'message' => 'Login successful'];
            }
        }
        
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
    
    public function createUser($username, $password, $email = '') {
        $users = $this->getUsers();
        
        // Check if user already exists
        foreach ($users as $user) {
            if ($user['username'] === $username) {
                return ['success' => false, 'message' => 'Username already exists'];
            }
        }
        
        // Validate input
        $minUsername = $this->config->get('security.username_min_length', 3);
        $minPassword = $this->config->get('security.password_min_length', 6);
        
        if (strlen($username) < $minUsername) {
            return ['success' => false, 'message' => "Username must be at least {$minUsername} characters"];
        }
        
        if (strlen($password) < $minPassword) {
            return ['success' => false, 'message' => "Password must be at least {$minPassword} characters"];
        }
        
        $newUser = [
            'id' => uniqid('user_'),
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
        return file_put_contents($this->usersFile, json_encode($users, JSON_PRETTY_PRINT));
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
    
    private function logAudit($action, $username = null) {
        $logFile = dirname(__DIR__) . '/admin_audit.log';
        $username = $username ?? ($_SESSION['username'] ?? 'unknown');
        $ip = $_SERVER['REMOTE_ADDR'] ?? 'unknown';
        $entry = date('Y-m-d H:i:s') . " | $action | $username | $ip\n";
        file_put_contents($logFile, $entry, FILE_APPEND);
    }
    
    public function getCurrentUser() {
        if (!$this->isLoggedIn()) {
            return null;
        }
        
        $users = $this->getUsers();
        foreach ($users as $user) {
            if ($user['id'] === $_SESSION['user_id']) {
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
