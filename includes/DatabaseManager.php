<?php
class DatabaseManager {
    private $config;
    private $dbConfigFile;
    private $pdo = null;
    private $secretStore;
    
    public function __construct() {
        $this->config = Config::getInstance();
        require_once __DIR__ . '/SecretStore.php';
        $this->secretStore = new SecretStore();
        $this->dbConfigFile = $this->config->getConfigPath() . 'database_config.json';
    }
    
    public function getConfig() {
        if (file_exists($this->dbConfigFile)) {
            $config = json_decode(file_get_contents($this->dbConfigFile), true);
            if (!is_array($config)) {
                return null;
            }
            if (isset($config['password']) && is_string($config['password']) && strpos($config['password'], 'v1:') === 0) {
                try {
                    $config['password'] = $this->secretStore->decrypt($config['password']);
                } catch (Throwable $e) {
                    error_log('Unable to decrypt database secret: ' . $e->getMessage());
                    return null;
                }
            }
            return $config;
        }
        return null;
    }

    public function getPublicConfig() {
        $config = $this->getConfig();
        if (!is_array($config)) {
            return null;
        }

        $config['password_configured'] = isset($config['password']) && $config['password'] !== '';
        unset($config['password']);
        return $config;
    }
    
    public function saveConfig($config) {
        if (!is_array($config)
            || !is_string($config['host'] ?? null)
            || !preg_match('/^[a-zA-Z0-9._:-]+$/', $config['host'])
            || !is_string($config['database'] ?? null)
            || !preg_match('/^[a-zA-Z0-9_$-]+$/', $config['database'])
            || !is_string($config['username'] ?? null)
            || $config['username'] === '') {
            return false;
        }

        $port = filter_var($config['port'] ?? 3306, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1, 'max_range' => 65535]]);
        if ($port === false) {
            return false;
        }

        $password = $config['password'] ?? '';
        if (!is_string($password)) {
            return false;
        }
        if ($password === '') {
            $existing = $this->getConfig();
            $password = is_array($existing) ? ($existing['password'] ?? '') : '';
        }

        $safeConfig = [
            'host' => $config['host'],
            'port' => $port,
            'database' => $config['database'],
            'username' => $config['username'],
            'password' => $password === '' ? '' : $this->secretStore->encrypt($password)
        ];
        $temporaryFile = $this->dbConfigFile . '.' . bin2hex(random_bytes(8)) . '.tmp';
        if (file_put_contents($temporaryFile, json_encode($safeConfig, JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR), LOCK_EX) === false) {
            return false;
        }
        chmod($temporaryFile, 0600);
        if (!rename($temporaryFile, $this->dbConfigFile)) {
            unlink($temporaryFile);
            return false;
        }
        chmod($this->dbConfigFile, 0600);
        return true;
    }
    
    public function connect($config = null) {
        if ($config === null) {
            $config = $this->getConfig();
        }
        
        if (!$config) {
            return ['success' => false, 'message' => 'No database configuration found'];
        }
        
        try {
            $dsn = "mysql:host={$config['host']};port={$config['port']};dbname={$config['database']};charset=utf8mb4";
            $this->pdo = new PDO($dsn, $config['username'], $config['password'], [
                PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
                PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
                PDO::ATTR_EMULATE_PREPARES => false,
                PDO::ATTR_TIMEOUT => $this->config->get('database.connection_timeout', 10)
            ]);
            
            return ['success' => true, 'message' => 'Database connected successfully'];
        } catch (PDOException $e) {
            return ['success' => false, 'message' => 'Connection failed: ' . $e->getMessage()];
        }
    }
    
    public function getTables() {
        if (!$this->pdo) {
            $result = $this->connect();
            if (!$result['success']) {
                return $result;
            }
        }
        
        try {
            $stmt = $this->pdo->query("SHOW TABLES");
            $tables = $stmt->fetchAll(PDO::FETCH_COLUMN);
            
            $tableInfo = [];
            foreach ($tables as $table) {
                $tableInfo[] = [
                    'name' => $table,
                    'rows' => $this->getTableRowCount($table),
                    'size' => $this->getTableSize($table)
                ];
            }
            
            return ['success' => true, 'tables' => $tableInfo];
        } catch (PDOException $e) {
            return ['success' => false, 'message' => $e->getMessage()];
        }
    }
    
    public function getTableStructure($tableName) {
        if (!$this->pdo) {
            $result = $this->connect();
            if (!$result['success']) {
                return $result;
            }
        }
        
        try {
            if (!$this->tableExists($tableName)) {
                return ['success' => false, 'message' => 'Table not found'];
            }

            $stmt = $this->pdo->prepare("DESCRIBE `{$tableName}`");
            $stmt->execute();
            $structure = $stmt->fetchAll();
            
            return ['success' => true, 'structure' => $structure];
        } catch (PDOException $e) {
            return ['success' => false, 'message' => $e->getMessage()];
        }
    }
    
    public function getTableData($tableName, $limit = 100, $offset = 0, $search = '', $orderBy = '', $orderDir = 'ASC') {
        if (!$this->pdo) {
            $result = $this->connect();
            if (!$result['success']) {
                return $result;
            }
        }
        
        try {
            if (!$this->tableExists($tableName)) {
                return ['success' => false, 'message' => 'Table not found'];
            }
            $limit = max(1, min(500, (int)$limit));
            $offset = max(0, (int)$offset);

            $whereClause = '';
            $params = [];
            $structure = $this->getTableStructure($tableName);
            if (!$structure['success']) {
                return $structure;
            }
            
            if (!empty($search)) {
                $searchConditions = [];
                foreach ($structure['structure'] as $column) {
                    $searchConditions[] = "`{$column['Field']}` LIKE ?";
                    $params[] = "%{$search}%";
                }
                $whereClause = 'WHERE ' . implode(' OR ', $searchConditions);
            }
            
            $orderClause = '';
            if (!empty($orderBy)) {
                $columnNames = array_column($structure['structure'], 'Field');
                $orderDir = strtoupper((string)$orderDir);
                if (!in_array($orderBy, $columnNames, true) || !in_array($orderDir, ['ASC', 'DESC'], true)) {
                    return ['success' => false, 'message' => 'Invalid sort column or direction'];
                }
                $orderClause = "ORDER BY `{$orderBy}` {$orderDir}";
            }
            
            // Get total count
            $countSql = "SELECT COUNT(*) as total FROM `{$tableName}` {$whereClause}";
            $countStmt = $this->pdo->prepare($countSql);
            $countStmt->execute($params);
            $totalCount = $countStmt->fetch()['total'];
            
            // Get data
            $sql = "SELECT * FROM `{$tableName}` {$whereClause} {$orderClause} LIMIT {$limit} OFFSET {$offset}";
            $stmt = $this->pdo->prepare($sql);
            $stmt->execute($params);
            $data = $stmt->fetchAll();
            
            return [
                'success' => true,
                'data' => $data,
                'total' => $totalCount,
                'limit' => $limit,
                'offset' => $offset,
                'has_more' => ($offset + $limit) < $totalCount
            ];
        } catch (PDOException $e) {
            return ['success' => false, 'message' => $e->getMessage()];
        }
    }
    
    public function executeQuery($query) {
        if (!$this->pdo) {
            $result = $this->connect();
            if (!$result['success']) {
                return $result;
            }
        }
        
        if (!is_string($query)
            || strlen($query) > 10000
            || strpos($query, ';') !== false
            || strpos($query, '--') !== false
            || strpos($query, '/*') !== false
            || !preg_match('/^\s*(SELECT|SHOW)\b/i', $query)
            || preg_match('/\b(INTO\s+(OUTFILE|DUMPFILE)|FOR\s+UPDATE|LOCK\s+IN\s+SHARE\s+MODE|SLEEP|BENCHMARK|LOAD_FILE|GET_LOCK|RELEASE_LOCK)\b/i', $query)) {
            return ['success' => false, 'message' => 'Query is not permitted'];
        }

        try {
            $this->pdo->exec('SET TRANSACTION READ ONLY');
            $this->pdo->beginTransaction();
            $stmt = $this->pdo->prepare($query);
            $stmt->execute();
            
            if (strtoupper(substr(trim($query), 0, 6)) === 'SELECT') {
                $data = $stmt->fetchAll();
                $columns = !empty($data) ? array_keys($data[0]) : [];
                $this->pdo->commit();
                
                return [
                    'success' => true,
                    'type' => 'select',
                    'data' => $data,
                    'columns' => $columns,
                    'affected_rows' => $stmt->rowCount()
                ];
            } else {
                $this->pdo->commit();
                return [
                    'success' => true,
                    'type' => 'other',
                    'affected_rows' => $stmt->rowCount(),
                    'message' => 'Query executed successfully'
                ];
            }
        } catch (PDOException $e) {
            if ($this->pdo->inTransaction()) {
                $this->pdo->rollBack();
            }
            error_log('Database query failed: ' . $e->getMessage());
            return ['success' => false, 'message' => $e->getMessage()];
        }
    }
    
    public function deleteRecord($tableName, $primaryKey, $primaryValue) {
        if (!$this->pdo) {
            $result = $this->connect();
            if (!$result['success']) {
                return $result;
            }
        }
        
        try {
            if (!$this->tableExists($tableName) || !$this->columnExists($tableName, $primaryKey)) {
                return ['success' => false, 'message' => 'Invalid table or key'];
            }

            // First, get the record to show in confirmation
            $selectStmt = $this->pdo->prepare("SELECT * FROM `{$tableName}` WHERE `{$primaryKey}` = ?");
            $selectStmt->execute([$primaryValue]);
            $record = $selectStmt->fetch();
            
            if (!$record) {
                return ['success' => false, 'message' => 'Record not found'];
            }
            
            // Delete the record
            $deleteStmt = $this->pdo->prepare("DELETE FROM `{$tableName}` WHERE `{$primaryKey}` = ?");
            $deleteStmt->execute([$primaryValue]);
            
            if ($deleteStmt->rowCount() > 0) {
                return [
                    'success' => true,
                    'message' => 'Record deleted successfully',
                    'deleted_record' => $record
                ];
            } else {
                return ['success' => false, 'message' => 'No record was deleted'];
            }
        } catch (PDOException $e) {
            return ['success' => false, 'message' => $e->getMessage()];
        }
    }
    
    public function getPrimaryKey($tableName) {
        if (!$this->pdo) {
            $result = $this->connect();
            if (!$result['success']) {
                return $result;
            }
        }
        
        try {
            if (!$this->tableExists($tableName)) {
                return ['success' => false, 'message' => 'Table not found'];
            }

            $stmt = $this->pdo->query("SHOW KEYS FROM `{$tableName}` WHERE Key_name = 'PRIMARY'");
            $primaryKeys = $stmt->fetchAll();
            
            if (empty($primaryKeys)) {
                // If no primary key, try to find a unique identifier
                $stmt = $this->pdo->query("DESCRIBE `{$tableName}`");
                $columns = $stmt->fetchAll();
                
                // Look for common primary key names
                $commonKeys = ['id', 'ID', 'Id', 'user_id', 'userid', 'record_id', 'recordid'];
                foreach ($columns as $column) {
                    if (in_array($column['Field'], $commonKeys)) {
                        return ['success' => true, 'primary_key' => $column['Field']];
                    }
                }
                
                // If no common key found, return the first column
                return ['success' => true, 'primary_key' => $columns[0]['Field'] ?? null];
            }
            
            return ['success' => true, 'primary_key' => $primaryKeys[0]['Column_name']];
        } catch (PDOException $e) {
            return ['success' => false, 'message' => $e->getMessage()];
        }
    }
    
    private function getTableRowCount($tableName) {
        try {
            $stmt = $this->pdo->query("SELECT COUNT(*) as count FROM `{$tableName}`");
            return $stmt->fetch()['count'];
        } catch (PDOException $e) {
            return 0;
        }
    }
    
    private function getTableSize($tableName) {
        try {
            $stmt = $this->pdo->prepare("
                SELECT 
                    ROUND(((data_length + index_length) / 1024 / 1024), 2) AS 'size_mb'
                FROM information_schema.tables 
                WHERE table_schema = DATABASE() 
                AND table_name = ?
            ");
            $stmt->execute([$tableName]);
            $result = $stmt->fetch();
            return $result ? $result['size_mb'] . ' MB' : 'Unknown';
        } catch (PDOException $e) {
            return 'Unknown';
        }
    }
    
    public function testConnection($config) {
        try {
            $dsn = "mysql:host={$config['host']};port={$config['port']};dbname={$config['database']};charset=utf8mb4";
            $pdo = new PDO($dsn, $config['username'], $config['password'], [
                PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
                PDO::ATTR_TIMEOUT => 5
            ]);
            
            return ['success' => true, 'message' => 'Database connection test successful'];
        } catch (PDOException $e) {
            return ['success' => false, 'message' => 'Connection test failed: ' . $e->getMessage()];
        }
    }

    private function tableExists($tableName) {
        if (!is_string($tableName) || !preg_match('/^[a-zA-Z0-9_$]+$/', $tableName)) {
            return false;
        }

        $stmt = $this->pdo->prepare('SELECT 1 FROM information_schema.tables WHERE table_schema = DATABASE() AND table_name = ?');
        $stmt->execute([$tableName]);
        return (bool)$stmt->fetchColumn();
    }

    private function columnExists($tableName, $columnName) {
        if (!is_string($columnName) || !preg_match('/^[a-zA-Z0-9_$]+$/', $columnName) || !$this->tableExists($tableName)) {
            return false;
        }

        $stmt = $this->pdo->prepare('SELECT 1 FROM information_schema.columns WHERE table_schema = DATABASE() AND table_name = ? AND column_name = ?');
        $stmt->execute([$tableName, $columnName]);
        return (bool)$stmt->fetchColumn();
    }
} 