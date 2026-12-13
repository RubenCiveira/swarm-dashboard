import type { Command } from 'commander';
import chalk from 'chalk';
import { clientFromProfile } from '../client.js';
import { resolveProfile } from '../config.js';
import { getAppDescriptor } from '../api.js';

/** "https://github.com/Org/Repo.git" | "git@github.com:org/repo.git" → "Org/Repo" (solo GitHub). */
export function githubRepoSlug(repository: string): string | null {
  const m = repository.trim().match(/github\.com[:/]+([^/]+)\/([^/]+?)(?:\.git)?\/?$/i);
  return m ? `${m[1]}/${m[2]}` : null;
}

export function webhookUrl(server: string): string {
  return `${server.replace(/\/$/, '')}/api/webhooks/github`;
}

export function registerWebhook(program: Command): void {
  program
    .command('webhook [nombre-o-id]')
    .description('Cómo configurar el despliegue automático con un webhook de GitHub')
    .option('-h, --host <url>', 'URL del servidor')
    .action(async (nameOrId: string | undefined, opts: { host?: string }) => {
      const profile = resolveProfile(opts.host);
      const url = webhookUrl(profile.server);

      let slug = '<owner>/<repo>';
      if (nameOrId) {
        try {
          const d = await getAppDescriptor(clientFromProfile(opts.host), nameOrId);
          slug = githubRepoSlug(d.app.repository) ?? slug;
          const branch = d.app.branch ?? 'rama por defecto del repo';
          console.log(chalk.bold(`App "${d.app.name}"`) + chalk.dim(` · rama: ${branch}`));
          if (!d.app.auto_deploy) {
            console.log(chalk.yellow('⚠ auto_deploy está desactivado: el webhook no la desplegará.'));
            console.log(chalk.dim('  Actívalo con  auto_deploy: true  en el descriptor y swarm apps push.'));
          }
          console.log('');
        } catch (err: unknown) {
          console.error(chalk.red(`✗ ${err instanceof Error ? err.message : String(err)}`));
          process.exit(1);
        }
      }

      if (/\/\/(localhost|127\.|10\.|192\.168\.)/.test(url)) {
        console.log(chalk.yellow('⚠ El servidor parece local: GitHub necesita poder acceder a esta URL desde internet.\n'));
      }

      console.log(`${chalk.bold('URL del webhook:')} ${chalk.cyan(url)}`);
      console.log(`${chalk.bold('Secreto:')}         el valor de GITHUB_WEBHOOK_SECRET en el .env del servidor`);
      console.log(`${chalk.bold('Evento:')}          push · Content type: application/json\n`);

      console.log(chalk.bold('Crearlo con la CLI de GitHub') + chalk.dim(' (con el secreto en la variable GITHUB_WEBHOOK_SECRET):'));
      console.log(`  gh api repos/${slug}/hooks \\
    -f name=web -f 'events[]=push' \\
    -f 'config[url]=${url}' \\
    -f 'config[content_type]=json' \\
    -f "config[secret]=$GITHUB_WEBHOOK_SECRET"\n`);
      console.log(chalk.dim(`O a mano: https://github.com/${slug}/settings/hooks/new`));
      console.log(chalk.dim('Al crearlo GitHub envía un "ping": en Recent Deliveries debe verse 200 con {"message":"pong"}.'));
    });
}
