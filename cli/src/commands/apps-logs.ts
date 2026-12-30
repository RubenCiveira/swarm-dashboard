import type { Command } from 'commander';
import chalk from 'chalk';
import { clientFromProfile } from '../client.js';
import type { ApiApp } from '../descriptor.js';

interface DeployLog {
  deployment_date: string;
  log_content: string;
}

export function registerAppsLogs(appsCommand: Command): void {
  appsCommand
    .command('logs <nombre-o-id>')
    .description('Ver logs de despliegue de una aplicación')
    .option('-h, --host <url>', 'URL del servidor')
    .option('-n, --last <n>', 'Mostrar solo los últimos N despliegues', '1')
    .action(async (nameOrId: string, opts: { host?: string; last: string }) => {
      const client = clientFromProfile(opts.host);

      let appId: number;
      if (/^\d+$/.test(nameOrId)) {
        appId = parseInt(nameOrId, 10);
      } else {
        const allRes = await client.get<ApiApp[]>('/api/apps');
        const found  = allRes.data.find((a) => a.name === nameOrId);
        if (!found) {
          console.error(chalk.red(`✗ No se encontró ninguna app con el nombre "${nameOrId}"`));
          process.exit(1);
        }
        appId = found.id;
      }

      const limit = parseInt(opts.last, 10);
      if (!Number.isInteger(limit) || limit < 1) {
        console.error(chalk.red('✗ -n debe ser un número mayor que 0'));
        process.exit(1);
      }
      // The server returns the most recent first.
      const res    = await client.get<{ logs: DeployLog[] }>(`/api/apps/${appId}/logs`, { params: { limit } });
      const logs   = res.data.logs ?? [];

      if (!logs.length) {
        console.log(chalk.dim('No hay logs de despliegue disponibles.'));
        return;
      }

      // The N most recent, printed oldest first so the latest one ends at the bottom.
      const shown  = logs.slice(0, limit).reverse();

      for (const entry of shown) {
        const date = utcDate(entry.deployment_date).toLocaleString();
        console.log(chalk.bold.cyan(`── Despliegue: ${date} `) + chalk.dim('─'.repeat(30)));
        console.log(entry.log_content);
      }
    });
}

/** SQLite CURRENT_TIMESTAMP is UTC without a zone ("YYYY-MM-DD HH:MM:SS"): read it as UTC. */
function utcDate(value: string): Date {
  return /[zZ]|[+-]\d\d:?\d\d$/.test(value) ? new Date(value) : new Date(value.replace(' ', 'T') + 'Z');
}
