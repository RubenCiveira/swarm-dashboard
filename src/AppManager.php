<?php
require_once 'ConfigManager.php';
require_once 'GitCredentialManager.php';
require_once 'DatabaseManager.php';
require_once 'ProxyRules.php';
require_once __DIR__ . '/deployer/DeployCommand.php';

class AppManager {
    private $db;
    private $gitCredentialManager;
    private $databaseManager;
    
    public function __construct(Database $database) {
        $this->db = $database->getPdo();
        $this->gitCredentialManager = new GitCredentialManager($database);
        $this->databaseManager = new DatabaseManager($database);
        
        // Crear directorio de datos si no existe
        if (!file_exists(__DIR__ . '/../data')) {
            mkdir(__DIR__ . '/../data', 0755, true);
        }
    }
    
    public function getAllApps() {
        $stmt = $this->db->query("
            SELECT a.*, d.name as database_name, d.db_type, d.status as db_status,
                   w.name as workspace_name, w.icon as workspace_icon, w.color as workspace_color
            FROM apps a 
            LEFT JOIN databases d ON a.database_id = d.id
            LEFT JOIN workspaces w ON a.workspace_id = w.id
            ORDER BY a.created_at DESC
        ");
        return $stmt->fetchAll(PDO::FETCH_ASSOC);
    }
    
    public function getApp($id) {
        $stmt = $this->db->prepare("
            SELECT a.*, d.name as database_name,
                   w.name as workspace_name, w.icon as workspace_icon, w.color as workspace_color
            FROM apps a 
            LEFT JOIN databases d ON a.database_id = d.id
            LEFT JOIN workspaces w ON a.workspace_id = w.id
            WHERE a.id = ?
        ");
        $stmt->execute([$id]);
        return $stmt->fetch(PDO::FETCH_ASSOC);
    }
    
    public function createApp($data) {
        try {
            // Validar datos
            if (empty($data['name']) || empty($data['repository']) || empty($data['hostname'])) {
                return ['success' => false, 'message' => 'Faltan campos obligatorios'];
            }
            if ($error = $this->hostnameError($data['hostname'], null)) {
                return ['success' => false, 'message' => $error];
            }
            $ephemeral = self::toFlag($data['ephemeral'] ?? false);
            if ($ephemeral && file_exists(ConfigManager::getDirectoryForHostname($data['hostname']))) {
                // Un entorno efímero se purga borrando su carpeta: nunca una que ya existía
                return ['success' => false, 'message' => "Ya existe la carpeta de {$data['hostname']}: una app efímera necesita una nueva"];
            }
            
            if (!self::isValidBranch($data['branch'] ?? null)) {
                return ['success' => false, 'message' => 'Nombre de rama no válido'];
            }
            try {
                $proxyRules = ProxyRules::toJson(ProxyRules::normalize($data['proxy_rules'] ?? null, $data['hostname'] ?? null));
            } catch (InvalidArgumentException $e) {
                return ['success' => false, 'message' => $e->getMessage()];
            }

            // Calcular directorio automáticamente basado en hostname
            $directory = ConfigManager::getDirectoryForHostname($data['hostname']);
        
            $stmt = $this->db->prepare("
                INSERT INTO apps (name, repository, hostname, directory, database_id, config_maps, git_credential_id, custom_git_token, log_type, log_path, trace_type, trace_path, cron_path, cron_period, workspace_id, build_output, branch, auto_deploy, proxy_rules, ephemeral) 
                VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)
            ");
            
            // Encriptar token personalizado si existe
            $customToken = null;
            if (!empty($data['custom_git_token'])) {
                $customToken = $this->gitCredentialManager->encryptToken($data['custom_git_token']);
            }
            $workspaceId = isset($data['workspace_id']) && $data['workspace_id'] !== '' ? (int)$data['workspace_id'] : null;
            $stmt->execute([
                $data['name'],
                $data['repository'],
                $data['hostname'],
                $directory,
                $data['database_id'] ?? null,
                $data['config_maps'] ?? '',
                $data['git_credential_id'] ?? null,
                $customToken,
                $data['log_type'] ?? null,
                $data['log_path'] ?? null,
                $data['trace_type'] ?? null,
                $data['trace_path'] ?? null,
                $data['cron_path'] ?? null,
                $data['cron_period'] ?? null,
                $workspaceId,
                self::normalizeBuildOutput($data['build_output'] ?? null),
                self::normalizeBranch($data['branch'] ?? null),
                self::toFlag($data['auto_deploy'] ?? false),
                $proxyRules,
                $ephemeral,
            ]);
            
            $appId = $this->db->lastInsertId();
            
            // Si se especificó una base de datos, verificar/configurar automáticamente
            if (!empty($data['database_id'])) {
                $dbResult = $this->databaseManager->testConnection($data['database_id']);
                if (!$dbResult['success']) {
                    // Intentar configurar la base de datos automáticamente
                    $setupResult = $this->databaseManager->createDatabaseAndUser($data['database_id']);
                    // No fallar la creación de la app si la BD falla, solo registrar
                }
            }
            
            return [
                'success' => true, 
                'message' => 'Aplicación creada exitosamente',
                'app_id' => $appId,
                'directory' => $directory
            ];
            
        } catch (PDOException $e) {
            return ['success' => false, 'message' => 'Error: ' . $e->getMessage()];
        }
    }
    
    public function updateApp($id, $data) {
        try {
            $current = $this->getApp($id);
            if (!$current) {
                return ['success' => false, 'message' => 'Aplicación no encontrada'];
            }
            if (empty($data['hostname'])) {
                return ['success' => false, 'message' => 'Faltan campos obligatorios'];
            }
            if ($error = $this->hostnameError($data['hostname'], (int)$id)) {
                return ['success' => false, 'message' => $error];
            }
            if (array_key_exists('ephemeral', $data) && $data['ephemeral'] !== null
                && self::toFlag($data['ephemeral']) !== (int)$current['ephemeral']) {
                return ['success' => false, 'message' => 'ephemeral solo se fija al crear la app'];
            }
            if ((int)$current['ephemeral'] === 1 && $data['hostname'] !== $current['hostname']) {
                return ['success' => false, 'message' => 'El hostname de una app efímera no se puede cambiar'];
            }
            if (!self::isValidBranch($data['branch'] ?? null)) {
                return ['success' => false, 'message' => 'Nombre de rama no válido'];
            }
            try {
                $proxyRules = ProxyRules::toJson(ProxyRules::normalize($data['proxy_rules'] ?? null, $data['hostname'] ?? null));
            } catch (InvalidArgumentException $e) {
                return ['success' => false, 'message' => $e->getMessage()];
            }
            // Calcular directorio automáticamente basado en hostname
            $directory = ConfigManager::getDirectoryForHostname($data['hostname']);
            
            $stmt = $this->db->prepare("
                UPDATE apps 
                SET name = ?, repository = ?, hostname = ?, directory = ?, 
                    database_id = ?, config_maps = ?, git_credential_id = ?, custom_git_token = ?, log_type = ?, log_path = ?, trace_type = ?, trace_path = ?, cron_path = ?, cron_period = ?, workspace_id = ?, build_output = ?, branch = ?, auto_deploy = ?, proxy_rules = ?, updated_at = CURRENT_TIMESTAMP
                WHERE id = ?
            ");
            $customToken = null;
            if (!empty($data['custom_git_token'])) {
                $customToken = $this->gitCredentialManager->encryptToken($data['custom_git_token']);
            }
            $workspaceId = isset($data['workspace_id']) && $data['workspace_id'] !== '' ? (int)$data['workspace_id'] : null;
            $stmt->execute([
                $data['name'],
                $data['repository'],
                $data['hostname'],
                $directory,
                $data['database_id'] ?? null,
                $data['config_maps'],
                $data['git_credential_id'] ?? null,
                $customToken,
                $data['log_type'] ?? null,
                $data['log_path'] ?? null,
                $data['trace_type'] ?? null,
                $data['trace_path'] ?? null,
                $data['cron_path'] ?? null,
                $data['cron_period'] ?? null,
                $workspaceId,
                self::normalizeBuildOutput($data['build_output'] ?? null),
                self::normalizeBranch($data['branch'] ?? null),
                self::toFlag($data['auto_deploy'] ?? false),
                $proxyRules,
                $id
            ]);
            
            return ['success' => true, 'message' => 'Aplicación actualizada exitosamente'];
            
        } catch (PDOException $e) {
            return ['success' => false, 'message' => 'Error: ' . $e->getMessage()];
        }
    }
    
    /**
     * Motivo por el que el hostname no vale, o null. Su carpeta es PUBLIC_PATH/hostname: nada de
     * "..", barras ni caracteres raros, y no puede compartirla con otra app.
     */
    private function hostnameError(string $hostname, ?int $exceptId): ?string {
        if (!preg_match('/^[A-Za-z0-9_]([A-Za-z0-9_-]*[A-Za-z0-9_])?(\.[A-Za-z0-9_]([A-Za-z0-9_-]*[A-Za-z0-9_])?)*$/', $hostname)
            || strlen($hostname) > 253) {
            return "Hostname no válido: {$hostname}";
        }
        $stmt = $this->db->prepare("SELECT name FROM apps WHERE lower(hostname) = lower(?) AND id <> ?");
        $stmt->execute([$hostname, $exceptId ?? 0]);
        $other = $stmt->fetchColumn();
        return $other === false ? null : "El hostname {$hostname} ya lo usa la app {$other}";
    }

    /**
     * Desmonta un entorno efímero: borra su carpeta, su base de datos si también es efímera y no la
     * usa otra app (DROP de la base y del usuario), y la app. Se niega con apps no efímeras.
     */
    public function purgeApp($id) {
        $app = $this->getApp($id);
        if (!$app) {
            return ['success' => false, 'message' => 'Aplicación no encontrada'];
        }
        if ((int)$app['ephemeral'] !== 1) {
            return ['success' => false, 'message' => "La app {$app['name']} no es efímera: no se purga (usa clean y delete)"];
        }
        // Mismo bloqueo que deployApp: no se purga a mitad de un despliegue
        $lock = fopen(sys_get_temp_dir() . "/swarm-deploy-{$app['id']}.lock", 'c');
        if ($lock) {
            flock($lock, LOCK_EX);
        }
        $log = "Purgando el entorno efímero {$app['name']}\n";

        $databaseId = $app['database_id'] ?? null;
        if ($databaseId) {
            $database = $this->databaseManager->getDatabase($databaseId);
            $stmt = $this->db->prepare("SELECT COUNT(*) FROM apps WHERE database_id = ? AND id <> ?");
            $stmt->execute([$databaseId, $id]);
            $shared = (int)$stmt->fetchColumn();
            if (!$database) {
                $databaseId = null;
            } elseif ((int)$database['ephemeral'] !== 1) {
                $log .= "Base de datos {$database['name']} no efímera: se conserva\n";
                $databaseId = null;
            } elseif ((int)$database['provisioned'] !== 1) {
                $log .= "Base de datos {$database['name']} no la creó swarm: se quita del dashboard sin borrarla\n";
            } elseif ($shared > 0) {
                $log .= "Base de datos {$database['name']} la usan otras {$shared} apps: se conserva\n";
                $databaseId = null;
            } else {
                $drop = $this->databaseManager->dropDatabaseAndUser($databaseId);
                if (!$drop['success']) {
                    return ['success' => false, 'message' => "No se pudo borrar la base de datos: {$drop['message']}", 'logs' => $log];
                }
                $log .= $drop['logs'] ?? "Base de datos {$database['name']} borrada\n";
            }
        }

        if (file_exists($app['directory'])) {
            if (!$this->deleteDirectory($app['directory'])) {
                return ['success' => false, 'message' => "No se pudo borrar {$app['directory']}", 'logs' => $log];
            }
            $log .= "Directorio borrado: {$app['directory']}\n";
        }

        $deleted = $this->deleteApp($id);
        if (!$deleted['success']) {
            return ['success' => false, 'message' => $deleted['message'], 'logs' => $log];
        }
        $log .= "App {$app['name']} eliminada\n";

        if ($databaseId) {
            $removed = $this->databaseManager->deleteDatabase($databaseId);
            $log .= $removed['success'] ? "Base de datos quitada del dashboard\n" : "⚠️  {$removed['message']}\n";
        }
        return ['success' => true, 'message' => "Entorno {$app['name']} purgado", 'logs' => $log];
    }

    /**
     * Carpeta de build relativa al repo, sin barras sobrantes ni "..": vacía → NULL (autodetectar).
     */
    private static function normalizeBuildOutput($value): ?string {
        $value = trim((string)($value ?? ''), " /");
        if ($value === '' || in_array('..', explode('/', $value), true)) {
            return null;
        }
        return $value;
    }

    /** Rama vacía → NULL (rama por defecto del repo). */
    private static function normalizeBranch($value): ?string {
        $value = trim((string)($value ?? ''));
        return $value === '' ? null : $value;
    }

    /** Nombres de rama seguros para pasar a git: sin espacios, "..", ni caracteres de shell. */
    public static function isValidBranch($value): bool {
        $value = trim((string)($value ?? ''));
        if ($value === '') {
            return true;
        }
        return (bool)preg_match('#^[A-Za-z0-9._/-]+$#', $value)
            && !str_contains($value, '..')
            && !str_starts_with($value, '-')
            && !str_starts_with($value, '/')
            && !str_ends_with($value, '/')
            && !str_ends_with($value, '.lock');
    }

    private static function toFlag($value): int {
        return filter_var($value, FILTER_VALIDATE_BOOLEAN) ? 1 : 0;
    }

    public function deleteApp($id) {
        try {
            // Eliminar logs primero
            $stmt = $this->db->prepare("DELETE FROM deployment_logs WHERE app_id = ?");
            $stmt->execute([$id]);
            
            // Eliminar aplicación
            $stmt = $this->db->prepare("DELETE FROM apps WHERE id = ?");
            $stmt->execute([$id]);
            
            return ['success' => true, 'message' => 'Aplicación eliminada exitosamente'];
            
        } catch (PDOException $e) {
            return ['success' => false, 'message' => 'Error: ' . $e->getMessage()];
        }
    }
    
    /**
     * Procesa las variables de plantilla en el contenido del .env
     */
    private function processEnvTemplate($envContent, $database) {
        if (!$database) {
            return $envContent;
        }
        
        // Desencriptar contraseña
        $dbPassword = $this->databaseManager->decryptPassword($database['db_password']);
        
        // Definir las variables de reemplazo
        $replacements = [
            '%DB_HOST%' => $database['db_host'],
            '%DB_PORT%' => $database['db_port'],
            '%DB_NAME%' => $database['db_name'],
            '%DB_USER%' => $database['db_username'],
            '%DB_PASS%' => $dbPassword,
            '%DB_TYPE%' => $database['db_type'] === 'pgsql' ? 'pgsql' : 'mysql',
            '%APP_NAME%' => '', // Se llenará en deployApp
            '%APP_URL%' => '', // Se llenará en deployApp
            '%APP_ENV%' => 'production'
        ];
        
        // Reemplazar las variables
        foreach ($replacements as $placeholder => $value) {
            $envContent = str_replace($placeholder, $value, $envContent);
        }
        
        return $envContent;
    }
    
    public function cleanApp($id) {
        $app = $this->getApp($id);
        if (!$app) {
            return ['success' => false, 'message' => 'Aplicación no encontrada'];
        }
        $logContent = "Iniciando borrado para {$app['name']}\n";
        if (file_exists($app['directory'])) {
            if ($this->deleteDirectory($app['directory'])) {
                $logContent .= "Directorio borrado: {$app['directory']}\n";
            } else {
                $logContent .= "⚠️ Error borrando el directorio: {$app['directory']}\n";
            }
        }
        return [
            'success' => true, 
            'message' => 'Despliegue completado exitosamente',
            'logs' => $logContent
        ];
    }

    /**
     * @param string|null   $trigger    Origen del despliegue para el log (p. ej. "push de GitHub abc123 por usuario").
     * @param string|null   $sha        Commit exacto a desplegar; debe pertenecer a la rama de la app.
     * @param callable|null $shouldSkip Se llama con el bloqueo ya tomado; si devuelve un motivo, no se despliega.
     */
    public function deployApp($id, ?string $trigger = null, ?string $sha = null, ?callable $shouldSkip = null) {
        $app = $this->getApp($id);
        if (!$app) {
            return ['success' => false, 'message' => 'Aplicación no encontrada'];
        }

        // Un despliegue a la vez por app (manual, CLI o webhook): el siguiente espera a que acabe.
        // El bloqueo se libera solo al salir de la función, al liberarse $lock.
        $lock = fopen(sys_get_temp_dir() . "/swarm-deploy-{$app['id']}.lock", 'c');
        if ($lock) {
            flock($lock, LOCK_EX);
        }

        if ($shouldSkip && ($reason = $shouldSkip())) {
            return ['success' => true, 'skipped' => true, 'message' => $reason, 'logs' => $reason];
        }
        if ($sha !== null && !preg_match('/^[0-9a-f]{7,40}$/i', $sha)) {
            return ['success' => false, 'message' => "SHA no válido: {$sha}", 'logs' => ''];
        }

        $logContent = "Iniciando despliegue para {$app['name']}\n";
        if ($trigger) {
            $logContent .= "Origen: {$trigger}\n";
        }
        $branch = !empty($app['branch']) && self::isValidBranch($app['branch']) ? $app['branch'] : null;
        $logContent .= "Rama: " . ($branch ?? 'por defecto del repositorio') . "\n";
        
        try {
            // Obtener configuración de PHP
            $phpExecutable = ConfigManager::getPhpExecutable();
            $logContent .= "Usando PHP: {$phpExecutable}\n";
            
            // Verificar que PHP esté disponible
            $phpVersion = shell_exec("{$phpExecutable} -v 2>&1");
            if (strpos($phpVersion, 'PHP') === false) {
                throw new Exception("PHP no encontrado en: {$phpExecutable}");
            }
            $logContent .= "Versión de PHP: " . trim(explode("\n", $phpVersion)[0]) . "\n";
            
            // Obtener información de la base de datos si está configurada
            $database = null;
            if (!empty($app['database_id'])) {
                $database = $this->databaseManager->getDatabase($app['database_id']);
                
                if ($database) {
                    $logContent .= "\n=== CONFIGURACIÓN DE BASE DE DATOS ===\n";
                    $logContent .= "Base de datos asociada: {$database['name']} ({$database['db_type']})\n";
                    
                    // Verificar conexión primero
                    $testResult = $this->databaseManager->testConnection($app['database_id']);
                    if (!$testResult['success']) {
                        $logContent .= "⚠️  Conexión fallida, intentando configurar base de datos...\n";
                        
                        // Intentar configurar la base de datos
                        $setupResult = $this->databaseManager->createDatabaseAndUser($app['database_id']);
                        if ($setupResult['success']) {
                            $logContent .= "✅ Base de datos configurada exitosamente\n";
                            if (isset($setupResult['logs'])) {
                                $logContent .= $setupResult['logs'];
                            }
                        } else {
                            $logContent .= "❌ Error configurando base de datos: " . $setupResult['message'] . "\n";
                            $logContent .= "⚠️  Continuando con el despliegue sin base de datos...\n";
                        }
                    } else {
                        $logContent .= "✅ Conexión a base de datos verificada\n";
                    }
                    
                    $logContent .= "=== FIN CONFIGURACIÓN BASE DE DATOS ===\n\n";
                }
            }
            
            // Obtener credenciales para el repositorio
            $credential = $this->gitCredentialManager->getCredentialForApp($id);
            [$envGit, $gitUrl] = $this->gitCredentialManager->buildGitUrl($app['repository'], $credential);

            if ($credential) {
                $logContent .= "Usando credenciales con $envGit para repositorio privado $gitUrl\n";
            }
            
            // Crear directorio si no existe
            if (!file_exists($app['directory'])) {
                mkdir($app['directory'], 0755, true);
                $logContent .= "Directorio creado: {$app['directory']}\n";
            }
            
            // Clonar o actualizar repositorio
            if (file_exists($app['directory'] . '/.git')) {
                // Actualizar repositorio existente - resetear cambios locales primero
                $logContent .= "Reseteando cambios locales y actualizando repositorio...\n";

                // Primero obtener la información del remoto
                $output = shell_exec("cd {$app['directory']} && ".$envGit . " git fetch origin 2>&1");
                $logContent .= "Obteniendo información del remoto:\n$output\n";

                // Rama a desplegar: la configurada o la rama por defecto del remoto
                $target = $branch;
                if (!$target) {
                    shell_exec("cd {$app['directory']} && ".$envGit . " git remote set-head origin --auto 2>&1");
                    $head = trim((string)shell_exec("cd {$app['directory']} && git symbolic-ref --short refs/remotes/origin/HEAD 2>/dev/null"));
                    $target = str_starts_with($head, 'origin/') ? substr($head, 7) : null;
                }
                if (!$target) {
                    throw new Exception("No se pudo determinar la rama por defecto del repositorio remoto");
                }
                $qBranch = escapeshellarg($target);
                $qRemote = escapeshellarg("origin/{$target}");
                exec("cd {$app['directory']} && git rev-parse --verify --quiet {$qRemote} 2>&1", $ignored, $code);
                if ($code !== 0) {
                    throw new Exception("La rama '{$target}' no existe en el repositorio remoto");
                }
                // Resetear cambios locales y situarse en la rama
                // If the checkout fails (e.g. an untracked file of the old branch is tracked in the new
                // one) the deployment fails: building would publish the previous code.
                $logContent .= "Reseteando y actualizando repositorio (rama {$target}):\n";
                deployRun("cd {$app['directory']} && git reset --hard && git checkout -B {$qBranch} {$qRemote} && git reset --hard {$qRemote}", $logContent);

                // Verificar el estado final
                $status = shell_exec("cd {$app['directory']} && ".$envGit . " git status --porcelain 2>&1");
                if (!$status || empty(trim($status))) {
                    $logContent .= "✅ Repositorio limpio y actualizado\n";
                } else {
                    $logContent .= "⚠️  Estado del repositorio:\n$status\n";
                }
            } else {
                // Clonar repositorio
                $branchArg = $branch ? '-b ' . escapeshellarg($branch) . ' ' : '';
                $output = shell_exec($envGit . " git clone {$branchArg}{$gitUrl} {$app['directory']} 2>&1");
                $logContent .= "Clonando repositorio:\n$output\n";
                if (!file_exists($app['directory'] . '/.git')) {
                    throw new Exception("No se pudo clonar el repositorio");
                }
            }

            // Commit concreto (CI / webhook): debe estar en la rama desplegada
            if ($sha !== null) {
                $qSha = escapeshellarg($sha);
                $current = trim((string)shell_exec("cd {$app['directory']} && git rev-parse --abbrev-ref HEAD 2>/dev/null"));
                exec("cd {$app['directory']} && git cat-file -e {$qSha}^{commit} 2>&1", $ignored, $code);
                if ($code !== 0) {
                    throw new Exception("El commit {$sha} no existe en el repositorio");
                }
                exec("cd {$app['directory']} && git merge-base --is-ancestor {$qSha} HEAD 2>&1", $ignored, $code);
                if ($code !== 0) {
                    throw new Exception("El commit {$sha} no pertenece a la rama {$current}");
                }
                $logContent .= "Fijando el commit solicitado {$sha}:\n";
                deployRun("cd {$app['directory']} && git reset --hard {$qSha}", $logContent);
            }
            $commit = trim((string)shell_exec("cd {$app['directory']} && git log -1 --format='%h %s' 2>&1"));
            $logContent .= "Commit desplegado: {$commit}\n";
            
            // Procesar archivo .env con variables de plantilla
            $this->deployConfigMaps($app, $database);
            try {
                if (file_exists($app['directory'] . '/composer.json')) {
                    require_once __DIR__ . '/deployer/DeployComposer.php';
                    $logContent .= deployWithComposer($app);
                } else if( file_exists($app['directory'] . '/angular.json')) {
                    require_once __DIR__ . '/deployer/DeployAngular.php';
                    $logContent .= deployWithAngular($app);
                } else if (file_exists($app['directory'] . '/package.json')) {
                    require_once __DIR__ . '/deployer/DeployNpm.php';
                    $logContent .= deployWithNpm($app);
                }
            } catch (DeployStepException $e) {
                // The build output written before the failure goes to the saved log too
                $logContent .= $e->getStepLog();
                throw new Exception("Falló la compilación: " . $e->getMessage(), 0, $e);
            }
            $this->deployConfigMaps($app, $database);
            $logContent .= $this->deployProxyRules($app);
            
            // Establecer permisos
            
            // Actualizar estado de la aplicación
            $stmt = $this->db->prepare("
                UPDATE apps 
                SET status = 'active', last_deployment = CURRENT_TIMESTAMP 
                WHERE id = ?
            ");
            $stmt->execute([$id]);
            
            $logContent .= "Despliegue completado exitosamente\n";
            
            // Guardar log
            $this->saveDeploymentLog($id, $logContent);
            
            return [
                'success' => true, 
                'message' => 'Despliegue completado exitosamente',
                'logs' => $logContent
            ];
            
        } catch (Exception $e) {
            $logContent .= "Error durante el despliegue: " . $e->getMessage() . "\n";
            $this->saveDeploymentLog($id, $logContent);
            
            return [
                'success' => false, 
                'message' => 'Error durante el despliegue: ' . $e->getMessage(),
                'logs' => $logContent
            ];
        }
    }

    private function deployConfigMaps($app, $database): string {
        $logContent = "";
        if (!empty($app['config_maps'])) {
            $files = json_decode($app['config_maps'], true);
            foreach($files as $filename => $filecontent) {

                $processedEnvContent = $this->processEnvTemplate($filecontent, $database);
                
                // Añadir variables adicionales de la aplicación
                $appReplacements = [
                    '%APP_NAME%' => $app['name'],
                    '%APP_URL%' => "https://{$app['hostname']}"
                ];
                
                foreach ($appReplacements as $placeholder => $value) {
                    $processedEnvContent = str_replace($placeholder, $value, $processedEnvContent);
                }
                $on = dirname($app['directory'] . '/' . $filename );
                if( !is_dir($on) ) {
                    mkdir($on, 0777, true);
                }
                file_put_contents($app['directory'] . '/' . $filename, $processedEnvContent);
                $logContent .= "Archivo $filename creado con variables procesadas\n";
                
                // Mostrar las variables que fueron reemplazadas
                preg_match_all('/%[A-Z_]+%/', $filecontent, $matches);
                if (!empty($matches[0])) {
                    $logContent .= "Variables de plantilla {$filename} en procesadas: " . implode(', ', array_unique($matches[0])) . "\n";
                }
            }
        }
        shell_exec("chown -R www-data:www-data {$app['directory']} 2>/dev/null");
        shell_exec("chmod -R 755 {$app['directory']}");
        $logContent .= "Permisos establecidos\n";
        return $logContent;
    }
    
    /**
     * Escribe las reglas de proxy en public/.htaccess (bloque "swarm-proxy", al principio). Va tras
     * los config_maps, así que también se combina con un .htaccess que llegue por config_maps.
     */
    private function deployProxyRules(array $app): string {
        $publicDir = rtrim($app['directory'], '/') . '/public';
        $htaccess = $publicDir . '/.htaccess';
        $rules = ProxyRules::normalize($app['proxy_rules'] ?? null, $app['hostname']);
        $existing = file_exists($htaccess) ? file_get_contents($htaccess) : null;
        if ($rules === [] && ($existing === null || !str_contains($existing, ProxyRules::BEGIN))) {
            return '';
        }
        if (!is_dir($publicDir)) {
            mkdir($publicDir, 0755, true);
        }
        $content = ProxyRules::applyToHtaccess($existing, $rules, file_exists($publicDir . '/index.html'));
        if ($content === null) {
            unlink($htaccess);
        } elseif (file_put_contents($htaccess, $content) === false) {
            throw new Exception("No se pudo escribir {$htaccess}");
        }
        if ($rules === []) {
            return "Reglas de proxy retiradas de public/.htaccess\n";
        }
        $log = "Reglas de proxy en public/.htaccess:\n";
        foreach ($rules as $rule) {
            $log .= "  {$rule['path']} → {$rule['target']}" . ($rule['strip_prefix'] ? '' : ' (sin quitar el prefijo)')
                . ($rule['websocket'] ? ' + websocket' : '') . "\n";
        }
        $needed = ['mod_rewrite', 'mod_headers', 'mod_proxy', 'mod_proxy_http'];
        if (array_filter($rules, fn($r) => $r['websocket'])) {
            $needed[] = 'mod_proxy_wstunnel';
        }
        if (function_exists('apache_get_modules')) {
            $missing = array_diff($needed, apache_get_modules());
            if ($missing) {
                $log .= "⚠️  Faltan módulos de Apache: " . implode(', ', $missing) . "\n";
            }
        } else {
            $log .= "Requiere en Apache: " . implode(', ', $needed)
                . "; en el virtual host, SSLProxyEngine On (destinos https) y AllowOverride FileInfo\n";
        }
        return $log;
    }

    private function saveDeploymentLog($appId, $logContent) {
        $stmt = $this->db->prepare("INSERT INTO deployment_logs (app_id, log_content) VALUES (?, ?)");
        $stmt->execute([$appId, $logContent]);
    }
    
    /** Most recent first (ties within the same second broken by insertion order). */
    public function getDeploymentLogs($appId, $limit = 10) {
        $limit = max(1, min(100, (int) $limit));
        $stmt = $this->db->prepare("
            SELECT log_content, deployment_date 
            FROM deployment_logs 
            WHERE app_id = ? 
            ORDER BY deployment_date DESC, id DESC 
            LIMIT ?
        ");
        $stmt->execute([$appId, $limit]);
        return $stmt->fetchAll(PDO::FETCH_ASSOC);
    }

    private function deleteDirectory(string $dir): bool {
        if (!is_dir($dir)) return false;
        $items = array_diff(scandir($dir), ['.', '..']);
        foreach ($items as $item) {
            $path = "$dir/$item";
            is_dir($path) ? $this->deleteDirectory($path) : unlink($path);
        }
        return rmdir($dir);
    }
}
?>
