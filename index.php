<?php
require_once 'includes/Config.php';
require_once 'includes/Auth.php';

$config = Config::getInstance();
$auth = new Auth();

// Check if already logged in
if ($auth->isLoggedIn()) {
    header('Location: admin.php');
    exit;
}

$error = '';
$success = '';

// CSRF token generation
$csrf_token = $auth->getCsrfToken();

$usersFile = $config->getConfigPath() . 'users.json';
$existingUsers = file_exists($usersFile) ? json_decode(file_get_contents($usersFile), true) : [];
$isFirstRun = !file_exists($usersFile) || (is_array($existingUsers) && count($existingUsers) === 0);

// Handle login form submission
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!$auth->validateCsrfToken($_POST['csrf_token'] ?? null)) {
        $error = 'Invalid CSRF token.';
    } else {
        if (isset($_POST['login'])) {
            $username = $_POST['username'] ?? '';
            $password = $_POST['password'] ?? '';
            
            $result = $auth->login($username, $password);
            if ($result['success']) {
                header('Location: admin.php');
                exit;
            } else {
                $error = $result['message'];
            }
        } elseif (isset($_POST['setup']) && $isFirstRun) {
            $username = trim($_POST['username'] ?? '');
            $password = $_POST['password'] ?? '';
            $confirm_password = $_POST['confirm_password'] ?? '';
            
            $result = $auth->createUser($username, $password, $confirm_password);
            if ($result['success']) {
                $success = 'Admin account created successfully. You can now log in.';
                $isFirstRun = false;
            } else {
                $error = $result['message'];
            }
        } elseif (isset($_POST['setup'])) {
            $error = 'Initial setup is already complete.';
        }
    }
}

?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title><?php echo $isFirstRun ? 'Admin Setup' : 'Admin Login'; ?> - <?php echo htmlspecialchars($config->get('app.name', 'Admin Console'), ENT_QUOTES, 'UTF-8'); ?></title>
    <style>
        * {
            margin: 0;
            padding: 0;
            box-sizing: border-box;
        }

        body {
            font-family: 'Courier New', monospace;
            background: 
                linear-gradient(135deg, 
                    #2d4a1d 0%, 
                    #1a3d1a 25%, 
                    #2d4a1d 50%, 
                    #1a3d1a 75%, 
                    #2d4a1d 100%
                ),
                radial-gradient(circle at 20% 80%, #3d5a2d 0%, transparent 50%),
                radial-gradient(circle at 80% 20%, #1a3d1a 0%, transparent 50%);
            background-size: 100% 100%, 300px 300px, 200px 200px;
            color: #00ff00;
            height: 100vh;
            display: flex;
            align-items: center;
            justify-content: center;
            overflow: hidden;
            position: relative;
        }
        
        body::before {
            content: '';
            position: absolute;
            top: 0;
            left: 0;
            width: 100%;
            height: 100%;
            background: 
                repeating-linear-gradient(
                    0deg,
                    transparent,
                    transparent 2px,
                    rgba(0, 255, 0, 0.03) 2px,
                    rgba(0, 255, 0, 0.03) 4px
                );
            pointer-events: none;
            z-index: 1;
        }

        .login-container {
            background: rgba(0, 0, 0, 0.9);
            border: 2px solid #00ff00;
            border-radius: 15px;
            padding: 40px;
            width: 450px;
            box-shadow: 0 0 30px rgba(0, 255, 0, 0.3);
            position: relative;
            z-index: 2;
        }
        
        .login-container::before {
            content: '';
            position: absolute;
            top: -2px;
            left: -2px;
            right: -2px;
            bottom: -2px;
            background: linear-gradient(45deg, #00ff00, #008000, #00ff00);
            border-radius: 17px;
            z-index: -1;
            animation: borderGlow 2s ease-in-out infinite alternate;
        }
        
        @keyframes borderGlow {
            0% { opacity: 0.5; }
            100% { opacity: 1; }
        }
        
        .login-header {
            text-align: center;
            margin-bottom: 30px;
        }
        
        .login-header h1 {
            font-size: 1.8em;
            margin-bottom: 10px;
            text-shadow: 0 0 10px #00ff00;
            font-weight: bold;
        }
        
        .login-header p {
            font-size: 0.9em;
            color: #888;
        }
        
        .form-group {
            margin-bottom: 20px;
        }
        
        .form-group label {
            display: block;
            margin-bottom: 8px;
            font-weight: bold;
            color: #00ff00;
        }
        
        .form-group input {
            width: 100%;
            padding: 12px 15px;
            background: #000;
            border: 1px solid #00ff00;
            border-radius: 8px;
            color: #00ff00;
            font-family: 'Courier New', monospace;
            font-size: 14px;
            transition: all 0.3s ease;
        }
        
        .form-group input:focus {
            outline: none;
            box-shadow: 0 0 15px rgba(0, 255, 0, 0.5);
            border-color: #00ff00;
        }
        
        .login-btn {
            width: 100%;
            padding: 15px;
            background: linear-gradient(45deg, #00ff00, #008000);
            color: #000;
            border: none;
            border-radius: 8px;
            font-family: 'Courier New', monospace;
            font-weight: bold;
            font-size: 16px;
            cursor: pointer;
            transition: all 0.3s ease;
            text-transform: uppercase;
            letter-spacing: 1px;
        }
        
        .login-btn:hover {
            background: linear-gradient(45deg, #008000, #00ff00);
            box-shadow: 0 0 20px rgba(0, 255, 0, 0.7);
            transform: translateY(-2px);
        }
        
        .error {
            color: #ff0000;
            text-align: center;
            margin-bottom: 20px;
            font-weight: bold;
            text-shadow: 0 0 5px #ff0000;
            background: rgba(255, 0, 0, 0.1);
            border: 1px solid #ff0000;
            border-radius: 5px;
            padding: 10px;
        }
        
        .success {
            color: #00ff00;
            text-align: center;
            margin-bottom: 20px;
            font-weight: bold;
            text-shadow: 0 0 5px #00ff00;
            background: rgba(0, 255, 0, 0.1);
            border: 1px solid #00ff00;
            border-radius: 5px;
            padding: 10px;
        }
        
        .info-box {
            background: rgba(0, 255, 0, 0.1);
            border: 1px solid #00ff00;
            border-radius: 8px;
            padding: 15px;
            margin-bottom: 20px;
            font-size: 0.9em;
        }
        
        .info-box strong {
            color: #00ff00;
        }
        
        .terminal-effect {
            position: absolute;
            top: 0;
            left: 0;
            width: 100%;
            height: 100%;
            pointer-events: none;
            background: repeating-linear-gradient(
                0deg,
                transparent,
                transparent 2px,
                rgba(0, 255, 0, 0.03) 2px,
                rgba(0, 255, 0, 0.03) 4px
            );
            z-index: 1;
        }
        
        .version-info {
            position: absolute;
            bottom: 20px;
            right: 20px;
            font-size: 0.8em;
            color: #666;
            z-index: 2;
        }
        
        /* Mobile Responsive Design */
        @media (max-width: 768px) {
            .login-container {
                width: 90%;
                max-width: 400px;
                padding: 30px 20px;
                margin: 20px;
            }
            
            .login-header h1 {
                font-size: 1.5em;
            }
            
            .login-header p {
                font-size: 0.8em;
            }
            
            .form-group input {
                padding: 15px 12px;
                font-size: 16px; /* Prevents zoom on iOS */
            }
            
            .login-btn {
                padding: 15px;
                font-size: 14px;
                min-height: 50px;
            }
            
            .info-box {
                font-size: 0.8em;
                padding: 12px;
            }
            
            .version-info {
                bottom: 10px;
                right: 10px;
                font-size: 0.7em;
            }
        }
        
        @media (max-width: 480px) {
            .login-container {
                width: 95%;
                padding: 25px 15px;
            }
            
            .login-header h1 {
                font-size: 1.3em;
            }
            
            .form-group input {
                padding: 12px 10px;
            }
            
            .login-btn {
                padding: 12px;
                font-size: 13px;
            }
        }
        
        /* Touch-friendly improvements */
        @media (hover: none) and (pointer: coarse) {
            .login-btn {
                min-height: 50px;
                min-width: 50px;
            }
            
            .form-group input {
                min-height: 44px;
            }
        }
    </style>
</head>
<body>
    <div class="terminal-effect"></div>
    
    <div class="login-container">
        <div class="login-header">
            <h1><?php echo $isFirstRun ? '⚡ ADMIN SETUP' : '🔐 ADMIN LOGIN'; ?></h1>
            <p><?php echo $isFirstRun ? 'FIRST TIME SETUP - CREATE ADMIN ACCOUNT' : 'ENTER CREDENTIALS TO PROCEED'; ?></p>
        </div>
        
        <?php if ($isFirstRun): ?>
            <div class="info-box">
                <strong>🔧 Auto-Detected Settings:</strong><br>
                Script Root: <?php echo htmlspecialchars(dirname(__FILE__)); ?><br>
                Web Root: <?php echo htmlspecialchars($_SERVER['DOCUMENT_ROOT'] ?: dirname(__FILE__)); ?>
            </div>
        <?php endif; ?>
        
        <?php if ($error): ?>
            <div class="error">⚠️ <?php echo htmlspecialchars($error); ?></div>
        <?php endif; ?>
        
        <?php if ($success): ?>
            <div class="success">✅ <?php echo htmlspecialchars($success); ?></div>
        <?php endif; ?>
        
        <form method="POST">
            <input type="hidden" name="csrf_token" value="<?php echo htmlspecialchars($csrf_token); ?>">
            <div class="form-group">
                <label for="username"><?php echo $isFirstRun ? 'ADMIN USERNAME:' : 'USERNAME:'; ?></label>
                <input type="text" id="username" name="username" required autocomplete="off" 
                       minlength="<?php echo $config->get('security.username_min_length', 3); ?>">
            </div>
            
            <div class="form-group">
                <label for="password"><?php echo $isFirstRun ? 'ADMIN PASSWORD:' : 'PASSWORD:'; ?></label>
                <input type="password" id="password" name="password" required 
                       minlength="<?php echo $config->get('security.password_min_length', 12); ?>">
            </div>
            
            <?php if ($isFirstRun): ?>
                <div class="form-group">
                    <label for="confirm_password">CONFIRM PASSWORD:</label>
                    <input type="password" id="confirm_password" name="confirm_password" required 
                           minlength="<?php echo $config->get('security.password_min_length', 12); ?>">
                </div>
            <?php endif; ?>
            
            <button type="submit" name="<?php echo $isFirstRun ? 'setup' : 'login'; ?>" class="login-btn">
                <?php echo $isFirstRun ? '🔐 CREATE ADMIN ACCOUNT' : '🔓 AUTHENTICATE'; ?>
            </button>
        </form>
    </div>
    
    <div class="version-info">
        v<?php echo $config->get('app.version', '2.0.0'); ?>
    </div>
    
    <script>
        // Add some interactive effects
        document.addEventListener('DOMContentLoaded', function() {
            const inputs = document.querySelectorAll('input');
            const btn = document.querySelector('.login-btn');
            
            inputs.forEach(input => {
                input.addEventListener('focus', function() {
                    this.parentElement.style.transform = 'scale(1.02)';
                });
                
                input.addEventListener('blur', function() {
                    this.parentElement.style.transform = 'scale(1)';
                });
            });
            
            // Password confirmation validation
            const password = document.getElementById('password');
            const confirmPassword = document.getElementById('confirm_password');
            
            if (confirmPassword) {
                confirmPassword.addEventListener('input', function() {
                    if (this.value !== password.value) {
                        this.style.borderColor = '#ff0000';
                    } else {
                        this.style.borderColor = '#00ff00';
                    }
                });
            }
        });
    </script>
</body>
</html> 