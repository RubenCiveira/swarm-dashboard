import fs from 'node:fs';
import path from 'node:path';
import type { Command } from 'commander';
import chalk from 'chalk';
import { clientFromProfile } from '../client.js';
import { fromYaml, fromJson } from '../descriptor.js';
import { pushDescriptor } from '../api.js';

export function registerAppsPush(appsCommand: Command): void {
  appsCommand
    .command('push <fichero>')
    .description('Crear o actualizar una aplicación a partir de un descriptor')
    .option('-h, --host <url>', 'URL del servidor')
    .option('--dry-run', 'Mostrar qué se enviaría sin ejecutar cambios')
    .option('--create-only', 'Fallar si la app ya existe')
    .option('--update-only', 'Fallar si la app no existe')
    .action(async (
      fichero: string,
      opts: { host?: string; dryRun?: boolean; createOnly?: boolean; updateOnly?: boolean }
    ) => {
      const absPath = path.resolve(fichero);
      if (!fs.existsSync(absPath)) {
        console.error(chalk.red(`✗ Fichero no encontrado: ${absPath}`));
        process.exit(1);
      }

      const content    = fs.readFileSync(absPath, 'utf8');
      const descriptor = absPath.endsWith('.json') ? fromJson(content) : fromYaml(content);
      const client     = clientFromProfile(opts.host);

      try {
        const result = await pushDescriptor(client, descriptor, opts, (msg) => console.log(chalk.dim(`  ${msg}`)));

        if (result.action === 'dry-run') {
          console.log(chalk.bold.cyan(`[dry-run] ${result.request}`));
          console.log(JSON.stringify(result.payload, null, 2));
          return;
        }
        const verb = result.action === 'created' ? 'creada' : 'actualizada';
        console.log(chalk.green(`✓ App "${descriptor.app.name}" ${verb} (id: ${result.id})`));
      } catch (err: unknown) {
        console.error(chalk.red(`✗ ${err instanceof Error ? err.message : String(err)}`));
        process.exit(1);
      }
    });
}
