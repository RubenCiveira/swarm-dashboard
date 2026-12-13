import { execFileSync } from 'node:child_process';
import fs from 'node:fs';
import path from 'node:path';
import type { Command } from 'commander';
import chalk from 'chalk';
import { clientFromProfile } from '../client.js';
import { resolveProfile } from '../config.js';
import { getDeployToken } from '../api.js';
import { githubRepoSlug } from './webhook.js';

const SECRET_NAME = 'SWARM_DEPLOY_TOKEN';

function fail(err: unknown): never {
  console.error(chalk.red(`✗ ${err instanceof Error ? err.message : String(err)}`));
  process.exit(1);
}

function run(cmd: string, args: string[], input?: string): string {
  try {
    return execFileSync(cmd, args, { encoding: 'utf8', input, stdio: ['pipe', 'pipe', 'pipe'] }).trim();
  } catch (err: unknown) {
    const e = err as { code?: string; stderr?: string };
    if (e.code === 'ENOENT') throw new Error(`No se encontró "${cmd}" en el PATH`);
    throw new Error((e.stderr || String(err)).trim());
  }
}

/** Nombre seguro para fichero/grupo de concurrencia a partir del nombre de la app. */
function fileSafe(name: string): string {
  return name.toLowerCase().replace(/[^a-z0-9]+/g, '-').replace(/^-|-$/g, '') || 'app';
}

/** Rama por defecto del repo en GitHub (vía gh), o null si no se puede consultar. */
function defaultBranch(slug: string): string | null {
  try {
    return run('gh', ['api', `repos/${slug}`, '--jq', '.default_branch']) || null;
  } catch {
    return null;
  }
}

/** Repo GitHub (owner/repo) del checkout local en `dir`, según el remoto origin. */
function localRepoSlug(dir: string): string | null {
  try {
    return githubRepoSlug(run('git', ['-C', dir, 'remote', 'get-url', 'origin']));
  } catch {
    return null;
  }
}

export function workflowYaml(opts: { app: string; branch: string; server: string }): string {
  const { app, branch, server } = opts;
  return `# Generado por "swarm ci setup ${app}". Despliega en Swarm Dashboard el commit que ha pasado por este workflow.
# El token (secreto ${SECRET_NAME}) se deriva del repositorio: solo permite desplegar apps de este repo.
name: Deploy ${app} (swarm)

on:
  push:
    branches: [${JSON.stringify(branch)}]
  workflow_dispatch:

# Un despliegue de esta app a la vez; si llegan varios, el servidor despliega el más reciente
concurrency:
  group: swarm-deploy-${fileSafe(app)}
  cancel-in-progress: false

jobs:
  # ── Condiciones previas ───────────────────────────────────────────────────────
  # Añade aquí tus comprobaciones (tests, lint, build...) y ponlas en "needs" del job deploy.
  # test:
  #   runs-on: ubuntu-latest
  #   steps:
  #     - uses: actions/checkout@v4
  #     - uses: actions/setup-node@v4
  #       with: { node-version: 22, cache: npm }
  #     - run: npm ci
  #     - run: npm test

  deploy:
    # needs: [test]
    # environment: production   # aprobación manual opcional (Settings → Environments)
    runs-on: ubuntu-latest
    timeout-minutes: 40
    env:
      SWARM_SERVER: ${JSON.stringify(server.replace(/\/$/, ''))}
      SWARM_APP: ${JSON.stringify(app)}
      SWARM_DEPLOY_TOKEN: \${{ secrets.${SECRET_NAME} }}
    steps:
      - name: Desplegar \${{ github.sha }}
        run: |
          set -euo pipefail
          if [ -z "$SWARM_DEPLOY_TOKEN" ]; then
            echo "::error::Falta el secreto ${SECRET_NAME}. Ejecuta: swarm ci setup $SWARM_APP"; exit 1
          fi
          auth="Authorization: Bearer $SWARM_DEPLOY_TOKEN"
          body=$(jq -n \\
            --arg sha "$GITHUB_SHA" --arg branch "$GITHUB_REF_NAME" --arg app "$SWARM_APP" \\
            --arg default_branch "\${{ github.event.repository.default_branch }}" \\
            --arg actor "$GITHUB_ACTOR" \\
            --arg run_url "$GITHUB_SERVER_URL/$GITHUB_REPOSITORY/actions/runs/$GITHUB_RUN_ID" \\
            '{sha: $sha, branch: $branch, default_branch: $default_branch, app: $app, actor: $actor, run_url: $run_url}')

          resp=$(curl -sS -X POST "$SWARM_SERVER/api/ci/deploy" -H "$auth" -H "Content-Type: application/json" \\
            -d "$body" -w '\\n%{http_code}')
          code=\${resp##*$'\\n'}; json=\${resp%$'\\n'*}
          echo "$json" | jq . || echo "$json"
          if [ "$code" != 202 ]; then echo "::error::El servidor respondió $code"; exit 1; fi

          failed=0
          for job in $(echo "$json" | jq -r '.jobs[].job'); do
            echo "Esperando el despliegue #$job..."
            for i in $(seq 1 220); do
              st=$(curl -sS "$SWARM_SERVER/api/ci/deployments/$job" -H "$auth")
              [ "$(echo "$st" | jq -r .finished)" = true ] && break
              sleep 10
            done
            status=$(echo "$st" | jq -r .status)
            echo "::group::Log del despliegue #$job"
            echo "$st" | jq -r '.log // empty'
            echo "::endgroup::"
            echo "Despliegue #$job: $status — $(echo "$st" | jq -r '.message // empty')"
            case "$status" in
              success|skipped) ;;
              *) echo "::error::Despliegue #$job: $status"; failed=1 ;;
            esac
          done
          exit $failed
`;
}

export function registerCi(program: Command): void {
  const ci = program
    .command('ci')
    .description('Desplegar desde GitHub Actions con el token de despliegue del repositorio')
    .addHelpText('after', `
Ejemplos:
  $ cd ~/proyectos/mi-app && swarm ci setup mi-app   # secreto en GitHub + .github/workflows/swarm-deploy-mi-app.yml
  $ swarm ci setup mi-app --print                    # solo muestra el workflow
  $ swarm ci token mi-app                            # muestra el token (para configurarlo a mano)

Las condiciones previas (tests, aprobación...) se añaden en el workflow generado: job "deploy", clave "needs".`);

  ci
    .command('token <nombre-o-id>')
    .description('Mostrar el token de despliegue de la app (derivado de su repositorio)')
    .option('-h, --host <url>', 'URL del servidor')
    .action(async (nameOrId: string, opts: { host?: string }) => {
      try {
        const info = await getDeployToken(clientFromProfile(opts.host), nameOrId);
        console.log(info.token);
      } catch (err) {
        fail(err);
      }
    });

  ci
    .command('setup <nombre-o-id>')
    .description('Crear la GitHub Action de despliegue: guarda el secreto con gh y genera el workflow')
    .option('-h, --host <url>', 'URL del servidor')
    .option('-d, --dir <ruta>', 'Checkout local del repositorio', '.')
    .option('-b, --branch <rama>', 'Rama que dispara el despliegue (por defecto la de la app o la del repo)')
    .option('--print', 'Mostrar el workflow por pantalla sin escribir nada ni tocar GitHub')
    .option('--no-secret', 'No guardar el secreto en GitHub (solo generar el workflow)')
    .option('-f, --force', 'Sobrescribir el workflow si ya existe')
    .action(async (nameOrId: string, opts: {
      host?: string; dir: string; branch?: string; print?: boolean; secret: boolean; force?: boolean;
    }) => {
      try {
        const profile = resolveProfile(opts.host);
        const info = await getDeployToken(clientFromProfile(opts.host), nameOrId);
        const slug = githubRepoSlug(info.repository);
        if (!slug) throw new Error(`El repositorio "${info.repository}" no es de GitHub`);

        const branch = opts.branch ?? info.branch ?? (opts.print ? null : defaultBranch(slug)) ?? 'main';
        const yaml = workflowYaml({ app: info.app, branch, server: profile.server });

        if (opts.print) {
          process.stdout.write(yaml);
          return;
        }

        // El workflow va dentro del checkout del repo correcto
        const dir = path.resolve(opts.dir);
        const local = localRepoSlug(dir);
        if (!local) {
          throw new Error(`${dir} no es un checkout de GitHub (sin remoto origin). Usa --dir <ruta> o --print.`);
        }
        if (local.toLowerCase() !== slug.toLowerCase()) {
          throw new Error(`${dir} es ${local}, pero la app "${info.app}" usa ${slug}. Usa --dir <ruta>.`);
        }
        const file = path.join(dir, '.github', 'workflows', `swarm-deploy-${fileSafe(info.app)}.yml`);
        if (fs.existsSync(file) && !opts.force) {
          throw new Error(`Ya existe ${path.relative(process.cwd(), file)} (usa --force para sobrescribirlo)`);
        }

        console.log(chalk.bold(`App "${info.app}"`) + chalk.dim(` · ${slug} · rama: ${branch}`));

        if (opts.secret) {
          // El valor va por stdin: no aparece en la línea de comandos ni en el historial
          run('gh', ['secret', 'set', SECRET_NAME, '--repo', slug], info.token);
          console.log(chalk.green(`✓ Secreto ${SECRET_NAME} guardado en ${slug}`));
        }

        fs.mkdirSync(path.dirname(file), { recursive: true });
        fs.writeFileSync(file, yaml, 'utf8');
        const rel = path.relative(process.cwd(), file) || file;
        console.log(chalk.green(`✓ Workflow escrito en ${rel}`));

        if (info.auto_deploy) {
          console.log(chalk.yellow('⚠ La app tiene auto_deploy (webhook) activo: cada push se desplegaría dos veces.'));
          console.log(chalk.dim('  Desactívalo con  auto_deploy: false  en el descriptor y swarm apps push.'));
        }
        console.log('');
        console.log(chalk.bold('Siguientes pasos:'));
        console.log(`  1. Añade tus condiciones previas en el workflow (job "deploy" → "needs").`);
        console.log(`  2. git add ${rel} && git commit -m "ci: deploy con swarm" && git push`);
        console.log(chalk.dim(`  Ejecuciones: https://github.com/${slug}/actions`));
      } catch (err) {
        fail(err);
      }
    });
}
