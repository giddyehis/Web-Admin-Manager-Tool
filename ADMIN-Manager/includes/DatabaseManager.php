<?php
class DatabaseManager {
    private $config;
    private $dbConfigFile;
    private $pdo = null;
    
    public function __construct() {
        $this->config = Config::getInstance();
        $this->dbConfigFile = $this->config->getConfigPath() . 'database_config.json';
    }
    
    public function getConfig() {
        if (file_exists($this->dbConfigFile)) {
            return json_decode(file_get_contents($this->dbConfigFile), true);
        }
        return null;
    }
    
    public function saveConfig($config) {
        return file_put_contents($this->dbConfigFile, json_encode($config, JSON_PRETTY_PRINT));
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
            $whereClause = '';
            $params = [];
            
            if (!empty($search)) {
                $structure = $this->getTableStructure($tableName);
                if (!$structure['success']) {
                    return $structure;
                }
                
                $searchConditions = [];
                foreach ($structure['structure'] as $column) {
                    $searchConditions[] = "`{$column['Field']}` LIKE ?";
                    $params[] = "%{$search}%";
                }
                $whereClause = 'WHERE ' . implode(' OR ', $searchConditions);
            }
            
            $orderClause = '';
            if (!empty($orderBy)) {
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
        
        try {
            $stmt = $this->pdo->prepare($query);
            $stmt->execute();
            
            if (strtoupper(substr(trim($query), 0, 6)) === 'SELECT') {
                $data = $stmt->fetchAll();
                $columns = !empty($data) ? array_keys($data[0]) : [];
                
                return [
                    'success' => true,
                    'type' => 'select',
                    'data' => $data,
                    'columns' => $columns,
                    'affected_rows' => $stmt->rowCount()
                ];
            } else {
                return [
                    'success' => true,
                    'type' => 'other',
                    'affected_rows' => $stmt->rowCount(),
                    'message' => 'Query executed successfully'
                ];
            }
        } catch (PDOException $e) {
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
            $stmt = $this->pdo->query("
                SELECT 
                    ROUND(((data_length + index_length) / 1024 / 1024), 2) AS 'size_mb'
                FROM information_schema.tables 
                WHERE table_schema = DATABASE() 
                AND table_name = '{$tableName}'
            ");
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
} 