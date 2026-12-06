<?php
declare(strict_types=1);

namespace App\Core;

use App\Config;
use RuntimeException;

class View
{
    private const VIEWS_BASE_PATH = __DIR__ . '/../../views/';

    /** @var array<string, string> */
    private static array $assetCache = [];

    /**
     * Verilen görünüm (view) dosyasını değişkenlerle birlikte render eder.
     * Nokta notasyonunu destekler: 'admin.dashboard' -> 'views/admin/dashboard.php'
     *
     * @param string $viewPath Nokta notasyonu ile view adı
     * @param array $data Görünüme aktarılacak değişkenler
     * @throws RuntimeException Görünüm bulunamazsa
     */
    public static function render(string $viewPath, array $data = []): void
    {
        $relativePath = str_replace('.', '/', $viewPath) . '.php';
        $fullPath = self::VIEWS_BASE_PATH . $relativePath;

        if (!file_exists($fullPath)) {
            throw new RuntimeException("Görünüm dosyası bulunamadı: [{$viewPath}] ({$fullPath})");
        }

        // Değişkenleri görünüm kapsamına aktar
        extract($data, EXTR_SKIP);

        require $fullPath;
    }

    /**
     * Bir görünümün var olup olmadığını denetler
     */
    public static function exists(string $viewPath): bool
    {
        $relativePath = str_replace('.', '/', $viewPath) . '.php';
        return file_exists(self::VIEWS_BASE_PATH . $relativePath);
    }

    /**
     * Yerel CSS/JS varlık dosyalarına dosya değişiklik zamanına (filemtime) dayalı versiyon ekler
     */
    public static function asset(string $path): string
    {
        $trimmed = trim($path);
        if (preg_match('#^(https?:)?//#i', $trimmed)) {
            return $trimmed;
        }

        $cleanPath = '/' . ltrim(str_replace('\\', '/', $trimmed), '/');

        if (isset(self::$assetCache[$cleanPath])) {
            return self::$assetCache[$cleanPath];
        }

        $pathWithoutQuery = strtok($cleanPath, '?') ?: $cleanPath;
        if (str_contains($pathWithoutQuery, '..')) {
            return $cleanPath;
        }

        $rootResolved = realpath(Config::ROOT_PATH);
        $rootPath = rtrim(str_replace('\\', '/', $rootResolved !== false ? $rootResolved : Config::ROOT_PATH), '/');
        $fullPath = $rootPath . $pathWithoutQuery;

        $appVersion = defined('App\Config::APP_VERSION') ? Config::APP_VERSION : '1.0.0';
        $version = $appVersion;

        if (is_file($fullPath)) {
            $mtime = @filemtime($fullPath);
            if ($mtime !== false) {
                $version = $appVersion . '.' . $mtime;
            }
        }

        $separator = str_contains($cleanPath, '?') ? '&' : '?';
        $versioned = $cleanPath . $separator . 'v=' . rawurlencode($version);

        self::$assetCache[$cleanPath] = $versioned;
        return $versioned;
    }
}
