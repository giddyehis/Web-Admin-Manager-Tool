<?php
class UploadManager {
    private $config;
    private $stagingDir;

    public function __construct() {
        $this->config = Config::getInstance();
        $privateRoot = realpath($this->config->getConfigPath());
        if ($privateRoot === false) {
            throw new RuntimeException('Private application data directory is unavailable');
        }
        $this->stagingDir = $privateRoot . DIRECTORY_SEPARATOR . 'upload_staging';

        if (!is_dir($this->stagingDir) && !mkdir($this->stagingDir, 0700, true) && !is_dir($this->stagingDir)) {
            throw new RuntimeException('Unable to create the private upload staging directory');
        }

        $stagingRealPath = realpath($this->stagingDir);
        if (is_link($this->stagingDir) || $stagingRealPath === false || !$this->isWithinRoot($stagingRealPath, $privateRoot)) {
            throw new RuntimeException('Upload staging directory must remain inside private application data');
        }
        $this->stagingDir = $stagingRealPath;
        if (!chmod($this->stagingDir, 0700)) {
            throw new RuntimeException('Unable to secure the upload staging directory');
        }
    }

    public function stageUpload($file) {
        if (!isset($file['error'], $file['tmp_name'], $file['name'], $file['size']) || $file['error'] !== UPLOAD_ERR_OK) {
            return ['success' => false, 'message' => 'The uploaded file could not be received'];
        }

        $maxSize = (int)$this->config->get('file_manager.max_upload_size', 104857600);
        if ($file['size'] < 0 || $file['size'] > $maxSize) {
            return ['success' => false, 'message' => 'File exceeds the configured upload size limit'];
        }

        $stagedUploads = glob($this->stagingDir . DIRECTORY_SEPARATOR . '*.json') ?: [];
        $maxUploads = (int)$this->config->get('file_manager.max_staged_uploads', 100);
        $maxStagedBytes = (int)$this->config->get('file_manager.max_staging_bytes', 1073741824);
        $stagedBytes = 0;
        foreach ($stagedUploads as $stagedMetadataPath) {
            $stagedMetadata = json_decode(file_get_contents($stagedMetadataPath), true);
            if (is_array($stagedMetadata)) {
                $stagedBytes += max(0, (int)($stagedMetadata['size'] ?? 0));
            }
        }
        if (count($stagedUploads) >= $maxUploads || $stagedBytes + $file['size'] > $maxStagedBytes) {
            return ['success' => false, 'message' => 'Private staging capacity has been reached; remove staged files before uploading more'];
        }

        if (!is_uploaded_file($file['tmp_name'])) {
            return ['success' => false, 'message' => 'Upload source is not a valid HTTP upload'];
        }

        $originalName = str_replace('\\', '/', $file['name']);
        $originalName = basename($originalName);
        $originalName = preg_replace('/[\x00-\x1F\x7F]/', '', $originalName);
        if ($originalName === '' || $originalName === '.' || $originalName === '..') {
            $originalName = 'upload.bin';
        }

        $id = bin2hex(random_bytes(16));
        $payloadPath = $this->payloadPath($id);
        $metadataPath = $this->metadataPath($id);

        if (!move_uploaded_file($file['tmp_name'], $payloadPath)) {
            return ['success' => false, 'message' => 'Failed to move upload into private staging'];
        }

        chmod($payloadPath, 0600);
        $metadata = [
            'id' => $id,
            'name' => $originalName,
            'size' => (int)$file['size'],
            'uploaded_at' => gmdate('c')
        ];

        if (file_put_contents($metadataPath, json_encode($metadata, JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR), LOCK_EX) === false) {
            unlink($payloadPath);
            return ['success' => false, 'message' => 'Failed to record staged upload metadata'];
        }

        chmod($metadataPath, 0600);
        return ['success' => true, 'message' => 'Upload staged privately; deployment requires a separate authorized action', 'upload' => $metadata];
    }

    public function getStagedUploads() {
        $uploads = [];
        foreach (glob($this->stagingDir . DIRECTORY_SEPARATOR . '*.json') ?: [] as $metadataPath) {
            $metadata = json_decode(file_get_contents($metadataPath), true);
            if (!is_array($metadata) || !$this->isValidId($metadata['id'] ?? '') || !is_file($this->payloadPath($metadata['id']))) {
                continue;
            }

            unset($metadata['path']);
            $uploads[] = $metadata;
        }

        usort($uploads, function($left, $right) {
            return strcmp($right['uploaded_at'] ?? '', $left['uploaded_at'] ?? '');
        });

        return ['success' => true, 'uploads' => $uploads];
    }

    public function deploy($id, $relativeDirectory = '') {
        if (!$this->isValidId($id)) {
            return ['success' => false, 'message' => 'Invalid staged upload identifier'];
        }

        $configuredRoot = trim((string)$this->config->get('file_manager.deployment_root', ''));
        if ($configuredRoot === '') {
            return ['success' => false, 'message' => 'Deployment is disabled until an administrator configures a managed deployment root'];
        }

        $root = realpath($configuredRoot);
        if ($root === false || !is_dir($root)) {
            return ['success' => false, 'message' => 'Configured deployment root is unavailable'];
        }

        $metadataPath = $this->metadataPath($id);
        $payloadPath = $this->payloadPath($id);
        $metadata = is_file($metadataPath) ? json_decode(file_get_contents($metadataPath), true) : null;
        if (!is_array($metadata) || !is_file($payloadPath)) {
            return ['success' => false, 'message' => 'Staged upload not found'];
        }

        $relativeDirectory = trim((string)$relativeDirectory);
        if (strpbrk($relativeDirectory, "\0\r\n") !== false || substr($relativeDirectory, 0, 1) === '/') {
            return ['success' => false, 'message' => 'Invalid deployment directory'];
        }

        $destinationDirectory = $root;
        if ($relativeDirectory !== '') {
            $destinationDirectory = realpath($root . DIRECTORY_SEPARATOR . $relativeDirectory);
        }

        if ($destinationDirectory === false || !is_dir($destinationDirectory) || !$this->isWithinRoot($destinationDirectory, $root)) {
            return ['success' => false, 'message' => 'Deployment directory must already exist inside the configured managed root'];
        }

        $fileName = basename(str_replace('\\', '/', $metadata['name'] ?? ''));
        if ($fileName === '' || $fileName === '.' || $fileName === '..') {
            return ['success' => false, 'message' => 'Invalid staged filename'];
        }

        $destination = $destinationDirectory . DIRECTORY_SEPARATOR . $fileName;
        if (file_exists($destination) || is_link($destination)) {
            return ['success' => false, 'message' => 'Deployment will not overwrite an existing file'];
        }

        $source = fopen($payloadPath, 'rb');
        $target = fopen($destination, 'xb');
        if ($source === false || $target === false) {
            if (is_resource($source)) {
                fclose($source);
            }
            if (is_resource($target)) {
                fclose($target);
            }
            return ['success' => false, 'message' => 'Failed to deploy staged file'];
        }

        $copiedBytes = stream_copy_to_stream($source, $target);
        fclose($source);
        fclose($target);
        if ($copiedBytes !== (int)$metadata['size']) {
            unlink($destination);
            return ['success' => false, 'message' => 'Incomplete deployment; partial file was removed'];
        }

        if (!chmod($destination, 0644)) {
            unlink($destination);
            return ['success' => false, 'message' => 'Could not set safe file permissions; deployment was rolled back'];
        }

        return ['success' => true, 'message' => 'File deployed; staged original retained', 'path' => $destination];
    }

    public function deleteStagedUpload($id) {
        if (!$this->isValidId($id)) {
            return ['success' => false, 'message' => 'Invalid staged upload identifier'];
        }

        $payloadPath = $this->payloadPath($id);
        $metadataPath = $this->metadataPath($id);
        if (!is_file($payloadPath) || !is_file($metadataPath)) {
            return ['success' => false, 'message' => 'Staged upload not found'];
        }

        if (!unlink($payloadPath) || !unlink($metadataPath)) {
            return ['success' => false, 'message' => 'Failed to remove staged upload'];
        }

        return ['success' => true, 'message' => 'Staged upload removed'];
    }

    private function isValidId($id) {
        return is_string($id) && preg_match('/^[a-f0-9]{32}$/', $id) === 1;
    }

    private function payloadPath($id) {
        return $this->stagingDir . DIRECTORY_SEPARATOR . $id . '.payload';
    }

    private function metadataPath($id) {
        return $this->stagingDir . DIRECTORY_SEPARATOR . $id . '.json';
    }

    private function isWithinRoot($path, $root) {
        $root = rtrim($root, DIRECTORY_SEPARATOR);
        return $path === $root || strpos($path, $root . DIRECTORY_SEPARATOR) === 0;
    }
}
