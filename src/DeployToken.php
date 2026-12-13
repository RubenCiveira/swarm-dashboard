<?php

require_once __DIR__ . '/ConfigManager.php';
require_once __DIR__ . '/GithubWebhook.php';

/**
 * Tokens de despliegue para CI (GitHub Actions), derivados del repositorio:
 *
 *   token = "swd_" + HMAC-SHA256(secreto del servidor, "deploy:" + repo normalizado)
 *
 * No se guardan: se recalculan. Un token solo autoriza desplegar las apps de su repositorio.
 * Cambiar el secreto invalida todos los tokens.
 *
 * Secreto: DEPLOY_TOKEN_SECRET en .env o, si no existe, data/deploy-token.secret (se genera solo).
 */
class DeployToken
{
    private const PREFIX = 'swd_';

    public static function secret(): string
    {
        $fromEnv = ConfigManager::get('DEPLOY_TOKEN_SECRET');
        if (!empty($fromEnv)) {
            return $fromEnv;
        }

        $file = dirname(__DIR__) . '/data/deploy-token.secret';
        if (is_file($file)) {
            $secret = trim((string)file_get_contents($file));
            if ($secret !== '') {
                return $secret;
            }
        }
        $secret = bin2hex(random_bytes(32));
        if (@file_put_contents($file, $secret, LOCK_EX) === false) {
            throw new RuntimeException("No se pudo crear {$file}: define DEPLOY_TOKEN_SECRET en .env");
        }
        @chmod($file, 0600);
        return $secret;
    }

    public static function forRepository(string $repository): ?string
    {
        $repo = GithubWebhook::normalizeRepository($repository);
        if ($repo === null) {
            return null;
        }
        return self::PREFIX . hash_hmac('sha256', "deploy:{$repo}", self::secret());
    }

    /** Apps cuyo repositorio corresponde al token (vacío si el token no es válido). */
    public static function appsForToken(PDO $db, string $token): array
    {
        if (!str_starts_with($token, self::PREFIX)) {
            return [];
        }
        $apps = [];
        foreach ($db->query("SELECT id, name, repository, branch, auto_deploy FROM apps") as $app) {
            $expected = self::forRepository((string)$app['repository']);
            if ($expected !== null && hash_equals($expected, $token)) {
                $apps[] = $app;
            }
        }
        return $apps;
    }
}
