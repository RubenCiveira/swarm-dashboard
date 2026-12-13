<?php

/**
 * Recibe webhooks de GitHub y lanza el despliegue de las apps afectadas.
 *
 * Despliega las apps con auto_deploy activo cuyo repositorio coincide con el del push
 * y cuya rama (o la rama por defecto del repo, si la app no fija ninguna) es la del push.
 *
 * Requiere GITHUB_WEBHOOK_SECRET en .env: sin secreto no se acepta ninguna petición.
 */
class GithubWebhook
{
    /** @var callable(int $appId, string $trigger): void */
    private $launcher;

    public function __construct(private PDO $db, private ?string $secret, ?callable $launcher = null)
    {
        $this->launcher = $launcher ?? [self::class, 'launchBackgroundDeploy'];
    }

    /**
     * @return array{0:int,1:array} [código HTTP, cuerpo JSON]
     */
    public function handle(string $rawBody, string $event, string $signature, string $contentType = 'application/json'): array
    {
        if (empty($this->secret)) {
            return [503, ['error' => 'Webhook no configurado: define GITHUB_WEBHOOK_SECRET en .env']];
        }
        if (!$this->isValidSignature($rawBody, $signature)) {
            return [401, ['error' => 'Firma no válida']];
        }

        $payload = $this->decodePayload($rawBody, $contentType);
        if ($payload === null) {
            return [400, ['error' => 'Payload no válido']];
        }

        if ($event === 'ping') {
            return [200, ['message' => 'pong', 'repository' => $payload['repository']['full_name'] ?? null]];
        }
        if ($event !== 'push') {
            return [200, ['message' => "Evento '{$event}' ignorado"]];
        }
        if (!empty($payload['deleted'])) {
            return [200, ['message' => 'Borrado de rama ignorado']];
        }

        $ref = (string)($payload['ref'] ?? '');
        if (!str_starts_with($ref, 'refs/heads/')) {
            return [200, ['message' => "Ref '{$ref}' ignorada (solo ramas)"]];
        }
        $branch        = substr($ref, strlen('refs/heads/'));
        $repo          = $payload['repository'] ?? [];
        $defaultBranch = (string)($repo['default_branch'] ?? '');
        $repoKeys      = array_filter(array_map(
            [self::class, 'normalizeRepository'],
            [$repo['clone_url'] ?? null, $repo['html_url'] ?? null, $repo['ssh_url'] ?? null, $repo['git_url'] ?? null],
        ));

        $sha     = substr((string)($payload['after'] ?? ''), 0, 7);
        $pusher  = $payload['pusher']['name'] ?? $payload['sender']['login'] ?? 'desconocido';
        $trigger = "push de GitHub a {$branch} ({$sha}) por {$pusher}";

        $deployed = [];
        foreach ($this->db->query("SELECT id, name, repository, branch FROM apps WHERE auto_deploy = 1") as $app) {
            if (!in_array(self::normalizeRepository($app['repository']), $repoKeys, true)) {
                continue;
            }
            $appBranch = $app['branch'] ?: $defaultBranch;
            if ($appBranch !== $branch) {
                continue;
            }
            ($this->launcher)((int)$app['id'], $trigger);
            $deployed[] = ['id' => (int)$app['id'], 'name' => $app['name']];
        }

        if (!$deployed) {
            return [200, ['message' => "Ninguna app con despliegue automático para {$branch}", 'deployed' => []]];
        }
        return [202, ['message' => 'Despliegue lanzado', 'branch' => $branch, 'deployed' => $deployed]];
    }

    private function isValidSignature(string $rawBody, string $signature): bool
    {
        if (!str_starts_with($signature, 'sha256=')) {
            return false;
        }
        $expected = 'sha256=' . hash_hmac('sha256', $rawBody, $this->secret);
        return hash_equals($expected, $signature);
    }

    /** GitHub envía JSON o application/x-www-form-urlencoded con el JSON en "payload". */
    private function decodePayload(string $rawBody, string $contentType): ?array
    {
        if (str_contains($contentType, 'application/x-www-form-urlencoded')) {
            parse_str($rawBody, $form);
            $rawBody = (string)($form['payload'] ?? '');
        }
        $data = json_decode($rawBody, true);
        return is_array($data) ? $data : null;
    }

    /**
     * Reduce cualquier forma de URL de repo a "host/owner/repo" en minúsculas:
     * https://github.com/Org/Repo.git, https://user@github.com/org/repo, git@github.com:org/repo.git...
     */
    public static function normalizeRepository(?string $url): ?string
    {
        $url = trim((string)$url);
        if ($url === '') {
            return null;
        }
        if (preg_match('#^[\w.-]+@([^:/]+):(.+)$#', $url, $m)) {      // git@host:owner/repo
            $host = $m[1];
            $path = $m[2];
        } else {
            $parts = parse_url($url);
            if (empty($parts['host']) || empty($parts['path'])) {
                return null;
            }
            $host = $parts['host'];
            $path = $parts['path'];
        }
        $path = preg_replace('#\.git$#', '', trim($path, '/'));
        return strtolower("{$host}/{$path}");
    }

    /** Lanza "php deploy.php <id>" desacoplado de la petición HTTP. */
    public static function launchBackgroundDeploy(int $appId, string $trigger): void
    {
        $php    = escapeshellarg(ConfigManager::getPhpExecutable());
        $script = escapeshellarg(dirname(__DIR__) . '/deploy.php');
        exec("nohup {$php} {$script} {$appId} " . escapeshellarg($trigger) . ' > /dev/null 2>&1 &');
    }
}
