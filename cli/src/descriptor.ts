import yaml from 'js-yaml';

// Shape of the API response for an app
export interface ApiApp {
  id: number;
  name: string;
  repository: string;
  hostname: string;
  directory: string;
  git_credential_id: number | null;
  database_id: number | null;
  database_name?: string | null;
  workspace_id: number | null;
  workspace_name: string | null;
  config_maps: string | null;
  log_type: string | null;
  log_path: string | null;
  trace_type: string | null;
  trace_path: string | null;
  cron_path: string | null;
  cron_period: string | null;
  build_output: string | null;
  branch: string | null;
  auto_deploy: number | null;
  proxy_rules: string | null;
  ephemeral?: number | null;
  status: string;
  last_deployment: string | null;
}

// Shape of the YAML descriptor file
export interface AppDescriptor {
  version: string;
  app: {
    name: string;
    repository: string;
    hostname: string;
    directory: string;
    workspace?: string;          // workspace path, e.g. "personal" or "personal/apps"
    branch?: string;             // branch to deploy (default: repository default branch)
    auto_deploy?: boolean;       // deploy on GitHub push to that branch (webhook)
    git_credential?: string;     // credential name (swarm credentials list); takes precedence over git_credential_id
    git_credential_id?: number | null;
    database?: string;           // database name (swarm db list); takes precedence over database_id
    database_id?: number | null;
    ephemeral?: boolean;         // test environment: purgeable, manageable by --scope ephemeral tokens; set on create only
    log?: { type: string; path: string };
    traces?: { type: string; path: string };
    cron?: { path: string; period: string };
    build?: { output?: string };  // npm projects: folder produced by "npm run build" (default: autodetect)
    config_maps?: Record<string, string>;  // file name → file content (supports %PLACEHOLDERS%)
    proxy?: ProxyRule[];          // paths of the app's domain that Apache forwards to a backend (public/.htaccess)
  };
}

// A path of the app's own domain forwarded to a backend, so the SPA calls its API on the same origin
export interface ProxyRule {
  path: string;            // public prefix, e.g. /api
  target: string;          // fixed backend origin, optionally with a path: https://api.example.com[/v1]
  strip_prefix?: boolean;  // default true: /api/x → <target>/x; false: /api/x → <target>/api/x
  websocket?: boolean;     // default false: also forward websocket upgrades (needs mod_proxy_wstunnel)
}

// Shape of a workspace returned by GET /api/workspaces
export interface ApiWorkspace {
  id: number;
  name: string;
  parent_id: number | null;
  icon: string | null;
  color: string | null;
  children: ApiWorkspace[];
}

export function apiAppToDescriptor(app: ApiApp): AppDescriptor {
  const descriptor: AppDescriptor = {
    version: '1',
    app: {
      name:       app.name,
      repository: app.repository,
      hostname:   app.hostname,
      directory:  app.directory,
    },
  };

  if (app.workspace_name)            descriptor.app.workspace          = app.workspace_name;
  if (app.branch)                    descriptor.app.branch             = app.branch;
  if (Number(app.auto_deploy) === 1) descriptor.app.auto_deploy        = true;
  if (Number(app.ephemeral) === 1)   descriptor.app.ephemeral          = true;
  if (app.git_credential_id != null) descriptor.app.git_credential_id = app.git_credential_id;
  if (app.database_name)             descriptor.app.database           = app.database_name;
  else if (app.database_id != null)  descriptor.app.database_id        = app.database_id;

  if (app.log_type && app.log_path) {
    descriptor.app.log = { type: app.log_type, path: app.log_path };
  }
  if (app.trace_type && app.trace_path) {
    descriptor.app.traces = { type: app.trace_type, path: app.trace_path };
  }
  if (app.cron_path && app.cron_period) {
    descriptor.app.cron = { path: app.cron_path, period: app.cron_period };
  }
  if (app.build_output) {
    descriptor.app.build = { output: app.build_output };
  }
  if (app.config_maps) {
    try {
      descriptor.app.config_maps = JSON.parse(app.config_maps) as Record<string, string>;
    } catch {
      // leave undefined if unparseable
    }
  }
  if (app.proxy_rules) {
    try {
      const rules = JSON.parse(app.proxy_rules) as ProxyRule[];
      descriptor.app.proxy = rules.map((r) => {
        const rule: ProxyRule = { path: r.path, target: r.target };
        if (r.strip_prefix === false) rule.strip_prefix = false;
        if (r.websocket === true) rule.websocket = true;
        return rule;
      });
    } catch {
      // leave undefined if unparseable
    }
  }

  return descriptor;
}

export function descriptorToApiPayload(
  d: AppDescriptor,
  resolvedWorkspaceId?: number | null,
): Record<string, unknown> {
  const app = d.app;
  return {
    name:              app.name,
    repository:        app.repository,
    hostname:          app.hostname,
    directory:         app.directory,
    git_credential_id: app.git_credential_id ?? null,
    database_id:       app.database_id ?? null,
    workspace_id:      resolvedWorkspaceId ?? null,
    log_type:          app.log?.type  ?? '',
    log_path:          app.log?.path  ?? '',
    trace_type:        app.traces?.type ?? '',
    trace_path:        app.traces?.path ?? '',
    cron_path:         app.cron?.path   ?? null,
    cron_period:       app.cron?.period ?? null,
    build_output:      app.build?.output ?? null,
    branch:            app.branch ?? null,
    auto_deploy:       app.auto_deploy === true,
    ephemeral:         app.ephemeral,  // undefined → omitted: on update the server keeps it
    config_maps:       app.config_maps ? JSON.stringify(app.config_maps) : '',
    proxy_rules:       app.proxy && app.proxy.length > 0 ? JSON.stringify(app.proxy) : '',
  };
}

export function toYaml(descriptor: AppDescriptor): string {
  return yaml.dump(descriptor, { lineWidth: 120, quotingType: '"', forceQuotes: false });
}

export function fromYaml(content: string): AppDescriptor {
  return yaml.load(content) as AppDescriptor;
}

export function fromJson(content: string): AppDescriptor {
  return JSON.parse(content) as AppDescriptor;
}
