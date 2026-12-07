<?php
class SecretStore {
    private $keyFile;

    public function __construct() {
        $this->keyFile = Config::getInstance()->getConfigPath() . 'secret.key';
    }

    public function encrypt($plaintext) {
        if (!is_string($plaintext)) {
            throw new InvalidArgumentException('Secret must be a string');
        }

        $iv = random_bytes(12);
        $tag = '';
        $ciphertext = openssl_encrypt($plaintext, 'AES-256-GCM', $this->getKey(), OPENSSL_RAW_DATA, $iv, $tag);
        if ($ciphertext === false) {
            throw new RuntimeException('Unable to encrypt secret');
        }

        return 'v1:' . base64_encode($iv . $tag . $ciphertext);
    }

    public function decrypt($ciphertext) {
        if (!is_string($ciphertext)) {
            throw new InvalidArgumentException('Encrypted secret must be a string');
        }

        $key = $this->getKey();
        if (strpos($ciphertext, 'v1:') === 0) {
            $data = base64_decode(substr($ciphertext, 3), true);
            if ($data === false || strlen($data) < 28) {
                throw new RuntimeException('Encrypted secret is invalid');
            }

            $plaintext = openssl_decrypt(
                substr($data, 28),
                'AES-256-GCM',
                $key,
                OPENSSL_RAW_DATA,
                substr($data, 0, 12),
                substr($data, 12, 16)
            );
            if ($plaintext === false) {
                throw new RuntimeException('Encrypted secret authentication failed');
            }
            return $plaintext;
        }

        $legacy = base64_decode($ciphertext, true);
        if ($legacy === false || strlen($legacy) < 17) {
            throw new RuntimeException('Encrypted secret is invalid');
        }

        $plaintext = openssl_decrypt(substr($legacy, 16), 'AES-256-CBC', $key, OPENSSL_RAW_DATA, substr($legacy, 0, 16));
        if ($plaintext === false) {
            throw new RuntimeException('Legacy encrypted secret could not be decrypted');
        }
        return $plaintext;
    }

    private function getKey() {
        if (!is_file($this->keyFile)) {
            $handle = @fopen($this->keyFile, 'x');
            if ($handle !== false) {
                fwrite($handle, bin2hex(random_bytes(32)));
                fclose($handle);
                chmod($this->keyFile, 0600);
            } elseif (!is_file($this->keyFile)) {
                throw new RuntimeException('Unable to create the application encryption key');
            }
        }

        $storedKey = trim(file_get_contents($this->keyFile));
        if (strlen($storedKey) < 32) {
            throw new RuntimeException('Application encryption key is invalid');
        }

        return substr(hash('sha256', $storedKey, true), 0, 32);
    }
}
