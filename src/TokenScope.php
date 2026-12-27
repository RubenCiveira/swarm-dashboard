<?php

use Psr\Http\Message\ServerRequestInterface;

/**
 * Alcance de los tokens de API.
 *
 * Un token sin alcance (null) puede lo mismo que la sesión web. Un token "ephemeral" (pensado para
 * CI y scripts que montan y desmontan entornos de prueba) solo puede:
 *   - leer listados (apps, bases de datos, workspaces, credenciales sin secretos, sus tokens),
 *   - crear apps y bases de datos efímeras, y crear workspaces,
 *   - tocar, desplegar, vaciar, purgar y leer los logs de las apps efímeras,
 *   - preparar, probar, borrar (DROP) y quitar las bases de datos efímeras,
 *   - borrar sus propios tokens (logout).
 * Todo lo demás se rechaza: lo que no está en la lista está prohibido.
 */
class TokenScope
{
    public const FULL = null;
    public const EPHEMERAL = 'ephemeral';
    public const ALL = [self::EPHEMERAL];

    public function __construct(private \PDO $pdo) {}

    /** Un alcance válido para guardar: null (completo) o uno de ALL. */
    public static function normalize($value): ?string
    {
        $value = trim((string)($value ?? ''));
        if ($value === '' || $value === 'full') {
            return self::FULL;
        }
        if (!in_array($value, self::ALL, true)) {
            throw new InvalidArgumentException("Alcance de token no válido: {$value}");
        }
        return $value;
    }

    /** null si la petición está permitida; si no, el motivo. */
    public function deny(ServerRequestInterface $request, ?string $scope): ?string
    {
        if ($scope === self::FULL) {
            return null;
        }
        $method = strtoupper($request->getMethod());
        if (!preg_match('#/api/(.*)$#', $request->getUri()->getPath(), $m)) {
            return 'Un token efímero solo puede usar la API';
        }
        $path = rtrim($m[1], '/');
        $allowed = $this->ephemeral($method, $path, $request);
        return $allowed ? null : "Un token efímero no puede hacer {$method} /api/{$path}";
    }

    private function ephemeral(string $method, string $path, ServerRequestInterface $request): bool
    {
        // Listados y lecturas sin secretos
        if ($method === 'GET' && in_array($path, ['apps', 'databases', 'workspaces', 'git-credentials', 'auth/tokens'], true)) {
            return true;
        }
        if ($method === 'GET' && preg_match('#^databases/(\d+)$#', $path)) {
            return true;
        }
        if ($method === 'DELETE' && preg_match('#^auth/tokens/\d+$#', $path)) {
            return true;   // AuthController solo deja borrar los propios
        }
        if ($method === 'POST' && $path === 'workspaces') {
            return true;   // push crea los niveles de workspace que falten
        }

        // Altas: solo efímeras
        if ($method === 'POST' && $path === 'databases') {
            return self::flag($this->body($request)['ephemeral'] ?? false);
        }
        if ($method === 'POST' && $path === 'apps') {
            $body = $this->body($request);
            return self::flag($body['ephemeral'] ?? false) && $this->onlyEphemeralDatabase($body);
        }

        // Apps efímeras
        if (preg_match('#^apps/(\d+)(?:/(logs|deploy|clean|purge))?$#', $path, $m)) {
            $action = $m[2] ?? '';
            $ok = match (true) {
                $action === '' => in_array($method, ['GET', 'PUT', 'DELETE'], true),
                $action === 'logs' => $method === 'GET',
                default => $method === 'POST',
            };
            if ($ok && $method === 'PUT' && !$this->onlyEphemeralDatabase($this->body($request))) {
                return false;
            }
            return $ok && $this->isEphemeral('apps', (int)$m[1]);
        }

        // Bases de datos efímeras
        if (preg_match('#^databases/(\d+)(?:/(test|setup|drop))?$#', $path, $m)) {
            $action = $m[2] ?? '';
            $ok = $action === '' ? in_array($method, ['PUT', 'DELETE'], true) : $method === 'POST';
            return $ok && $this->isEphemeral('databases', (int)$m[1]);
        }

        return false;
    }

    /** Una app efímera solo puede usar una base de datos efímera (si no, recibiría sus credenciales). */
    private function onlyEphemeralDatabase(array $body): bool
    {
        $id = $body['database_id'] ?? null;
        return $id === null || $id === '' || (ctype_digit((string)$id) && $this->isEphemeral('databases', (int)$id));
    }

    private function isEphemeral(string $table, int $id): bool
    {
        $stmt = $this->pdo->prepare("SELECT ephemeral FROM {$table} WHERE id = ?");
        $stmt->execute([$id]);
        return (int)$stmt->fetchColumn() === 1;
    }

    /** El cuerpo de la petición (este middleware corre antes del de Slim que lo interpreta). */
    private function body(ServerRequestInterface $request): array
    {
        $parsed = $request->getParsedBody();
        if (is_array($parsed)) {
            return $parsed;
        }
        $stream = $request->getBody();
        $raw = (string)$stream;
        if ($stream->isSeekable()) {
            $stream->rewind();
        }
        if (str_contains($request->getHeaderLine('Content-Type'), 'json')) {
            $data = json_decode($raw, true);
            return is_array($data) ? $data : [];
        }
        parse_str($raw, $data);
        return $data;
    }

    private static function flag($value): bool
    {
        return filter_var($value, FILTER_VALIDATE_BOOLEAN);
    }
}
