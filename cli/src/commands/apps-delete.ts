import type { Command } from 'commander';
import chalk from 'chalk';
import * as readline from 'node:readline/promises';
import { stdin as input, stdout as output } from 'node:process';
import { clientFromProfile } from '../client.js';
import type { ApiApp } from '../descriptor.js';
import { purgeApp } from '../api.js';

export function registerAppsDelete(appsCommand: Command): void {
  appsCommand
    .command('delete <nombre-o-id>')
    .description('Eliminar una aplicación')
    .option('-h, --host <url>', 'URL del servidor')
    .option('-y, --yes', 'Confirmar sin interacción')
    .option('--purge', 'Solo apps efímeras: borrar también su carpeta y su base de datos efímera (DROP)')
    .action(async (nameOrId: string, opts: { host?: string; yes?: boolean; purge?: boolean }) => {
      const client = clientFromProfile(opts.host);

      let appId: number;
      let appName: string;
      if (/^\d+$/.test(nameOrId)) {
        appId = parseInt(nameOrId, 10);
        appName = nameOrId;
      } else {
        const allRes = await client.get<ApiApp[]>('/api/apps');
        const found  = allRes.data.find((a) => a.name === nameOrId);
        if (!found) {
          console.error(chalk.red(`✗ No se encontró ninguna app con el nombre "${nameOrId}"`));
          process.exit(1);
        }
        appId   = found.id;
        appName = found.name;
      }

      if (!opts.yes) {
        const rl     = readline.createInterface({ input, output });
        const question = opts.purge
          ? `¿Purgar la app "${appName}" (carpeta, app y su base de datos efímera con todos sus datos)? [s/N] `
          : `¿Eliminar la app "${appName}"? [s/N] `;
        const answer = await rl.question(chalk.yellow(question));
        rl.close();
        if (answer.toLowerCase() !== 's') {
          console.log(chalk.dim('Operación cancelada.'));
          return;
        }
      }

      if (opts.purge) {
        try {
          const purged = await purgeApp(client, appId);
          if (purged.logs) console.log(chalk.dim(purged.logs.trimEnd()));
          if (!purged.success) throw new Error(purged.message ?? 'desconocido');
          console.log(chalk.green(`✓ App "${appName}" purgada.`));
          return;
        } catch (err) {
          console.error(chalk.red(`✗ ${err instanceof Error ? err.message : String(err)}`));
          process.exit(1);
        }
      }

      const res    = await client.delete<{ success: boolean; message?: string }>(`/api/apps/${appId}`);
      const result = res.data;

      if (result.success) {
        console.log(chalk.green(`✓ App "${appName}" eliminada.`));
      } else {
        console.error(chalk.red(`✗ Error: ${result.message ?? 'desconocido'}`));
        process.exit(1);
      }
    });
}
