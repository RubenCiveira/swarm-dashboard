# Apache CI/CD Manager

Sistema de gestión CI/CD sencillo para servidores Apache con múltiples dominios.

## Características

- ✅ Gestión visual de aplicaciones PHP
- ✅ Integración con repositorios Git
- ✅ Editor de archivos .env integrado (Monaco Editor)
- ✅ Despliegue automático con un clic
- ✅ Logs de despliegue detallados
- ✅ Gestión de bases de datos opcionales
- ✅ Interfaz web responsive

## Instalación

### Requisitos

- PHP 7.4 o superior
- Apache con mod_rewrite habilitado
- Git
- Composer
- SQLite (incluido en PHP)

### Pasos de instalación

1. **Clonar el repositorio:**
   \`\`\`bash
   git clone <tu-repositorio> apache-cicd-manager
   cd apache-cicd-manager
   \`\`\`

2. **Ejecutar el script de instalación:**
   \`\`\`bash
   chmod +x scripts/install.sh
   ./scripts/install.sh
   \`\`\`

3. **Configurar Apache:**
   
   Crear un VirtualHost para la aplicación:
   \`\`\`apache
   <VirtualHost *:80>
       ServerName cicd.tudominio.com
       DocumentRoot /ruta/a/apache-cicd-manager/public
       DirectoryIndex index.php
       
       <Directory /ruta/a/apache-cicd-manager/public>
           AllowOverride All
           Require all granted
       </Directory>
       
       ErrorLog ${APACHE_LOG_DIR}/cicd_error.log
       CustomLog ${APACHE_LOG_DIR}/cicd_access.log combined
   </VirtualHost>
   \`\`\`

4. **Reiniciar Apache:**
   \`\`\`bash
   sudo systemctl restart apache2
   \`\`\`

## Configuración

### Variables de entorno

Crea un archivo `.env` en la raíz del proyecto con la siguiente configuración:

\`\`\`env
# Ruta base donde se desplegarán las aplicaciones
PUBLIC_PATH=/var/www/html

# Secreto compartido con los webhooks de GitHub (despliegue automático al hacer push).
# Sin él, /api/webhooks/github rechaza todas las peticiones.
GITHUB_WEBHOOK_SECRET=un-secreto-largo-y-aleatorio

# Secreto con el que se derivan los tokens de despliegue de GitHub Actions (opcional).
# Si no se define, se genera automáticamente en data/deploy-token.secret.
# Cambiarlo invalida todos los tokens (hay que repetir "swarm ci setup" en cada repo).
# DEPLOY_TOKEN_SECRET=

# Otras configuraciones opcionales...
\`\`\`

### Estructura de directorios

Con la configuración `PUBLIC_PATH=/var/www/html`, las aplicaciones se desplegarán automáticamente en:

- `ejemplo.com` → `/var/www/html/ejemplo.com`
- `mi-app.local` → `/var/www/html/mi-app.local`
- `tienda.com` → `/var/www/html/tienda.com`

## Uso

### Crear una nueva aplicación

1. Accede a la interfaz web
2. Haz clic en "Nueva Aplicación"
3. Completa los campos:
   - **Nombre**: Nombre descriptivo de tu aplicación
   - **Repositorio Git**: URL del repositorio (HTTPS)
   - **Hostname**: Dominio donde se servirá la aplicación (el directorio se calculará automáticamente)
   - **Base de datos**: Nombre de la BD si es necesaria (opcional)
   - **Rama**: rama a desplegar (vacío = rama por defecto del repositorio)
   - **Token de despliegue** (solo al editar): token para GitHub Actions, ver [Despliegue desde GitHub Actions](#despliegue-desde-github-actions-con-condiciones-previas)
   - **Desplegar automáticamente**: despliega al hacer push a esa rama (ver [Despliegue automático](#despliegue-automático-webhook-de-github))
   - **Carpeta de build**: solo para proyectos npm; carpeta que genera `npm run build` (opcional, se autodetecta)
   - **Archivo .env**: Configuración de entorno

El sistema calculará automáticamente el directorio de instalación como `PUBLIC_PATH/hostname`.

### Desplegar una aplicación

1. Haz clic en el botón "Desplegar" de la aplicación
2. El sistema automáticamente:
   - Clona o actualiza el repositorio
   - Escribe los ficheros de configuración (.env y demás config maps)
   - Construye el proyecto según lo que encuentre en la raíz del repo
     (ver [Tipos de proyecto](#tipos-de-proyecto))
   - Configura permisos
   - Actualiza el estado

### Tipos de proyecto

Se usa el primero que coincida, comprobando la raíz del repositorio:

| Fichero en la raíz | Build | Qué se sirve |
|---|---|---|
| `composer.json` | `composer install --no-dev --optimize-autoloader` | el repo (PHP) |
| `angular.json` | `npm install` + `ng build --configuration=production` | `outputPath` del primer proyecto, copiado a `public/` |
| `package.json` | `npm ci` (o `npm install` sin lock) + `npm run build` | la carpeta de build, copiada a `public/` |
| ninguno | — | el repo tal cual |

Si un comando del build termina con error (también un script de Composer como `post-install-cmd`/`post-update-cmd`, que suele lanzar migraciones), o si falla el cambio de rama del repositorio, el despliegue queda **fallido** y el log guarda la salida del comando. En Angular, un `ng build` fallido no toca el `public/` publicado.

Los proyectos Node solo pueden ser **sitios estáticos** (SPA o generadores estáticos):
Apache sirve `public/` y no se arranca ningún proceso Node. Node 22 se descarga
automáticamente en `bin/` la primera vez.

### Despliegue automático (webhook de GitHub)

Una app con **Desplegar automáticamente** activado (`auto_deploy: true` en el descriptor) se
despliega cada vez que GitHub notifica un push a su rama. Si la app no fija rama, se usa la rama
por defecto del repositorio.

1. Define `GITHUB_WEBHOOK_SECRET` en el `.env` del servidor.
2. Activa el despliegue automático en la app (formulario web o descriptor).
3. Crea el webhook en el repositorio de GitHub (*Settings → Webhooks → Add webhook*):
   - **Payload URL**: `https://<servidor>/api/webhooks/github`
   - **Content type**: `application/json`
   - **Secret**: el valor de `GITHUB_WEBHOOK_SECRET`
   - **Events**: *Just the push event*

   O, con la CLI de GitHub (`gh`) autenticada como administrador del repo:

   ```bash
   swarm webhook mi-app --create        # pide el secreto, o usa $GITHUB_WEBHOOK_SECRET / --secret-stdin
   ```

   Crea el webhook (o lo actualiza si ya hay uno con la misma URL, sin duplicarlo) y espera el
   `ping` de GitHub para confirmar que el servidor acepta la firma. Sin `--create`,
   `swarm webhook <app>` solo muestra la URL y el comando `gh api` equivalente.

Funcionamiento:

- La petición se valida con la firma `X-Hub-Signature-256`; sin firma válida se responde 401.
- Se despliegan las apps con despliegue automático cuyo repositorio (da igual si es HTTPS o SSH,
  con o sin `.git`) y rama coinciden con el push. Se ignoran los tags y los borrados de rama.
- El webhook responde enseguida (202) y el despliegue sigue en segundo plano (`php deploy.php <id>`),
  porque GitHub corta a los 10 segundos. El resultado aparece en los logs de despliegue de la app,
  con el commit y quién hizo el push.
- No se ejecutan a la vez dos despliegues de la misma app: el siguiente espera a que termine el anterior.
- Al crear el webhook, GitHub envía un `ping`; en *Recent Deliveries* debe verse `200` con `{"message":"pong"}`.

El servidor tiene que ser accesible desde internet para que GitHub pueda llamarlo.

### Despliegue desde GitHub Actions (con condiciones previas)

En lugar de desplegar en cada push (webhook), un workflow de GitHub Actions puede pedir el
despliegue solo cuando se cumplen sus condiciones: tests en verde, cambios en ciertas rutas,
aprobación manual con *environments*, lanzamiento manual...

**Token de despliegue.** Cada repositorio tiene un token propio que no se guarda en ningún sitio:
se calcula como `HMAC-SHA256(secreto del servidor, URL normalizada del repositorio)`. Solo permite
desplegar apps de ese repositorio, y no sirve para nada más en el dashboard. Se ve en el formulario de
la app (*Token de despliegue*) y con `swarm ci token <app>`.

**Configuración desde la consola**, dentro del checkout del repositorio:

```bash
swarm ci setup mi-app
```

1. Guarda el token como secreto `SWARM_DEPLOY_TOKEN` del repo (con `gh secret set`, por stdin).
2. Genera `.github/workflows/swarm-deploy-mi-app.yml`, que se dispara con los push a la rama de la
   app y con `workflow_dispatch`.
3. Solo queda añadir las condiciones previas en el workflow (job `deploy` → `needs: [test]`,
   `environment: production`...) y hacer commit y push.

Opciones: `--print` (muestra el workflow sin tocar nada), `--dir <ruta>`, `--branch <rama>`,
`--no-secret`, `--force`. Si la app tiene además `auto_deploy`, desactívalo para no desplegar dos veces.

**Qué hace el workflow:**

- `POST /api/ci/deploy` con el commit exacto (`sha`) que ha pasado las condiciones previas. El servidor
  rechaza commits que no pertenecen a la rama de la app.
- El servidor pone el despliegue en cola y responde enseguida; el workflow consulta
  `GET /api/ci/deployments/{id}` hasta que termina, muestra el log y falla si el despliegue falla.
- Si se encolan varios despliegues de la misma app, se despliega el más reciente y los anteriores se
  marcan como `skipped`.

### Ver logs de despliegue

- Haz clic en "Logs" para ver el historial de despliegues
- Los logs incluyen detalles de cada paso del proceso

## Estructura del proyecto

\`\`\`
apache-cicd-manager/
├── public/
│   ├── index.php          # Punto de entrada
│   └── dashboard.html     # Interfaz web
├── src/
│   ├── Database.php       # Gestión de base de datos
│   └── AppManager.php     # Lógica de aplicaciones
├── data/
│   └── apps.db           # Base de datos SQLite
├── scripts/
│   ├── setup-database.sql # Script de BD
│   └── install.sh        # Script de instalación
├── composer.json
└── README.md
\`\`\`

## CLI (`swarm`)

```bash
cd cli && npm install && npm run link     # instala el comando swarm
swarm login -h https://mi-servidor/swarm-dashboard/public
swarm credentials add github-personal --from-gh   # registra el token de GitHub (o --token-stdin)
swarm apps push mi-app.swarm.yaml                 # crea o actualiza la app a partir del descriptor
swarm apps deploy mi-app
swarm apps logs mi-app
swarm webhook mi-app --create                     # crea el webhook de GitHub (despliegue al hacer push)
swarm ci setup mi-app                             # o GitHub Action con condiciones previas (desde el checkout)
swarm db list | create <nombre> | drop <nombre>   # bases de datos (ver "Entornos de prueba efímeros")
swarm cheatsheet                                  # chuleta completa
```

### Descriptor de aplicación

`swarm apps pull <app>` descarga el descriptor de una app existente; `swarm apps push <fichero>`
la crea o actualiza (por `name`). Usa `--dry-run` para ver la petición sin aplicarla.

```yaml
version: "1"
app:
  name: mi-app                     # clave para crear o actualizar
  repository: https://github.com/org/mi-app.git
  hostname: mi-app.example.com     # el directorio se calcula a partir del hostname
  workspace: personal/apps         # opcional; los niveles que falten se crean
  branch: main                     # opcional; por defecto, la rama por defecto del repo
  auto_deploy: true                # desplegar al hacer push a esa rama (webhook de GitHub)
  git_credential: github-personal  # nombre de una credencial (swarm credentials list)
  database: mi-app-db              # opcional: nombre de "swarm db list" (o database_id: 3)
  ephemeral: true                  # opcional, solo al crear: entorno de prueba purgable
  build:
    output: dist                   # solo proyectos npm; opcional (ver abajo)
  config_maps:                     # nombre de fichero → contenido
    .env: |
      APP_URL=%APP_URL%
      DB_HOST=%DB_HOST%
  proxy:                           # opcional; ver "Proxy hacia backends"
    - path: /api
      target: https://api.example.com
```

En `config_maps` se sustituyen `%APP_NAME%`, `%APP_URL%`, `%APP_ENV%` y, si hay base de datos,
`%DB_HOST%`, `%DB_PORT%`, `%DB_NAME%`, `%DB_USER%`, `%DB_PASS%` y `%DB_TYPE%`.

### Proyectos npm / TypeScript

Cualquier proyecto con `package.json` y un script `build` que genere un sitio estático
(Vite, React, Vue, Svelte, Astro estático, etc.) se despliega así:

1. Se escriben los `config_maps`, de modo que el `.env` ya existe al compilar.
2. Se borra de `public/` lo que no está versionado en git (restos del build anterior).
3. `npm ci` si hay `package-lock.json`, o `npm install` si no (se instalan también las `devDependencies`).
4. `npm run build`.
5. La carpeta de salida se copia a `public/`, y se borran `node_modules` y la carpeta del build.

**Carpeta de salida:** la de `build.output` (o el campo *Carpeta de build* del formulario web).
Si no se indica, se usa la primera que tenga `index.html` de entre `dist`, `build`, `out`,
`dist/browser`, `dist/*/` y `dist/*/browser`.

**Variables de entorno del build:** las que el bundler lee del `.env` (por ejemplo `VITE_*`)
se definen en `config_maps`:

```yaml
version: "1"
app:
  name: mi-spa
  repository: https://github.com/org/mi-spa.git
  hostname: mi-spa.example.com
  git_credential: github-personal
  build:
    output: dist
  config_maps:
    .env: |
      VITE_API_URL=https://api.example.com
```

```bash
swarm apps push mi-spa.swarm.yaml --dry-run   # revisar
swarm apps push mi-spa.swarm.yaml
swarm apps deploy mi-spa
swarm apps logs mi-spa                         # salida de npm si algo falla
```

Errores habituales (el despliegue queda marcado como fallido):

| Mensaje | Causa |
|---|---|
| `package.json no define el script "build"` | falta `scripts.build` |
| `El comando terminó con código N: ... run build` | el build falla; mira el log |
| `La carpeta de salida configurada "x" no existe` | `build.output` no coincide con lo que genera el build |
| `No se encontró la carpeta de salida del build` | el build no genera `dist`, `build` ni `out`: indica `build.output` |

`public/` se regenera en cada despliegue: no guardes ahí ficheros subidos a mano.
Los repos con `angular.json` siguen usando `ng build`, y los que tienen `composer.json` siguen usando Composer.

### Proxy hacia backends (SPA y API en el mismo origen)

Con `proxy` en el descriptor, Apache reenvía rutas del dominio de la app a un backend. La SPA
llama a `/api/...` en su propio origen y el navegador no hace peticiones entre orígenes: el
backend puede dejar CORS cerrado (sin orígenes permitidos) y las cookies pueden ser `SameSite=Strict`.

```yaml
version: "1"
app:
  name: mi-spa
  hostname: mi-spa.example.com
  config_maps:
    .env: |
      VITE_API_URL=/api
  proxy:
    - path: /api                         # mi-spa.example.com/api/x → https://api.example.com/x
      target: https://api.example.com
    - path: /v1
      target: https://appwrite.example.com/v1
      websocket: true                    # también los upgrades websocket (realtime)
    - path: /files
      target: https://files.example.com
      strip_prefix: false                # /files/x → https://files.example.com/files/x
```

| Campo | Valor |
|---|---|
| `path` | Prefijo público, p. ej. `/api`: letras, números y `. _ ~ -`, sin segmentos `.` ni `..`. Dos reglas no pueden solaparse. |
| `target` | Destino fijo, `http(s)://host[:puerto][/ruta]`, sin query, credenciales ni `%`. No puede ser el hostname de la propia app. |
| `strip_prefix` | Por defecto `true`: el backend no ve el prefijo. |
| `websocket` | Por defecto `false`. |

Las reglas se validan al guardar (formulario, API o `swarm apps push`) y se escriben al desplegar
en un bloque `# BEGIN swarm-proxy … # END swarm-proxy` al principio de `public/.htaccess`, antes
del fallback de la SPA o del front controller. Si la app no trae `.htaccess` y hay `index.html`,
se añade también el fallback de la SPA (`# BEGIN swarm-spa-fallback`). Si se quitan las reglas,
en el siguiente despliegue se retiran los bloques y queda el `.htaccess` de la app.

Qué hace cada regla:

- Reenvía el resto del path tal como llegó (sin decodificar) y la query. Rechaza los segmentos
  `.` y `..`, también codificados, para no salir de la ruta del destino: esas peticiones las
  resuelve la SPA.
- Quita las cabeceras `Forwarded` y `X-Forwarded-*` que manda el cliente y pone
  `X-Forwarded-Proto`; `mod_proxy` añade `X-Forwarded-For`, `X-Forwarded-Host` y `X-Forwarded-Server`.
- Devuelve al dominio de la app las redirecciones del backend (`Location`) y quita el `Domain`
  de sus cookies.

Requisitos del servidor, que no se pueden poner en un `.htaccess`:

- Módulos `mod_rewrite`, `mod_headers`, `mod_proxy`, `mod_proxy_http` y, con `websocket`,
  `mod_proxy_wstunnel`.
- En el virtual host de la app:

  ```apache
  SSLProxyEngine On               # destinos https; sin esto el proxy responde 500
  SSLProxyVerify require
  SSLProxyCheckPeerName On
  AllowEncodedSlashes NoDecode    # si la API recibe %2F en el path (sin esto, 404)
  <Directory /var/www/html/mi-spa.example.com/public>
      AllowOverride FileInfo      # RewriteRule, RequestHeader y Header
  </Directory>
  ```

El backend debe fiarse de `X-Forwarded-*` solo si la petición viene del Apache. No proxifiques un
proveedor OIDC: su `issuer` tiene que seguir siendo su propio dominio.

### Entornos de prueba efímeros (preparar → probar → borrar)

Una app o una base de datos **efímera** es un entorno de prueba: se crea, se prueba y se purga de
una vez. Con un hostname nuevo (p. ej. aleatorio), el manejador de nombres dinámicos del servidor
la sirve al instante desde `hosts/<hostname>/public`.

```bash
swarm login -h https://mi-servidor/swarm-dashboard/public --scope ephemeral --profile ci
export SWARM_PROFILE=ci            # o SWARM_SERVER + SWARM_TOKEN en CI

H=t$(openssl rand -hex 4).test.example.com
swarm db create test-pr123 --ephemeral                 # base + usuario nuevos, contraseña aleatoria
swarm apps push api.swarm.yaml --name test-pr123 --hostname $H --database test-pr123 --ephemeral
swarm apps deploy test-pr123                           # config_maps recibe %DB_HOST%, %DB_PASS%...
npx postman collection run ... --env-var base=https://$H   # o phpunit/playwright contra la URL
swarm apps delete test-pr123 --purge -y                # carpeta + app + DROP de la base y su usuario
```

`swarm db create <nombre>` deriva la base y el usuario del nombre (letras, números y `_`), o los
toma de `--db-name` y `--user`; `-t pgsql` para PostgreSQL; `--password-stdin` para dar la contraseña.
`swarm apps push` admite `--name`, `--hostname`, `--database` y `--ephemeral` para reutilizar un
descriptor en cada entorno.

Garantías:

- **Solo se borra lo efímero.** `apps delete --purge` se niega con apps no efímeras. Por API (CLI,
  CI, MCP) solo hay `DROP` de bases efímeras; las demás se borran desde la web.
- **Solo se borra lo que creó swarm.** Una base efímera se prepara solo si su base y su usuario no
  existen en el servidor, y solo entonces queda marcada para poder borrarla. Si la preparación
  falla a medias, se deshace lo creado. Su base, usuario, host y tipo no se pueden cambiar después.
- **Nada se comparte con lo real.** `ephemeral` solo se fija al crear. Una app efímera necesita un
  hostname nuevo, sin carpeta previa, y su hostname no se puede cambiar. Ninguna app puede repetir
  el hostname de otra.
- **Al purgar**, la base solo se borra si también es efímera, la creó swarm y no la usa otra app.

**Tokens restringidos (`--scope ephemeral`)**: pensados para CI. Leen los listados (apps, bases de
datos, workspaces, credenciales sin secretos) y solo crean, modifican, despliegan, purgan o borran
apps y bases de datos efímeras. Una app efímera solo puede asociarse a una base efímera (si no,
recibiría sus credenciales). No pueden tocar credenciales Git, backups ni nada más. La página de
aprobación del login indica el alcance del token.

Validaciones para todas las bases de datos: nombre de base y usuario con letras, números y `_`
(hasta 64 y 32), host sin caracteres de DSN y, en PostgreSQL, sin el prefijo reservado `pg_`.
El hostname de una app no admite `..`, barras ni espacios, porque es el nombre de su carpeta.

### Servidor MCP

`swarm mcp` expone el CLI como servidor MCP (stdio) para Claude y otros asistentes:
herramientas `apps_list`, `app_get`, `app_push`, `app_deploy`, `app_logs`, `app_purge`, `db_list`,
`db_create`, `credentials_list`, `credential_add`, `credential_test` y `swarm_usage`, más el prompt `register_app`.
El token nunca pasa por el asistente: `credential_add` lo lee de `gh auth token` o de una variable de entorno.

```bash
swarm mcp install     # lo registra en Claude Code (claude mcp add)
swarm mcp config      # configuración para Claude Desktop, Cursor y VS Code
```

## API Endpoints

- `GET /api/apps` - Listar aplicaciones
- `POST /api/apps` - Crear aplicación
- `GET /api/apps/{id}` - Obtener aplicación
- `PUT /api/apps/{id}` - Actualizar aplicación
- `DELETE /api/apps/{id}` - Eliminar aplicación
- `POST /api/apps/{id}/deploy` - Desplegar aplicación
- `POST /api/apps/{id}/purge` - Purgar una app efímera (carpeta, app y su base efímera)
- `GET|POST /api/databases`, `PUT|DELETE /api/databases/{id}` - Bases de datos
- `POST /api/databases/{id}/setup` - Crear la base y su usuario en el servidor
- `POST /api/databases/{id}/drop` - `DROP` de la base y su usuario (con token de API, solo efímeras)
- `GET /api/auth/login-request?scope=ephemeral` - Login del CLI con token restringido
- `POST /api/webhooks/github` - Webhook de GitHub (sin sesión; autenticado por firma HMAC)
- `GET /api/apps/{id}/deploy-token` - Token de despliegue de la app para GitHub Actions
- `POST /api/ci/deploy` - Encolar un despliegue desde CI (Bearer: token de despliegue del repo)
- `GET /api/ci/deployments/{id}` - Estado y log de un despliegue encolado (mismo token)
- `GET /api/apps/{id}/logs` - Obtener logs

## Configuración avanzada

### Personalizar rutas de instalación

Edita la variable `$appsPath` en `src/AppManager.php`:

\`\`\`php
private $appsPath = '/var/www/html'; // Cambia esta ruta
\`\`\`

### Configurar permisos personalizados

Modifica los comandos de permisos en el método `deployApp()`:

\`\`\`php
shell_exec("chown -R www-data:www-data {$app['directory']}");
shell_exec("chmod -R 755 {$app['directory']}");
\`\`\`

## Seguridad

- ⚠️ **Importante**: Este sistema ejecuta comandos del sistema
- Asegúrate de que solo usuarios autorizados tengan acceso
- Considera implementar autenticación adicional
- Revisa los permisos de archivos y directorios

## Desarrollo local

Para desarrollo, puedes usar el servidor integrado de PHP:

\`\`\`bash
composer start
\`\`\`

Luego accede a `http://localhost:8080`

## Contribuir

1. Fork el proyecto
2. Crea una rama para tu feature
3. Commit tus cambios
4. Push a la rama
5. Abre un Pull Request

## Licencia

MIT License - ver archivo LICENSE para detalles.
