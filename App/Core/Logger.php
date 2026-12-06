<?php
declare(strict_types=1);

namespace App\Core;

use App\Config;
use DateTimeZone;
use Monolog\Formatter\LineFormatter;
use Monolog\Handler\RotatingFileHandler;
use Monolog\Level;
use Monolog\Logger as MonologLogger;
use Monolog\LogRecord;
use Throwable;

/**
 * UniPano Merkezi ve Yüksek Performanslı Loglama Servisi (Monolog Tabanlı)
 * 
 * PSR-3 standartlarına tam uyumluluk, 30 günlük (aylık) rotasyon,
 * 2 yıllık saklama süresi, otomatik bağlam enjeksiyonu ve hata toleranslı (fail-safe) yapı.
 */
class Logger
{
    /** @var array<string, MonologLogger> */
    private static array $channels = [];

    private static ?RotatingFileHandler $sharedHandler = null;
    private static bool $handlersRegistered = false;
    private static bool $pruned = false;
    private static string $memoryReserve = '';

    private function __construct()
    {
    }

    /**
     * Belirtilen log kanalına ait Monolog instance'ını döndürür
     */
    public static function channel(string $name = 'app'): MonologLogger
    {
        $name = strtolower(trim($name));
        if ($name === '') {
            $name = 'app';
        }

        if (isset(self::$channels[$name])) {
            return self::$channels[$name];
        }

        $logDir = Config::LOG_DIR;
        if (!is_dir($logDir)) {
            @mkdir($logDir, 0777, true);
            @chmod($logDir, 0777);
        }

        // 2 yıldan eski logları periyodik temizle
        if (!self::$pruned) {
            self::$pruned = true;
            self::pruneOldLogs();
        }

        if (self::$sharedHandler === null) {
            $logLevelName = defined('App\Config::LOG_LEVEL') ? Config::LOG_LEVEL : 'DEBUG';
            $maxFiles = defined('App\Config::LOG_MAX_FILES') ? Config::LOG_MAX_FILES : 24; // 24 ay (2 yıl)
            $filePrefix = defined('App\Config::LOG_FILE_PREFIX') ? Config::LOG_FILE_PREFIX : 'unipano';

            try {
                $level = Level::fromName($logLevelName);
            } catch (Throwable) {
                $level = Level::Debug;
            }

            $logPath = rtrim($logDir, '/') . '/' . $filePrefix . '.log';

            // 30 günlük (aylık) rotasyon: unipano-YYYY-MM.log
            // filePermission: null verilir; böylece Monolog'un StreamHandler içindeki chmod() çağrısı ve
            // web sunucusu (www-data) yetki çakışması (EPERM) kesinlikle engellenir.
            self::$sharedHandler = new RotatingFileHandler(
                $logPath,
                $maxFiles,
                $level,
                true,
                null
            );

            // 30 günlük / aylık rotasyon formatı
            self::$sharedHandler->setFilenameFormat('{filename}-{date}', RotatingFileHandler::FILE_PER_MONTH);

            // Standart satır formatı: [Y-m-d H:i:s] [kanal] SEVİYE: Mesaj {bağlam} {ekstra}
            $formatter = new LineFormatter(
                "[%datetime%] [%channel%] %level_name%: %message% %context% %extra%\n",
                'Y-m-d H:i:s',
                false,
                true
            );
            self::$sharedHandler->setFormatter($formatter);

            // Beklenen mevcut ay log dosyasını 0666 izinleriyle hazırla (CLI & Apache ortak yazabilmesi için)
            $currentMonthFile = rtrim($logDir, '/') . '/' . $filePrefix . '-' . date('Y-m') . '.log';
            if (!file_exists($currentMonthFile)) {
                $oldMask = umask(0000);
                @touch($currentMonthFile);
                @chmod($currentMonthFile, 0666);
                umask($oldMask);
            } else {
                @chmod($currentMonthFile, 0666);
            }
        }

        $logger = new MonologLogger($name, [self::$sharedHandler], [], new DateTimeZone(Config::TIMEZONE));
        $logger->pushProcessor(self::getContextProcessor());

        self::$channels[$name] = $logger;
        return $logger;
    }

    /**
     * İstemci IP'si, kullanıcı ID'si ve istek bilgilerini log kayıtlarına otomatik bağlayan işlemci
     */
    private static function getContextProcessor(): callable
    {
        return function (LogRecord $record): LogRecord {
            $extra = $record->extra;

            if (PHP_SAPI === 'cli') {
                $extra['cli'] = true;
                if (isset($_SERVER['argv'][0])) {
                    $extra['script'] = basename($_SERVER['argv'][0]);
                }
            } else {
                $ip = $_SERVER['HTTP_X_FORWARDED_FOR'] ?? $_SERVER['REMOTE_ADDR'] ?? '127.0.0.1';
                $extra['ip'] = trim(explode(',', $ip)[0]);

                if (class_exists(Session::class) && session_status() === PHP_SESSION_ACTIVE && Session::isLoggedIn()) {
                    $userId = Session::getUserId();
                    if ($userId !== null) {
                        $extra['user_id'] = $userId;
                    }
                }

                if (isset($_SERVER['REQUEST_METHOD'])) {
                    $extra['method'] = $_SERVER['REQUEST_METHOD'];
                }

                if (isset($_SERVER['REQUEST_URI'])) {
                    $extra['uri'] = parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH) ?? '/';
                }

                $action = $_POST['functionName'] ?? $_POST['action'] ?? $_GET['functionName'] ?? $_GET['action'] ?? null;
                if (is_string($action) && $action !== '') {
                    $extra['action'] = $action;
                }

                if (isset($_SERVER['CONTENT_LENGTH']) && (int)$_SERVER['CONTENT_LENGTH'] > 0) {
                    $extra['content_length'] = (int)$_SERVER['CONTENT_LENGTH'];
                }

                if (!empty($_SERVER['HTTP_USER_AGENT'])) {
                    $ua = (string)$_SERVER['HTTP_USER_AGENT'];
                    $extra['ua'] = strlen($ua) > 180 ? substr($ua, 0, 180) . '...' : $ua;
                }
            }

            return $record->with(extra: $extra);
        };
    }

    /* =========================================================================
     * Kolay Erişim Statik Metotları (Fail-Safe Facade)
     * Loglama hatası ana uygulamanın akışını ASLA bozmaz.
     * ========================================================================= */

    public static function emergency(string $message, array $context = []): void
    {
        try {
            self::channel('app')->emergency($message, $context);
        } catch (Throwable $e) {
            error_log("UniPano Log Acil Durum: {$message} | " . $e->getMessage());
        }
    }

    public static function alert(string $message, array $context = []): void
    {
        try {
            self::channel('app')->alert($message, $context);
        } catch (Throwable $e) {
            error_log("UniPano Log Alarm: {$message} | " . $e->getMessage());
        }
    }

    public static function critical(string $message, array $context = []): void
    {
        try {
            self::channel('app')->critical($message, $context);
        } catch (Throwable $e) {
            error_log("UniPano Log Kritik: {$message} | " . $e->getMessage());
        }
    }

    public static function error(string $message, array $context = []): void
    {
        try {
            self::channel('app')->error($message, $context);
        } catch (Throwable $e) {
            error_log("UniPano Log Hata: {$message} | " . $e->getMessage());
        }
    }

    public static function warning(string $message, array $context = []): void
    {
        try {
            self::channel('app')->warning($message, $context);
        } catch (Throwable $e) {
            error_log("UniPano Log Uyarı: {$message} | " . $e->getMessage());
        }
    }

    public static function notice(string $message, array $context = []): void
    {
        try {
            self::channel('app')->notice($message, $context);
        } catch (Throwable $e) {
            error_log("UniPano Log Not: {$message} | " . $e->getMessage());
        }
    }

    public static function info(string $message, array $context = []): void
    {
        try {
            self::channel('app')->info($message, $context);
        } catch (Throwable $e) {
            error_log("UniPano Log Bilgi: {$message} | " . $e->getMessage());
        }
    }

    public static function debug(string $message, array $context = []): void
    {
        try {
            self::channel('app')->debug($message, $context);
        } catch (Throwable $e) {
            error_log("UniPano Log Debug: {$message} | " . $e->getMessage());
        }
    }

    public static function log(string|Level $level, string $message, array $context = []): void
    {
        try {
            if (is_string($level)) {
                try {
                    $level = Level::fromName(strtoupper($level));
                } catch (Throwable) {
                    $level = Level::Info;
                }
            }
            self::channel('app')->log($level, $message, $context);
        } catch (Throwable $e) {
            error_log("UniPano Log: {$message} | " . $e->getMessage());
        }
    }

    /**
     * Güvenlik olayları için kestirme metot (security kanalı)
     */
    public static function security(string $message, array $context = []): void
    {
        try {
            self::channel('security')->warning($message, $context);
        } catch (Throwable $e) {
            error_log("UniPano Security: {$message} | " . $e->getMessage());
        }
    }

    /**
     * Denetim ve kullanıcı işlem geçmişi için kestirme metot (audit kanalı)
     */
    public static function audit(string $action, array $details = []): void
    {
        try {
            self::channel('audit')->info($action, $details);
        } catch (Throwable $e) {
            error_log("UniPano Audit: {$action} | " . $e->getMessage());
        }
    }

    /**
     * Hata ve İstisnaları (Throwable) detaylı bağlamla otomatik loglar
     */
    public static function exception(Throwable $e, string $customMessage = '', array $context = []): void
    {
        try {
            $context['exception_class'] = get_class($e);
            $context['code'] = $e->getCode();
            $context['file'] = $e->getFile() . ':' . $e->getLine();

            $frames = [];
            foreach (array_slice($e->getTrace(), 0, 5) as $frame) {
                $loc = isset($frame['file']) ? basename((string)$frame['file']) . ':' . ($frame['line'] ?? '?') : '[internal]';
                $fn = ($frame['class'] ?? '') . ($frame['type'] ?? '') . ($frame['function'] ?? '');
                $frames[] = "{$loc} {$fn}()";
            }
            if (!empty($frames)) {
                $context['trace'] = implode(' <- ', $frames);
            }

            $msg = empty($customMessage)
                ? "İstisna Hatası: {$e->getMessage()}"
                : "{$customMessage}: {$e->getMessage()}";

            self::channel('app')->error($msg, $context);
        } catch (Throwable $loggingEx) {
            self::writeFallbackLine('app', 'ERROR', ($customMessage ?: 'Exception') . ': ' . $e->getMessage(), [
                'file' => $e->getFile() . ':' . $e->getLine(),
                'log_error' => $loggingEx->getMessage(),
            ]);
            error_log("UniPano Exception Log Fail: " . $e->getMessage() . " | " . $loggingEx->getMessage());
        }
    }

    /**
     * 2 yıldan (varsayılan 730 gün) eski tüm log dosyalarını otomatik temizler
     */
    public static function pruneOldLogs(): void
    {
        $logDir = Config::LOG_DIR;
        if (!is_dir($logDir)) {
            return;
        }

        $files = glob(rtrim($logDir, '/') . '/*.log');
        if (!$files) {
            return;
        }

        $retentionDays = defined('App\Config::LOG_RETENTION_DAYS') ? Config::LOG_RETENTION_DAYS : 730;
        $cutoffTimestamp = time() - ($retentionDays * 86400);

        foreach ($files as $file) {
            $mtime = filemtime($file);
            if ($mtime !== false && $mtime < $cutoffTimestamp) {
                @unlink($file);
            }
        }
    }

    /**
     * Global PHP hata, istisna ve ölümcül çökme (fatal error) yakalayıcılarını kaydeder
     */
    public static function registerHandlers(): void
    {
        if (self::$handlersRegistered) {
            return;
        }
        self::$handlersRegistered = true;

        // Bellek taşması (OOM) durumunda shutdown handler'ın log yazabilmesi için tampon ayır
        self::$memoryReserve = str_repeat(' ', 65536);

        // 1. PHP Hataları ve Uyarıları Yakalayıcısı
        set_error_handler(static function (int $severity, string $message, string $file, int $line): bool {
            if (!(error_reporting() & $severity)) {
                return true;
            }

            static $handling = false;
            if ($handling) {
                return true;
            }
            $handling = true;

            try {
                $context = ['file' => "{$file}:{$line}", 'severity' => $severity];

                if (in_array($severity, [E_USER_ERROR, E_RECOVERABLE_ERROR], true)) {
                    self::channel('system')->error("PHP Hatası: {$message}", $context);
                    $handling = false;
                    throw new \ErrorException($message, 0, $severity, $file, $line);
                } elseif (in_array($severity, [E_WARNING, E_USER_WARNING, E_CORE_WARNING, E_COMPILE_WARNING], true)) {
                    self::channel('system')->warning("PHP Uyarısı: {$message}", $context);
                } else {
                    self::channel('system')->notice("PHP Notu: {$message}", $context);
                }
            } catch (\ErrorException $e) {
                $handling = false;
                throw $e;
            } catch (Throwable) {
                // Sonsuz döngü engeli
            } finally {
                $handling = false;
            }

            // true dönerek PHP'nin varsayılan HTML hata çıktısının JSON yanıtlarını bozmasını engelle
            return true;
        });

        // 2. Yakalanamayan İstisnalar (Uncaught Exceptions)
        set_exception_handler(static function (Throwable $e): void {
            self::exception($e, "Yakalanamayan İstisna (Uncaught Exception)");

            if (PHP_SAPI !== 'cli') {
                if (!headers_sent()) {
                    http_response_code(500);
                }
                if (self::isJsonRequest()) {
                    if (!headers_sent()) {
                        header('Content-Type: application/json; charset=utf-8');
                    }
                    echo json_encode([
                        'success' => false,
                        'error' => 'Bir sunucu hatası meydana geldi. Olay sistem günlüklerine kaydedildi.'
                    ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
                } else {
                    echo "<!DOCTYPE html><html lang='tr'><head><meta charset='utf-8'><title>Sistem Hatası</title></head><body style='font-family:sans-serif;text-align:center;padding:50px;'><h1>500 - Bir Sistem Hatası Oluştu</h1><p>İşlem sırasında beklenmeyen bir hata meydana geldi. Olay teknik ekibe iletildi.</p><a href='/'>Ana Sayfa</a></body></html>";
                }
            }
        });

        // 3. Ölümcül Kapanma Hataları (Fatal Shutdown Errors)
        register_shutdown_function(static function (): void {
            $error = error_get_last();
            $fatalTypes = [E_ERROR, E_PARSE, E_CORE_ERROR, E_COMPILE_ERROR, E_USER_ERROR, E_RECOVERABLE_ERROR];
            if ($error === null || !in_array($error['type'], $fatalTypes, true)) {
                return;
            }

            // OOM durumunda ayrılmış belleği serbest bırak
            self::$memoryReserve = '';

            $context = [
                'file' => "{$error['file']}:{$error['line']}",
                'type' => $error['type'],
                'memory_peak_mb' => round(memory_get_peak_usage(true) / 1048576, 2),
            ];
            $msg = "Kritik Kapanma Hatası (Fatal Error): {$error['message']}";

            try {
                self::channel('system')->critical($msg, $context);
            } catch (Throwable) {
                self::writeFallbackLine('system', 'CRITICAL', $msg, $context);
                error_log($msg . ' in ' . $context['file']);
            }

            if (PHP_SAPI !== 'cli' && !headers_sent()) {
                http_response_code(500);
                if (self::isJsonRequest()) {
                    header('Content-Type: application/json; charset=utf-8');
                    echo json_encode([
                        'success' => false,
                        'error' => 'Sunucu işlem sırasında kritik bir hata ile karşılaştı. Detaylar sistem günlüklerine kaydedildi.'
                    ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
                } else {
                    echo "<!DOCTYPE html><html lang='tr'><head><meta charset='utf-8'><title>Kritik Sistem Hatası</title></head><body style='font-family:sans-serif;text-align:center;padding:50px;'><h1>500 - Kritik Sistem Hatası</h1><p>İşlem sırasında kritik bir sunucu hatası meydana geldi. Olay teknik ekibe iletildi.</p><a href='/'>Ana Sayfa</a></body></html>";
                }
            }
        });
    }

    /**
     * İsteğin JSON yanıt bekleyip beklemediğini kontrol eder
     */
    private static function isJsonRequest(): bool
    {
        $requestedWith = $_SERVER['HTTP_X_REQUESTED_WITH'] ?? '';
        if (strcasecmp($requestedWith, 'xmlhttprequest') === 0) {
            return true;
        }
        $accept = strtolower((string)($_SERVER['HTTP_ACCEPT'] ?? ''));
        if (str_contains($accept, 'application/json')) {
            return true;
        }
        $uri = parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH) ?? '/';
        return str_starts_with($uri, '/admin/ajax')
            || str_starts_with($uri, '/api/')
            || $uri === '/ajax.php';
    }

    /**
     * Monolog başarısız olduğunda (ör. bellek yetersizliği) doğrudan log dosyasına yazar
     */
    private static function writeFallbackLine(string $channel, string $level, string $message, array $context = []): void
    {
        try {
            $logDir = rtrim(Config::LOG_DIR, '/');
            if (!is_dir($logDir)) {
                @mkdir($logDir, 0777, true);
            }
            $filePrefix = defined('App\Config::LOG_FILE_PREFIX') ? Config::LOG_FILE_PREFIX : 'unipano';
            $filePath = $logDir . '/' . $filePrefix . '-' . date('Y-m') . '.log';
            $cleanMsg = str_replace(["\r", "\n"], ' ', $message);
            $ctxJson = !empty($context) ? json_encode($context, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) : '{}';
            $extra = [
                'ip' => $_SERVER['REMOTE_ADDR'] ?? '127.0.0.1',
                'uri' => parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH) ?? '/',
            ];
            $extraJson = json_encode($extra, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
            $line = sprintf("[%s] [%s] %s: %s %s %s\n", date('Y-m-d H:i:s'), $channel, strtoupper($level), $cleanMsg, $ctxJson, $extraJson);
            @file_put_contents($filePath, $line, FILE_APPEND | LOCK_EX);
        } catch (Throwable) {
            // Son çare sessizce geç
        }
    }

    /**
     * Log dosyalarını yeniden eskiye sıralı dosya yolları olarak döndürür
     *
     * @return array<int, string>
     */
    private static function getSortedLogFilePaths(): array
    {
        $logDir = Config::LOG_DIR;
        if (!is_dir($logDir)) {
            return [];
        }

        $files = glob(rtrim($logDir, '/') . '/*.log');
        if (!$files) {
            return [];
        }

        usort($files, static function (string $a, string $b): int {
            $cmp = (filemtime($b) ?: 0) <=> (filemtime($a) ?: 0);
            return $cmp !== 0 ? $cmp : strcmp(basename($b), basename($a));
        });

        return $files;
    }

    /**
     * storage/logs altındaki mevcut log dosyalarının listesini döndürür
     * 
     * @return array<int, array{filename: string, size: int, sizeHuman: string, modifiedAt: string}>
     */
    public static function getLogFiles(): array
    {
        $files = self::getSortedLogFilePaths();
        if (empty($files)) {
            return [];
        }

        $result = [];
        foreach ($files as $filePath) {
            $bytes = filesize($filePath) ?: 0;
            $result[] = [
                'filename' => basename($filePath),
                'size' => $bytes,
                'sizeHuman' => self::formatBytes($bytes),
                'modifiedAt' => date('Y-m-d H:i:s', filemtime($filePath) ?: time())
            ];
        }

        return $result;
    }

    /**
     * Belirtilen log dosyasından son N satırı bellek dostu şekilde ayrıştırarak döndürür
     *
     * @return array<int, array{raw: string, datetime: string, channel: string, level: string, message: string}>
     */
    public static function readLogLines(string $filename = '', int $limit = 200): array
    {
        $logDir = rtrim(Config::LOG_DIR, '/');

        if (empty($filename)) {
            $files = self::getSortedLogFilePaths();
            if (empty($files)) {
                return [];
            }
            $filePath = $files[0];
        } else {
            // Path traversal önlemi
            $sanitized = basename($filename);
            $filePath = "{$logDir}/{$sanitized}";
        }

        if (!file_exists($filePath) || !is_readable($filePath)) {
            return [];
        }

        $sliced = self::tailFileLines($filePath, max(1, $limit));
        if (empty($sliced)) {
            return [];
        }

        // En güncel en üstte
        $sliced = array_reverse($sliced);

        $parsed = [];
        $pattern = '/^\[(?P<datetime>[^\]]+)\]\s+\[(?P<channel>[^\]]+)\]\s+(?P<level>[A-Z]+):\s+(?P<message>.*)$/';

        foreach ($sliced as $line) {
            if (preg_match($pattern, $line, $matches)) {
                $parsed[] = [
                    'raw' => $line,
                    'datetime' => $matches['datetime'],
                    'channel' => $matches['channel'],
                    'level' => $matches['level'],
                    'message' => $matches['message'],
                ];
            } else {
                $parsed[] = [
                    'raw' => $line,
                    'datetime' => '',
                    'channel' => 'system',
                    'level' => 'INFO',
                    'message' => $line,
                ];
            }
        }

        return $parsed;
    }

    /**
     * Büyük log dosyalarını belleğe tamamen yüklemeden son N satırı okur
     *
     * @return array<int, string>
     */
    private static function tailFileLines(string $filePath, int $limit): array
    {
        $handle = @fopen($filePath, 'rb');
        if ($handle === false) {
            return [];
        }

        try {
            if (fseek($handle, 0, SEEK_END) !== 0) {
                return [];
            }
            $fileSize = ftell($handle);
            if ($fileSize === false || $fileSize === 0) {
                return [];
            }

            $chunkSize = 8192;
            $pos = $fileSize;
            $buffer = '';
            $lineCount = 0;

            while ($pos > 0 && $lineCount <= $limit) {
                $readSize = min($chunkSize, $pos);
                $pos -= $readSize;
                fseek($handle, $pos, SEEK_SET);
                $chunk = fread($handle, $readSize);
                if ($chunk === false) {
                    break;
                }
                $buffer = $chunk . $buffer;
                $lineCount = substr_count($buffer, "\n");
            }

            $rawLines = explode("\n", str_replace("\r\n", "\n", $buffer));
            $nonEmpty = [];
            foreach ($rawLines as $line) {
                if ($line !== '') {
                    $nonEmpty[] = $line;
                }
            }

            return array_slice($nonEmpty, -$limit);
        } finally {
            fclose($handle);
        }
    }

    private static function formatBytes(int $bytes): string
    {
        if ($bytes >= 1048576) {
            return number_format($bytes / 1048576, 2) . ' MB';
        }
        if ($bytes >= 1024) {
            return number_format($bytes / 1024, 1) . ' KB';
        }
        return $bytes . ' B';
    }
}
