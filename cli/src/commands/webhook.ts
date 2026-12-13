import { execFileSync } from 'node:child_process';
import type { Command } from 'commander';
import chalk from 'chalk';
import { clientFromProfile } from '../client.js';
import { resolveProfile } from '../config.js';
import { getAppDescriptor } from '../api.js';
import { promptHidden, readStdin } from '../prompt.js';

/** "https://github.com/Org/Repo.git" | "git@github.com:org/repo.git" → "Org/Repo" (solo GitHub). */
export function githubRepoSlug(repository: string): string | null {
  const m = repository.trim().match(/github\.com[:/]+([^/]+)\/([^/]+?)(?:\.git)?\/?$/i);
  return m ? `${m[1]}/${m[2]}` : null;
}

export function webhookUrl(server: string): string {
  return `${server.replace(/\/$/, '')}/api/webhooks/github`;
}

interface GhHook {
  id: number;
  active: boolean;
  events: string[];
  config: { url?: string; content_type?: string };
}

interface GhDelivery {
  event: string;
  status_code: number;
  status: string;
  delivered_at: string;
}

/** Runs "gh api"; the body goes through stdin so the secret never appears in the process list. */
function gh<T>(args: string[], body?: unknown): T {
  try {
    const out = execFileSync('gh', ['api', ...args, ...(body ? ['--input', '-'] : [])], {
      encoding: 'utf8',
      input: body ? JSON.stringify(body) : undefined,
      stdio: ['pipe', 'pipe', 'pipe'],
    });
    return (out.trim() ? JSON.parse(out) : null) as T;
  } catch (err: unknown) {
    const e = err as { code?: string; stderr?: string; stdout?: string };
    if (e.code === 'ENOENT') {
      throw new Error('No se encontró la CLI de GitHub (gh). Instálala y ejecuta "gh auth login".');
    }
    const detail = (e.stdout || e.stderr || String(err)).trim();
    if (/HTTP 404/.test(detail) || /"Not Found"/.test(detail)) {
      throw new Error('GitHub respondió 404: el repo no existe o tu usuario de gh no es administrador del repositorio.');
    }
    throw new Error(`gh api ${args.join(' ')}: ${detail}`);
  }
}

const sleep = (ms: number) => new Promise((r) => setTimeout(r, ms));

async function obtainSecret(opts: { secretStdin?: boolean }): Promise<string> {
  if (opts.secretStdin) return readStdin();
  if (process.env['GITHUB_WEBHOOK_SECRET']) return process.env['GITHUB_WEBHOOK_SECRET'];
  if (!process.stdin.isTTY) {
    throw new Error('Falta el secreto: exporta GITHUB_WEBHOOK_SECRET o usa --secret-stdin.');
  }
  return promptHidden('Secreto del webhook (GITHUB_WEBHOOK_SECRET del servidor, no se mostrará): ');
}

/**
 * Creates the webhook, or updates it if one already points to the same URL
 * (so running it again re-syncs secret and events instead of duplicating).
 */
async function ensureWebhook(slug: string, url: string, secret: string): Promise<{ action: 'creado' | 'actualizado'; id: number }> {
  const hooks = gh<GhHook[]>([`repos/${slug}/hooks?per_page=100`]) ?? [];
  const existing = hooks.find((h) => h.config?.url === url);
  const body = {
    active: true,
    events: ['push'],
    config: { url, content_type: 'json', secret, insecure_ssl: '0' },
  };

  if (existing) {
    gh<GhHook>(['-X', 'PATCH', `repos/${slug}/hooks/${existing.id}`], body);
    // PATCH doesn't trigger a ping: ask for one so the delivery check below has something to show
    gh<null>(['-X', 'POST', `repos/${slug}/hooks/${existing.id}/pings`]);
    return { action: 'actualizado', id: existing.id };
  }
  const created = gh<GhHook>(['-X', 'POST', `repos/${slug}/hooks`], { name: 'web', ...body });
  return { action: 'creado', id: created.id };
}

/** Waits for GitHub's ping delivery and returns it (null if it did not arrive in time). */
async function waitForPing(slug: string, hookId: number, since: number): Promise<GhDelivery | null> {
  for (let i = 0; i < 8; i++) {
    await sleep(1500);
    const deliveries = gh<GhDelivery[]>([`repos/${slug}/hooks/${hookId}/deliveries?per_page=5`]) ?? [];
    const ping = deliveries.find((d) => d.event === 'ping' && Date.parse(d.delivered_at) >= since - 5000);
    if (ping) return ping;
  }
  return null;
}

export function registerWebhook(program: Command): void {
  program
    .command('webhook [nombre-o-id]')
    .description('Configurar el despliegue automático con un webhook de GitHub')
    .option('-h, --host <url>', 'URL del servidor')
    .option('--create', 'Crear (o actualizar) el webhook en GitHub usando la CLI gh')
    .option('--secret-stdin', 'Con --create: leer el secreto desde stdin')
    .addHelpText('after', `
Ejemplos:
  $ swarm webhook mi-app                     # muestra URL, secreto y comando gh
  $ swarm webhook mi-app --create            # lo crea con gh (pide el secreto o usa $GITHUB_WEBHOOK_SECRET)
  $ ssh servidor 'grep ^GITHUB_WEBHOOK_SECRET= .../.env | cut -d= -f2' | swarm webhook mi-app --create --secret-stdin

Si ya existe un webhook con la misma URL se actualiza (secreto y eventos), no se duplica.`)
    .action(async (nameOrId: string | undefined, opts: { host?: string; create?: boolean; secretStdin?: boolean }) => {
      try {
        const profile = resolveProfile(opts.host);
        const url = webhookUrl(profile.server);

        let slug: string | null = null;
        if (nameOrId) {
          const d = await getAppDescriptor(clientFromProfile(opts.host), nameOrId);
          slug = githubRepoSlug(d.app.repository);
          const branch = d.app.branch ?? 'rama por defecto del repo';
          console.log(chalk.bold(`App "${d.app.name}"`) + chalk.dim(` · ${d.app.repository} · rama: ${branch}`));
          if (!slug) {
            throw new Error(`El repositorio "${d.app.repository}" no es de GitHub.`);
          }
          if (!d.app.auto_deploy) {
            console.log(chalk.yellow('⚠ auto_deploy está desactivado: el webhook no la desplegará.'));
            console.log(chalk.dim('  Actívalo con  auto_deploy: true  en el descriptor y swarm apps push.'));
          }
          console.log('');
        }

        if (/\/\/(localhost|127\.|10\.|192\.168\.)/.test(url)) {
          console.log(chalk.yellow('⚠ El servidor parece local: GitHub necesita poder acceder a esta URL desde internet.\n'));
        }

        if (opts.create) {
          if (!slug) throw new Error('Indica la app: swarm webhook <app> --create');
          const secret = await obtainSecret(opts);
          if (!secret) throw new Error('El secreto está vacío');

          const since = Date.now();
          const result = await ensureWebhook(slug, url, secret);
          console.log(chalk.green(`✓ Webhook ${result.action} en ${slug} (id: ${result.id}) → ${url}`));

          process.stdout.write(chalk.dim('  Esperando el ping de GitHub... '));
          const ping = await waitForPing(slug, result.id, since);
          if (!ping) {
            console.log(chalk.yellow('sin respuesta todavía'));
            console.log(chalk.dim(`  Revísalo en https://github.com/${slug}/settings/hooks/${result.id}`));
          } else if (ping.status_code === 200) {
            console.log(chalk.green('200 OK: el servidor acepta la firma'));
          } else {
            console.log(chalk.red(`${ping.status_code} ${ping.status}`));
            if (ping.status_code === 401) console.log(chalk.yellow('  El secreto no coincide con GITHUB_WEBHOOK_SECRET del servidor.'));
            if (ping.status_code === 503) console.log(chalk.yellow('  El servidor no tiene GITHUB_WEBHOOK_SECRET en su .env.'));
            if (ping.status_code === 404) console.log(chalk.yellow('  El servidor aún no tiene la ruta /api/webhooks/github: despliega el dashboard.'));
            process.exit(1);
          }
          return;
        }

        const shownSlug = slug ?? '<owner>/<repo>';
        console.log(`${chalk.bold('URL del webhook:')} ${chalk.cyan(url)}`);
        console.log(`${chalk.bold('Secreto:')}         el valor de GITHUB_WEBHOOK_SECRET en el .env del servidor`);
        console.log(`${chalk.bold('Evento:')}          push · Content type: application/json\n`);
        console.log(`${chalk.bold('Crearlo automáticamente:')} swarm webhook ${nameOrId ?? '<app>'} --create\n`);
        console.log(chalk.bold('O con la CLI de GitHub') + chalk.dim(' (con el secreto en la variable GITHUB_WEBHOOK_SECRET):'));
        console.log(`  gh api repos/${shownSlug}/hooks \\
    -f name=web -f 'events[]=push' \\
    -f 'config[url]=${url}' \\
    -f 'config[content_type]=json' \\
    -f "config[secret]=$GITHUB_WEBHOOK_SECRET"\n`);
        console.log(chalk.dim(`O a mano: https://github.com/${shownSlug}/settings/hooks/new`));
      } catch (err: unknown) {
        console.error(chalk.red(`✗ ${err instanceof Error ? err.message : String(err)}`));
        process.exit(1);
      }
    });
}
