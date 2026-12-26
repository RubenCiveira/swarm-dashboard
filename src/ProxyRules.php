<?php

/**
 * Reglas de proxy de una app: rutas de su dominio que Apache reenvía a un backend.
 *
 * Sirven para que una SPA hable con su API en el mismo origen (app.dominio/api/... en lugar de
 * api.dominio/...): el backend puede dejar CORS cerrado y las cookies pueden ser SameSite=Strict.
 *
 * Se publican como un bloque del public/.htaccess de la app. El destino de cada regla es fijo y
 * se valida al guardar: nada de la petición llega al host de destino, así que no hay proxy abierto.
 *
 * Requisitos del servidor (no se pueden poner en un .htaccess): mod_rewrite, mod_headers,
 * mod_proxy y mod_proxy_http (mod_proxy_wstunnel si alguna regla lleva websocket), y en el
 * virtual host "SSLProxyEngine On" para destinos https y "AllowOverride FileInfo".
 */
class ProxyRules
{
    public const BEGIN = '# BEGIN swarm-proxy';
    public const END = '# END swarm-proxy';
    public const FALLBACK_BEGIN = '# BEGIN swarm-spa-fallback';
    public const FALLBACK_END = '# END swarm-spa-fallback';

    private const MAX_RULES = 20;
    private const SEGMENT = '[A-Za-z0-9_~-][A-Za-z0-9._~-]*';

    /**
     * Valida y normaliza las reglas: [] si no hay ninguna.
     *
     * @param mixed $value lista de reglas, su JSON, o vacío
     * @return list<array{path: string, target: string, strip_prefix: bool, websocket: bool}>
     * @throws InvalidArgumentException con un mensaje para el usuario si alguna no es válida
     */
    public static function normalize($value, ?string $hostname = null): array
    {
        if ($value === null || $value === '' || $value === []) {
            return [];
        }
        if (is_string($value)) {
            $value = json_decode($value, true);
            if (!is_array($value)) {
                throw new InvalidArgumentException('Las reglas de proxy no son un JSON válido');
            }
        }
        if (!is_array($value) || !array_is_list($value)) {
            throw new InvalidArgumentException('Las reglas de proxy deben ser una lista');
        }
        if (count($value) > self::MAX_RULES) {
            throw new InvalidArgumentException('Como mucho ' . self::MAX_RULES . ' reglas de proxy');
        }

        $rules = [];
        foreach ($value as $i => $rule) {
            $n = $i + 1;
            if (!is_array($rule)) {
                throw new InvalidArgumentException("Regla de proxy {$n}: debe ser un objeto con path y target");
            }
            $path = rtrim(trim((string)($rule['path'] ?? '')), '/');
            if (!preg_match('#^(/' . self::SEGMENT . ')+$#', $path)) {
                throw new InvalidArgumentException(
                    "Regla de proxy {$n}: path \"{$path}\" no válido (p. ej. /api; letras, números, . _ ~ -, sin segmentos . o ..)"
                );
            }
            $target = rtrim(trim((string)($rule['target'] ?? '')), '/');
            if (!preg_match('#^https?://[A-Za-z0-9]([A-Za-z0-9.-]*[A-Za-z0-9])?(:[0-9]{1,5})?(/' . self::SEGMENT . ')*$#', $target)) {
                throw new InvalidArgumentException(
                    "Regla de proxy {$n}: target \"{$target}\" no válido (http(s)://host[:puerto][/ruta], sin query ni credenciales)"
                );
            }
            $targetHost = strtolower((string)parse_url($target, PHP_URL_HOST));
            if ($hostname !== null && $targetHost === strtolower(trim($hostname))) {
                throw new InvalidArgumentException("Regla de proxy {$n}: el target no puede ser el propio hostname de la app");
            }
            foreach ($rules as $other) {
                if (self::overlaps($path, $other['path'])) {
                    throw new InvalidArgumentException("Reglas de proxy: \"{$path}\" se solapa con \"{$other['path']}\"");
                }
            }
            $rules[] = [
                'path' => $path,
                'target' => $target,
                'strip_prefix' => self::flag($rule['strip_prefix'] ?? true),
                'websocket' => self::flag($rule['websocket'] ?? false),
            ];
        }
        return $rules;
    }

    /** JSON para guardar, o null si no hay reglas. */
    public static function toJson(array $rules): ?string
    {
        return $rules === [] ? null : json_encode($rules, JSON_UNESCAPED_SLASHES);
    }

    /**
     * El public/.htaccess con las reglas: el bloque del proxy va al principio, para que ninguna
     * regla de la app (el fallback de la SPA, el front controller de PHP) se lo coma.
     *
     * Sin .htaccess previo se añade el fallback de la SPA si hay index.html. Sin reglas, se quitan
     * los bloques de swarm y queda lo de la app; null si no queda nada (no hace falta el fichero).
     */
    public static function applyToHtaccess(?string $existing, array $rules, bool $hasIndexHtml): ?string
    {
        $content = self::removeBlock((string)$existing, self::BEGIN, self::END);
        $hadOwnContent = trim(self::removeBlock($content, self::FALLBACK_BEGIN, self::FALLBACK_END)) !== '';
        if ($rules === []) {
            $content = $hadOwnContent ? self::removeBlock($content, self::FALLBACK_BEGIN, self::FALLBACK_END) : '';
            return trim($content) === '' ? null : ltrim($content);
        }
        if (!$hadOwnContent) {
            $content = $hasIndexHtml ? self::renderFallback() : '';
        }
        return self::renderBlock($rules) . ($content === '' ? '' : "\n" . ltrim($content));
    }

    /** El bloque de .htaccess con las reglas. */
    public static function renderBlock(array $rules): string
    {
        $lines = [
            self::BEGIN,
            '# Generado por swarm-dashboard a partir de "proxy" en el descriptor: no editar a mano.',
            '# Requiere mod_rewrite, mod_headers, mod_proxy, mod_proxy_http; en el virtual host,',
            '# SSLProxyEngine On (destinos https) y AllowOverride FileInfo.',
            'RewriteEngine On',
        ];
        foreach ($rules as $rule) {
            $lines = array_merge($lines, self::renderRule($rule));
        }
        $lines[] = self::END;
        return implode("\n", $lines) . "\n";
    }

    private static function renderRule(array $rule): array
    {
        $public = $rule['path'];                                   // /api
        $local = preg_quote(substr($public, 1), '#');              // api (relativo a public/)
        $raw = preg_quote($public, '#');
        // Lo que ve el backend como raíz de esta ruta
        $backend = $rule['strip_prefix'] ? $rule['target'] : $rule['target'] . $public;
        $wsBackend = preg_replace('#^http#', 'ws', $backend);

        // El resto del path se toma de la línea de petición tal cual llegó (sin decodificar, para
        // no romper %2F ni espacios codificados). La regla además exige que el path normalizado
        // por Apache esté bajo la ruta, y se rechazan segmentos . y .. (también codificados),
        // para no salir de la ruta del destino.
        $noDotSegments = 'RewriteCond %{THE_REQUEST} !^\S+\s[^?\s]*(/|%2f)(\.|%2e){1,2}(/|%2f|\?|\s) [NC]';
        $capture = 'RewriteCond %{THE_REQUEST} ^\S+\s' . $raw . '(?:/([^?\s]*))?(?:\?\S*)?\s';
        $match = '^' . $local . '(?:/|$)';

        $lines = ['', "# {$public} → {$backend}" . ($rule['strip_prefix'] ? '' : ' (sin quitar el prefijo)')];
        if ($rule['websocket']) {
            $lines[] = 'RewriteCond %{HTTP:Upgrade} =websocket [NC]';
            $lines[] = $noDotSegments;
            $lines[] = $capture;
            $lines[] = "RewriteRule {$match} {$wsBackend}/%1 [P,L,NE]";
        }
        $lines[] = $noDotSegments;
        $lines[] = $capture;
        $lines[] = "RewriteRule {$match} {$backend}/%1 [P,L,NE]";
        $lines[] = "<If \"%{REQUEST_URI} =~ m#^{$raw}(/|\$)#\">";
        $lines[] = '    # Cabeceras de reenvío: fuera las que manda el cliente (mod_proxy pone X-Forwarded-For/Host/Server)';
        $lines[] = '    RequestHeader unset Forwarded';
        $lines[] = '    RequestHeader unset X-Forwarded-For';
        $lines[] = '    RequestHeader unset X-Forwarded-Host';
        $lines[] = '    RequestHeader unset X-Forwarded-Server';
        $lines[] = '    RequestHeader unset X-Forwarded-Port';
        $lines[] = '    RequestHeader set X-Forwarded-Proto "expr=%{REQUEST_SCHEME}"';
        $lines[] = '    # Redirecciones y cookies del backend, de vuelta al dominio de la app';
        $lines[] = '    Header edit Location "^' . preg_quote($backend, '#') . '(?=/|$)" "' . $public . '"';
        $lines[] = '    Header edit* Set-Cookie "(?i);\s*Domain=[^;]*" ""';
        $lines[] = '</If>';
        return $lines;
    }

    private static function renderFallback(): string
    {
        return implode("\n", [
            self::FALLBACK_BEGIN,
            '# SPA: lo que no es un fichero ni una carpeta lo resuelve index.html',
            'RewriteEngine On',
            'RewriteCond %{REQUEST_FILENAME} !-f',
            'RewriteCond %{REQUEST_FILENAME} !-d',
            'RewriteRule ^ index.html [L]',
            self::FALLBACK_END,
        ]) . "\n";
    }

    private static function removeBlock(string $content, string $begin, string $end): string
    {
        $pattern = '#^' . preg_quote($begin, '#') . '\R.*?^' . preg_quote($end, '#') . '\R?#ms';
        return preg_replace($pattern, '', $content);
    }

    /** Una ruta es prefijo de la otra (por segmentos). */
    private static function overlaps(string $a, string $b): bool
    {
        return $a === $b || str_starts_with($a, $b . '/') || str_starts_with($b, $a . '/');
    }

    private static function flag($value): bool
    {
        return filter_var($value, FILTER_VALIDATE_BOOLEAN);
    }
}
