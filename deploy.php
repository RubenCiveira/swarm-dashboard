<?php
/**
 * Despliega una app desde la línea de comandos. Lo usa el webhook de GitHub para
 * desplegar en segundo plano (GitHub corta la conexión a los 10 s).
 *
 *   php deploy.php <app-id> [origen]
 */
if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

require_once __DIR__ . '/vendor/autoload.php';
require_once __DIR__ . '/src/Database.php';
require_once __DIR__ . '/src/AppManager.php';

$appId = isset($argv[1]) && ctype_digit($argv[1]) ? (int)$argv[1] : 0;
if (!$appId) {
    fwrite(STDERR, "Uso: php deploy.php <app-id> [origen]\n");
    exit(2);
}

set_time_limit(0);
$manager = new AppManager(new Database());
$result  = $manager->deployApp($appId, $argv[2] ?? 'línea de comandos');

echo ($result['success'] ? 'OK: ' : 'ERROR: ') . ($result['message'] ?? '') . "\n";
exit($result['success'] ? 0 : 1);
