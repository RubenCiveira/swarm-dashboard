import { execFileSync } from 'node:child_process';
import * as readline from 'node:readline/promises';
import { Writable } from 'node:stream';
import type { Command } from 'commander';
import chalk from 'chalk';
import { clientFromProfile } from '../client.js';
import {
  GIT_PROVIDERS,
  deleteCredential,
  listCredentials,
  saveCredential,
  testCredential,
} from '../api.js';

function fail(err: unknown): never {
  console.error(chalk.red(`✗ ${err instanceof Error ? err.message : String(err)}`));
  process.exit(1);
}

async function readStdin(): Promise<string> {
  const chunks: Buffer[] = [];
  for await (const chunk of process.stdin) chunks.push(chunk as Buffer);
  return Buffer.concat(chunks).toString('utf8').trim();
}

/** Prompts without echoing what is typed. */
async function promptHidden(question: string): Promise<string> {
  let muted = false;
  const out = new Writable({
    write(chunk, _enc, cb) {
      if (!muted) process.stdout.write(chunk);
      cb();
    },
  });
  const rl = readline.createInterface({ input: process.stdin, output: out, terminal: true });
  const pending = rl.question(question);
  muted = true;
  const answer = await pending;
  rl.close();
  process.stdout.write('\n');
  return answer.trim();
}

interface TokenOpts {
  token?: string;
  tokenStdin?: boolean;
  fromGh?: boolean;
}

/**
 * Token sources, in order: --token, --token-stdin, --from-gh, $GITHUB_TOKEN / $GH_TOKEN, hidden prompt.
 */
async function obtainToken(opts: TokenOpts): Promise<{ token: string; source: string }> {
  if (opts.token) return { token: opts.token, source: '--token' };
  if (opts.tokenStdin) return { token: await readStdin(), source: 'stdin' };
  if (opts.fromGh) {
    try {
      const token = execFileSync('gh', ['auth', 'token'], { encoding: 'utf8', stdio: ['ignore', 'pipe', 'pipe'] }).trim();
      return { token, source: 'gh auth token' };
    } catch {
      throw new Error('No se pudo obtener el token con "gh auth token". ¿Está instalado gh y has hecho "gh auth login"?');
    }
  }
  const env = process.env['GITHUB_TOKEN'] ? 'GITHUB_TOKEN' : process.env['GH_TOKEN'] ? 'GH_TOKEN' : null;
  if (env) return { token: process.env[env]!, source: `$${env}` };

  if (!process.stdin.isTTY) {
    throw new Error('No se indicó token. Usa --token-stdin, --from-gh o la variable GITHUB_TOKEN.');
  }
  return { token: await promptHidden('Token (no se mostrará): '), source: 'prompt' };
}

export function registerCredentials(program: Command): void {
  const creds = program
    .command('credentials')
    .alias('creds')
    .description('Gestionar credenciales Git (tokens de GitHub, GitLab, Bitbucket)')
    .addHelpText('after', `
Ejemplos:
  $ swarm credentials add github-personal --from-gh            # usa el token de la CLI gh
  $ echo "$TOKEN" | swarm credentials add github-ci --token-stdin --username mi-usuario
  $ swarm credentials add github-personal                      # pide el token sin mostrarlo
  $ swarm credentials test github-personal
  $ swarm credentials list

Después, en el descriptor de la app (*.swarm.yaml):
  app:
    git_credential: github-personal`);

  creds
    .command('list')
    .description('Listar las credenciales registradas (nunca muestra el token)')
    .option('-h, --host <url>', 'URL del servidor')
    .option('--json', 'Salida en formato JSON')
    .action(async (opts: { host?: string; json?: boolean }) => {
      try {
        const list = await listCredentials(clientFromProfile(opts.host));
        if (opts.json) {
          console.log(JSON.stringify(list, null, 2));
          return;
        }
        if (!list.length) {
          console.log(chalk.dim('No hay credenciales registradas. Añade una con: swarm credentials add <nombre> --from-gh'));
          return;
        }
        const pad = (s: string, n: number) => s.slice(0, n).padEnd(n);
        console.log([pad('ID', 5), pad('Nombre', 28), pad('Proveedor', 11), pad('Usuario', 20), 'Descripción'].map((h) => chalk.bold(h)).join('  '));
        for (const c of list) {
          console.log([pad(String(c.id), 5), pad(c.name, 28), pad(c.provider, 11), pad(c.username ?? '—', 20), c.description ?? ''].join('  '));
        }
      } catch (err) {
        fail(err);
      }
    });

  creds
    .command('add <nombre>')
    .alias('set')
    .description('Registrar un token Git (si el nombre ya existe, sustituye el token)')
    .option('-h, --host <url>', 'URL del servidor')
    .option('-p, --provider <proveedor>', `Proveedor: ${GIT_PROVIDERS.join(' | ')}`, 'github')
    .option('-u, --username <usuario>', 'Usuario Git (opcional)')
    .option('-d, --description <texto>', 'Descripción')
    .option('--token <token>', 'Token en claro (queda en el historial del shell: mejor --token-stdin o --from-gh)')
    .option('--token-stdin', 'Leer el token desde stdin')
    .option('--from-gh', 'Usar el token de la CLI de GitHub (gh auth token)')
    .option('--no-test', 'No verificar el token contra el proveedor tras guardarlo')
    .action(async (name: string, opts: TokenOpts & {
      host?: string; provider: string; username?: string; description?: string; test: boolean;
    }) => {
      try {
        if (!(GIT_PROVIDERS as readonly string[]).includes(opts.provider)) {
          throw new Error(`Proveedor no válido "${opts.provider}". Usa: ${GIT_PROVIDERS.join(', ')}`);
        }
        const { token, source } = await obtainToken(opts);
        if (!token) throw new Error('El token está vacío');
        if (source === '--token') {
          console.log(chalk.yellow('⚠ El token pasado con --token queda en el historial del shell.'));
        }

        const client = clientFromProfile(opts.host);
        const result = await saveCredential(client, {
          name,
          provider:    opts.provider,
          token,
          username:    opts.username,
          description: opts.description,
        });
        const verb = result.action === 'created' ? 'registrada' : 'actualizada';
        console.log(chalk.green(`✓ Credencial "${name}" ${verb} (id: ${result.id}, token desde ${source})`));

        if (opts.test) {
          const t = await testCredential(client, result.id);
          console.log(t.success ? chalk.green(`✓ ${t.message}`) : chalk.yellow(`⚠ ${t.message}`));
        }
        console.log(chalk.dim(`  Úsala en el descriptor con: git_credential: ${name}`));
      } catch (err) {
        fail(err);
      }
    });

  creds
    .command('test <nombre-o-id>')
    .description('Comprobar que el token es válido contra el proveedor')
    .option('-h, --host <url>', 'URL del servidor')
    .action(async (nameOrId: string, opts: { host?: string }) => {
      try {
        const r = await testCredential(clientFromProfile(opts.host), nameOrId);
        if (r.success) {
          console.log(chalk.green(`✓ ${r.message}`));
        } else {
          console.error(chalk.red(`✗ ${r.message}`));
          process.exit(1);
        }
      } catch (err) {
        fail(err);
      }
    });

  creds
    .command('delete <nombre-o-id>')
    .alias('rm')
    .description('Eliminar una credencial (falla si alguna app la usa)')
    .option('-h, --host <url>', 'URL del servidor')
    .option('-y, --yes', 'Confirmar sin interacción')
    .action(async (nameOrId: string, opts: { host?: string; yes?: boolean }) => {
      try {
        if (!opts.yes) {
          const rl = readline.createInterface({ input: process.stdin, output: process.stdout });
          const answer = await rl.question(chalk.yellow(`¿Eliminar la credencial "${nameOrId}"? [s/N] `));
          rl.close();
          if (answer.toLowerCase() !== 's') {
            console.log(chalk.dim('Operación cancelada.'));
            return;
          }
        }
        const r = await deleteCredential(clientFromProfile(opts.host), nameOrId);
        if (!r.success) throw new Error(r.message ?? 'desconocido');
        console.log(chalk.green(`✓ Credencial "${r.name}" eliminada.`));
      } catch (err) {
        fail(err);
      }
    });
}
