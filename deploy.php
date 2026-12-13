<?php
/**
 * Despliega una app desde la línea de comandos.
 *
 *   php deploy.php --job <job-id>      ejecuta un trabajo de la cola (lo lanzan el webhook y la API de CI)
 *   php deploy.php <app-id> [origen]   despliegue directo
 */
if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

require_once __DIR__ . '/vendor/autoload.php';
require_once __DIR__ . '/src/Database.php';
require_once __DIR__ . '/src/AppManager.php';
require_once __DIR__ . '/src/DeployQueue.php';

set_time_limit(0);
$database = new Database();
$manager  = new AppManager($database);

if (($argv[1] ?? '') === '--job' && ctype_digit($argv[2] ?? '')) {
    $result = (new DeployQueue($database->getPdo()))->run((int)$argv[2], $manager);
} elseif (ctype_digit($argv[1] ?? '')) {
    $result = $manager->deployApp((int)$argv[1], $argv[2] ?? 'línea de comandos');
} else {
    fwrite(STDERR, "Uso: php deploy.php --job <job-id> | php deploy.php <app-id> [origen]\n");
    exit(2);
}

echo ($result['success'] ? 'OK: ' : 'ERROR: ') . ($result['message'] ?? '') . "\n";
exit($result['success'] ? 0 : 1);
