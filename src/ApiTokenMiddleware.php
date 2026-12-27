<?php

use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\MiddlewareInterface;
use Psr\Http\Server\RequestHandlerInterface;
use Slim\Psr7\Response;

require_once __DIR__ . '/TokenScope.php';

class ApiTokenMiddleware implements MiddlewareInterface
{
    private TokenScope $scopes;

    public function __construct(private \PDO $pdo)
    {
        $this->scopes = new TokenScope($pdo);
    }

    public function process(ServerRequestInterface $request, RequestHandlerInterface $handler): ResponseInterface
    {
        $authorization = $request->getHeaderLine('Authorization');

        if (!str_starts_with($authorization, 'Bearer ')) {
            return $handler->handle($request);
        }
        // /api/ci/* usa tokens de despliegue por repositorio (swd_...), validados en CiController
        if (str_contains($request->getUri()->getPath(), '/api/ci/')) {
            return $handler->handle($request);
        }

        $token = substr($authorization, 7);
        $row = $this->findToken($token);

        if ($row === null) {
            return $this->unauthorized('Token inválido');
        }

        if ($row['expires_at'] !== null && $row['expires_at'] < date('Y-m-d H:i:s')) {
            return $this->unauthorized('Token expirado');
        }

        $denied = $this->scopes->deny($request, $row['scope'] ?? null);
        if ($denied !== null) {
            return $this->unauthorized($denied, 403);
        }

        $request = $request->withAttribute('api_user', [
            'email' => $row['email'],
            'name'  => $row['name'],
            'token_id' => $row['id'],
            'scope' => $row['scope'] ?? null,
        ]);

        return $handler->handle($request);
    }

    private function findToken(string $token): ?array
    {
        $stmt = $this->pdo->prepare(
            'SELECT id, email, name, expires_at, scope FROM api_tokens WHERE token = :token LIMIT 1'
        );
        $stmt->execute(['token' => $token]);
        $row = $stmt->fetch(\PDO::FETCH_ASSOC);
        return $row ?: null;
    }

    private function unauthorized(string $message, int $status = 401): ResponseInterface
    {
        $response = new Response();
        $response->getBody()->write(json_encode(['error' => $message]));
        return $response
            ->withHeader('Content-Type', 'application/json')
            ->withStatus($status);
    }
}
