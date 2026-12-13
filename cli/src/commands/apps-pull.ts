import fs from 'node:fs';
import type { Command } from 'commander';
import chalk from 'chalk';
import { clientFromProfile } from '../client.js';
import { toYaml } from '../descriptor.js';
import { getAppDescriptor } from '../api.js';

export function registerAppsPull(appsCommand: Command): void {
  appsCommand
    .command('pull <nombre-o-id>')
    .description('Descargar el descriptor de una aplicación')
    .option('-h, --host <url>', 'URL del servidor')
    .option('-o, --output <fichero>', 'Fichero de salida (usa "-" para stdout)')
    .option('--format <fmt>', 'Formato de salida: yaml | json', 'yaml')
    .action(async (nameOrId: string, opts: { host?: string; output?: string; format: string }) => {
      const client = clientFromProfile(opts.host);

      let descriptor;
      try {
        descriptor = await getAppDescriptor(client, nameOrId);
      } catch (err: unknown) {
        console.error(chalk.red(`✗ ${err instanceof Error ? err.message : String(err)}`));
        process.exit(1);
      }

      let content: string;
      if (opts.format === 'json') {
        content = JSON.stringify(descriptor, null, 2);
      } else {
        content = toYaml(descriptor);
      }

      const outputPath = opts.output ?? `${descriptor.app.name}.swarm.yaml`;

      if (outputPath === '-') {
        process.stdout.write(content);
      } else {
        fs.writeFileSync(outputPath, content, 'utf8');
        console.log(chalk.green(`✓ Descriptor guardado en ${outputPath}`));
      }
    });
}
