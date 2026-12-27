import chalk from 'chalk';
import { Command } from 'commander';
import { registerLogin }      from './commands/login.js';
import { registerLogout }     from './commands/logout.js';
import { registerAppsList }   from './commands/apps-list.js';
import { registerAppsPull }   from './commands/apps-pull.js';
import { registerAppsPush }   from './commands/apps-push.js';
import { registerAppsDeploy } from './commands/apps-deploy.js';
import { registerAppsLogs }   from './commands/apps-logs.js';
import { registerAppsDelete } from './commands/apps-delete.js';
import { registerAppsClean }  from './commands/apps-clean.js';
import { registerCredentials } from './commands/credentials.js';
import { registerMcp, USAGE } from './commands/mcp.js';
import { registerWebhook }    from './commands/webhook.js';
import { registerCi }         from './commands/ci.js';
import { registerDb }         from './commands/db.js';

const program = new Command();

program
  .name('swarm')
  .description('CLI para gestionar aplicaciones en Swarm Dashboard')
  .version('1.0.0');

registerLogin(program);
registerLogout(program);

// apps sub-command tree
registerAppsList(program);

const appsCmd = program.commands.find((c) => c.name() === 'apps')!;
registerAppsPull(appsCmd);
registerAppsPush(appsCmd);
registerAppsDeploy(appsCmd);
registerAppsLogs(appsCmd);
registerAppsDelete(appsCmd);
registerAppsClean(appsCmd);

registerCredentials(program);
registerDb(program);
registerMcp(program);
registerWebhook(program);
registerCi(program);

program
  .command('cheatsheet')
  .alias('usage')
  .description('Chuleta de comandos y formato del descriptor')
  .action(() => console.log(USAGE));

// Errores no capturados de cualquier comando (403 de un token restringido, red...): mensaje, no traza
program.parseAsync().catch((err: unknown) => {
  console.error(chalk.red(`\n✗ ${err instanceof Error ? err.message : String(err)}`));
  process.exit(1);
});
