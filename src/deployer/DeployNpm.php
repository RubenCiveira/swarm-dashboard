<?php

require_once __DIR__ . '/NodeRuntime.php';

/**
 * Despliegue genérico de proyectos Node/TypeScript que generan un sitio estático
 * (Vite, React, Vue, Svelte, Astro estático...):
 *   npm ci | npm install  →  npm run build  →  copia la carpeta de salida a public/
 *
 * La carpeta de salida es $app['build_output'] (relativa al repo) o, si está vacía,
 * la primera de dist/, build/, out/ que contenga un index.html.
 *
 * Lanza RuntimeException si algo falla, para que el despliegue quede marcado como fallido.
 */
function deployWithNpm(array $app): string
{
    $log = "";
    $dir = rtrim($app['directory'], '/');
    $qDir = escapeshellarg($dir);

    $package = json_decode((string)file_get_contents("{$dir}/package.json"), true);
    if (!is_array($package)) {
        throw new \RuntimeException("package.json no es un JSON válido");
    }
    if (empty($package['scripts']['build'])) {
        throw new \RuntimeException('package.json no define el script "build": no hay nada que compilar');
    }

    [$nodeBin, $npmBin] = ensureLocalNode($log);
    $npm = escapeshellarg($nodeBin) . ' ' . escapeshellarg($npmBin);

    // public/ puede ser carpeta de fuentes (p. ej. assets estáticos de Vite) y además contiene
    // el build anterior: quitamos lo no versionado para no arrastrar ficheros viejos al nuevo build.
    if (is_dir("{$dir}/public") && is_dir("{$dir}/.git")) {
        npmRun("cd {$qDir} && git clean -fdx -- public", $log);
    }

    $hadLock = file_exists("{$dir}/package-lock.json");
    if ($hadLock) {
        $log .= "Instalando dependencias con npm ci...\n";
        npmRun("cd {$qDir} && {$npm} ci --no-audit --no-fund", $log);
    } else {
        $log .= "Instalando dependencias con npm install (no hay package-lock.json)...\n";
        npmRun("cd {$qDir} && {$npm} install --no-audit --no-fund", $log);
    }

    $log .= "Compilando con npm run build...\n";
    npmRun("cd {$qDir} && {$npm} run build", $log);

    $outputRel = npmResolveOutput($dir, $app['build_output'] ?? null);
    $outputDir = "{$dir}/{$outputRel}";
    $log .= "Carpeta de salida: {$outputRel}\n";
    if (!file_exists("{$outputDir}/index.html")) {
        $log .= "⚠️  No hay index.html en {$outputRel}: se copia igualmente\n";
    }

    $publicDir = "{$dir}/public";
    if (realpath($outputDir) !== realpath($publicDir)) {
        npmRun("rm -rf " . escapeshellarg($publicDir), $log);
        mkdir($publicDir, 0755, true);
        npmRun("cp -R " . escapeshellarg($outputDir) . "/. " . escapeshellarg($publicDir) . "/", $log);
        $topLevel = explode('/', $outputRel)[0];   // dist/browser → borrar dist entero
        if ($topLevel !== 'public') {
            npmRun("rm -rf " . escapeshellarg("{$dir}/{$topLevel}"), $log);
        }
        $log .= "Archivos copiados a public/\n";
    }

    // Limpieza: node_modules ocupa mucho; el lock generado aquí ensuciaría el repo
    npmRun("rm -rf " . escapeshellarg("{$dir}/node_modules"), $log);
    if (!$hadLock && file_exists("{$dir}/package-lock.json")) {
        unlink("{$dir}/package-lock.json");
    }
    $log .= "Limpieza de node_modules completada\n";

    return $log;
}

/** Ejecuta un comando, añade su salida al log y lanza excepción si termina con error. */
function npmRun(string $cmd, string &$log): void
{
    $output = [];
    $code = 0;
    exec("{$cmd} 2>&1", $output, $code);
    if ($output) {
        $log .= implode("\n", $output) . "\n";
    }
    if ($code === 127) {
        throw new \RuntimeException("Comando no encontrado (código 127) con PATH=" . getenv('PATH') . ": {$cmd}");
    }
    if ($code !== 0) {
        throw new \RuntimeException("El comando terminó con código {$code}: {$cmd}");
    }
}

/** Devuelve la carpeta de salida relativa al repo. */
function npmResolveOutput(string $dir, ?string $configured): string
{
    if ($configured !== null && trim($configured, " /") !== '') {
        $rel = trim($configured, " /");
        if (!is_dir("{$dir}/{$rel}")) {
            throw new \RuntimeException("La carpeta de salida configurada \"{$rel}\" no existe tras el build");
        }
        return $rel;
    }

    foreach (['dist', 'build', 'out', 'dist/browser'] as $candidate) {
        if (file_exists("{$dir}/{$candidate}/index.html")) {
            return $candidate;
        }
    }
    // dist/<proyecto>/ o dist/<proyecto>/browser/ (estructura tipo Angular/Nx)
    $nested = array_merge(glob("{$dir}/dist/*/index.html") ?: [], glob("{$dir}/dist/*/browser/index.html") ?: []);
    foreach ($nested as $index) {
        return substr(dirname($index), strlen($dir) + 1);
    }
    foreach (['dist', 'build', 'out'] as $candidate) {
        if (is_dir("{$dir}/{$candidate}")) {
            return $candidate;
        }
    }
    throw new \RuntimeException(
        'No se encontró la carpeta de salida del build (dist/, build/, out/). Indícala en "Carpeta de build" (build.output en el descriptor)'
    );
}
