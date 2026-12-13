<?php

const SWARM_NODE_VERSION = '22.16.0';

/**
 * Garantiza un Node.js local en bin/ (lo descarga la primera vez), lo pone en el PATH
 * y devuelve [ruta node, ruta npm]. Compartido por los deployers Angular y npm.
 */
function ensureLocalNode(string &$log): array
{
    $binDir = __DIR__ . '/../../bin';
    if (!file_exists($binDir)) {
        mkdir($binDir, 0755, true);
    }
    $binDir = realpath($binDir);
    $nodeBin = "{$binDir}/node";
    $npmBin = "{$binDir}/npm";

    if (!file_exists($nodeBin) || !file_exists($npmBin)) {
        $log .= "Descargando Node.js y npm...\n";
        [$outputname, $nodeUrl] = getNodeJsDownloadUrl(SWARM_NODE_VERSION);
        $basename = basename($nodeUrl);
        $archive = "{$binDir}/{$basename}";

        file_put_contents($archive, file_get_contents($nodeUrl));
        $log .= "Archivo descargado...\n";

        shell_exec("cd {$binDir} && tar -xf {$basename} && rm {$basename}");

        symlink("{$binDir}/{$outputname}/bin/node", $nodeBin);
        symlink("{$binDir}/{$outputname}/bin/npm", $npmBin);

        $log .= "Node y npm instalados localmente en bin/\n";
    }
    putenv("PATH=$binDir:" . getenv("PATH"));
    putenv("HOME=$binDir");

    return [$nodeBin, $npmBin];
}

function getNodeJsDownloadUrl(string $version = '18.20.2'): array
{
    $os = PHP_OS_FAMILY;
    $arch = php_uname('m');

    if ($os === 'Linux') {
        $platform = 'linux';
    } elseif ($os === 'Darwin') {
        $platform = 'darwin';
    } elseif ($os === 'Windows') {
        $platform = 'win';
    } else {
        throw new \RuntimeException("Sistema operativo no soportado: $os");
    }

    switch ($arch) {
        case 'x86_64':
        case 'amd64':
            $archName = 'x64';
            break;
        case 'aarch64':
        case 'arm64':
            $archName = 'arm64';
            break;
        case 'armv7l':
            $archName = 'armv7l';
            break;
        default:
            throw new \RuntimeException("Arquitectura no soportada: $arch");
    }

    $ext = ($platform === 'win') ? 'zip' : 'tar.xz';
    $name = "node-v{$version}-{$platform}-{$archName}";
    return [$name, "https://nodejs.org/dist/v{$version}/{$name}.{$ext}"];
}
