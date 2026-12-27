import * as readline from 'node:readline/promises';
import { stdin as input, stdout as output } from 'node:process';
import type { Command } from 'commander';
import chalk from 'chalk';
import Table from 'cli-table3';
import { clientFromProfile } from '../client.js';
import { readStdin } from '../prompt.js';
import { DB_TYPES, createDatabase, dropDatabase, listDatabases, type DbType } from '../api.js';

function fail(err: unknown): never {
  console.error(chalk.red(`✗ ${err instanceof Error ? err.message : String(err)}`));
  process.exit(1);
}

export function registerDb(program: Command): void {
  const db = program.command('db').description('Gestionar bases de datos (MariaDB/MySQL o PostgreSQL)');

  db.command('list')
    .description('Listar las bases de datos registradas')
    .option('-h, --host <url>', 'URL del servidor')
    .option('--json', 'Salida en formato JSON')
    .action(async (opts: { host?: string; json?: boolean }) => {
      try {
        const list = await listDatabases(clientFromProfile(opts.host));
        if (opts.json) {
          console.log(JSON.stringify(list, null, 2));
          return;
        }
        if (!list.length) {
          console.log(chalk.dim('No hay bases de datos registradas.'));
          return;
        }
        const table = new Table({ head: ['ID', 'Nombre', 'Tipo', 'Base', 'Usuario', 'Host', 'Estado', 'Efímera'] });
        for (const d of list) {
          table.push([d.id, d.name, d.db_type, d.db_name, d.db_username, d.db_host, d.status, Number(d.ephemeral) === 1 ? 'sí' : '']);
        }
        console.log(table.toString());
      } catch (err) {
        fail(err);
      }
    });

  db.command('create <nombre>')
    .description('Registrar una base de datos y crearla en el servidor (base + usuario con permisos)')
    .option('-h, --host <url>', 'URL del servidor')
    .option('-t, --type <tipo>', `Tipo: ${DB_TYPES.join(' | ')}`, 'mariadb')
    .option('--db-name <nombre>', 'Nombre de la base (por defecto, derivado del nombre: letras, números y _)')
    .option('--user <usuario>', 'Usuario (por defecto, derivado del nombre, hasta 32)')
    .option('--password-stdin', 'Leer la contraseña de stdin (por defecto se genera una aleatoria)')
    .option('--db-host <host>', 'Host del servidor de base de datos', 'localhost')
    .option('--port <puerto>', 'Puerto (por defecto el del tipo)')
    .option('--description <texto>', 'Descripción')
    .option('-e, --ephemeral', 'Efímera: se borra al purgar la app y la gestionan los tokens restringidos')
    .option('--no-setup', 'Solo registrarla, sin crearla en el servidor')
    .option('--json', 'Salida en formato JSON')
    .addHelpText('after', `
La contraseña no se muestra: la app la recibe en sus config_maps con %DB_PASS%.
Ejemplo para un entorno de prueba:
  swarm db create test-pr123 --ephemeral
  swarm apps push app.swarm.yaml --name test-pr123 --hostname <aleatorio>.<dominio> --database test-pr123 --ephemeral`)
    .action(async (name: string, opts: {
      host?: string; type: string; dbName?: string; user?: string; passwordStdin?: boolean; dbHost: string;
      port?: string; description?: string; ephemeral?: boolean; setup: boolean; json?: boolean;
    }) => {
      try {
        if (!(DB_TYPES as readonly string[]).includes(opts.type)) {
          throw new Error(`Tipo no válido: ${opts.type} (${DB_TYPES.join(' | ')})`);
        }
        const result = await createDatabase(clientFromProfile(opts.host), {
          name,
          type: opts.type as DbType,
          dbName: opts.dbName,
          username: opts.user,
          password: opts.passwordStdin ? await readStdin() : undefined,
          host: opts.dbHost,
          port: opts.port ? parseInt(opts.port, 10) : undefined,
          description: opts.description,
          ephemeral: opts.ephemeral === true,
          setup: opts.setup,
        }, opts.json ? undefined : (msg) => console.log(chalk.dim(`  ${msg}`)));
        if (opts.json) {
          console.log(JSON.stringify(result, null, 2));
          return;
        }
        console.log(chalk.green(`✓ Base de datos "${result.name}" lista (id: ${result.id})`));
        if (result.logs) console.log(chalk.dim(result.logs.trimEnd()));
      } catch (err) {
        fail(err);
      }
    });

  db.command('drop <nombre-o-id>')
    .description('Borrar (DROP) la base de datos y su usuario en el servidor y quitarla del dashboard; solo efímeras')
    .option('-h, --host <url>', 'URL del servidor')
    .option('-y, --yes', 'Confirmar sin interacción')
    .option('--keep-record', 'Hacer el DROP pero dejarla registrada en el dashboard')
    .action(async (nameOrId: string, opts: { host?: string; yes?: boolean; keepRecord?: boolean }) => {
      try {
        if (!opts.yes) {
          const rl = readline.createInterface({ input, output });
          const answer = await rl.question(chalk.yellow(`¿Borrar la base de datos "${nameOrId}" y todos sus datos? [s/N] `));
          rl.close();
          if (answer.toLowerCase() !== 's') {
            console.log(chalk.dim('Operación cancelada.'));
            return;
          }
        }
        const result = await dropDatabase(clientFromProfile(opts.host), nameOrId, opts.keepRecord === true);
        if (!result.success) throw new Error(result.message ?? 'desconocido');
        if (result.logs) console.log(chalk.dim(result.logs.trimEnd()));
        console.log(chalk.green(`✓ Base de datos "${result.name}" borrada`));
      } catch (err) {
        fail(err);
      }
    });
}
