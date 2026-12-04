<?php
declare(strict_types=1);

error_reporting(E_ALL);
@ini_set('display_errors', '0');
@ini_set('log_errors', '1');

require_once __DIR__ . "/vendor/autoload.php";

use App\Controllers\RedirectController;
use App\Core\Logger;
use App\Core\Request;

Logger::registerHandlers();

$request = new Request();
$code = (string)$request->input('c', '');

if (empty($code)) {
    Logger::channel('qr')->warning('Geçersiz QR kod bağlantısı: kod parametresi boş', [
        'ip' => $request->getIp(),
    ]);
    http_response_code(400);
    echo "<h1>Geçersiz QR Kod Bağlantısı</h1>";
    exit;
}

try {
    $controller = new RedirectController();
    $controller->handle($request, $code);
} catch (\Throwable $e) {
    Logger::exception($e, 'QR kod yönlendirme sırasında hata', ['code' => $code]);
    http_response_code(500);
    echo "<h1>500 - Yönlendirme sırasında bir hata oluştu</h1>";
    exit;
}
