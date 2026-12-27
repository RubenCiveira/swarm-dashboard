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
    .option('--name <nombre>', 'Sustituye app.name (un descriptor para varios entornos de prueba)')
    .option('--hostname <host>', 'Sustituye app.hostname')
    .option('--database <nombre>', 'Sustituye app.database (nombre de swarm db list)')
    .option('-e, --ephemeral', 'Crea la app como efímera (entorno de prueba purgable)')
    .addHelpText('after', `
El tipo de build se decide al desplegar según la raíz del repo:
  composer.json → composer install    angular.json → ng build    package.json → npm run build

Proyecto npm/TypeScript (Vite, React, Vue...), ejemplo de descriptor:
  version: "1"
  app:
    name: mi-spa
    repository: https://github.com/org/mi-spa.git
    hostname: mi-spa.example.com
    git_credential: github-personal
    build: { output: dist }          # opcional: autodetecta dist, build, out
    config_maps:
      .env: |
        VITE_API_URL=/api
    proxy:                           # opcional: la API en el mismo origen (public/.htaccess)
      - path: /api
        target: https://api.example.com

Formato completo: swarm cheatsheet`)
    .action(async (
      fichero: string,
      opts: {
        host?: string; dryRun?: boolean; createOnly?: boolean; updateOnly?: boolean;
        name?: string; hostname?: string; database?: string; ephemeral?: boolean;
      }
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
        console.log(chalk.green(`✓ App "${opts.name ?? descriptor.app.name}" ${verb} (id: ${result.id})`));
      } catch (err: unknown) {
        console.error(chalk.red(`✗ ${err instanceof Error ? err.message : String(err)}`));
        process.exit(1);
      }
    });
}
