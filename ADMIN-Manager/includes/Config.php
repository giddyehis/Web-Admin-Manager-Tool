<?php
class Config {
    private static $instance = null;
    private $config = [];
    private $configPath;
    
    private function __construct() {
        $this->configPath = dirname(__DIR__) . '/config/';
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
        return file_put_contents($mainConfig, json_encode($this->config, JSON_PRETTY_PRINT));
    }
    
    public function getConfigPath() {
        return $this->configPath;
    }
} 