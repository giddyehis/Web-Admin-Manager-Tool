<?php
require_once 'includes/Config.php';
require_once 'includes/Auth.php';
require_once 'includes/FileManager.php';
require_once 'includes/DatabaseManager.php';
require_once 'includes/EmailManager.php';

// Error reporting: hide errors from users, log to file
ini_set('display_errors', 0);
ini_set('log_errors', 1);
ini_set('error_log', __DIR__ . '/admin_error.log');
error_reporting(E_ALL);

$config = Config::getInstance();
$auth = new Auth();
$fileManager = new FileManager();
$dbManager = new DatabaseManager();
$emailManager = new EmailManager();

// Handle logout before any other processing
if (isset($_GET['logout']) && $_GET['logout'] == '1') {
    $auth->logout();
    header('Location: index.php');
    exit;
}

// Require authentication
$auth->requireAuth();

$currentUser = $auth->getCurrentUser();
// Sanitize 'path' input: allow only valid directory paths
$currentPath = isset($_GET['path']) ? realpath($_GET['path']) : ($_SERVER['DOCUMENT_ROOT'] ?: dirname(__FILE__));
if ($currentPath === false || strpos($currentPath, $_SERVER['DOCUMENT_ROOT']) !== 0) {
    // Invalid or outside web root, fallback
    $currentPath = $_SERVER['DOCUMENT_ROOT'] ?: dirname(__FILE__);
}
// Sanitize 'show_hidden' input: must be boolean
$showHidden = isset($_GET['show_hidden']) ? (bool)filter_var($_GET['show_hidden'], FILTER_VALIDATE_BOOLEAN) : false;
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title><?php echo $config->get('app.name', 'Admin Console'); ?></title>
    <link href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.0.0/css/all.min.css" rel="stylesheet">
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
            line-height: 1.6;
            position: relative;
            overflow-x: hidden;
        }
        
        body::before {
            content: '';
            position: fixed;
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
            z-index: -1;
        }

        .container {
            max-width: 1400px;
            margin: 0 auto;
            padding: 20px;
        }

        .header {
            background: 
                linear-gradient(135deg, 
                    rgba(45, 74, 29, 0.95) 0%, 
                    rgba(26, 61, 26, 0.95) 50%, 
                    rgba(45, 74, 29, 0.95) 100%
                );
            padding: 25px;
            border-radius: 15px;
            margin-bottom: 20px;
            border: 3px solid #00ff00;
            box-shadow: 
                0 0 20px rgba(0, 255, 0, 0.3),
                inset 0 0 20px rgba(0, 0, 0, 0.3);
            position: relative;
        }
        
        .header::before {
            content: '';
            position: absolute;
            top: -3px;
            left: -3px;
            right: -3px;
            bottom: -3px;
            background: 
                linear-gradient(45deg, #00ff00, #008000, #00ff00, #006600, #00ff00);
            border-radius: 18px;
            z-index: -1;
            animation: borderGlow 3s ease-in-out infinite alternate;
        }
        
        .header::after {
            content: '⚡ ADMINISTRATOR SECURITY SYSTEM ⚡';
            position: absolute;
            top: -15px;
            left: 50%;
            transform: translateX(-50%);
            background: linear-gradient(45deg, #00ff00, #008000);
            color: #000;
            padding: 5px 15px;
            border-radius: 15px;
            font-size: 0.8em;
            font-weight: bold;
            text-transform: uppercase;
            letter-spacing: 2px;
            box-shadow: 0 0 10px rgba(0, 255, 0, 0.5);
        }
        
        @keyframes borderGlow {
            0% { opacity: 0.3; }
            100% { opacity: 0.8; }
        }
        
        .header-content {
            display: flex;
            justify-content: space-between;
            align-items: center;
        }
        
        .header-left h1 {
            font-size: 2em;
            margin-bottom: 5px;
            text-shadow: 0 0 10px #00ff00;
        }
        
        .header-left p {
            color: #888;
            font-size: 0.9em;
        }
        
        .header-right {
            text-align: right;
        }
        
        .user-info {
            margin-bottom: 10px;
        }
        
        .user-info span {
            color: #00ff00;
            font-weight: bold;
        }
        
        .nav-tabs {
            display: flex;
            background: rgba(0, 0, 0, 0.5);
            border-radius: 10px;
            padding: 5px;
            margin-bottom: 20px;
            border: 1px solid #00ff00;
        }
        
        .nav-tab {
            flex: 1;
            padding: 12px 20px;
            background: transparent;
            border: none;
            color: #00ff00;
            font-family: 'Courier New', monospace;
            font-weight: bold;
            cursor: pointer;
            transition: all 0.3s ease;
            border-radius: 8px;
            text-transform: uppercase;
            letter-spacing: 1px;
        }
        
        .nav-tab:hover {
            background: rgba(0, 255, 0, 0.2);
        }
        
        .nav-tab.active {
            background: #00ff00;
            color: #000;
            box-shadow: 0 0 15px rgba(0, 255, 0, 0.5);
        }
        
        .tab-content {
            display: none;
            background: rgba(0, 0, 0, 0.8);
            border: 2px solid #00ff00;
            border-radius: 15px;
            padding: 25px;
            box-shadow: 0 0 20px rgba(0, 255, 0, 0.2);
        }
        
        .tab-content.active {
            display: block;
        }
        
        .breadcrumb {
            display: flex;
            align-items: center;
            margin-bottom: 20px;
            flex-wrap: wrap;
        }
        
        .breadcrumb-item {
            color: #00ff00;
            text-decoration: none;
            padding: 5px 10px;
            border-radius: 5px;
            transition: all 0.3s ease;
        }
        
        .breadcrumb-item:hover {
            background: rgba(0, 255, 0, 0.2);
        }
        
        .breadcrumb-separator {
            color: #00ff00;
            margin: 0 5px;
        }
        
        .toolbar {
            display: flex;
            justify-content: space-between;
            align-items: center;
            margin-bottom: 20px;
            flex-wrap: wrap;
            gap: 10px;
        }
        
        .toolbar-left, .toolbar-right {
            display: flex;
            align-items: center;
            gap: 10px;
            flex-wrap: wrap;
        }
        
        .btn {
            background: linear-gradient(45deg, #00ff00, #008000);
            color: #000;
            border: none;
            padding: 10px 20px;
            border-radius: 8px;
            font-family: 'Courier New', monospace;
            font-weight: bold;
            cursor: pointer;
            transition: all 0.3s ease;
            text-transform: uppercase;
            letter-spacing: 1px;
            font-size: 0.9em;
        }
        
        .btn:hover {
            background: linear-gradient(45deg, #008000, #00ff00);
            box-shadow: 0 0 15px rgba(0, 255, 0, 0.5);
            transform: translateY(-2px);
        }
        
        .btn-secondary {
            background: rgba(0, 0, 0, 0.8);
            color: #00ff00;
            border: 1px solid #00ff00;
        }
        
        .btn-secondary:hover {
            background: rgba(0, 255, 0, 0.2);
        }
        
        .search-box {
            background: rgba(0, 0, 0, 0.8);
            border: 1px solid #00ff00;
            color: #00ff00;
            padding: 10px 15px;
            border-radius: 8px;
            font-family: 'Courier New', monospace;
            min-width: 200px;
        }
        
        .search-box:focus {
            outline: none;
            box-shadow: 0 0 10px rgba(0, 255, 0, 0.5);
        }
        
        .file-explorer {
            display: grid;
            gap: 15px;
        }
        
        .folder-item, .file-item {
            background: rgba(0, 0, 0, 0.7);
            border: 1px solid #00ff00;
            border-radius: 10px;
            padding: 15px;
            cursor: pointer;
            transition: all 0.3s ease;
            position: relative;
        }
        
        .folder-item:hover, .file-item:hover {
            background: rgba(0, 255, 0, 0.1);
            box-shadow: 0 0 15px rgba(0, 255, 0, 0.3);
        }
        
        .item-header {
            display: flex;
            align-items: center;
            margin-bottom: 10px;
        }
        
        .item-icon {
            font-size: 1.5em;
            margin-right: 10px;
        }
        
        .item-name {
            font-weight: bold;
            word-break: break-word;
        }
        
        .item-details {
            color: #888;
            font-size: 0.9em;
            margin-bottom: 10px;
        }
        
        .item-actions {
            display: flex;
            gap: 5px;
            flex-wrap: wrap;
        }
        
        .action-btn {
            background: rgba(0, 0, 0, 0.8);
            border: 1px solid #00ff00;
            color: #00ff00;
            padding: 5px 10px;
            border-radius: 5px;
            cursor: pointer;
            transition: all 0.3s ease;
            font-size: 0.8em;
        }
        
        .action-btn:hover {
            background: rgba(0, 255, 0, 0.2);
        }
        
        .modal {
            display: none;
            position: fixed;
            z-index: 1000;
            left: 0;
            top: 0;
            width: 100%;
            height: 100%;
            background-color: rgba(0, 0, 0, 0.8);
        }
        
        .modal-content {
            background: rgba(0, 0, 0, 0.95);
            border: 2px solid #00ff00;
            border-radius: 15px;
            margin: 5% auto;
            padding: 25px;
            width: 90%;
            max-width: 600px;
            max-height: 80vh;
            overflow-y: auto;
            position: relative;
        }
        
        .modal-header {
            display: flex;
            justify-content: space-between;
            align-items: center;
            margin-bottom: 20px;
            border-bottom: 1px solid #00ff00;
            padding-bottom: 10px;
        }
        
        .close {
            color: #00ff00;
            font-size: 28px;
            font-weight: bold;
            cursor: pointer;
            transition: all 0.3s ease;
        }
        
        .close:hover {
            color: #ff0000;
        }
        
        .form-group {
            margin-bottom: 15px;
        }
        
        .form-group label {
            display: block;
            margin-bottom: 5px;
            color: #00ff00;
            font-weight: bold;
        }
        
        .form-group input, .form-group textarea, .form-group select {
            width: 100%;
            padding: 10px;
            background: rgba(0, 0, 0, 0.8);
            border: 1px solid #00ff00;
            color: #00ff00;
            border-radius: 5px;
            font-family: 'Courier New', monospace;
        }
        
        .form-group input:focus, .form-group textarea:focus, .form-group select:focus {
            outline: none;
            box-shadow: 0 0 10px rgba(0, 255, 0, 0.5);
        }
        
        .notification {
            position: fixed;
            top: 20px;
            right: 20px;
            padding: 15px 25px;
            border-radius: 10px;
            z-index: 1001;
            animation: slideIn 0.3s ease;
            font-weight: bold;
            border: 2px solid;
            max-width: 400px;
        }
        
        .notification.success {
            background: rgba(0, 255, 0, 0.9);
            color: #000;
            border-color: #00ff00;
        }
        
        .notification.error {
            background: rgba(255, 0, 0, 0.9);
            color: #fff;
            border-color: #ff0000;
        }
        
        .notification.warning {
            background: rgba(255, 165, 0, 0.9);
            color: #000;
            border-color: #ffa500;
        }
        
        @keyframes slideIn {
            from { transform: translateX(100%); }
            to { transform: translateX(0); }
        }
        
        .loading {
            display: none;
            text-align: center;
            padding: 20px;
            color: #00ff00;
        }
        
        .spinner {
            border: 3px solid rgba(0, 255, 0, 0.3);
            border-top: 3px solid #00ff00;
            border-radius: 50%;
            width: 30px;
            height: 30px;
            animation: spin 1s linear infinite;
            margin: 0 auto 10px;
        }
        
        @keyframes spin {
            0% { transform: rotate(0deg); }
            100% { transform: rotate(360deg); }
        }
        
        .table-container {
            overflow-x: auto;
            margin-top: 20px;
        }
        
        .data-table {
            width: 100%;
            border-collapse: collapse;
            background: rgba(0, 0, 0, 0.7);
            border-radius: 10px;
            overflow: hidden;
        }
        
        .data-table th, .data-table td {
            padding: 12px;
            text-align: left;
            border-bottom: 1px solid #00ff00;
        }
        
        .data-table th {
            background: rgba(0, 255, 0, 0.2);
            color: #00ff00;
            font-weight: bold;
        }
        
        .data-table tr:hover {
            background: rgba(0, 255, 0, 0.1);
        }
        
        .pagination {
            display: flex;
            justify-content: center;
            gap: 10px;
            margin-top: 20px;
        }
        
        .pagination button {
            background: rgba(0, 0, 0, 0.8);
            border: 1px solid #00ff00;
            color: #00ff00;
            padding: 8px 12px;
            border-radius: 5px;
            cursor: pointer;
            transition: all 0.3s ease;
        }
        
        .pagination button:hover {
            background: rgba(0, 255, 0, 0.2);
        }
        
        .pagination button.active {
            background: #00ff00;
            color: #000;
        }
        
        /* Mobile Responsive Design */
        @media (max-width: 768px) {
            .container {
                padding: 10px;
            }
            
            .header {
                padding: 15px;
                margin-bottom: 15px;
            }
            
            .header-content {
                flex-direction: column;
                text-align: center;
                gap: 15px;
            }
            
            .header-left h1 {
                font-size: 1.5em;
            }
            
            .header::after {
                font-size: 0.7em;
                padding: 3px 10px;
                top: -10px;
            }
            
            .nav-tabs {
                flex-direction: column;
                gap: 5px;
            }
            
            .nav-tab {
                padding: 15px 10px;
                font-size: 0.9em;
                min-height: 50px;
                display: flex;
                align-items: center;
                justify-content: center;
            }
            
            .tab-content {
                padding: 15px;
            }
            
            .toolbar {
                flex-direction: column;
                align-items: stretch;
                gap: 15px;
            }
            
            .toolbar-left, .toolbar-right {
                justify-content: center;
                flex-wrap: wrap;
            }
            
            .btn {
                padding: 12px 15px;
                font-size: 0.85em;
                min-height: 44px;
                min-width: 44px;
                display: flex;
                align-items: center;
                justify-content: center;
            }
            
            .search-box {
                min-width: 100%;
                padding: 12px;
                font-size: 16px; /* Prevents zoom on iOS */
            }
            
            .breadcrumb {
                font-size: 0.9em;
                gap: 5px;
            }
            
            .breadcrumb-item {
                padding: 8px 12px;
                font-size: 0.85em;
            }
            
            .file-explorer {
                gap: 10px;
            }
            
            .folder-item, .file-item {
                padding: 12px;
            }
            
            .item-header {
                flex-direction: column;
                align-items: flex-start;
                gap: 8px;
            }
            
            .item-icon {
                font-size: 1.2em;
                margin-right: 0;
            }
            
            .item-name {
                font-size: 0.95em;
                word-break: break-all;
            }
            
            .item-details {
                font-size: 0.8em;
                line-height: 1.4;
            }
            
            .item-actions {
                gap: 8px;
                justify-content: center;
            }
            
            .action-btn {
                padding: 8px 12px;
                font-size: 0.75em;
                min-height: 36px;
                min-width: 36px;
                display: flex;
                align-items: center;
                justify-content: center;
            }
            
            .modal-content {
                margin: 10% auto;
                width: 95%;
                padding: 20px;
                max-height: 85vh;
            }
            
            .modal-header h3 {
                font-size: 1.2em;
            }
            
            .form-group input, .form-group textarea, .form-group select {
                padding: 12px;
                font-size: 16px; /* Prevents zoom on iOS */
            }
            
            .notification {
                top: 10px;
                right: 10px;
                left: 10px;
                max-width: none;
                font-size: 0.9em;
            }
            
            .data-table {
                font-size: 0.85em;
            }
            
            .data-table th, .data-table td {
                padding: 8px 6px;
            }
            
            .pagination {
                flex-wrap: wrap;
                gap: 8px;
            }
            
            .pagination button {
                padding: 10px 15px;
                min-height: 44px;
                min-width: 44px;
            }
        }
        
        /* Small Mobile Devices */
        @media (max-width: 480px) {
            .header-left h1 {
                font-size: 1.3em;
            }
            
            .nav-tab {
                font-size: 0.8em;
                padding: 12px 8px;
            }
            
            .btn {
                padding: 10px 12px;
                font-size: 0.8em;
            }
            
            .action-btn {
                padding: 6px 10px;
                font-size: 0.7em;
            }
            
            .item-name {
                font-size: 0.9em;
            }
            
            .item-details {
                font-size: 0.75em;
            }
        }
        
        /* Touch-friendly improvements */
        @media (hover: none) and (pointer: coarse) {
            .btn, .action-btn, .nav-tab {
                min-height: 44px;
                min-width: 44px;
            }
            
            .folder-item, .file-item {
                min-height: 60px;
            }
            
            .item-actions {
                gap: 10px;
            }
        }
        
        /* Landscape orientation adjustments */
        @media (max-width: 768px) and (orientation: landscape) {
            .header-content {
                flex-direction: row;
                text-align: left;
            }
            
            .nav-tabs {
                flex-direction: row;
                overflow-x: auto;
                padding: 5px;
            }
            
            .nav-tab {
                white-space: nowrap;
                min-width: 120px;
            }
        }
    </style>
</head>
<body>
    <div class="container">
        <div class="header">
            <div class="header-content">
                <div class="header-left">
                    <h1><?php echo $config->get('app.name', 'Admin Console'); ?></h1>
                    <p>🎖️ SECURITY & INTELLIGENCE SYSTEM</p>
                </div>
                <div class="header-right">
                    <div class="user-info">
                        Welcome, <span><?php echo isset($currentUser['username']) ? htmlspecialchars($currentUser['username']) : 'Guest'; ?></span>
                    </div>
                    <button onclick="logout()" class="btn btn-secondary">🔓 Logout</button>
                </div>
            </div>
        </div>

        <div class="nav-tabs">
            <button class="nav-tab active" onclick="showTab('file-explorer')">📁 File Explorer</button>
            <button class="nav-tab" onclick="showTab('database')">🗄️ Database</button>
            <button class="nav-tab" onclick="showTab('email')">📧 Email</button>
            <button class="nav-tab" onclick="showTab('logs')">📋 Logs</button>
            <button class="nav-tab" onclick="showTab('watchlist')">🛡️ Watch List</button>
        </div>

        <!-- File Explorer Tab -->
        <div id="file-explorer" class="tab-content active">
            <div class="breadcrumb" id="breadcrumb">
                <!-- Breadcrumb will be populated by JavaScript -->
            </div>
            
            <div class="toolbar">
                <div class="toolbar-left">
                    <button class="btn" onclick="createFolder()">📁 New Folder</button>
                    <button class="btn" onclick="uploadFile()">📤 Upload File</button>
                    <button class="btn" onclick="showZipOptions()">🗜️ Create Zip</button>
                    <button class="btn btn-secondary" onclick="toggleHiddenFiles()">
                        <i class="fas fa-eye"></i> Hidden Files
                    </button>
                </div>
                <div class="toolbar-right">
                    <input type="text" class="search-box" id="searchBox" placeholder="Search files..." onkeyup="searchFiles()">
                    <button class="btn btn-secondary" onclick="refreshCurrentPath()">🔄 Refresh</button>
                </div>
            </div>
            
            <div class="loading" id="loading">
                <div class="spinner"></div>
                Loading...
            </div>
            
            <div class="file-explorer" id="fileExplorer">
                <!-- File explorer content will be populated by JavaScript -->
            </div>
        </div>

        <!-- Database Tab -->
        <div id="database" class="tab-content">
            <div class="toolbar">
                <div class="toolbar-left">
                    <button class="btn" onclick="showDatabaseConfig()">⚙️ Database Config</button>
                    <button class="btn" onclick="refreshTables()">🔄 Refresh Tables</button>
                </div>
                <div class="toolbar-right">
                    <button class="btn btn-secondary" onclick="showQueryEditor()">🔍 Query Editor</button>
                </div>
            </div>
            
            <div id="databaseContent">
                <!-- Database content will be populated by JavaScript -->
            </div>
        </div>

        <!-- Email Tab -->
        <div id="email" class="tab-content">
            <div class="toolbar">
                <div class="toolbar-left">
                    <button class="btn" onclick="showEmailAccountForm()">📧 Add Email Account</button>
                    <button class="btn" onclick="showSmtpConfig()">⚙️ SMTP Config</button>
                </div>
                <div class="toolbar-right">
                    <button class="btn btn-secondary" onclick="showSmtpTest()">🧪 Test SMTP</button>
                </div>
            </div>
            
            <div id="emailContent">
                <!-- Email content will be populated by JavaScript -->
            </div>
        </div>

        <!-- Logs Tab -->
        <div id="logs" class="tab-content">
            <div class="toolbar">
                <div class="toolbar-left">
                    <button class="btn" onclick="refreshLogs()">🔄 Refresh Logs</button>
                    <button class="btn" onclick="exportLogs()">📤 Export</button>
                </div>
                <div class="toolbar-right">
                    <input type="text" class="search-box" id="logSearchBox" placeholder="Search logs..." onkeyup="searchLogs()">
                </div>
            </div>
            
            <div id="logsContent">
                <!-- Logs content will be populated by JavaScript -->
            </div>
        </div>

        <!-- Watch List Tab -->
        <div id="watchlist" class="tab-content">
            <div class="toolbar">
                <div class="toolbar-left">
                    <input type="text" id="watchlistUrl" placeholder="Enter URL to watch..." class="search-box">
                    <input type="text" id="watchlistLabel" placeholder="Label (optional)" class="search-box">
                    <button class="btn" onclick="addWatchlistUrl()">➕ Add to Watch List</button>
                </div>
            </div>
            <div id="watchlistContent">
                <!-- Watch list will be populated by JavaScript -->
            </div>
        </div>
    </div>

    <!-- Modals -->
    <div id="modal" class="modal">
        <div class="modal-content">
            <div class="modal-header">
                <h3 id="modalTitle">Modal Title</h3>
                <span class="close" onclick="closeModal()">&times;</span>
            </div>
            <div id="modalBody">
                <!-- Modal content will be populated by JavaScript -->
            </div>
        </div>
    </div>

    <script>
        let currentPath = '<?php echo addslashes($currentPath); ?>';
        let showHiddenFiles = <?php echo $showHidden ? 'true' : 'false'; ?>;
        
        // Global authentication check
        function checkAuth(response) {
            if (response.status === 401) {
                showNotification('Session expired. Redirecting to login...', 'warning');
                setTimeout(() => {
                    window.location.href = 'index.php';
                }, 2000);
                return false;
            }
            return true;
        }
        
        // Enhanced fetch wrapper with auth check
        function secureFetch(url, options = {}) {
            return fetch(url, options)
                .then(response => {
                    if (!checkAuth(response)) {
                        throw new Error('Authentication required');
                    }
                    return response;
                });
        }
        
        // Logout function
        function logout() {
            if (confirm('Are you sure you want to logout?')) {
                secureFetch('ajax_handler.php', {
                    method: 'POST',
                    headers: {
                        'Content-Type': 'application/x-www-form-urlencoded',
                    },
                    body: 'action=logout'
                })
                .then(response => response.json())
                .then(data => {
                    if (data.success) {
                        showNotification('Logged out successfully. Redirecting...', 'success');
                        setTimeout(() => {
                            window.location.href = 'index.php';
                        }, 1500);
                    } else {
                        showNotification(data.message, 'error');
                    }
                })
                .catch(error => {
                    if (error.message === 'Authentication required') {
                        window.location.href = 'index.php';
                        return;
                    }
                    showNotification('Logout failed', 'error');
                });
            }
        }
        
        // Initialize the application
        document.addEventListener('DOMContentLoaded', function() {
            loadFileExplorer();
            loadDatabaseContent();
            loadEmailContent();
            loadLogsContent();
            loadWatchlist(); // Load watchlist when the page loads
            
            // Set up session timeout warning (50 minutes for 1-hour session)
            setTimeout(() => {
                showNotification('Your session will expire in 10 minutes. Please save your work.', 'warning');
            }, 3000000); // 50 minutes
            
            // Set up session timeout redirect (55 minutes)
            setTimeout(() => {
                showNotification('Session expired. Redirecting to login...', 'warning');
                setTimeout(() => {
                    window.location.href = 'index.php';
                }, 5000);
            }, 3300000); // 55 minutes
        });
        
        // Tab management
        function showTab(tabName) {
            // Hide all tabs
            document.querySelectorAll('.tab-content').forEach(tab => {
                tab.classList.remove('active');
            });
            document.querySelectorAll('.nav-tab').forEach(tab => {
                tab.classList.remove('active');
            });
            
            // Show selected tab
            document.getElementById(tabName).classList.add('active');
            event.target.classList.add('active');
        }
        
        // File Explorer Functions
        function loadFileExplorer() {
            showLoading(true);
            secureFetch(`ajax_handler.php?action=get_directory_contents&path=${encodeURIComponent(currentPath)}&show_hidden=${showHiddenFiles ? 1 : 0}`)
                .then(response => response.json())
                .then(data => {
                    showLoading(false);
                    if (data.success) {
                        updateBreadcrumb(data.breadcrumbs);
                        updateFileExplorer(data.folders, data.files);
                    } else {
                        showNotification(data.message, 'error');
                    }
                })
                .catch(error => {
                    showLoading(false);
                    if (error.message === 'Authentication required') {
                        return; // Already handled by checkAuth
                    }
                    showNotification('Failed to load directory contents', 'error');
                });
        }
        
        function updateBreadcrumb(breadcrumbs) {
            const breadcrumbEl = document.getElementById('breadcrumb');
            breadcrumbEl.innerHTML = '';
            
            breadcrumbs.forEach((crumb, index) => {
                if (index > 0) {
                    breadcrumbEl.innerHTML += '<span class="breadcrumb-separator">/</span>';
                }
                breadcrumbEl.innerHTML += `<a href="#" class="breadcrumb-item" onclick="navigateTo('${crumb.path}')">${crumb.name}</a>`;
            });
        }
        
        function updateFileExplorer(folders, files) {
            const explorerEl = document.getElementById('fileExplorer');
            explorerEl.innerHTML = '';
            
            // Add folders
            folders.forEach(folder => {
                const isPublic = folder.path.includes('/public_html');
                explorerEl.innerHTML += `
                    <div class="folder-item" onclick="navigateTo('${folder.path}')">
                        <div class="item-header">
                            <div class="item-icon">📁</div>
                            <div class="item-name">${folder.name}</div>
                        </div>
                        <div class="item-details">
                            Permissions: ${folder.permissions} | Owner: ${folder.owner}
                        </div>
                        <div class="item-actions">
                            <button class="action-btn" onclick="event.stopPropagation(); renameFolder('${folder.path}', '${folder.name}')">✏️</button>
                            <button class="action-btn" onclick="event.stopPropagation(); deleteFolder('${folder.path}')">🗑️</button>
                            <button class="action-btn" onclick="event.stopPropagation(); changePermissions('${folder.path}')">🔒</button>
                            ${isPublic ? `<button class='action-btn' onclick="event.stopPropagation(); copyUrlPath('${folder.path}')">🔗 Copy URL</button>` : ''}
                        </div>
                    </div>
                `;
            });
            
            // Add files
            files.forEach(file => {
                const isPublic = file.path.includes('/public_html');
                explorerEl.innerHTML += `
                    <div class="file-item" onclick="openFile('${file.path}')">
                        <div class="item-header">
                            <div class="item-icon">📄</div>
                            <div class="item-name">${file.name}</div>
                        </div>
                        <div class="item-details">
                            Size: ${file.size_formatted} | Modified: ${file.modified}
                        </div>
                        <div class="item-actions">
                            <button class="action-btn" onclick="event.stopPropagation(); renameFile('${file.path}', '${file.name}')">✏️</button>
                            <button class="action-btn" onclick="event.stopPropagation(); downloadFile('${file.path}')">⬇️</button>
                            <button class="action-btn" onclick="event.stopPropagation(); deleteFile('${file.path}')">🗑️</button>
                            <button class="action-btn" onclick="event.stopPropagation(); changePermissions('${file.path}')">🔒</button>
                            ${file.extension === 'zip' ? `<button class='action-btn' onclick="event.stopPropagation(); viewZipContents('${file.path}')">👁️ View</button>` : ''}
                            ${file.extension === 'zip' ? `<button class='action-btn' onclick="event.stopPropagation(); extractZipFile('${file.path}')">📦 Extract</button>` : ''}
                            ${isPublic ? `<button class='action-btn' onclick="event.stopPropagation(); copyUrlPath('${file.path}')">🔗 Copy URL</button>` : ''}
                        </div>
                    </div>
                `;
            });
        }
        
        function navigateTo(path) {
            currentPath = path;
            loadFileExplorer();
        }
        
        function createFolder() {
            const name = prompt('Enter folder name:');
            if (name) {
                fetch('ajax_handler.php', {
                    method: 'POST',
                    headers: {
                        'Content-Type': 'application/x-www-form-urlencoded',
                    },
                    body: `action=create_folder&path=${encodeURIComponent(currentPath)}&name=${encodeURIComponent(name)}`
                })
                .then(response => response.json())
                .then(data => {
                    if (data.success) {
                        showNotification(data.message, 'success');
                        loadFileExplorer();
                    } else {
                        showNotification(data.message, 'error');
                    }
                });
            }
        }
        
        function uploadFile() {
            const input = document.createElement('input');
            input.type = 'file';
            input.multiple = true;
            input.onchange = function() {
                const files = Array.from(this.files);
                files.forEach(file => {
                    const formData = new FormData();
                    formData.append('file', file);
                    formData.append('action', 'upload_file');
                    formData.append('path', currentPath);
                    
                    fetch('ajax_handler.php', {
                        method: 'POST',
                        body: formData
                    })
                    .then(response => response.json())
                    .then(data => {
                        if (data.success) {
                            showNotification(data.message, 'success');
                            loadFileExplorer();
                        } else {
                            showNotification(data.message, 'error');
                        }
                    });
                });
            };
            input.click();
        }
        
        function toggleHiddenFiles() {
            showHiddenFiles = !showHiddenFiles;
            loadFileExplorer();
        }
        
        function searchFiles() {
            const query = document.getElementById('searchBox').value;
            if (query.length > 2) {
                fetch(`ajax_handler.php?action=search_files&path=${encodeURIComponent(currentPath)}&query=${encodeURIComponent(query)}`)
                    .then(response => response.json())
                    .then(data => {
                        if (data.success) {
                            updateFileExplorer([], data.results);
                        }
                    });
            } else if (query.length === 0) {
                loadFileExplorer();
            }
        }
        
        function refreshCurrentPath() {
            loadFileExplorer();
        }
        
        function renameFile(filePath, fileName) {
            const newName = prompt('Enter new file name:', fileName);
            if (newName && newName !== fileName) {
                fetch('ajax_handler.php?action=rename_file', {
                    method: 'POST',
                    headers: { 'Content-Type': 'application/x-www-form-urlencoded' },
                    body: `old_path=${encodeURIComponent(filePath)}&new_name=${encodeURIComponent(newName)}`
                })
                .then(response => response.json())
                .then(data => {
                    showNotification(data.message, data.success ? 'success' : 'error');
                    if (data.success) loadFileExplorer();
                });
            }
        }
        function renameFolder(folderPath, folderName) {
            const newName = prompt('Enter new folder name:', folderName);
            if (newName && newName !== folderName) {
                fetch('ajax_handler.php?action=rename_folder', {
                    method: 'POST',
                    headers: { 'Content-Type': 'application/x-www-form-urlencoded' },
                    body: `old_path=${encodeURIComponent(folderPath)}&new_name=${encodeURIComponent(newName)}`
                })
                .then(response => response.json())
                .then(data => {
                    showNotification(data.message, data.success ? 'success' : 'error');
                    if (data.success) loadFileExplorer();
                });
            }
        }
        
        // Database Functions
        function loadDatabaseContent() {
            fetch('ajax_handler.php?action=get_db_tables')
                .then(response => response.json())
                .then(data => {
                    if (data.success) {
                        updateDatabaseContent(data.tables);
                    } else {
                        document.getElementById('databaseContent').innerHTML = `
                            <div class="notification error">${data.message}</div>
                        `;
                    }
                });
        }
        
        function updateDatabaseContent(tables) {
            const contentEl = document.getElementById('databaseContent');
            if (tables.length === 0) {
                contentEl.innerHTML = '<p>No database configuration found. Please configure your database first.</p>';
                return;
            }
            
            let html = '<div class="table-container"><table class="data-table"><thead><tr><th>Table Name</th><th>Rows</th><th>Size</th><th>Actions</th></tr></thead><tbody>';
            
            tables.forEach(table => {
                html += `
                    <tr>
                        <td>${table.name}</td>
                        <td>${table.rows}</td>
                        <td>${table.size}</td>
                        <td>
                            <button class="btn btn-secondary" onclick="viewTableData('${table.name}')">View Data</button>
                            <button class="btn btn-secondary" onclick="viewTableStructure('${table.name}')">Structure</button>
                        </td>
                    </tr>
                `;
            });
            
            html += '</tbody></table></div>';
            contentEl.innerHTML = html;
        }
        
        function viewTableData(tableName, offset = 0, limit = 100) {
            showLoading(true);
            fetch(`ajax_handler.php?action=get_table_data&table=${encodeURIComponent(tableName)}&offset=${offset}&limit=${limit}`)
                .then(response => response.json())
                .then(data => {
                    showLoading(false);
                    if (data.success && data.data) {
                        let html = `<div style='max-height:60vh;overflow:auto;'>`;
                        if (data.data.length === 0) {
                            html += '<p>No data found in this table.</p>';
                        } else {
                            html += `<table class='data-table'><thead><tr>`;
                            // Table headers
                            Object.keys(data.data[0]).forEach(col => {
                                html += `<th>${col}</th>`;
                            });
                            html += `</tr></thead><tbody>`;
                            // Table rows
                            data.data.forEach(row => {
                                html += '<tr>';
                                Object.values(row).forEach(val => {
                                    html += `<td>${val === null ? '<span style="color:#888">NULL</span>' : val}</td>`;
                                });
                                html += '</tr>';
                            });
                            html += `</tbody></table>`;
                        }
                        html += `</div>`;
                        // Pagination controls
                        html += `<div style='margin-top:15px; text-align:center;'>`;
                        if (offset > 0) {
                            html += `<button class='btn btn-secondary' onclick="viewTableData('${tableName}', ${Math.max(0, offset - limit)}, ${limit})">Previous</button> `;
                        }
                        if (data.has_more) {
                            html += `<button class='btn btn-secondary' onclick="viewTableData('${tableName}', ${offset + limit}, ${limit})">Next</button>`;
                        }
                        html += `</div>`;
                        showModal('Table Data: ' + tableName, html);
                    } else {
                        showNotification(data.message || 'Failed to load table data', 'error');
                    }
                })
                .catch(error => {
                    showLoading(false);
                    showNotification('Failed to load table data', 'error');
                });
        }
        
        // Email Functions
        function loadEmailContent() {
            fetch('ajax_handler.php?action=get_email_accounts')
                .then(response => response.json())
                .then(data => {
                    if (data.success) {
                        updateEmailContent(data.accounts);
                    }
                });
            // Add info note
            const contentEl = document.getElementById('emailContent');
            if (contentEl) {
                const note = document.createElement('div');
                note.className = 'notification info';
                note.style.margin = '15px 0';
                note.innerHTML = 'Note: Real email inbox integration (IMAP/POP3) is not enabled. Only simulated messages are shown.';
                contentEl.prepend(note);
            }
        }
        
        function updateEmailContent(accounts) {
            const contentEl = document.getElementById('emailContent');
            if (accounts.length === 0) {
                contentEl.innerHTML = '<p>No email accounts found. Add your first email account.</p>';
                return;
            }
            let html = '<div class="table-container"><table class="data-table"><thead><tr><th>Username</th><th>Domain</th><th>Status</th><th>Actions</th></tr></thead><tbody>';
            accounts.forEach(account => {
                html += `
                    <tr>
                        <td>${account.username}</td>
                        <td>${account.domain}</td>
                        <td>${account.status}</td>
                        <td>
                            <button class="btn btn-secondary" onclick="viewEmailMessages('${account.id}')">Messages</button>
                            <button class="btn btn-secondary" onclick="editEmailAccount('${account.id}')">Edit</button>
                            <button class="btn btn-secondary" onclick="deleteEmailAccount('${account.id}')">Delete</button>
                        </td>
                    </tr>
                `;
            });
            html += '</tbody></table></div>';
            contentEl.innerHTML = html;
        }
        // Email Messages Viewer with Mark as Read/Unread and Delete
        function viewEmailMessages(accountId) {
            fetch('ajax_handler.php?action=get_email_messages&account_id=' + encodeURIComponent(accountId))
                .then(response => response.json())
                .then(data => {
                    if (data.success && data.messages) {
                        let html = `<div class='table-container'><table class='data-table'><thead><tr><th>From</th><th>Subject</th><th>Date</th><th>Status</th><th>Size</th><th>Actions</th></tr></thead><tbody>`;
                        data.messages.forEach(msg => {
                            html += `<tr${msg.unread ? " style='font-weight:bold;'" : ''}>
                                <td>${msg.from}</td>
                                <td>${msg.subject}</td>
                                <td>${msg.date}</td>
                                <td>${msg.unread ? 'Unread' : 'Read'}</td>
                                <td>${msg.size}</td>
                                <td>
                                    <button class='btn btn-secondary' onclick="viewFullEmailMessage('${accountId}', '${msg.id}')">View</button>
                                    <button class='btn btn-secondary' onclick="markEmailReadStatus('${accountId}', '${msg.id}', ${!msg.unread})">Mark as ${msg.unread ? 'Read' : 'Unread'}</button>
                                    <button class='btn btn-secondary' onclick="confirmDeleteEmail('${accountId}', '${msg.id}')">Delete</button>
                                    <button class='btn btn-secondary' onclick="moveEmailToFolderDialog('${accountId}', '${msg.id}')">Move</button>
                                </td>
                            </tr>`;
                        });
                        html += '</tbody></table></div>';
                        showModal('Email Messages', html);
                    } else {
                        showNotification(data.message || 'Failed to load messages', 'error');
                    }
                });
        }
        function moveEmailToFolderDialog(accountId, emailId) {
            fetch('ajax_handler.php?action=list_imap_folders&account_id=' + encodeURIComponent(accountId))
                .then(response => response.json())
                .then(data => {
                    if (data.success && data.folders) {
                        let form = `<form id='moveEmailForm'><label>Move to folder: <select name='folder'>`;
                        data.folders.forEach(f => {
                            form += `<option value='${f}'>${f}</option>`;
                        });
                        form += `</select></label><br/><button type='submit'>Move</button></form>`;
                        showModal('Move Email', form);
                        document.getElementById('moveEmailForm').onsubmit = function(e) {
                            e.preventDefault();
                            const folder = e.target.folder.value;
                            fetch('ajax_handler.php?action=move_email_to_folder', {
                                method: 'POST',
                                headers: { 'Content-Type': 'application/x-www-form-urlencoded' },
                                body: `account_id=${encodeURIComponent(accountId)}&email_id=${encodeURIComponent(emailId)}&folder=${encodeURIComponent(folder)}`
                            })
                            .then(r => r.json())
                            .then(d => {
                                showNotification(d.message, d.success ? 'success' : 'error');
                                if (d.success) {
                                    closeModal();
                                    viewEmailMessages(accountId);
                                }
                            });
                        };
                    } else {
                        showNotification(data.message || 'Failed to list folders', 'error');
                    }
                });
        }
        function viewFullEmailMessage(accountId, emailId) {
            fetch('ajax_handler.php?action=get_full_email_message&account_id=' + encodeURIComponent(accountId) + '&email_id=' + encodeURIComponent(emailId))
                .then(response => response.json())
                .then(data => {
                    if (data.success && data.message) {
                        let msg = data.message;
                        let html = `<div style='margin-bottom:10px;'><b>From:</b> ${msg.from}<br><b>Subject:</b> ${msg.subject}<br><b>Date:</b> ${msg.date}</div>`;
                        if (msg.body && (msg.body.trim().startsWith('<') || msg.body.includes('<html'))) {
                            html += `<div style='background:#222;padding:15px;border-radius:8px;max-height:50vh;overflow:auto;'>${msg.body}</div>`;
                        } else {
                            html += `<pre style='background:#222;padding:15px;border-radius:8px;max-height:50vh;overflow:auto;'>${msg.body}</pre>`;
                        }
                        if (msg.attachments && msg.attachments.length > 0) {
                            html += `<div style='margin-top:15px;'><b>Attachments:</b><ul>`;
                            msg.attachments.forEach(att => {
                                html += `<li>${att.filename}</li>`;
                            });
                            html += `</ul></div>`;
                        }
                        showModal('View Email', html);
                    } else {
                        showNotification(data.message || 'Failed to load message', 'error');
                    }
                });
        }
        function markEmailReadStatus(accountId, emailId, read) {
            fetch('ajax_handler.php?action=mark_email_read_status', {
                method: 'POST',
                headers: { 'Content-Type': 'application/x-www-form-urlencoded' },
                body: `account_id=${encodeURIComponent(accountId)}&email_id=${encodeURIComponent(emailId)}&read=${read ? 1 : 0}`
            })
            .then(r => r.json())
            .then(d => {
                showNotification(d.message, d.success ? 'success' : 'error');
                if (d.success) {
                    // Refresh messages view
                    viewEmailMessages(accountId);
                }
            });
        }
        function confirmDeleteEmail(accountId, emailId) {
            if (confirm('Are you sure you want to delete this email? It will be moved to Trash if possible.')) {
                deleteEmail(accountId, emailId);
            }
        }
        function deleteEmail(accountId, emailId) {
            fetch('ajax_handler.php?action=delete_email', {
                method: 'POST',
                headers: { 'Content-Type': 'application/x-www-form-urlencoded' },
                body: `account_id=${encodeURIComponent(accountId)}&email_id=${encodeURIComponent(emailId)}`
            })
            .then(r => r.json())
            .then(d => {
                showNotification(d.message, d.success ? 'success' : 'error');
                if (d.success) {
                    // Refresh messages view
                    viewEmailMessages(accountId);
                }
            });
        }
        
        // Logs Functions
        function loadLogsContent() {
            // List available log files (hardcoded for now, can be dynamic)
            const logFiles = [
                { name: 'Admin Error Log', file: 'admin_error.log' },
                { name: 'Admin Audit Log', file: 'admin_audit.log' }
            ];
            let html = `<div style='margin-bottom:15px;'>
                <label for='logFileSelect'>Select Log File: </label>
                <select id='logFileSelect' onchange='loadSelectedLogFile()'>`;
            logFiles.forEach(lf => {
                html += `<option value='${lf.file}'>${lf.name}</option>`;
            });
            html += `</select>
                <button class='btn btn-secondary' onclick='exportLogs()'>Export</button>
            </div>`;
            html += `<input type='text' id='logSearchBox' class='search-box' placeholder='Search logs...' onkeyup='searchLogs()' style='margin-bottom:10px;width:300px;'>`;
            html += `<div id='logViewer' style='margin-top:10px;'></div>`;
            document.getElementById('logsContent').innerHTML = html;
            loadSelectedLogFile();
        }
        function loadSelectedLogFile() {
            const file = document.getElementById('logFileSelect').value;
            fetch(`ajax_handler.php?action=read_file&file=${encodeURIComponent(file)}&start_line=0&lines=1000`)
                .then(r => r.json())
                .then(d => {
                    if (d.success && d.content !== undefined) {
                        renderLogViewer(d.content);
                    } else {
                        document.getElementById('logViewer').innerHTML = `<div class='notification error'>${d.message || 'Failed to load log file.'}</div>`;
                    }
                });
        }
        function renderLogViewer(log) {
            let lines = log.split(/\r?\n/);
            let html = '<div style="max-height:60vh;overflow:auto;font-family:monospace;background:#181818;color:#eee;padding:10px;border-radius:8px;">';
            // Legend
            html += `<div style='margin-bottom:10px;'>
                <span style='background:#f55;color:#fff;padding:2px 8px;border-radius:5px;margin-right:8px;'><span style="font-weight:bold;">&#9888; Error</span></span>
                <span style='background:#ff5;color:#222;padding:2px 8px;border-radius:5px;margin-right:8px;'><span style="font-weight:bold;">&#9888; Warning</span></span>
                <span style='background:#5f5;color:#222;padding:2px 8px;border-radius:5px;margin-right:8px;'><span style="font-weight:bold;">&#9432; Info</span></span>
                <span style='background:#6cf;color:#222;padding:2px 8px;border-radius:5px;'><span style="font-weight:bold;">&#128295; Debug</span></span>
            </div>`;
            lines.forEach((line, idx) => {
                let lineNum = `<span style='color:#888;user-select:none;margin-right:8px;'>${(idx+1).toString().padStart(4,'0')}</span>`;
                // Detect log level
                let level = '';
                if (/\b(ERROR|FAIL|CRITICAL)\b/i.test(line)) level = 'error';
                else if (/\b(WARN|WARNING)\b/i.test(line)) level = 'warn';
                else if (/\b(INFO)\b/i.test(line)) level = 'info';
                else if (/\b(DEBUG)\b/i.test(line)) level = 'debug';
                // Style per level
                let bg = '', icon = '', label = '';
                if (level === 'error') { bg = 'background:#f55;color:#fff;'; icon = '&#9888;'; label = 'Error'; }
                else if (level === 'warn') { bg = 'background:#ff5;color:#222;'; icon = '&#9888;'; label = 'Warning'; }
                else if (level === 'info') { bg = 'background:#5f5;color:#222;'; icon = '&#9432;'; label = 'Info'; }
                else if (level === 'debug') { bg = 'background:#6cf;color:#222;'; icon = '&#128295;'; label = 'Debug'; }
                // Highlight timestamp
                let timestamp = '';
                let msg = line;
                let tsMatch = line.match(/(\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2})/);
                if (tsMatch) {
                    timestamp = `<span style='color:#6cf;font-weight:bold;'>${tsMatch[1]}</span>`;
                    msg = line.replace(tsMatch[1], '');
                }
                // Highlight log level in message
                msg = msg.replace(/\b(ERROR|FAIL|CRITICAL)\b/g, '<span style="font-weight:bold;">$1</span>');
                msg = msg.replace(/\b(WARN|WARNING)\b/g, '<span style="font-weight:bold;">$1</span>');
                msg = msg.replace(/\b(INFO|DEBUG)\b/g, '<span style="font-weight:bold;">$1</span>');
                // Card style
                html += `<div style='margin-bottom:7px;padding:8px 12px;border-radius:7px;${bg}display:flex;align-items:center;box-shadow:0 1px 4px #0002;'>
                    ${lineNum}
                    ${level ? `<span style='margin-right:8px;font-size:1.2em;'>${icon}</span>` : ''}
                    <span style='margin-right:12px;'>${timestamp}</span>
                    <span>${label ? `<span style='font-weight:bold;margin-right:6px;'>${label}:</span>` : ''}${msg.trim() || '<span style="color:#888">(empty)</span>'}</span>
                </div>`;
            });
            html += '</div>';
            document.getElementById('logViewer').innerHTML = html;
        }
        function searchLogs() {
            const query = document.getElementById('logSearchBox').value.toLowerCase();
            const file = document.getElementById('logFileSelect').value;
            fetch(`ajax_handler.php?action=read_file&file=${encodeURIComponent(file)}&start_line=0&lines=1000`)
                .then(r => r.json())
                .then(d => {
                    if (d.success && d.content !== undefined) {
                        let filtered = d.content.split(/\r?\n/).filter(line => line.toLowerCase().includes(query)).join('\n');
                        renderLogViewer(filtered);
                    }
                });
        }
        function exportLogs() {
            const file = document.getElementById('logFileSelect').value;
            window.location = `ajax_handler.php?action=download_file&file=${encodeURIComponent(file)}`;
        }
        
        // Watch List Functions
        function loadWatchlist() {
            fetch('ajax_handler.php?action=get_watchlist')
                .then(response => response.json())
                .then(data => {
                    if (data.success) {
                        updateWatchlistContent(data.watchlist);
                    }
                });
        }
        function updateWatchlistContent(watchlist) {
            const contentEl = document.getElementById('watchlistContent');
            if (!watchlist.length) {
                contentEl.innerHTML = '<p>No URLs in watch list.</p>';
                return;
            }
            let html = '<table class="data-table"><thead><tr><th>URL</th><th>Label</th><th>Status</th><th>Last Scan</th><th>Actions</th></tr></thead><tbody>';
            watchlist.forEach(entry => {
                html += `<tr>
                    <td>${entry.url}</td>
                    <td>${entry.label || ''}</td>
                    <td>${entry.status}</td>
                    <td>${entry.last_scan || ''}</td>
                    <td>
                        <button class="btn btn-secondary" onclick="rescanWatchlistUrl('${entry.url}')">🔄 Rescan</button>
                        <button class="btn btn-secondary" onclick="removeWatchlistUrl('${entry.url}')">🗑️ Remove</button>
                    </td>
                </tr>`;
            });
            html += '</tbody></table>';
            contentEl.innerHTML = html;
        }
        function addWatchlistUrl() {
            const url = document.getElementById('watchlistUrl').value;
            const label = document.getElementById('watchlistLabel').value;
            fetch('ajax_handler.php?action=add_watchlist_url', {
                method: 'POST',
                headers: { 'Content-Type': 'application/x-www-form-urlencoded' },
                body: `url=${encodeURIComponent(url)}&label=${encodeURIComponent(label)}`
            })
            .then(response => response.json())
            .then(data => {
                if (data.success) {
                    showNotification(data.message, 'success');
                    loadWatchlist();
                } else {
                    showNotification(data.message, 'error');
                }
            });
        }
        function removeWatchlistUrl(url) {
            fetch('ajax_handler.php?action=remove_watchlist_url', {
                method: 'POST',
                headers: { 'Content-Type': 'application/x-www-form-urlencoded' },
                body: `url=${encodeURIComponent(url)}`
            })
            .then(response => response.json())
            .then(data => {
                if (data.success) {
                    showNotification(data.message, 'success');
                    loadWatchlist();
                } else {
                    showNotification(data.message, 'error');
                }
            });
        }
        function rescanWatchlistUrl(url) {
            fetch('ajax_handler.php?action=rescan_watchlist_url', {
                method: 'POST',
                headers: { 'Content-Type': 'application/x-www-form-urlencoded' },
                body: `url=${encodeURIComponent(url)}`
            })
            .then(response => response.json())
            .then(data => {
                if (data.success) {
                    showNotification(data.message, 'success');
                    updateWatchlistContent(data.watchlist);
                } else {
                    showNotification(data.message, 'error');
                }
            });
        }
        // Load watchlist when Watch List tab is shown
        document.querySelector("button.nav-tab[onclick*='watchlist']").addEventListener('click', loadWatchlist);
        
        // Utility Functions
        function showLoading(show) {
            document.getElementById('loading').style.display = show ? 'block' : 'none';
        }
        
        function showNotification(message, type) {
            const notification = document.createElement('div');
            notification.className = `notification ${type}`;
            notification.textContent = message;
            document.body.appendChild(notification);
            
            setTimeout(() => {
                notification.remove();
            }, 5000);
        }
        
        function showNotificationWithCopyUrl(filePath) {
            const publicRoot = '/public_html';
            const webRoot = window.location.origin;
            const idx = filePath.indexOf(publicRoot);
            let notification = document.createElement('div');
            notification.className = 'notification success';
            if (idx !== -1) {
                const urlPath = filePath.substring(idx + publicRoot.length);
                const fullUrl = webRoot + urlPath;
                notification.innerHTML = `File uploaded! <button style='margin-left:10px;' onclick="navigator.clipboard.writeText('${fullUrl}').then(()=>{this.textContent='Copied!'; setTimeout(()=>{notification.remove();},1500);});">Copy URL</button>`;
            } else {
                notification.textContent = 'File uploaded!';
            }
            document.body.appendChild(notification);
            setTimeout(() => { notification.remove(); }, 7000);
        }
        
        function showModal(title, content) {
            document.getElementById('modalTitle').textContent = title;
            document.getElementById('modalBody').innerHTML = content;
            document.getElementById('modal').style.display = 'block';
        }
        
        function closeModal() {
            document.getElementById('modal').style.display = 'none';
        }
        
        // Close modal when clicking outside
        window.onclick = function(event) {
            const modal = document.getElementById('modal');
            if (event.target === modal) {
                closeModal();
            }
        }

        function copyUrlPath(path) {
            // Assume public_html maps to the root of the website
            const publicRoot = '/public_html';
            const webRoot = window.location.origin;
            const idx = path.indexOf(publicRoot);
            if (idx !== -1) {
                const urlPath = path.substring(idx + publicRoot.length);
                const fullUrl = webRoot + urlPath;
                navigator.clipboard.writeText(fullUrl).then(() => {
                    showNotification('URL copied to clipboard!', 'success');
                });
            } else {
                showNotification('Not a public URL.', 'error');
            }
        }

        // Database Config Modal
        function showDatabaseConfig() {
            fetch('ajax_handler.php?action=get_db_config')
                .then(response => response.json())
                .then(data => {
                    if (data.success) {
                        let config = data.config || {};
                        // Provide default fields if config is empty
                        const defaultFields = {
                            host: config.host || '',
                            port: config.port || '3306',
                            database: config.database || '',
                            username: config.username || '',
                            password: config.password || ''
                        };
                        let form = `<form id='dbConfigForm'>`;
                        for (const key in defaultFields) {
                            const type = key === 'password' ? 'password' : 'text';
                            form += `<label>${key}: <input name='${key}' type='${type}' value='${defaultFields[key]}'></label><br/>`;
                        }
                        form += `<button type='submit'>Save</button>`;
                        form += `</form>`;
                        showModal('Database Config', form);
                        document.getElementById('dbConfigForm').onsubmit = function(e) {
                            e.preventDefault();
                            const formData = new FormData(e.target);
                            const dbConfig = {};
                            for (const [k, v] of formData.entries()) dbConfig[k] = v;
                            fetch('ajax_handler.php?action=save_db_config', {
                                method: 'POST',
                                headers: { 'Content-Type': 'application/x-www-form-urlencoded' },
                                body: 'db_config=' + encodeURIComponent(JSON.stringify(dbConfig))
                            })
                            .then(r => r.json())
                            .then(d => {
                                showNotification(d.message, d.success ? 'success' : 'error');
                                if (d.success) closeModal();
                                loadDatabaseContent();
                            });
                        };
                    } else {
                        showNotification(data.message, 'error');
                    }
                });
        }
        // Query Editor Modal
        function showQueryEditor() {
            let form = `<form id='queryForm'><textarea name='query' rows='6' style='width:100%'></textarea><br/><button type='submit'>Run Query</button></form>`;
            showModal('Query Editor', form);
            document.getElementById('queryForm').onsubmit = function(e) {
                e.preventDefault();
                const query = e.target.query.value;
                fetch('ajax_handler.php?action=execute_query', {
                    method: 'POST',
                    headers: { 'Content-Type': 'application/x-www-form-urlencoded' },
                    body: 'query=' + encodeURIComponent(query)
                })
                .then(r => r.json())
                .then(d => {
                    if (d.success && d.data) {
                        showModal('Query Results', '<pre>' + JSON.stringify(d.data, null, 2) + '</pre>');
                    } else {
                        showNotification(d.message, 'error');
                    }
                });
            };
        }
        // Email Account Modal
        function showEmailAccountForm() {
            let form = `<form id='emailAccountForm'>
                <label>Email: <input name='email' type='email' required></label><br/>
                <label>Username: <input name='username' required></label><br/>
                <label>Domain: <input name='domain'></label><br/>
                <label>Status: <input name='status'></label><br/>
                <hr>
                <b>IMAP Settings</b><br/>
                <label>IMAP Host: <input name='imap_host'></label><br/>
                <label>IMAP Port: <input name='imap_port' value='993'></label><br/>
                <label>IMAP User: <input name='imap_user'></label><br/>
                <label>IMAP Password: <input name='imap_pass' type='password'></label><br/>
                <label>IMAP Encryption: <select name='imap_encryption'><option value='ssl'>SSL</option><option value='tls'>TLS</option></select></label><br/>
                <button type='submit'>Save</button>
            </form>`;
            showModal('Add Email Account', form);
            document.getElementById('emailAccountForm').onsubmit = function(e) {
                e.preventDefault();
                const formData = new FormData(e.target);
                const params = Array.from(formData.entries()).map(([k,v]) => `${encodeURIComponent(k)}=${encodeURIComponent(v)}`).join('&');
                fetch('ajax_handler.php?action=save_email_account', {
                    method: 'POST',
                    headers: { 'Content-Type': 'application/x-www-form-urlencoded' },
                    body: params
                })
                .then(r => r.json())
                .then(d => {
                    showNotification(d.message, d.success ? 'success' : 'error');
                    if (d.success) {
                        closeModal();
                        loadEmailContent();
                    }
                });
            };
        }
        // SMTP Config Modal
        function showSmtpConfig() {
            fetch('ajax_handler.php?action=get_smtp_config')
                .then(response => response.json())
                .then(data => {
                    let config = data.config || {};
                    // Provide default fields if config is empty
                    const defaultFields = {
                        host: config.host || '',
                        port: config.port || '587',
                        username: config.username || '',
                        password: config.password || '',
                        encryption: config.encryption || 'tls',
                        from_name: config.from_name || ''
                    };
                    let form = `<form id='smtpConfigForm' autocomplete='off'>
                        <fieldset style='border:1px solid #00ff00;padding:10px;margin-bottom:10px;'>
                        <legend>SMTP Server Settings</legend>
                        <label>Host: <input name='host' value='${defaultFields.host.trim()}' required></label><br/>
                        <label>Port: <input name='port' value='${defaultFields.port.trim()}' required></label><br/>
                        <label>Encryption: <select name='encryption'>
                            <option value='tls' ${defaultFields.encryption==='tls'?'selected':''}>TLS</option>
                            <option value='ssl' ${defaultFields.encryption==='ssl'?'selected':''}>SSL</option>
                        </select></label><br/>
                        </fieldset>
                        <fieldset style='border:1px solid #00ff00;padding:10px;margin-bottom:10px;'>
                        <legend>Authentication</legend>
                        <label>Username: <input name='username' value='${defaultFields.username.trim()}' required></label><br/>
                        <label>Password: <input name='password' type='password' value='${defaultFields.password.trim()}'></label><br/>
                        <label>From Name: <input name='from_name' value='${defaultFields.from_name.trim()}'></label><br/>
                        </fieldset>
                        <button type='submit'>Save</button>
                        <button type='button' onclick='testSmtpConfig()' style='margin-left:10px;'>Test Connection</button>
                        <div id='smtpDebug' style='margin-top:10px;color:#888;font-size:0.9em;'></div>
                    </form>`;
                    showModal('SMTP Config', form);
                    document.getElementById('smtpConfigForm').onsubmit = function(e) {
                        e.preventDefault();
                        const formData = new FormData(e.target);
                        const smtpConfig = {};
                        for (const [k, v] of formData.entries()) smtpConfig[k] = v.trim();
                        document.getElementById('smtpDebug').textContent = 'Sending: ' + JSON.stringify(smtpConfig);
                        fetch('ajax_handler.php?action=save_smtp_config', {
                            method: 'POST',
                            headers: { 'Content-Type': 'application/x-www-form-urlencoded' },
                            body: 'smtp_config=' + encodeURIComponent(JSON.stringify(smtpConfig))
                        })
                        .then(r => r.json())
                        .then(d => {
                            showNotification(d.message, d.success ? 'success' : 'error');
                            if (d.success) closeModal();
                        });
                    };
                });
        }
        function testSmtpConfig() {
            const form = document.getElementById('smtpConfigForm');
            const formData = new FormData(form);
            const smtpConfig = {};
            for (const [k, v] of formData.entries()) smtpConfig[k] = v.trim();
            document.getElementById('smtpDebug').textContent = 'Testing: ' + JSON.stringify(smtpConfig);
            fetch('ajax_handler.php?action=test_smtp_connection', {
                method: 'POST',
                headers: { 'Content-Type': 'application/x-www-form-urlencoded' },
                body: Object.entries(smtpConfig).map(([k,v]) => `${encodeURIComponent(k)}=${encodeURIComponent(v)}`).join('&')
            })
            .then(r => r.json())
            .then(d => {
                showNotification(d.message, d.success ? 'success' : 'error');
            });
        }
        // Add user feedback for SMTP test/send actions
        function showSmtpTest() {
            fetch('ajax_handler.php?action=get_smtp_config')
                .then(response => response.json())
                .then(data => {
                    let config = data.config || {};
                    // Provide default fields if config is empty
                    const defaultFields = {
                        host: config.host || '',
                        port: config.port || '587',
                        username: config.username || '',
                        password: config.password || '',
                        encryption: config.encryption || 'tls',
                        from_name: config.from_name || ''
                    };
                    let form = `<form id='smtpTestForm'>`;
                    for (const key in defaultFields) {
                        const type = key === 'password' ? 'password' : 'text';
                        form += `<label>${key}: <input name='${key}' type='${type}' value='${defaultFields[key]}'></label><br/>`;
                    }
                    form += `<button type='submit'>Test SMTP Connection</button>`;
                    form += `</form>`;
                    showModal('Test SMTP Connection', form);
                    document.getElementById('smtpTestForm').onsubmit = function(e) {
                        e.preventDefault();
                        const formData = new FormData(e.target);
                        const smtpConfig = {};
                        for (const [k, v] of formData.entries()) smtpConfig[k] = v;
                        fetch('ajax_handler.php?action=test_smtp_connection', {
                            method: 'POST',
                            headers: { 'Content-Type': 'application/x-www-form-urlencoded' },
                            body: Object.entries(smtpConfig).map(([k,v]) => `${encodeURIComponent(k)}=${encodeURIComponent(v)}`).join('&')
                        })
                        .then(r => r.json())
                        .then(d => {
                            showNotification(d.message, d.success ? 'success' : 'error');
                            if (d.success) closeModal();
                        });
                    };
                });
        }
        // File Viewer
        function openFile(filePath) {
            fetch('ajax_handler.php?action=read_file&file=' + encodeURIComponent(filePath) + '&start_line=0&lines=1000')
                .then(response => response.json())
                .then(data => {
                    if (data.success && data.content !== undefined) {
                        let rawContent = data.content;
                        let ext = filePath.split('.').pop().toLowerCase();
                        let advancedTypes = ['json', 'log', 'txt', 'csv', 'xml'];
                        let imageTypes = ['jpg', 'jpeg', 'png', 'gif', 'webp', 'bmp', 'svg'];
                        let videoTypes = ['mp4', 'webm', 'ogg'];
                        let advancedMode = false;
                        function renderView() {
                            // Image preview
                            if (imageTypes.includes(ext)) {
                                showModal('View File: ' + filePath, `<img src='ajax_handler.php?action=download_file&file=${encodeURIComponent(filePath)}' style='max-width:100%;max-height:60vh;display:block;margin:auto;' alt='Image preview'/>`);
                                return;
                            }
                            // Video preview
                            if (videoTypes.includes(ext)) {
                                showModal('View File: ' + filePath, `<video controls style='max-width:100%;max-height:60vh;display:block;margin:auto;'><source src='ajax_handler.php?action=download_file&file=${encodeURIComponent(filePath)}' type='video/${ext}'/>Your browser does not support the video tag.</video>`);
                                return;
                            }
                            // Advanced view button only for certain types
                            let showAdvanced = advancedTypes.includes(ext);
                            let toggleBtn = showAdvanced ? `<button style='float:right;margin-bottom:10px' onclick='window.toggleAdvancedView()'>${advancedMode ? 'Raw View' : 'Advanced View'}</button>` : '';
                            let contentHtml = '';
                            if (!advancedMode || !showAdvanced) {
                                contentHtml = toggleBtn + `<pre style='max-height:60vh;overflow:auto;'>${rawContent.replace(/</g,'&lt;')}</pre>`;
                            } else {
                                let advHtml = '';
                                if (ext === 'json') {
                                    try {
                                        advHtml = '<pre style="max-height:60vh;overflow:auto;">' + JSON.stringify(JSON.parse(rawContent), null, 2) + '</pre>';
                                    } catch (e) {
                                        advHtml = '<pre style="color:red">Invalid JSON</pre>';
                                    }
                                } else if (ext === 'xml') {
                                    advHtml = '<pre style="max-height:60vh;overflow:auto;">' + formatXml(rawContent) + '</pre>';
                                } else if (ext === 'csv') {
                                    advHtml = csvToTable(rawContent);
                                } else if (ext === 'log' || ext === 'txt') {
                                    advHtml = logViewer(rawContent);
                                } else {
                                    advHtml = '<pre style="max-height:60vh;overflow:auto;">' + rawContent.replace(/</g,'&lt;') + '</pre>';
                                }
                                contentHtml = toggleBtn + advHtml;
                            }
                            showModal('View File: ' + filePath, contentHtml);
                        }
                        window.toggleAdvancedView = function() {
                            advancedMode = !advancedMode;
                            renderView();
                        };
                        // Helper for XML formatting
                        function formatXml(xml) {
                            let formatted = '';
                            let reg = /(>)(<)(\/*)/g;
                            xml = xml.replace(reg, '$1\r\n$2$3');
                            let pad = 0;
                            xml.split('\r\n').forEach(function(node) {
                                let indent = 0;
                                if (node.match( /^<\// )) indent = -1;
                                else if (node.match( /^<[^!?]/ )) indent = 1;
                                let padding = new Array(pad + 1).join('  ');
                                formatted += padding + node + '\n';
                                pad += indent;
                            });
                            return formatted;
                        }
                        // Helper for CSV to table
                        function csvToTable(csv) {
                            let rows = csv.split(/\r?\n/).filter(Boolean);
                            let html = '<div style="max-height:60vh;overflow:auto;"><table border="1" style="border-collapse:collapse;width:100%">';
                            rows.forEach((row, i) => {
                                let cols = row.split(',');
                                html += '<tr>' + cols.map(col => `<${i===0?'th':'td'}>${col.replace(/</g,'&lt;')}</${i===0?'th':'td'}>`).join('') + '</tr>';
                            });
                            html += '</table></div>';
                            return html;
                        }
                        // Helper for log viewer
                        function logViewer(log) {
                            let lines = log.split(/\r?\n/);
                            let html = '<div style="max-height:60vh;overflow:auto;font-family:monospace;background:#181818;color:#eee;padding:10px;border-radius:8px;">';
                            // Legend
                            html += `<div style='margin-bottom:10px;'>
                                <span style='background:#f55;color:#fff;padding:2px 8px;border-radius:5px;margin-right:8px;'><span style="font-weight:bold;">&#9888; Error</span></span>
                                <span style='background:#ff5;color:#222;padding:2px 8px;border-radius:5px;margin-right:8px;'><span style="font-weight:bold;">&#9888; Warning</span></span>
                                <span style='background:#5f5;color:#222;padding:2px 8px;border-radius:5px;margin-right:8px;'><span style="font-weight:bold;">&#9432; Info</span></span>
                                <span style='background:#6cf;color:#222;padding:2px 8px;border-radius:5px;'><span style="font-weight:bold;">&#128295; Debug</span></span>
                            </div>`;
                            lines.forEach((line, idx) => {
                                let lineNum = `<span style='color:#888;user-select:none;margin-right:8px;'>${(idx+1).toString().padStart(4,'0')}</span>`;
                                // Detect log level
                                let level = '';
                                if (/\b(ERROR|FAIL|CRITICAL)\b/i.test(line)) level = 'error';
                                else if (/\b(WARN|WARNING)\b/i.test(line)) level = 'warn';
                                else if (/\b(INFO)\b/i.test(line)) level = 'info';
                                else if (/\b(DEBUG)\b/i.test(line)) level = 'debug';
                                // Style per level
                                let bg = '', icon = '', label = '';
                                if (level === 'error') { bg = 'background:#f55;color:#fff;'; icon = '&#9888;'; label = 'Error'; }
                                else if (level === 'warn') { bg = 'background:#ff5;color:#222;'; icon = '&#9888;'; label = 'Warning'; }
                                else if (level === 'info') { bg = 'background:#5f5;color:#222;'; icon = '&#9432;'; label = 'Info'; }
                                else if (level === 'debug') { bg = 'background:#6cf;color:#222;'; icon = '&#128295;'; label = 'Debug'; }
                                // Highlight timestamp
                                let timestamp = '';
                                let msg = line;
                                let tsMatch = line.match(/(\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2})/);
                                if (tsMatch) {
                                    timestamp = `<span style='color:#6cf;font-weight:bold;'>${tsMatch[1]}</span>`;
                                    msg = line.replace(tsMatch[1], '');
                                }
                                // Highlight log level in message
                                msg = msg.replace(/\b(ERROR|FAIL|CRITICAL)\b/g, '<span style="font-weight:bold;">$1</span>');
                                msg = msg.replace(/\b(WARN|WARNING)\b/g, '<span style="font-weight:bold;">$1</span>');
                                msg = msg.replace(/\b(INFO|DEBUG)\b/g, '<span style="font-weight:bold;">$1</span>');
                                // Card style
                                html += `<div style='margin-bottom:7px;padding:8px 12px;border-radius:7px;${bg}display:flex;align-items:center;box-shadow:0 1px 4px #0002;'>
                                    ${lineNum}
                                    ${level ? `<span style='margin-right:8px;font-size:1.2em;'>${icon}</span>` : ''}
                                    <span style='margin-right:12px;'>${timestamp}</span>
                                    <span>${label ? `<span style='font-weight:bold;margin-right:6px;'>${label}:</span>` : ''}${msg.trim() || '<span style="color:#888">(empty)</span>'}</span>
                                </div>`;
                            });
                            html += '</div>';
                            return html;
                        }
                        renderView();
                    } else {
                        showNotification(data.message || 'Failed to load file', 'error');
                    }
                });
        }
        // File Editor
        function editFile(filePath) {
            fetch('ajax_handler.php?action=read_file&file=' + encodeURIComponent(filePath) + '&start_line=0&lines=1000')
                .then(response => response.json())
                .then(data => {
                    if (data.success && data.content !== undefined) {
                        let form = `<form id='editFileForm'><textarea name='content' rows='20' style='width:100%'>${data.content.replace(/</g,'&lt;')}</textarea><input type='hidden' name='file' value='${filePath}'><br/><button type='submit'>Save</button></form>`;
                        showModal('Edit File: ' + filePath, form);
                        document.getElementById('editFileForm').onsubmit = function(e) {
                            e.preventDefault();
                            const formData = new FormData(e.target);
                            fetch('ajax_handler.php?action=write_file', {
                                method: 'POST',
                                body: new URLSearchParams(formData)
                            })
                            .then(r => r.json())
                            .then(d => {
                                showNotification(d.message, d.success ? 'success' : 'error');
                                if (d.success) closeModal();
                                loadFileExplorer();
                            });
                        };
                    } else {
                        showNotification(data.message || 'Failed to load file', 'error');
                    }
                });
        }
        // File Download
        function downloadFile(filePath) {
            window.location = 'ajax_handler.php?action=download_file&file=' + encodeURIComponent(filePath);
        }
        
        // Zip/Unzip Functions
        function showZipOptions() {
            const form = `
                <form id="zipForm">
                    <div class="form-group">
                        <label>Zip File Name:</label>
                        <input type="text" name="zip_name" value="archive.zip" required>
                    </div>
                    <div class="form-group">
                        <label>Include Hidden Files:</label>
                        <input type="checkbox" name="include_hidden" value="1">
                    </div>
                    <div class="form-group">
                        <label>Source (current directory):</label>
                        <input type="text" value="${currentPath}" readonly style="background:#333;">
                    </div>
                    <button type="submit" class="btn">Create Zip</button>
                </form>
            `;
            showModal('Create Zip Archive', form);
            
            document.getElementById('zipForm').onsubmit = function(e) {
                e.preventDefault();
                const formData = new FormData(e.target);
                const zipName = formData.get('zip_name');
                const includeHidden = formData.has('include_hidden');
                
                fetch('ajax_handler.php?action=create_zip', {
                    method: 'POST',
                    headers: { 'Content-Type': 'application/x-www-form-urlencoded' },
                    body: `source_path=${encodeURIComponent(currentPath)}&zip_name=${encodeURIComponent(zipName)}&include_hidden=${includeHidden ? 1 : 0}`
                })
                .then(response => response.json())
                .then(data => {
                    showNotification(data.message, data.success ? 'success' : 'error');
                    if (data.success) {
                        closeModal();
                        loadFileExplorer();
                    }
                });
            };
        }
        
        function extractZipFile(zipPath) {
            const extractPath = dirname(zipPath);
            const form = `
                <form id="extractForm">
                    <div class="form-group">
                        <label>Extract to:</label>
                        <input type="text" name="extract_path" value="${extractPath}" required>
                    </div>
                    <div class="form-group">
                        <label>Zip file:</label>
                        <input type="text" value="${zipPath}" readonly style="background:#333;">
                    </div>
                    <button type="submit" class="btn">Extract Zip</button>
                </form>
            `;
            showModal('Extract Zip File', form);
            
            document.getElementById('extractForm').onsubmit = function(e) {
                e.preventDefault();
                const formData = new FormData(e.target);
                const extractPath = formData.get('extract_path');
                
                fetch('ajax_handler.php?action=extract_zip', {
                    method: 'POST',
                    headers: { 'Content-Type': 'application/x-www-form-urlencoded' },
                    body: `zip_path=${encodeURIComponent(zipPath)}&extract_path=${encodeURIComponent(extractPath)}`
                })
                .then(response => response.json())
                .then(data => {
                    showNotification(data.message, data.success ? 'success' : 'error');
                    if (data.success) {
                        closeModal();
                        loadFileExplorer();
                    }
                });
            };
        }
        
        function viewZipContents(zipPath) {
            fetch(`ajax_handler.php?action=get_zip_contents&zip_path=${encodeURIComponent(zipPath)}`)
                .then(response => response.json())
                .then(data => {
                    if (data.success && data.contents) {
                        let html = '<div class="table-container"><table class="data-table"><thead><tr><th>Name</th><th>Size</th><th>Compressed</th><th>Modified</th></tr></thead><tbody>';
                        data.contents.forEach(item => {
                            const icon = item.is_dir ? '📁' : '📄';
                            html += `
                                <tr>
                                    <td>${icon} ${item.name}</td>
                                    <td>${item.size_formatted}</td>
                                    <td>${item.compressed_size_formatted}</td>
                                    <td>${item.modified}</td>
                                </tr>
                            `;
                        });
                        html += '</tbody></table></div>';
                        showModal('Zip Contents: ' + basename(zipPath), html);
                    } else {
                        showNotification(data.message || 'Failed to read zip contents', 'error');
                    }
                });
        }
        
        // Helper function to get directory name
        function dirname(path) {
            return path.substring(0, path.lastIndexOf('/'));
        }
        
        // Helper function to get base name
        function basename(path) {
            return path.substring(path.lastIndexOf('/') + 1);
        }
        
        function changePermissions(path) {
            const permissions = prompt('Enter permissions (e.g., 755):', '755');
            if (permissions && /^\d{3,4}$/.test(permissions)) {
                fetch('ajax_handler.php?action=change_permissions', {
                    method: 'POST',
                    headers: { 'Content-Type': 'application/x-www-form-urlencoded' },
                    body: `path=${encodeURIComponent(path)}&permissions=${encodeURIComponent(permissions)}`
                })
                .then(response => response.json())
                .then(data => {
                    showNotification(data.message, data.success ? 'success' : 'error');
                    if (data.success) loadFileExplorer();
                });
            }
        }
        
        function deleteFolder(folderPath) {
            const folderName = basename(folderPath);
            let confirmMessage = `Are you sure you want to delete the folder "${folderName}" and all its contents?`;
            
            // Special confirmation for system folders
            if (folderName === 'public_html' || folderName === 'www' || folderName === 'htdocs') {
                confirmMessage = `⚠️ WARNING: You are about to delete the "${folderName}" folder which may contain your entire website! Are you absolutely sure?`;
            } else if (folderName === 'config' || folderName === 'includes') {
                confirmMessage = `⚠️ WARNING: You are about to delete the "${folderName}" folder which may contain important system files! Are you sure?`;
            }
            
            if (confirm(confirmMessage)) {
                fetch('ajax_handler.php?action=delete_folder', {
                    method: 'POST',
                    headers: { 'Content-Type': 'application/x-www-form-urlencoded' },
                    body: `path=${encodeURIComponent(folderPath)}`
                })
                .then(response => response.json())
                .then(data => {
                    showNotification(data.message, data.success ? 'success' : 'error');
                    if (data.success) loadFileExplorer();
                });
            }
        }
        
        function deleteFile(filePath) {
            const fileName = basename(filePath);
            const fileExtension = fileName.split('.').pop().toLowerCase();
            
            let confirmMessage = `Are you sure you want to delete "${fileName}"?`;
            
            // Special confirmation for different file types
            if (fileExtension === 'zip') {
                confirmMessage = `Are you sure you want to delete the zip file "${fileName}"?`;
            } else if (fileExtension === 'php' || fileExtension === 'js' || fileExtension === 'html') {
                confirmMessage = `Are you sure you want to delete the ${fileExtension.toUpperCase()} file "${fileName}"? This may affect your website.`;
            } else if (fileExtension === 'sql') {
                confirmMessage = `Are you sure you want to delete the SQL file "${fileName}"? This may contain important database data.`;
            }
            
            if (confirm(confirmMessage)) {
                fetch('ajax_handler.php?action=delete_file', {
                    method: 'POST',
                    headers: { 'Content-Type': 'application/x-www-form-urlencoded' },
                    body: `path=${encodeURIComponent(filePath)}`
                })
                .then(response => response.json())
                .then(data => {
                    showNotification(data.message, data.success ? 'success' : 'error');
                    if (data.success) loadFileExplorer();
                });
            }
        }
    </script>
</body>
</html> 