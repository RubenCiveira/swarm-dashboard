<?php

require_once __DIR__ . '/DeployToken.php';
require_once __DIR__ . '/DeployQueue.php';

use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;

/**
 * API para CI (GitHub Actions). Se autentica con el token de despliegue del repositorio
 * (Authorization: Bearer swd_...), no con sesión ni con tokens de usuario.
 *
 *   POST /api/ci/deploy               {"sha": "...", "branch": "main", "default_branch": "main", "app": "opcional"}
 *   GET  /api/ci/deployments/{id}     estado de un despliegue lanzado con ese token
 */
class CiController
{
    private DeployQueue $queue;

    public function __construct(private PDO $db, ?DeployQueue $queue = null)
    {
        $this->queue = $queue ?? new DeployQueue($db);
    }

    public function deploy(Request $request, Response $response): Response
    {
        $apps = DeployToken::appsForToken($this->db, $this->bearer($request));
        if (!$apps) {
            return $this->json($response, 401, ['error' => 'Token de despliegue no válido']);
        }

        $body          = (array)($request->getParsedBody() ?? []);
        $sha           = isset($body['sha']) ? trim((string)$body['sha']) : null;
        $branch        = trim((string)($body['branch'] ?? ''));
        $defaultBranch = trim((string)($body['default_branch'] ?? ''));
        $only          = trim((string)($body['app'] ?? ''));
        $actor         = trim((string)($body['actor'] ?? ''));
        $runUrl        = trim((string)($body['run_url'] ?? ''));

        if ($sha !== null && $sha !== '' && !DeployQueue::isValidSha($sha)) {
            return $this->json($response, 400, ['error' => 'sha no válido']);
        }
        if ($only === '' && $branch === '') {
            return $this->json($response, 400, ['error' => 'Indica "branch" (o "app")']);
        }

        $targets = array_values(array_filter($apps, function ($app) use ($only, $branch, $defaultBranch) {
            if ($only !== '') {
                return $only === (string)$app['id'] || $only === $app['name'];
            }
            return ($app['branch'] ?: $defaultBranch) === $branch;
        }));
        if (!$targets) {
            $what = $only !== '' ? "la app '{$only}'" : "la rama '{$branch}'";
            return $this->json($response, 404, ['error' => "No hay apps de este repositorio para {$what}"]);
        }

        $trigger = 'GitHub Actions' . ($branch ? " en {$branch}" : '') . ($sha ? ' (' . substr($sha, 0, 7) . ')' : '')
            . ($actor ? " por {$actor}" : '') . ($runUrl ? " · {$runUrl}" : '');
        $queue = $this->queue;
        $jobs  = [];
        foreach ($targets as $app) {
            $jobId  = $queue->enqueue((int)$app['id'], $trigger, $sha ?: null);
            $jobs[] = ['job' => $jobId, 'app' => $app['name'], 'status_url' => "/api/ci/deployments/{$jobId}"];
        }
        return $this->json($response, 202, ['message' => 'Despliegue en cola', 'jobs' => $jobs]);
    }

    public function status(Request $request, Response $response, array $args): Response
    {
        $job = $this->queue->get((int)$args['id']);
        $expected = $job ? DeployToken::forRepository((string)$job['repository']) : null;
        // Mismo 404 para "no existe" y "es de otro repo": no se revela qué ids existen
        if (!$job || $expected === null || !hash_equals($expected, $this->bearer($request))) {
            return $this->json($response, 404, ['error' => 'Despliegue no encontrado']);
        }
        $finished = in_array($job['status'], ['success', 'failed', 'skipped'], true);
        return $this->json($response, 200, [
            'id'          => (int)$job['id'],
            'app'         => $job['app_name'],
            'sha'         => $job['sha'],
            'status'      => $job['status'],
            'finished'    => $finished,
            'message'     => $job['message'],
            'created_at'  => $job['created_at'],
            'started_at'  => $job['started_at'],
            'finished_at' => $job['finished_at'],
            'log'         => $finished ? $job['log'] : null,
        ]);
    }

    /** Para usuarios autenticados (dashboard / CLI): token de despliegue de una app. */
    public function tokenForApp(Request $request, Response $response, array $args): Response
    {
        $stmt = $this->db->prepare("SELECT id, name, repository, branch, auto_deploy FROM apps WHERE id = ?");
        $stmt->execute([(int)$args['id']]);
        $app = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!$app) {
            return $this->json($response, 404, ['error' => 'Aplicación no encontrada']);
        }
        $token = DeployToken::forRepository((string)$app['repository']);
        if ($token === null) {
            return $this->json($response, 422, ['error' => 'La URL del repositorio no es válida']);
        }
        return $this->json($response, 200, [
            'app'         => $app['name'],
            'repository'  => $app['repository'],
            'branch'      => $app['branch'],
            'auto_deploy' => (int)$app['auto_deploy'] === 1,
            'token'       => $token,
        ]);
    }

    private function bearer(Request $request): string
    {
        $header = $request->getHeaderLine('Authorization');
        return str_starts_with($header, 'Bearer ') ? trim(substr($header, 7)) : '';
    }

    private function json(Response $response, int $status, array $body): Response
    {
        $response->getBody()->write(json_encode($body, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
        return $response->withHeader('Content-Type', 'application/json')->withStatus($status);
    }
}
