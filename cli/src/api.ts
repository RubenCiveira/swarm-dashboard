/**
 * Operations against the Swarm Dashboard API shared by the CLI commands and the MCP server.
 * Nothing here writes to stdout or calls process.exit: errors are thrown, progress goes to `log`.
 */
import type { AxiosInstance } from 'axios';
import { randomBytes } from 'node:crypto';
import {
  apiAppToDescriptor,
  descriptorToApiPayload,
  type ApiApp,
  type ApiWorkspace,
  type AppDescriptor,
} from './descriptor.js';

export type Logger = (msg: string) => void;
const noop: Logger = () => {};

// ─── Apps ────────────────────────────────────────────────────────────────────

export async function listApps(client: AxiosInstance): Promise<ApiApp[]> {
  return (await client.get<ApiApp[]>('/api/apps')).data;
}

/** Accepts a numeric id or an exact app name. */
export async function resolveApp(client: AxiosInstance, nameOrId: string | number): Promise<{ id: number; name: string }> {
  const key = String(nameOrId);
  if (/^\d+$/.test(key)) return { id: parseInt(key, 10), name: key };
  const found = (await listApps(client)).find((a) => a.name === key);
  if (!found) throw new Error(`No se encontró ninguna app con el nombre "${key}"`);
  return { id: found.id, name: found.name };
}

export async function getAppDescriptor(client: AxiosInstance, nameOrId: string | number): Promise<AppDescriptor> {
  const { id } = await resolveApp(client, nameOrId);
  const app = (await client.get<ApiApp>(`/api/apps/${id}`)).data;
  const descriptor = apiAppToDescriptor(app);

  // Prefer the credential name over its id: it is portable between servers and readable.
  if (app.git_credential_id != null) {
    const cred = (await listCredentials(client)).find((c) => c.id === app.git_credential_id);
    if (cred) {
      delete descriptor.app.git_credential_id;
      descriptor.app.git_credential = cred.name;
    }
  }
  return descriptor;
}

/**
 * Resolves a workspace path (e.g. "personal" or "personal/apps") to its ID,
 * creating any missing levels along the way. Returns null if path is empty.
 */
export async function resolveWorkspacePath(
  client: AxiosInstance,
  workspacePath: string | undefined,
  log: Logger = noop,
): Promise<number | null> {
  if (!workspacePath?.trim()) return null;

  const parts = workspacePath.trim().split('/').map((p) => p.trim()).filter(Boolean);
  let nodes: ApiWorkspace[] = (await client.get<ApiWorkspace[]>('/api/workspaces')).data;
  let parentId: number | null = null;

  for (const part of parts) {
    const found = nodes.find((n) => n.name.toLowerCase() === part.toLowerCase());
    if (found) {
      parentId = found.id;
      nodes = found.children ?? [];
      continue;
    }
    const createRes: { data: { success: boolean; id?: number; message?: string } } = await client.post(
      '/api/workspaces',
      { name: part, parent_id: parentId ?? null, icon: 'folder', color: '#38bdf8' },
    );
    if (!createRes.data.success || createRes.data.id == null) {
      throw new Error(`No se pudo crear el workspace "${part}": ${createRes.data.message ?? 'desconocido'}`);
    }
    log(`Workspace "${part}" creado (id: ${createRes.data.id})`);
    parentId = createRes.data.id;
    nodes = [];
  }

  return parentId;
}

export interface PushOptions {
  dryRun?: boolean;
  createOnly?: boolean;
  updateOnly?: boolean;
  /** Overrides of the descriptor, for scripts that reuse one descriptor per test environment. */
  name?: string;
  hostname?: string;
  database?: string;
  ephemeral?: boolean;
}

export interface PushResult {
  action: 'created' | 'updated' | 'dry-run';
  id?: number;
  request?: string;
  payload?: Record<string, unknown>;
}

export async function pushDescriptor(
  client: AxiosInstance,
  descriptor: AppDescriptor,
  opts: PushOptions = {},
  log: Logger = noop,
): Promise<PushResult> {
  if (!descriptor?.app) throw new Error('El descriptor no es válido (falta app)');
  descriptor = {
    ...descriptor,
    app: {
      ...descriptor.app,
      ...(opts.name ? { name: opts.name } : {}),
      ...(opts.hostname ? { hostname: opts.hostname } : {}),
      ...(opts.database ? { database: opts.database } : {}),
      ...(opts.ephemeral ? { ephemeral: true } : {}),
    },
  };
  if (!descriptor.app.name) throw new Error('El descriptor no es válido (falta app.name)');
  const name = descriptor.app.name;

  // database (name) → database_id
  let databaseId = descriptor.app.database_id ?? null;
  if (descriptor.app.database) {
    databaseId = (await resolveDatabase(client, descriptor.app.database)).id;
    log(`database "${descriptor.app.database}" → id: ${databaseId}`);
  }

  // git_credential (name) → git_credential_id
  let credentialId = descriptor.app.git_credential_id ?? null;
  if (descriptor.app.git_credential) {
    credentialId = (await resolveCredential(client, descriptor.app.git_credential)).id;
    log(`git_credential "${descriptor.app.git_credential}" → id: ${credentialId}`);
  }

  let workspaceId: number | null = null;
  if (descriptor.app.workspace) {
    if (opts.dryRun) {
      log(`[dry-run] workspace: "${descriptor.app.workspace}" → se resolvería/crearía`);
    } else {
      workspaceId = await resolveWorkspacePath(client, descriptor.app.workspace, log);
      if (workspaceId !== null) log(`workspace "${descriptor.app.workspace}" → id: ${workspaceId}`);
    }
  }

  const payload = descriptorToApiPayload(descriptor, workspaceId);
  payload.git_credential_id = credentialId;
  payload.database_id = databaseId;

  const existing = (await listApps(client)).find((a) => a.name === name);
  if (existing && opts.createOnly) throw new Error(`La app "${name}" ya existe (--create-only)`);
  if (!existing && opts.updateOnly) throw new Error(`La app "${name}" no existe (--update-only)`);

  if (opts.dryRun) {
    return {
      action: 'dry-run',
      request: existing ? `PUT /api/apps/${existing.id}` : 'POST /api/apps',
      payload,
    };
  }

  if (existing) {
    const res = await client.put<{ success: boolean; message?: string }>(`/api/apps/${existing.id}`, payload);
    if (!res.data.success) throw new Error(`Error al actualizar: ${res.data.message ?? 'desconocido'}`);
    return { action: 'updated', id: existing.id };
  }

  const res = await client.post<{ success: boolean; app_id?: number; message?: string }>('/api/apps', payload);
  if (!res.data.success) throw new Error(`Error al crear: ${res.data.message ?? 'desconocido'}`);
  return { action: 'created', id: res.data.app_id };
}

export interface ActionResult {
  success: boolean;
  message?: string;
  logs?: string;
}

export async function deployApp(client: AxiosInstance, nameOrId: string | number): Promise<ActionResult & { name: string }> {
  const app = await resolveApp(client, nameOrId);
  const res = await client.post<ActionResult>(`/api/apps/${app.id}/deploy`);
  return { ...res.data, name: app.name };
}

export interface DeployLog {
  deployment_date: string;
  log_content: string;
}

export async function getDeployLogs(client: AxiosInstance, nameOrId: string | number, last = 1): Promise<DeployLog[]> {
  const { id } = await resolveApp(client, nameOrId);
  const logs = (await client.get<{ logs: DeployLog[] }>(`/api/apps/${id}/logs`)).data.logs ?? [];
  return logs.slice(-last);
}

/**
 * Tears down an ephemeral app: its folder, its database when that is ephemeral too and no other
 * app uses it (DROP of database and user), and the app. The server refuses non-ephemeral apps.
 */
export async function purgeApp(client: AxiosInstance, nameOrId: string | number): Promise<ActionResult & { name: string }> {
  const app = await resolveApp(client, nameOrId);
  const res = await client.post<ActionResult>(`/api/apps/${app.id}/purge`);
  return { ...res.data, name: app.name };
}

// ─── Databases ───────────────────────────────────────────────────────────────

export const DB_TYPES = ['mariadb', 'pgsql'] as const;
export type DbType = (typeof DB_TYPES)[number];

export interface ApiDatabase {
  id: number;
  name: string;
  db_name: string;
  db_type: string;
  db_host: string;
  db_port: number;
  db_username: string;
  description: string | null;
  status: string;
  ephemeral: number;
  created_at: string;
}

export interface DatabaseInput {
  name: string;
  type?: DbType;
  dbName?: string;
  username?: string;
  password?: string;
  host?: string;
  port?: number;
  description?: string;
  ephemeral?: boolean;
  /** Create the database and its user on the server right away (default true). */
  setup?: boolean;
}

export async function listDatabases(client: AxiosInstance): Promise<ApiDatabase[]> {
  return (await client.get<ApiDatabase[]>('/api/databases')).data;
}

/** Accepts a numeric id or an exact database name (the dashboard name, not db_name). */
export async function resolveDatabase(client: AxiosInstance, nameOrId: string | number): Promise<ApiDatabase> {
  const key = String(nameOrId);
  const list = await listDatabases(client);
  const found = /^\d+$/.test(key) ? list.find((d) => d.id === parseInt(key, 10)) : list.find((d) => d.name === key);
  if (!found) throw new Error(`No se encontró ninguna base de datos "${key}" (swarm db list)`);
  return found;
}

/** Identifier for the database and its user: letters, digits and _, lowercase. */
export function toIdentifier(value: string, max: number): string {
  const id = value.toLowerCase().replace(/[^a-z0-9_]+/g, '_').replace(/^_+|_+$/g, '').slice(0, max);
  if (!id) throw new Error(`No se puede derivar un identificador de "${value}": indica --db-name / --user`);
  return id;
}

export async function createDatabase(
  client: AxiosInstance,
  input: DatabaseInput,
  log: Logger = noop,
): Promise<ActionResult & { id: number; name: string; db_name: string; username: string }> {
  const dbName = input.dbName ?? toIdentifier(input.name, 64);
  const username = input.username ?? toIdentifier(input.name, 32);
  const password = input.password ?? randomBytes(18).toString('base64url');
  const res = await client.post<{ success: boolean; message?: string; database_id?: number | string }>('/api/databases', {
    name: input.name,
    db_type: input.type ?? 'mariadb',
    db_name: dbName,
    db_username: username,
    db_password: password,
    db_host: input.host ?? 'localhost',
    db_port: input.port ?? '',
    description: input.description ?? '',
    ephemeral: input.ephemeral === true,
  });
  if (!res.data.success || res.data.database_id == null) {
    throw new Error(`Error al registrar la base de datos: ${res.data.message ?? 'desconocido'}`);
  }
  const id = Number(res.data.database_id);
  log(`Base de datos "${input.name}" registrada (id: ${id}, base: ${dbName}, usuario: ${username})`);
  if (input.setup === false) {
    return { success: true, id, name: input.name, db_name: dbName, username, message: 'Registrada (sin crear en el servidor)' };
  }
  const setup = (await client.post<ActionResult>(`/api/databases/${id}/setup`)).data;
  if (!setup.success) {
    // Sin crear en el servidor no sirve: se quita el registro para poder reintentar con el mismo nombre
    const removed = await client.delete<ActionResult>(`/api/databases/${id}`).then((r) => r.data.success, () => false);
    throw new Error(
      `No se pudo crear en el servidor: ${setup.message ?? 'desconocido'}` +
        (removed ? '' : ` (queda registrada con id ${id}: quítala en la web)`),
    );
  }
  return { ...setup, id, name: input.name, db_name: dbName, username };
}

/**
 * DROP of the database and its user on the server, then removes it from the dashboard
 * (unless keepRecord). Through the API only ephemeral databases can be dropped.
 */
export async function dropDatabase(
  client: AxiosInstance,
  nameOrId: string | number,
  keepRecord = false,
): Promise<ActionResult & { name: string }> {
  const db = await resolveDatabase(client, nameOrId);
  const drop = (await client.post<ActionResult>(`/api/databases/${db.id}/drop`)).data;
  if (!drop.success || keepRecord) return { ...drop, name: db.name };
  const removed = (await client.delete<ActionResult>(`/api/databases/${db.id}`)).data;
  return { ...removed, logs: drop.logs, name: db.name };
}

// ─── Git credentials ─────────────────────────────────────────────────────────

export const GIT_PROVIDERS = ['github', 'gitlab', 'bitbucket', 'custom'] as const;
export type GitProvider = (typeof GIT_PROVIDERS)[number];

export interface GitCredential {
  id: number;
  name: string;
  provider: string;
  username: string | null;
  description: string | null;
  created_at: string;
}

export interface CredentialInput {
  name: string;
  provider: string;
  token: string;
  username?: string;
  description?: string;
}

export async function listCredentials(client: AxiosInstance): Promise<GitCredential[]> {
  return (await client.get<GitCredential[]>('/api/git-credentials')).data;
}

/** Accepts a numeric id or an exact credential name. */
export async function resolveCredential(client: AxiosInstance, nameOrId: string | number): Promise<GitCredential> {
  const key = String(nameOrId);
  const all = await listCredentials(client);
  const found = /^\d+$/.test(key)
    ? all.find((c) => c.id === parseInt(key, 10))
    : all.find((c) => c.name === key);
  if (!found) throw new Error(`No se encontró ninguna credencial "${key}"`);
  return found;
}

/**
 * Creates the credential, or replaces its token if one with the same name already exists
 * (so rotating a GitHub token is the same command as registering it).
 */
export async function saveCredential(
  client: AxiosInstance,
  input: CredentialInput,
): Promise<{ action: 'created' | 'updated'; id: number }> {
  const existing = (await listCredentials(client)).find((c) => c.name === input.name);

  if (existing) {
    const res = await client.put<{ success: boolean; message?: string }>(`/api/git-credentials/${existing.id}`, {
      name:        input.name,
      provider:    input.provider,
      username:    input.username ?? existing.username ?? null,
      token:       input.token,
      description: input.description ?? existing.description ?? '',
    });
    if (!res.data.success) throw new Error(res.data.message ?? 'Error al actualizar la credencial');
    return { action: 'updated', id: existing.id };
  }

  const res = await client.post<{ success: boolean; credential_id?: number | string; message?: string }>(
    '/api/git-credentials',
    {
      name:        input.name,
      provider:    input.provider,
      username:    input.username ?? null,
      token:       input.token,
      description: input.description ?? '',
    },
    { validateStatus: (s) => s < 500 },
  );
  if (!res.data.success || res.data.credential_id == null) {
    throw new Error(res.data.message ?? 'Error al crear la credencial');
  }
  return { action: 'created', id: Number(res.data.credential_id) };
}

export async function testCredential(client: AxiosInstance, nameOrId: string | number): Promise<ActionResult> {
  const cred = await resolveCredential(client, nameOrId);
  // 422 means "token invalid": a result, not a transport error.
  const res = await client.post<ActionResult>(`/api/git-credentials/${cred.id}/test`, undefined, {
    validateStatus: (s) => s === 200 || s === 422,
  });
  return res.data;
}

export async function deleteCredential(client: AxiosInstance, nameOrId: string | number): Promise<ActionResult & { name: string }> {
  const cred = await resolveCredential(client, nameOrId);
  const res = await client.delete<ActionResult>(`/api/git-credentials/${cred.id}`);
  return { ...res.data, name: cred.name };
}

// ─── CI (GitHub Actions) ─────────────────────────────────────────────────────

export interface DeployTokenInfo {
  app: string;
  repository: string;
  branch: string | null;
  auto_deploy: boolean;
  token: string;
}

/** Token de despliegue derivado del repositorio de la app (para el secreto SWARM_DEPLOY_TOKEN). */
export async function getDeployToken(client: AxiosInstance, nameOrId: string | number): Promise<DeployTokenInfo> {
  const { id } = await resolveApp(client, nameOrId);
  return (await client.get<DeployTokenInfo>(`/api/apps/${id}/deploy-token`)).data;
}
