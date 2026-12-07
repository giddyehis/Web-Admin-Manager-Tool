<?php
class Config {
    private static $instance = null;
    private $config = [];
    private $configPath;
    private $dataPath;
    
    private function __construct() {
        $this->configPath = dirname(__DIR__) . '/config/';
        $configuredDataPath = getenv('ADMIN_MANAGER_PRIVATE_DIR');
        if ($configuredDataPath !== false && $configuredDataPath !== '') {
            if ($configuredDataPath[0] !== DIRECTORY_SEPARATOR) {
                throw new RuntimeException('ADMIN_MANAGER_PRIVATE_DIR must be an absolute path');
            }
            $this->dataPath = rtrim($configuredDataPath, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR;
        } else {
            $documentRoot = realpath($_SERVER['DOCUMENT_ROOT'] ?? '');
            $privateParent = $documentRoot !== false ? dirname($documentRoot) : dirname(__DIR__);
            $projectName = preg_replace('/[^a-zA-Z0-9_-]/', '-', basename(dirname(__DIR__)));
            $projectId = substr(hash('sha256', dirname(__DIR__)), 0, 12);
            $this->dataPath = rtrim($privateParent, DIRECTORY_SEPARATOR)
                . DIRECTORY_SEPARATOR . '.' . $projectName . '-private-' . $projectId . DIRECTORY_SEPARATOR;
        }

        if (!is_dir($this->dataPath) && !mkdir($this->dataPath, 0700, true) && !is_dir($this->dataPath)) {
            throw new RuntimeException('Unable to create the private application data directory');
        }

        $dataPathReal = realpath($this->dataPath);
        $documentRoot = realpath($_SERVER['DOCUMENT_ROOT'] ?? '');
        if ($dataPathReal === false
            || ($documentRoot !== false && ($dataPathReal === $documentRoot
                || strpos($dataPathReal, rtrim($documentRoot, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR) === 0))) {
            throw new RuntimeException('Private application data must be outside the document root');
        }

        $this->dataPath = rtrim($dataPathReal, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR;
        if (!chmod($this->dataPath, 0700)) {
            throw new RuntimeException('Unable to secure the private application data directory');
        }

        $this->migratePrivateFiles();
        $this->loadConfig();
    }
    
    public static function getInstance() {
        if (self::$instance === null) {
            self::$instance = new self();
        }
        return self::$instance;
    }
    
    private function loadConfig() {
        $mainConfig = $this->configPath . 'admin_config.json';
        if (file_exists($mainConfig)) {
            $this->config = json_decode(file_get_contents($mainConfig), true) ?: [];
        }
    }
    
    public function get($key, $default = null) {
        $keys = explode('.', $key);
        $value = $this->config;
        
        foreach ($keys as $k) {
            if (isset($value[$k])) {
                $value = $value[$k];
            } else {
                return $default;
            }
        }
        
        return $value;
    }
    
    public function set($key, $value) {
        $keys = explode('.', $key);
        $config = &$this->config;
        
        foreach ($keys as $k) {
            if (!isset($config[$k])) {
                $config[$k] = [];
            }
            $config = &$config[$k];
        }
        
        $config = $value;
        return $this->saveConfig();
    }
    
    public function saveConfig() {
        $mainConfig = $this->configPath . 'admin_config.json';
        $temporaryFile = $mainConfig . '.' . bin2hex(random_bytes(8)) . '.tmp';
        if (file_put_contents($temporaryFile, json_encode($this->config, JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR), LOCK_EX) === false) {
            return false;
        }
        if (!rename($temporaryFile, $mainConfig)) {
            unlink($temporaryFile);
            return false;
        }
        return true;
    }
    
    public function getConfigPath() {
        return $this->dataPath;
    }

    private function migratePrivateFiles() {
        $files = [
            $this->configPath . 'users.json' => 'users.json',
            $this->configPath . 'database_config.json' => 'database_config.json',
            $this->configPath . 'email_accounts.json' => 'email_accounts.json',
            $this->configPath . 'smtp_config.json' => 'smtp_config.json',
            $this->configPath . 'secret.key' => 'secret.key',
            dirname(__DIR__) . '/admin_error.log' => 'admin_error.log',
            dirname(__DIR__) . '/admin_audit.log' => 'admin_audit.log',
            dirname(__DIR__) . '/data/watchlist.json' => 'watchlist.json'
        ];

        foreach ($files as $source => $fileName) {
            $destination = $this->dataPath . $fileName;
            if (!is_file($source)) {
                continue;
            }

            if (file_exists($destination)) {
                if (!is_file($destination) || !$this->filesMatch($source, $destination)) {
                    throw new RuntimeException('Conflicting private application data found for ' . $fileName);
                }
                if (!unlink($source)) {
                    throw new RuntimeException('Unable to remove the public copy of private data: ' . $fileName);
                }
                continue;
            }

            if (!rename($source, $destination)) {
                if (!copy($source, $destination)
                    || !$this->filesMatch($source, $destination)) {
                    throw new RuntimeException('Unable to migrate private application data: ' . $fileName);
                }
                if (!unlink($source)) {
                    throw new RuntimeException('Unable to remove the public copy of private data: ' . $fileName);
                }
            }

            if (!chmod($destination, 0600)) {
                throw new RuntimeException('Unable to migrate private application data: ' . $fileName);
            }
        }
    }

    private function filesMatch($first, $second) {
        $firstHash = hash_file('sha256', $first);
        $secondHash = hash_file('sha256', $second);
        return is_string($firstHash) && is_string($secondHash) && hash_equals($firstHash, $secondHash);
    }
} 