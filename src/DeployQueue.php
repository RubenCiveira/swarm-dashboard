<?php

require_once __DIR__ . '/ConfigManager.php';

/**
 * Cola de despliegues en segundo plano (tabla deploy_jobs).
 *
 * enqueue() crea el trabajo y lanza "php deploy.php --job <id>" desacoplado de la petición HTTP;
 * run() lo ejecuta (desde deploy.php). Si mientras espera llega otro trabajo más reciente para la
 * misma app, este se descarta (skipped): siempre gana el último commit.
 */
class DeployQueue
{
    /** @var callable(int $jobId): void */
    private $launcher;

    public function __construct(private PDO $db, ?callable $launcher = null)
    {
        $this->launcher = $launcher ?? [self::class, 'launchBackground'];
    }

    public function enqueue(int $appId, string $trigger, ?string $sha = null): int
    {
        if ($sha !== null && !self::isValidSha($sha)) {
            throw new InvalidArgumentException("SHA no válido: {$sha}");
        }
        $stmt = $this->db->prepare("INSERT INTO deploy_jobs (app_id, sha, trigger) VALUES (?, ?, ?)");
        $stmt->execute([$appId, $sha, $trigger]);
        $jobId = (int)$this->db->lastInsertId();
        ($this->launcher)($jobId);
        return $jobId;
    }

    public function get(int $jobId): ?array
    {
        $stmt = $this->db->prepare("
            SELECT j.*, a.name AS app_name, a.repository
            FROM deploy_jobs j JOIN apps a ON a.id = j.app_id
            WHERE j.id = ?
        ");
        $stmt->execute([$jobId]);
        return $stmt->fetch(PDO::FETCH_ASSOC) ?: null;
    }

    public function run(int $jobId, AppManager $apps): array
    {
        $job = $this->get($jobId);
        if (!$job) {
            return ['success' => false, 'message' => "Trabajo {$jobId} no encontrado"];
        }

        // Se comprueba ya con el bloqueo del despliegue tomado: si hay uno más reciente, este sobra
        $shouldSkip = function () use ($job): ?string {
            $stmt = $this->db->prepare("SELECT id FROM deploy_jobs WHERE app_id = ? AND id > ? AND status IN ('queued','running','success') LIMIT 1");
            $stmt->execute([$job['app_id'], $job['id']]);
            $newer = $stmt->fetchColumn();
            if ($newer) {
                return "Descartado: hay un despliegue más reciente (#{$newer})";
            }
            $this->db->prepare("UPDATE deploy_jobs SET status = 'running', started_at = datetime('now') WHERE id = ?")
                ->execute([$job['id']]);
            return null;
        };

        $result = $apps->deployApp((int)$job['app_id'], $job['trigger'], $job['sha'], $shouldSkip);

        $status = !empty($result['skipped']) ? 'skipped' : ($result['success'] ? 'success' : 'failed');
        $this->db->prepare("
            UPDATE deploy_jobs SET status = ?, message = ?, log = ?, finished_at = datetime('now') WHERE id = ?
        ")->execute([$status, $result['message'] ?? null, $result['logs'] ?? null, $jobId]);

        return $result;
    }

    public static function isValidSha(string $sha): bool
    {
        return (bool)preg_match('/^[0-9a-f]{7,40}$/i', $sha);
    }

    public static function launchBackground(int $jobId): void
    {
        $php    = escapeshellarg(ConfigManager::getPhpExecutable());
        $script = escapeshellarg(dirname(__DIR__) . '/deploy.php');
        exec("nohup {$php} {$script} --job {$jobId} > /dev/null 2>&1 &");
    }
}
