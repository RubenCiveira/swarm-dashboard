import axios, { type AxiosInstance, type AxiosError } from 'axios';
import chalk from 'chalk';
import { resolveProfile, type Profile } from './config.js';

/**
 * @param exitOn401 when false (e.g. MCP server mode) a 401 throws instead of killing the process.
 */
export function makeClient(profile: Profile, exitOn401 = true): AxiosInstance {
  const base = profile.server.replace(/\/$/, '');

  const client = axios.create({
    baseURL: base,
    headers: {
      Authorization: `Bearer ${profile.token}`,
      'Content-Type': 'application/json',
      Accept: 'application/json',
    },
    // Allow self-signed certs in local dev
    httpsAgent: undefined,
  });

  client.interceptors.response.use(
    (r) => r,
    (err: AxiosError) => {
      if (err.response?.status === 401) {
        if (!exitOn401) {
          return Promise.reject(new Error('No autenticado o token expirado. Ejecuta: swarm login -h <url>'));
        }
        console.error(chalk.red('✗ No autenticado o token expirado. Ejecuta: swarm login -h <url>'));
        process.exit(1);
      }
      // 403 (token restringido), 400... → el mensaje del servidor en vez de "status code N"
      const data = err.response?.data as { error?: string; message?: string } | undefined;
      const message = data?.error ?? data?.message;
      if (err.response && message) {
        return Promise.reject(new Error(`${message} (HTTP ${err.response.status})`));
      }
      return Promise.reject(err);
    }
  );

  return client;
}

/** Builds a client from the active profile, applying an optional server override. */
export function clientFromProfile(serverOverride?: string, exitOn401 = true): AxiosInstance {
  const profile = resolveProfile(serverOverride);
  return makeClient(profile, exitOn401);
}

/** Unauthenticated client — only for login-request flow. */
export function anonClient(server: string): AxiosInstance {
  return axios.create({
    baseURL: server.replace(/\/$/, ''),
    headers: { 'Content-Type': 'application/json', Accept: 'application/json' },
  });
}
