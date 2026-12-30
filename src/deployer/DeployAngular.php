<?php

require_once __DIR__ . '/NodeRuntime.php';
require_once __DIR__ . '/DeployCommand.php';

function deployWithAngular($app)
{
    $log = "";
    [$nodeBin, $npmBin] = ensureLocalNode($log);

    // Verificar que angular.json existe
    if (!file_exists($app['directory'] . '/angular.json')) {
        throw new DeployStepException("No se encontró angular.json en {$app['directory']}", $log);
    }
    $qDir = escapeshellarg($app['directory']);

    $log .= "Limpieando cache de npm...\n";
    deployRun("cd {$qDir} && {$nodeBin} {$npmBin} cache clean --force", $log);
    $log .= "Instalando dependencias Angular con npm...\n";
    deployRun("cd {$qDir} && {$nodeBin} {$npmBin} install --no-audit --no-fund", $log);

    $log .= "Compilando proyecto con ng build...\n";

    // Usar npx local si existe
    $ngCmd = "{$nodeBin} {$npmBin} exec ng build --configuration=production";
    // A failed build stops here: the published public/ is left as it was.
    deployRun("cd {$qDir} && {$ngCmd}", $log);

    // Obtener outputPath desde angular.json
    $angularJson = json_decode(file_get_contents($app['directory'] . '/angular.json'), true);
    $firstProject = array_key_first($angularJson['projects']);
    $outputPath = $angularJson['projects'][$firstProject]['architect']['build']['options']['outputPath'] ?? null;
    if (!$outputPath) {
        throw new DeployStepException("No se pudo determinar el directorio de salida desde angular.json", $log);
    }

    $distDir = "{$app['directory']}/{$outputPath}";
    if( file_exists($distDir.'/browser/index.html') ) {
        $distDir = $distDir . '/browser';
    }
    if (!is_dir($distDir)) {
        throw new DeployStepException("El build no generó {$distDir}", $log);
    }
    $publicDir = "{$app['directory']}/public";

    // Copiar al directorio public
    if (file_exists($publicDir)) {
        shell_exec("rm -rf {$publicDir}");
    }
    mkdir($publicDir, 0755, true);
    // "dist/." and not "dist/*": the glob skips dotfiles, and the build's .htaccess (SPA rewrite,
    // cache headers) would not be published
    deployRun("cp -R " . escapeshellarg($distDir) . "/. " . escapeshellarg($publicDir) . "/", $log);

    $log .= "Archivos copiados a directorio public/\n";

    // Limpiar node_modules para ahorrar espacio
    shell_exec("rm -rf {$app['directory']}/packages-lock.json");
    shell_exec("rm -rf {$app['directory']}/node_modules");
    shell_exec("rm -rf {$app['directory']}/{$outputPath}");
    $log .= "Limpieza de node_modules completada\n";

    return $log;
}
