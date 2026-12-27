import { execFileSync } from 'node:child_process';
import fs from 'node:fs';
import path from 'node:path';
import type { Command } from 'commander';
import { McpServer } from '@modelcontextprotocol/sdk/server/mcp.js';
import { StdioServerTransport } from '@modelcontextprotocol/sdk/server/stdio.js';
import { z } from 'zod';
import { clientFromProfile } from '../client.js';
import { fromJson, fromYaml, toYaml, type AppDescriptor } from '../descriptor.js';
import {
  DB_TYPES,
  GIT_PROVIDERS,
  createDatabase,
  deployApp,
  listDatabases,
  purgeApp,
  getAppDescriptor,
  getDeployLogs,
  listApps,
  listCredentials,
  pushDescriptor,
  saveCredential,
  testCredential,
} from '../api.js';

const USAGE = `# swarm CLI — chuleta

## Sesión
swarm login -h <url> [--profile <nombre>]   # login con Google (aprobación en navegador)
swarm login -h <url> --scope ephemeral --profile ci   # token restringido a apps/bases efímeras (CI)
swarm logout [--profile <nombre>]
Variables: SWARM_SERVER, SWARM_TOKEN, SWARM_PROFILE

## Credenciales Git (token de GitHub)
swarm credentials add <nombre> --from-gh            # toma el token de "gh auth token"
echo "$TOKEN" | swarm credentials add <nombre> --token-stdin [-u usuario]
swarm credentials add <nombre>                      # pide el token sin mostrarlo
  -p github|gitlab|bitbucket|custom (por defecto github); repetir con el mismo nombre rota el token
swarm credentials list | test <nombre> | delete <nombre>

## Aplicaciones
swarm apps list [--json]
swarm apps pull <app> [-o fichero|-] [--format yaml|json]
swarm apps push <fichero> [--dry-run] [--create-only|--update-only]
swarm apps deploy <app>
swarm apps logs <app> [-n N]
swarm apps push <fichero> --name N --hostname H --database D --ephemeral   # entorno de prueba
swarm apps clean <app> [-y]  |  swarm apps delete <app> [-y]
swarm apps delete <app> --purge [-y]   # solo efímeras: carpeta + app + su base efímera (DROP)
swarm webhook <app> [--create]   # webhook de GitHub para desplegar al hacer push
swarm ci setup <app> [--print]   # GitHub Action de despliegue con condiciones previas

## Bases de datos
swarm db list [--json]
swarm db create <nombre> [-t mariadb|pgsql] [--ephemeral] [--db-name x] [--user x] [--password-stdin] [--no-setup]
  → registra y crea base + usuario; contraseña aleatoria si no se da (llega a la app con %DB_PASS%)
swarm db drop <nombre> [-y] [--keep-record]   # DROP de base y usuario; por API solo efímeras

## Entorno de prueba efímero (preparar → probar → borrar)
swarm db create test-pr123 --ephemeral
swarm apps push app.swarm.yaml --name test-pr123 --hostname <aleatorio>.<dominio> \
  --database test-pr123 --ephemeral
swarm apps deploy test-pr123
<pruebas contra https://<aleatorio>.<dominio>>
swarm apps delete test-pr123 --purge -y
- ephemeral solo se fija al crear; el hostname tiene que ser nuevo (no puede existir su carpeta).
- Base efímera: su base y su usuario tienen que ser nuevos en el servidor, y no se pueden renombrar.
- Token --scope ephemeral: lee listados y solo crea/modifica/despliega/purga recursos efímeros.

## Descriptor (<app>.swarm.yaml)
version: "1"
app:
  name: mi-app                    # clave: push crea o actualiza por nombre
  repository: https://github.com/org/mi-app.git
  hostname: mi-app.example.com    # el directorio lo calcula el servidor a partir del hostname
  directory: /var/www/mi-app      # informativo (lo devuelve pull)
  workspace: personal/apps        # opcional, se crea si no existe
  branch: main                    # opcional: rama a desplegar (por defecto la del repo)
  auto_deploy: true               # desplegar al hacer push a esa rama (webhook de GitHub)
  git_credential: github-personal # nombre de "swarm credentials list"
  database: mi-app-db             # opcional: nombre de "swarm db list" (o database_id: 3)
  ephemeral: true                 # opcional, solo al crear: entorno de prueba purgable
  log:    { type: mono-json, path: var/log/app.log }
  traces: { type: otel-json, path: var/traces }
  cron:   { path: cron.php, period: "*/5 * * * *" }
  build:  { output: dist }        # solo proyectos npm; si se omite, autodetecta
  config_maps:                    # fichero → contenido, se escribe antes y después del build
    .env: |
      APP_ENV=%APP_ENV%
      APP_URL=%APP_URL%
      DB_HOST=%DB_HOST%
  proxy:                          # opcional: rutas del dominio que Apache reenvía a un backend
    - path: /api                  # mi-app.example.com/api/x → https://api.example.com/x
      target: https://api.example.com   # fijo; http(s)://host[:puerto][/ruta]
      strip_prefix: true          # por defecto true; false → https://api.example.com/api/x
      websocket: false            # por defecto false; true → también upgrades websocket
Plantillas: %APP_NAME% %APP_URL% %APP_ENV% %DB_HOST% %DB_PORT% %DB_NAME% %DB_USER% %DB_PASS% %DB_TYPE%

## Proxy (SPA y API en el mismo origen)
- Se escribe al principio de public/.htaccess (bloque swarm-proxy), antes del fallback de la SPA.
  Si la app no trae .htaccess y hay index.html, se añade también el fallback.
- El backend puede dejar CORS cerrado: el navegador solo ve el dominio de la app.
- Servidor: mod_rewrite, mod_headers, mod_proxy, mod_proxy_http (+ mod_proxy_wstunnel);
  en el virtual host, SSLProxyEngine On (destinos https) y AllowOverride FileInfo.
- No proxifiques el proveedor OIDC: su issuer debe seguir siendo su propio dominio.

## Cómo se construye al desplegar (según la raíz del repo, en este orden)
composer.json  → composer install --no-dev
angular.json   → npm install + ng build --configuration=production → public/
package.json   → npm ci (o npm install) + npm run build → public/
otro           → solo se clona el repo
Solo sitios estáticos: no se arranca ningún proceso Node.

## Despliegue automático (webhook de GitHub)
1. En el .env del servidor: GITHUB_WEBHOOK_SECRET=<secreto largo>
2. En el descriptor: branch: main   auto_deploy: true    → swarm apps push
3. swarm webhook <app> --create   # crea/actualiza el webhook con gh y verifica el ping
   (sin --create solo muestra la URL y el comando gh)
Cada push a la rama despliega en segundo plano; resultado en swarm apps logs <app>.
Solo despliega apps con auto_deploy: true cuyo repo y rama coincidan con el push.

## Despliegue desde GitHub Actions (con condiciones previas)
cd <checkout del repo> && swarm ci setup <app>
  → secreto SWARM_DEPLOY_TOKEN en GitHub (gh) + .github/workflows/swarm-deploy-<app>.yml
  → añade tus condiciones en el job deploy (needs: [test], environment...) y haz push
swarm ci token <app>        # token del repo (también en el formulario de la app)
El token se deriva del repo y del secreto del servidor: solo despliega apps de ese repo.
Despliega el commit exacto del workflow; si la app tiene auto_deploy, desactívalo.

## Proyectos npm / TypeScript (Vite, React, Vue, Svelte, Astro estático...)
- Requiere el script "build" en package.json; se instalan también devDependencies.
- Carpeta publicada: build.output o, si no se indica, la primera con index.html entre
  dist, build, out, dist/browser, dist/*/ y dist/*/browser.
- public/ se vacía en cada despliegue (lo versionado en git se conserva).
- Variables de build (VITE_*, etc.): ponlas en config_maps → .env (ya existe al compilar).
- Si el build falla, el despliegue queda como fallido: swarm apps logs <app>.
Ejemplo mínimo:
  version: "1"
  app:
    name: mi-spa
    repository: https://github.com/org/mi-spa.git
    hostname: mi-spa.example.com
    git_credential: github-personal
    build: { output: dist }
    config_maps:
      .env: |
        VITE_API_URL=https://api.example.com

## MCP
swarm mcp                 # servidor MCP por stdio
swarm mcp config          # muestra cómo registrarlo (Claude Code, Claude Desktop, VS Code)
`;

function text(value: unknown) {
  const body = typeof value === 'string' ? value : JSON.stringify(value, null, 2);
  return { content: [{ type: 'text' as const, text: body }] };
}

function errorResult(err: unknown) {
  const msg = err instanceof Error ? err.message : String(err);
  return { content: [{ type: 'text' as const, text: `Error: ${msg}` }], isError: true };
}

/** Wraps a handler so API errors come back as tool errors instead of crashing the server. */
function safe<A>(fn: (args: A) => Promise<ReturnType<typeof text>>) {
  return async (args: A) => {
    try {
      return await fn(args);
    } catch (err) {
      return errorResult(err);
    }
  };
}

function buildServer(host?: string): McpServer {
  // A fresh client per call, so a later "swarm login" is picked up without restarting.
  const client = () => clientFromProfile(host, false);

  const server = new McpServer(
    { name: 'swarm', version: '1.0.0' },
    { instructions: 'Gestiona aplicaciones y credenciales Git de Swarm Dashboard. Llama a swarm_usage para ver la chuleta del CLI y el formato del descriptor.' },
  );

  server.registerTool('swarm_usage', {
    title: 'Chuleta del CLI swarm',
    description: 'Devuelve los comandos del CLI swarm y el formato del descriptor de aplicación (*.swarm.yaml).',
    annotations: { readOnlyHint: true },
  }, async () => text(USAGE));

  server.registerResource('usage', 'swarm://usage', {
    title: 'Chuleta del CLI swarm',
    mimeType: 'text/markdown',
  }, async (uri) => ({ contents: [{ uri: uri.href, mimeType: 'text/markdown', text: USAGE }] }));

  server.registerTool('apps_list', {
    title: 'Listar aplicaciones',
    description: 'Lista las aplicaciones registradas con su id, nombre, hostname, estado y último despliegue.',
    annotations: { readOnlyHint: true },
  }, safe(async () => {
    const apps = await listApps(client());
    return text(apps.map((a) => ({
      id: a.id, name: a.name, hostname: a.hostname, status: a.status,
      workspace: a.workspace_name, last_deployment: a.last_deployment,
    })));
  }));

  server.registerTool('app_get', {
    title: 'Obtener descriptor de una app',
    description: 'Devuelve el descriptor de una aplicación en YAML (o JSON), listo para editar y volver a enviar con app_push.',
    inputSchema: {
      app: z.string().describe('Nombre o id de la aplicación'),
      format: z.enum(['yaml', 'json']).default('yaml'),
    },
    annotations: { readOnlyHint: true },
  }, safe(async ({ app, format }) => {
    const d = await getAppDescriptor(client(), app);
    return text(format === 'json' ? JSON.stringify(d, null, 2) : toYaml(d));
  }));

  server.registerTool('app_push', {
    title: 'Registrar o actualizar una app',
    description:
      'Crea la aplicación si no existe (por app.name) o la actualiza. Acepta el descriptor en YAML/JSON (descriptor) ' +
      'o la ruta a un fichero *.swarm.yaml (file). Usa dry_run para ver la petición sin aplicarla. Formato: ver swarm_usage.',
    inputSchema: {
      descriptor: z.string().optional().describe('Contenido del descriptor en YAML o JSON'),
      file: z.string().optional().describe('Ruta a un fichero descriptor (.yaml/.yml/.json)'),
      dry_run: z.boolean().default(false),
      create_only: z.boolean().default(false).describe('Fallar si la app ya existe'),
      update_only: z.boolean().default(false).describe('Fallar si la app no existe'),
    },
    annotations: { destructiveHint: false, idempotentHint: true },
  }, safe(async ({ descriptor, file, dry_run, create_only, update_only }) => {
    let content: string;
    let isJson: boolean;
    if (file) {
      const abs = path.resolve(file);
      content = fs.readFileSync(abs, 'utf8');
      isJson = abs.endsWith('.json');
    } else if (descriptor) {
      content = descriptor;
      isJson = descriptor.trimStart().startsWith('{');
    } else {
      throw new Error('Indica "descriptor" o "file"');
    }
    const parsed: AppDescriptor = isJson ? fromJson(content) : fromYaml(content);
    const log: string[] = [];
    const result = await pushDescriptor(
      client(), parsed,
      { dryRun: dry_run, createOnly: create_only, updateOnly: update_only },
      (m) => log.push(m),
    );
    return text({ ...result, app: parsed.app?.name, log });
  }));

  server.registerTool('app_deploy', {
    title: 'Desplegar una app',
    description: 'Lanza el despliegue de una aplicación y devuelve el resultado y sus logs.',
    inputSchema: { app: z.string().describe('Nombre o id de la aplicación') },
    annotations: { destructiveHint: false, idempotentHint: false, openWorldHint: true },
  }, safe(async ({ app }) => {
    const r = await deployApp(client(), app);
    return { ...text(r), isError: !r.success };
  }));

  server.registerTool('app_logs', {
    title: 'Logs de despliegue',
    description: 'Devuelve los logs de los últimos despliegues de una aplicación.',
    inputSchema: {
      app: z.string().describe('Nombre o id de la aplicación'),
      last: z.number().int().min(1).max(20).default(1).describe('Número de despliegues'),
    },
    annotations: { readOnlyHint: true },
  }, safe(async ({ app, last }) => text(await getDeployLogs(client(), app, last))));

  server.registerTool('app_purge', {
    title: 'Purgar entorno efímero',
    description:
      'Borra una app efímera: su carpeta, su base de datos si también es efímera y no la usa otra app ' +
      '(DROP de la base y del usuario, con todos sus datos) y la app. El servidor rechaza apps no efímeras.',
    inputSchema: { app: z.string().describe('Nombre o id de la aplicación efímera') },
    annotations: { destructiveHint: true },
  }, safe(async ({ app }) => text(await purgeApp(client(), app))));

  server.registerTool('db_list', {
    title: 'Listar bases de datos',
    description: 'Lista las bases de datos registradas (nombre, tipo, base, usuario, estado, efímera). Nunca devuelve la contraseña.',
    annotations: { readOnlyHint: true },
  }, safe(async () => text(await listDatabases(client()))));

  server.registerTool('db_create', {
    title: 'Crear base de datos',
    description:
      'Registra una base de datos y la crea en el servidor (base + usuario con permisos), con contraseña aleatoria. ' +
      'Para entornos de prueba usa ephemeral: true y asóciala a la app con database: <nombre> en el descriptor.',
    inputSchema: {
      name: z.string().describe('Nombre en el dashboard; de él se derivan la base y el usuario'),
      type: z.enum(DB_TYPES).default('mariadb'),
      ephemeral: z.boolean().default(false).describe('Se borra al purgar la app'),
    },
  }, safe(async ({ name, type, ephemeral }) => text(await createDatabase(client(), { name, type, ephemeral }))));

  server.registerTool('credentials_list', {
    title: 'Listar credenciales Git',
    description: 'Lista las credenciales Git registradas (nombre, proveedor, usuario). Nunca devuelve el token.',
    annotations: { readOnlyHint: true },
  }, safe(async () => text(await listCredentials(client()))));

  server.registerTool('credential_add', {
    title: 'Registrar token Git (GitHub)',
    description:
      'Registra un token Git en el servidor, o rota el token si ya existe una credencial con ese nombre. ' +
      'Por seguridad el token no se pasa como argumento: se lee de "gh auth token" (source=gh) o de una ' +
      'variable de entorno del servidor MCP (source=env, por defecto GITHUB_TOKEN). Verifica el token tras guardarlo.',
    inputSchema: {
      name: z.string().describe('Nombre de la credencial, p. ej. github-personal'),
      source: z.enum(['gh', 'env']).default('gh'),
      env_var: z.string().default('GITHUB_TOKEN').describe('Variable de entorno si source=env'),
      provider: z.enum(GIT_PROVIDERS).default('github'),
      username: z.string().optional(),
      description: z.string().optional(),
    },
    annotations: { destructiveHint: false, idempotentHint: true, openWorldHint: true },
  }, safe(async ({ name, source, env_var, provider, username, description }) => {
    let token: string;
    if (source === 'gh') {
      try {
        token = execFileSync('gh', ['auth', 'token'], { encoding: 'utf8', stdio: ['ignore', 'pipe', 'pipe'] }).trim();
      } catch {
        throw new Error('No se pudo ejecutar "gh auth token". Pide al usuario que haga "gh auth login" o usa source=env.');
      }
    } else {
      token = process.env[env_var] ?? '';
      if (!token) throw new Error(`La variable ${env_var} no está definida en el entorno del servidor MCP.`);
    }
    const c = client();
    const saved = await saveCredential(c, { name, provider, token, username, description });
    const test = await testCredential(c, saved.id);
    return text({ ...saved, name, test, usage: `En el descriptor: git_credential: ${name}` });
  }));

  server.registerTool('credential_test', {
    title: 'Verificar credencial Git',
    description: 'Comprueba contra el proveedor (GitHub/GitLab/Bitbucket) que el token de una credencial es válido.',
    inputSchema: { credential: z.string().describe('Nombre o id de la credencial') },
    annotations: { readOnlyHint: true, openWorldHint: true },
  }, safe(async ({ credential }) => {
    const r = await testCredential(client(), credential);
    return { ...text(r), isError: !r.success };
  }));

  server.registerPrompt('register_app', {
    title: 'Registrar una aplicación',
    description: 'Guía para dar de alta una app: credencial GitHub, descriptor y despliegue.',
    argsSchema: { repository: z.string().describe('URL del repositorio Git') },
  }, ({ repository }) => ({
    messages: [{
      role: 'user',
      content: {
        type: 'text',
        text:
          `Quiero registrar en Swarm Dashboard la app del repositorio ${repository}.\n` +
          '1. Revisa con credentials_list si hay una credencial GitHub adecuada; si no, regístrala con credential_add (source=gh).\n' +
          '2. Prepara el descriptor (formato en swarm_usage) preguntándome hostname, directorio y workspace que falten.\n' +
          '3. Ejecuta app_push con dry_run=true, enséñame el resultado y, si lo confirmo, sin dry_run.\n' +
          '4. Pregúntame antes de lanzar app_deploy.',
      },
    }],
  }));

  return server;
}

function printConfig(): void {
  const cmd = 'swarm';
  console.log(`# Claude Code
claude mcp add swarm -- ${cmd} mcp
#   con otro perfil:  claude mcp add swarm-prod -e SWARM_PROFILE=prod -- ${cmd} mcp

# Claude Desktop (claude_desktop_config.json) / Cursor (.cursor/mcp.json)
{
  "mcpServers": {
    "swarm": { "command": "${cmd}", "args": ["mcp"] }
  }
}

# VS Code (.vscode/mcp.json)
{
  "servers": {
    "swarm": { "type": "stdio", "command": "${cmd}", "args": ["mcp"] }
  }
}

# Sin instalar globalmente: usa "command": "npx", "args": ["-y", "@swarm/cli", "mcp"]
# Requiere haber hecho antes: swarm login -h <url>`);
}

export function registerMcp(program: Command): void {
  const mcp = program
    .command('mcp')
    .description('Servidor MCP (stdio) para usar swarm desde Claude u otros asistentes')
    .option('-h, --host <url>', 'URL del servidor (sobrescribe el perfil)')
    .option('--profile <name>', 'Perfil a usar')
    .action(async (opts: { host?: string; profile?: string }) => {
      if (opts.profile) process.env['SWARM_PROFILE'] = opts.profile;
      const server = buildServer(opts.host);
      await server.connect(new StdioServerTransport());
      console.error('swarm MCP server escuchando por stdio');
    });

  mcp
    .command('config')
    .description('Mostrar cómo registrar el servidor MCP en Claude Code, Claude Desktop o VS Code')
    .action(printConfig);

  mcp
    .command('install')
    .description('Registrar el servidor MCP en Claude Code (ejecuta "claude mcp add")')
    .option('--scope <scope>', 'local | user | project', 'user')
    .option('--profile <name>', 'Perfil a usar por el servidor MCP')
    .action((opts: { scope: string; profile?: string }) => {
      const args = ['mcp', 'add', '--scope', opts.scope];
      if (opts.profile) args.push('-e', `SWARM_PROFILE=${opts.profile}`);
      args.push(opts.profile ? `swarm-${opts.profile}` : 'swarm', '--', 'swarm', 'mcp');
      try {
        execFileSync('claude', args, { stdio: 'inherit' });
      } catch {
        console.error('No se pudo ejecutar "claude". Configúralo a mano:\n');
        printConfig();
        process.exit(1);
      }
    });
}

export { USAGE };
