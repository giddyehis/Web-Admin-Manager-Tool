<?php
class FileManager {
    private $config;
    private $cacheDir;
    private $rootDir;
    
    public function __construct() {
        $this->config = Config::getInstance();
        $this->cacheDir = $this->config->getConfigPath() . 'cache/';
        $this->rootDir = $_SERVER['DOCUMENT_ROOT'] ?: dirname(__DIR__);
        
        // Create cache directory if it doesn't exist
        if (!is_dir($this->cacheDir)) {
            mkdir($this->cacheDir, 0755, true);
        }
    }
    
    public function getDirectoryContents($path, $showHidden = false) {
        $cacheKey = 'dir_' . md5($path . '_' . ($showHidden ? '1' : '0'));
        $cacheFile = $this->cacheDir . $cacheKey . '.json';
        $cacheDuration = $this->config->get('file_manager.cache_duration', 300);
        
        // Check cache first
        if (file_exists($cacheFile) && (time() - filemtime($cacheFile)) < $cacheDuration) {
            $cached = json_decode(file_get_contents($cacheFile), true);
            if ($cached && isset($cached['timestamp']) && (time() - $cached['timestamp']) < $cacheDuration) {
                return $cached['data'];
            }
        }
        
        if (!is_dir($path)) {
            return ['success' => false, 'message' => 'Directory not found or not accessible'];
        }
        
        $folders = [];
        $files = [];
        $excludeDirs = $this->config->get('file_manager.exclude_dirs', []);
        
        $items = scandir($path);
        foreach ($items as $item) {
            if ($item === '.' || $item === '..') continue;
            
            // Skip hidden files if not requested
            if (!$showHidden && $item[0] === '.') continue;
            
            $itemPath = $path . '/' . $item;
            
            // Skip excluded directories
            if (is_dir($itemPath) && in_array($item, $excludeDirs)) continue;
            
            if (is_dir($itemPath)) {
                $folders[] = [
                    'name' => $item,
                    'path' => $itemPath,
                    'relative_path' => str_replace($this->rootDir . '/', '', $itemPath),
                    'permissions' => substr(sprintf('%o', fileperms($itemPath)), -4),
                    'owner' => posix_getpwuid(fileowner($itemPath))['name'] ?? 'unknown',
                    'modified' => date('Y-m-d H:i:s', filemtime($itemPath))
                ];
            } else {
                $files[] = [
                    'name' => $item,
                    'path' => $itemPath,
                    'relative_path' => str_replace($this->rootDir . '/', '', $itemPath),
                    'size' => filesize($itemPath),
                    'size_formatted' => $this->formatFileSize(filesize($itemPath)),
                    'modified' => date('Y-m-d H:i:s', filemtime($itemPath)),
                    'extension' => pathinfo($itemPath, PATHINFO_EXTENSION),
                    'readable' => is_readable($itemPath),
                    'writable' => is_writable($itemPath),
                    'permissions' => substr(sprintf('%o', fileperms($itemPath)), -4),
                    'owner' => posix_getpwuid(fileowner($itemPath))['name'] ?? 'unknown',
                    'type' => $this->getFileType($itemPath)
                ];
            }
        }
        
        // Sort folders and files alphabetically
        usort($folders, function($a, $b) { return strcasecmp($a['name'], $b['name']); });
        usort($files, function($a, $b) { return strcasecmp($a['name'], $b['name']); });
        
        $result = [
            'success' => true,
            'folders' => $folders,
            'files' => $files,
            'path' => $path,
            'parent_path' => dirname($path),
            'breadcrumbs' => $this->getBreadcrumbs($path)
        ];
        
        // Cache the result
        $cacheData = [
            'timestamp' => time(),
            'data' => $result
        ];
        file_put_contents($cacheFile, json_encode($cacheData));
        
        return $result;
    }
    
    public function createFolder($path, $name) {
        $targetPath = $path . '/' . $name;
        
        if (file_exists($targetPath)) {
            return ['success' => false, 'message' => 'Folder already exists'];
        }
        
        if (mkdir($targetPath, 0755, true)) {
            $this->clearCache($path);
            return ['success' => true, 'message' => 'Folder created successfully'];
        } else {
            return ['success' => false, 'message' => 'Failed to create folder'];
        }
    }
    
    public function renameFolder($oldPath, $newName) {
        $newPath = dirname($oldPath) . '/' . $newName;
        
        if (file_exists($newPath)) {
            return ['success' => false, 'message' => 'Target name already exists'];
        }
        
        if (rename($oldPath, $newPath)) {
            $this->clearCache(dirname($oldPath));
            return ['success' => true, 'message' => 'Folder renamed successfully'];
        } else {
            return ['success' => false, 'message' => 'Failed to rename folder'];
        }
    }
    
    public function deleteFolder($path) {
        if (!is_dir($path)) {
            return ['success' => false, 'message' => 'Not a directory'];
        }
        
        // Recursively delete directory contents
        if ($this->deleteDirectoryRecursive($path)) {
            $this->clearCache(dirname($path));
            return ['success' => true, 'message' => 'Folder deleted successfully'];
        } else {
            return ['success' => false, 'message' => 'Failed to delete folder'];
        }
    }
    
    public function deleteFile($path) {
        if (!file_exists($path)) {
            return ['success' => false, 'message' => 'File not found'];
        }
        
        if (is_dir($path)) {
            return ['success' => false, 'message' => 'Cannot delete directory with deleteFile method. Use deleteFolder instead.'];
        }
        
        if (!is_writable($path)) {
            return ['success' => false, 'message' => 'File is not writable'];
        }
        
        if (unlink($path)) {
            $this->clearCache(dirname($path));
            return ['success' => true, 'message' => 'File deleted successfully'];
        } else {
            return ['success' => false, 'message' => 'Failed to delete file'];
        }
    }
    
    private function deleteDirectoryRecursive($path) {
        if (!is_dir($path)) {
            return false;
        }
        
        $items = scandir($path);
        foreach ($items as $item) {
            if ($item === '.' || $item === '..') continue;
            
            $itemPath = $path . '/' . $item;
            
            if (is_dir($itemPath)) {
                if (!$this->deleteDirectoryRecursive($itemPath)) {
                    return false;
                }
            } else {
                if (!unlink($itemPath)) {
                    return false;
                }
            }
        }
        
        return rmdir($path);
    }
    
    public function changePermissions($path, $permissions) {
        if (!file_exists($path)) {
            return ['success' => false, 'message' => 'File or directory not found'];
        }
        
        $octal = octdec($permissions);
        if (chmod($path, $octal)) {
            $this->clearCache(dirname($path));
            return ['success' => true, 'message' => 'Permissions changed successfully'];
        } else {
            return ['success' => false, 'message' => 'Failed to change permissions'];
        }
    }
    
    public function readFile($filePath, $startLine = 0, $lines = 100) {
        if (!file_exists($filePath) || !is_readable($filePath)) {
            return ['success' => false, 'message' => 'File not readable or does not exist'];
        }
        
        $fileSize = filesize($filePath);
        $maxFileSize = $this->config->get('file_manager.max_file_size', 10485760);
        
        if ($fileSize > $maxFileSize) {
            return ['success' => false, 'message' => 'File too large to read'];
        }
        
        $content = [];
        $totalLines = 0;
        $currentLine = 0;
        
        $handle = fopen($filePath, 'r');
        if (!$handle) {
            return ['success' => false, 'message' => 'Failed to open file'];
        }
        
        while (($line = fgets($handle)) !== false) {
            $totalLines++;
            if ($currentLine >= $startLine && count($content) < $lines) {
                $content[] = rtrim($line, "\r\n");
            }
            $currentLine++;
        }
        fclose($handle);
        
        return [
            'success' => true,
            'content' => $content,
            'total_lines' => $totalLines,
            'start_line' => $startLine,
            'end_line' => $startLine + count($content),
            'has_more' => ($startLine + $lines) < $totalLines,
            'file_size' => $fileSize,
            'file_size_formatted' => $this->formatFileSize($fileSize)
        ];
    }
    
    public function writeFile($filePath, $content) {
        $dir = dirname($filePath);
        
        if (!is_dir($dir)) {
            if (!mkdir($dir, 0755, true)) {
                return ['success' => false, 'message' => 'Failed to create directory'];
            }
        }
        
        if (file_put_contents($filePath, $content) !== false) {
            $this->clearCache(dirname($filePath));
            return ['success' => true, 'message' => 'File saved successfully'];
        } else {
            return ['success' => false, 'message' => 'Failed to save file'];
        }
    }
    
    public function uploadFile($uploadPath, $file) {
        if ($file['error'] !== UPLOAD_ERR_OK) {
            return ['success' => false, 'message' => 'Upload error: ' . $file['error']];
        }
        
        $maxSize = $this->config->get('file_manager.max_file_size', 10485760);
        if ($file['size'] > $maxSize) {
            return ['success' => false, 'message' => 'File too large'];
        }
        
        $allowedExtensions = $this->config->get('file_manager.allowed_extensions', []);
        $extension = strtolower(pathinfo($file['name'], PATHINFO_EXTENSION));
        
        if (!empty($allowedExtensions) && !in_array($extension, $allowedExtensions)) {
            return ['success' => false, 'message' => 'File type not allowed'];
        }
        
        $targetPath = $uploadPath . '/' . basename($file['name']);
        
        if (move_uploaded_file($file['tmp_name'], $targetPath)) {
            $this->clearCache($uploadPath);
            return ['success' => true, 'message' => 'File uploaded successfully'];
        } else {
            return ['success' => false, 'message' => 'Failed to move uploaded file'];
        }
    }
    
    public function searchFiles($path, $query, $maxResults = 100) {
        $results = [];
        $query = strtolower($query);
        $excludeDirs = $this->config->get('file_manager.exclude_dirs', []);
        $maxDepth = $this->config->get('file_manager.max_recursion_depth', 10);
        
        $this->searchRecursive($path, $query, $results, $excludeDirs, $maxDepth, 0, $maxResults);
        
        return [
            'success' => true,
            'results' => $results,
            'count' => count($results)
        ];
    }
    
    private function searchRecursive($path, $query, &$results, $excludeDirs, $maxDepth, $currentDepth, $maxResults) {
        if ($currentDepth > $maxDepth || count($results) >= $maxResults) {
            return;
        }
        
        if (!is_dir($path)) {
            return;
        }
        
        $items = scandir($path);
        foreach ($items as $item) {
            if ($item === '.' || $item === '..') continue;
            
            $itemPath = $path . '/' . $item;
            
            if (is_dir($itemPath)) {
                if (!in_array($item, $excludeDirs)) {
                    $this->searchRecursive($itemPath, $query, $results, $excludeDirs, $maxDepth, $currentDepth + 1, $maxResults);
                }
            } else {
                if (strpos(strtolower($item), $query) !== false) {
                    $results[] = [
                        'name' => $item,
                        'path' => $itemPath,
                        'relative_path' => str_replace($this->rootDir . '/', '', $itemPath),
                        'size' => filesize($itemPath),
                        'size_formatted' => $this->formatFileSize(filesize($itemPath)),
                        'modified' => date('Y-m-d H:i:s', filemtime($itemPath)),
                        'extension' => pathinfo($itemPath, PATHINFO_EXTENSION),
                        'type' => $this->getFileType($itemPath)
                    ];
                }
            }
        }
    }
    
    private function getBreadcrumbs($path) {
        $breadcrumbs = [];
        $currentPath = $path;
        $rootDir = $this->rootDir;
        
        while ($currentPath !== $rootDir && $currentPath !== dirname($rootDir)) {
            $breadcrumbs[] = [
                'name' => basename($currentPath),
                'path' => $currentPath
            ];
            $currentPath = dirname($currentPath);
        }
        
        $breadcrumbs[] = [
            'name' => 'Root',
            'path' => $rootDir
        ];
        
        return array_reverse($breadcrumbs);
    }
    
    private function formatFileSize($bytes) {
        $units = ['B', 'KB', 'MB', 'GB', 'TB'];
        $bytes = max($bytes, 0);
        $pow = floor(($bytes ? log($bytes) : 0) / log(1024));
        $pow = min($pow, count($units) - 1);
        
        $bytes /= pow(1024, $pow);
        
        return round($bytes, 2) . ' ' . $units[$pow];
    }
    
    private function getFileType($filepath) {
        $extension = strtolower(pathinfo($filepath, PATHINFO_EXTENSION));
        
        $typeMap = [
            'log' => 'log', 'txt' => 'text', 'out' => 'output',
            'php' => 'php', 'js' => 'javascript', 'html' => 'html', 'css' => 'css',
            'json' => 'json', 'xml' => 'xml', 'yaml' => 'yaml', 'yml' => 'yaml',
            'csv' => 'csv', 'sql' => 'sql', 'zip' => 'archive', 'tar' => 'archive',
            'jpg' => 'image', 'jpeg' => 'image', 'png' => 'image', 'gif' => 'image',
            'pdf' => 'document', 'doc' => 'document', 'docx' => 'document',
            'md' => 'markdown'
        ];
        
        return $typeMap[$extension] ?? 'unknown';
    }
    
    private function clearCache($path) {
        $cacheFiles = glob($this->cacheDir . '*.json');
        foreach ($cacheFiles as $cacheFile) {
            unlink($cacheFile);
        }
    }

    public function renameFile($oldPath, $newName) {
        if (!file_exists($oldPath) || is_dir($oldPath)) {
            return ['success' => false, 'message' => 'File not found or is a directory'];
        }
        $newPath = dirname($oldPath) . '/' . $newName;
        if (file_exists($newPath)) {
            return ['success' => false, 'message' => 'Target file name already exists'];
        }
        if (rename($oldPath, $newPath)) {
            $this->clearCache(dirname($oldPath));
            return ['success' => true, 'message' => 'File renamed successfully'];
        } else {
            return ['success' => false, 'message' => 'Failed to rename file'];
        }
    }

    /**
     * Create a zip file from a directory or multiple files
     */
    public function createZip($sourcePath, $zipPath, $includeHidden = false) {
        if (!class_exists('ZipArchive')) {
            return ['success' => false, 'message' => 'ZipArchive extension not available'];
        }

        $zip = new ZipArchive();
        if ($zip->open($zipPath, ZipArchive::CREATE | ZipArchive::OVERWRITE) !== TRUE) {
            return ['success' => false, 'message' => 'Failed to create zip file'];
        }

        try {
            if (is_dir($sourcePath)) {
                // Create zip from directory
                $this->addDirectoryToZip($zip, $sourcePath, basename($sourcePath), $includeHidden);
            } else if (is_file($sourcePath)) {
                // Create zip from single file
                $zip->addFile($sourcePath, basename($sourcePath));
            } else {
                return ['success' => false, 'message' => 'Source path does not exist'];
            }

            $zip->close();
            $this->clearCache(dirname($zipPath));
            return ['success' => true, 'message' => 'Zip file created successfully'];
        } catch (Exception $e) {
            $zip->close();
            return ['success' => false, 'message' => 'Error creating zip: ' . $e->getMessage()];
        }
    }

    /**
     * Extract a zip file to a directory
     */
    public function extractZip($zipPath, $extractPath) {
        if (!class_exists('ZipArchive')) {
            return ['success' => false, 'message' => 'ZipArchive extension not available'];
        }

        if (!file_exists($zipPath)) {
            return ['success' => false, 'message' => 'Zip file not found'];
        }

        if (!is_dir($extractPath)) {
            if (!mkdir($extractPath, 0755, true)) {
                return ['success' => false, 'message' => 'Failed to create extraction directory'];
            }
        }

        $zip = new ZipArchive();
        if ($zip->open($zipPath) !== TRUE) {
            return ['success' => false, 'message' => 'Failed to open zip file'];
        }

        try {
            // Check for zip bomb protection
            $totalSize = 0;
            $fileCount = 0;
            $maxFiles = 10000; // Maximum number of files
            $maxSize = 100 * 1024 * 1024; // 100MB total extraction size

            for ($i = 0; $i < $zip->numFiles; $i++) {
                $fileInfo = $zip->statIndex($i);
                if ($fileInfo === false) continue;

                $totalSize += $fileInfo['size'];
                $fileCount++;

                if ($fileCount > $maxFiles) {
                    $zip->close();
                    return ['success' => false, 'message' => 'Too many files in zip (max: ' . $maxFiles . ')'];
                }

                if ($totalSize > $maxSize) {
                    $zip->close();
                    return ['success' => false, 'message' => 'Zip file too large to extract (max: ' . $this->formatFileSize($maxSize) . ')'];
                }
            }

            // Extract the files
            if ($zip->extractTo($extractPath)) {
                $zip->close();
                $this->clearCache($extractPath);
                return ['success' => true, 'message' => 'Zip file extracted successfully'];
            } else {
                $zip->close();
                return ['success' => false, 'message' => 'Failed to extract zip file'];
            }
        } catch (Exception $e) {
            $zip->close();
            return ['success' => false, 'message' => 'Error extracting zip: ' . $e->getMessage()];
        }
    }

    /**
     * Get zip file contents without extracting
     */
    public function getZipContents($zipPath) {
        if (!class_exists('ZipArchive')) {
            return ['success' => false, 'message' => 'ZipArchive extension not available'];
        }

        if (!file_exists($zipPath)) {
            return ['success' => false, 'message' => 'Zip file not found'];
        }

        $zip = new ZipArchive();
        if ($zip->open($zipPath) !== TRUE) {
            return ['success' => false, 'message' => 'Failed to open zip file'];
        }

        $contents = [];
        for ($i = 0; $i < $zip->numFiles; $i++) {
            $fileInfo = $zip->statIndex($i);
            if ($fileInfo === false) continue;

            $contents[] = [
                'name' => $fileInfo['name'],
                'size' => $fileInfo['size'],
                'size_formatted' => $this->formatFileSize($fileInfo['size']),
                'compressed_size' => $fileInfo['comp_size'],
                'compressed_size_formatted' => $this->formatFileSize($fileInfo['comp_size']),
                'modified' => date('Y-m-d H:i:s', $fileInfo['mtime']),
                'is_dir' => substr($fileInfo['name'], -1) === '/'
            ];
        }

        $zip->close();
        return ['success' => true, 'contents' => $contents];
    }

    /**
     * Helper method to recursively add directory contents to zip
     */
    private function addDirectoryToZip($zip, $dir, $basePath = '', $includeHidden = false) {
        $files = scandir($dir);
        foreach ($files as $file) {
            if ($file === '.' || $file === '..') continue;
            
            // Skip hidden files if not requested
            if (!$includeHidden && $file[0] === '.') continue;

            $filePath = $dir . '/' . $file;
            $zipPath = $basePath ? $basePath . '/' . $file : $file;

            if (is_dir($filePath)) {
                $zip->addEmptyDir($zipPath);
                $this->addDirectoryToZip($zip, $filePath, $zipPath, $includeHidden);
            } else {
                $zip->addFile($filePath, $zipPath);
            }
        }
    }
} 