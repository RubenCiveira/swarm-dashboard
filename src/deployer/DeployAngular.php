<?php

require_once __DIR__ . '/NodeRuntime.php';

function deployWithAngular($app)
{
    $log = "";
    [$nodeBin, $npmBin] = ensureLocalNode($log);

    // Verificar que angular.json existe
    if (!file_exists($app['directory'] . '/angular.json')) {
        return "No se encontró angular.json en {$app['directory']}";
    }

    $log .= "Limpieando cache de npm...\n";
    $cmd = "cd {$app['directory']} && {$nodeBin} {$npmBin} cache clean --force 2>&1";
    $log .= shell_exec($cmd);
    $log .= "Instalando dependencias Angular con npm...\n";
    $cmd = "cd {$app['directory']} && {$nodeBin} {$npmBin} install --no-audit --no-fund 2>&1";
    $log .= shell_exec($cmd);

    $log .= "Compilando proyecto con ng build...\n";

    // Usar npx local si existe
    $ngCmd = "{$nodeBin} {$npmBin} exec ng build --configuration=production";
    $buildOutput = shell_exec("cd {$app['directory']} && {$ngCmd} 2>&1");
    $log .= $buildOutput;

    // Obtener outputPath desde angular.json
    $angularJson = json_decode(file_get_contents($app['directory'] . '/angular.json'), true);
    $firstProject = array_key_first($angularJson['projects']);
    $outputPath = $angularJson['projects'][$firstProject]['architect']['build']['options']['outputPath'] ?? null;
    if (!$outputPath) {
        return "No se pudo determinar el directorio de salida desde angular.json";
    }

    $distDir = "{$app['directory']}/{$outputPath}";
    if( file_exists($distDir.'/browser/index.html') ) {
        $distDir = $distDir . '/browser';
    }
    $publicDir = "{$app['directory']}/public";

    // Copiar al directorio public
    if (file_exists($publicDir)) {
        shell_exec("rm -rf {$publicDir}");
    }
    mkdir($publicDir, 0755, true);
    shell_exec("cp -r {$distDir}/* {$publicDir}/");

    $log .= "Archivos copiados a directorio public/\n";

    // Limpiar node_modules para ahorrar espacio
    shell_exec("rm -rf {$app['directory']}/packages-lock.json");
    shell_exec("rm -rf {$app['directory']}/node_modules");
    shell_exec("rm -rf {$app['directory']}/{$outputPath}");
    $log .= "Limpieza de node_modules completada\n";

    return $log;
}
