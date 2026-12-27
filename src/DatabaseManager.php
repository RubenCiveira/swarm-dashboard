<?php

class DatabaseManager {
    private $db;
    
    public function __construct(Database $database) {
        $this->db = $database->getPdo();
    }
    
    public function getAllDatabases() {
        $stmt = $this->db->query("
            SELECT id, name, db_name, db_type, db_host, db_port, db_username, description, status, ephemeral, provisioned, created_at 
            FROM databases 
            ORDER BY name ASC
        ");
        return $stmt->fetchAll(PDO::FETCH_ASSOC);
    }
    
    public function getDatabase($id) {
        $stmt = $this->db->prepare("SELECT * FROM databases WHERE id = ?");
        $stmt->execute([$id]);
        return $stmt->fetch(PDO::FETCH_ASSOC);
    }
    
    public function createDatabase($data) {
        try {
            if (empty($data['name']) || empty($data['db_name']) || empty($data['db_type']) || 
                empty($data['db_username']) || empty($data['db_password'])) {
                return ['success' => false, 'message' => 'Faltan campos obligatorios'];
            }
            $data['db_host'] = $data['db_host'] ?? 'localhost';
            if ($error = $this->fieldsError($data, null)) {
                return ['success' => false, 'message' => $error];
            }
            $ephemeral = filter_var($data['ephemeral'] ?? false, FILTER_VALIDATE_BOOLEAN) ? 1 : 0;
            
            // Establecer puerto por defecto según el tipo
            $defaultPort = $data['db_type'] === 'pgsql' ? 5432 : 3306;
            $port = !empty($data['db_port']) ? (int)$data['db_port'] : $defaultPort;
            
            // Encriptar la contraseña
            $encryptedPassword = $this->encryptPassword($data['db_password']);
            
            $stmt = $this->db->prepare("
                INSERT INTO databases (name, db_name, db_type, db_host, db_port, db_username, db_password, description, ephemeral) 
                VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)
            ");
            
            $stmt->execute([
                $data['name'],
                $data['db_name'],
                $data['db_type'],
                $data['db_host'],
                $port,
                $data['db_username'],
                $encryptedPassword,
                $data['description'] ?? '',
                $ephemeral,
            ]);
            
            return [
                'success' => true, 
                'message' => 'Base de datos creada exitosamente',
                'database_id' => $this->db->lastInsertId()
            ];
            
        } catch (PDOException $e) {
            return ['success' => false, 'message' => 'Error: ' . $e->getMessage()];
        }
    }
    
    public function updateDatabase($id, $data) {
        try {
            $current = $this->getDatabase($id);
            if (!$current) {
                return ['success' => false, 'message' => 'Base de datos no encontrada'];
            }
            if ($error = $this->fieldsError($data, (int)$id)) {
                return ['success' => false, 'message' => $error];
            }
            if ((int)$current['ephemeral'] === 1) {
                // Lo que se borra al purgar no puede pasar a apuntar a otra base
                foreach (['db_name', 'db_username', 'db_host', 'db_type'] as $field) {
                    if ((string)$data[$field] !== (string)$current[$field]) {
                        return ['success' => false, 'message' => "En una base de datos efímera no se puede cambiar {$field}"];
                    }
                }
            }
            $encryptedPassword = !empty($data['db_password']) ? $this->encryptPassword($data['db_password']) : null;
            
            $defaultPort = $data['db_type'] === 'pgsql' ? 5432 : 3306;
            $port = !empty($data['db_port']) ? (int)$data['db_port'] : $defaultPort;
            
            if ($encryptedPassword) {
                $stmt = $this->db->prepare("
                    UPDATE databases 
                    SET name = ?, db_name = ?, db_type = ?, db_host = ?, db_port = ?, 
                        db_username = ?, db_password = ?, description = ?, updated_at = CURRENT_TIMESTAMP
                    WHERE id = ?
                ");
                $stmt->execute([
                    $data['name'],
                    $data['db_name'],
                    $data['db_type'],
                    $data['db_host'],
                    $port,
                    $data['db_username'],
                    $encryptedPassword,
                    $data['description'],
                    $id
                ]);
            } else {
                $stmt = $this->db->prepare("
                    UPDATE databases 
                    SET name = ?, db_name = ?, db_type = ?, db_host = ?, db_port = ?, 
                        db_username = ?, description = ?, updated_at = CURRENT_TIMESTAMP
                    WHERE id = ?
                ");
                $stmt->execute([
                    $data['name'],
                    $data['db_name'],
                    $data['db_type'],
                    $data['db_host'],
                    $port,
                    $data['db_username'],
                    $data['description'],
                    $id
                ]);
            }
            
            return ['success' => true, 'message' => 'Base de datos actualizada exitosamente'];
            
        } catch (PDOException $e) {
            return ['success' => false, 'message' => 'Error: ' . $e->getMessage()];
        }
    }
    
    /**
     * Nombres que acaban dentro del SQL de administración (CREATE/DROP con el usuario root) o del
     * DSN: solo letras, números y _ (el host, también . y -). Motivo del rechazo, o null.
     */
    private function identifiersError(array $data): ?string {
        if (!preg_match('/^[A-Za-z0-9_]{1,64}$/', (string)($data['db_name'] ?? ''))) {
            return 'Nombre de base de datos no válido (letras, números y _, hasta 64)';
        }
        if (!preg_match('/^[A-Za-z0-9_]{1,32}$/', (string)($data['db_username'] ?? ''))) {
            return 'Usuario de base de datos no válido (letras, números y _, hasta 32)';
        }
        if (!preg_match('/^[A-Za-z0-9.-]{1,253}$/', (string)($data['db_host'] ?? ''))) {
            return 'Host de base de datos no válido';
        }
        if (!in_array($data['db_type'] ?? '', ['mariadb', 'mysql', 'pgsql'], true)) {
            return 'Tipo de base de datos no válido (mariadb o pgsql)';
        }
        if ($data['db_type'] === 'pgsql' && (stripos($data['db_name'], 'pg_') === 0 || stripos($data['db_username'], 'pg_') === 0)) {
            return 'En PostgreSQL los nombres que empiezan por pg_ están reservados';
        }
        return null;
    }

    /** Además de los nombres: el nombre visible no se repite, ni la misma base o usuario en el mismo host. */
    private function fieldsError(array $data, ?int $exceptId): ?string {
        if ($error = $this->identifiersError($data)) {
            return $error;
        }
        $stmt = $this->db->prepare("
            SELECT name FROM databases
            WHERE id <> ? AND (name = ? OR (db_host = ? AND (db_name = ? OR db_username = ?)))
        ");
        $stmt->execute([$exceptId ?? 0, $data['name'] ?? '', $data['db_host'], $data['db_name'], $data['db_username']]);
        $other = $stmt->fetchColumn();
        return $other === false ? null : "Choca con la base de datos ya registrada {$other} (mismo nombre, base o usuario)";
    }

    /** Si la base o el usuario ya existen en el servidor, el motivo; si no, null. */
    private function existsError(PDO $pdo, array $database, string $type): ?string {
        if ($type === 'pgsql') {
            $db = $pdo->prepare("SELECT 1 FROM pg_database WHERE datname = ?");
            $user = $pdo->prepare("SELECT 1 FROM pg_roles WHERE rolname = ?");
        } else {
            $db = $pdo->prepare("SELECT 1 FROM information_schema.schemata WHERE schema_name = ?");
            $user = $pdo->prepare("SELECT 1 FROM mysql.user WHERE user = ?");
        }
        $db->execute([$database['db_name']]);
        if ($db->fetchColumn()) {
            return "La base {$database['db_name']} ya existe en el servidor: una base efímera tiene que ser nueva";
        }
        $user->execute([$database['db_username']]);
        if ($user->fetchColumn()) {
            return "El usuario {$database['db_username']} ya existe en el servidor: una base efímera necesita uno nuevo";
        }
        return null;
    }

    public function deleteDatabase($id) {
        try {
            // Verificar si hay aplicaciones usando esta base de datos
            $stmt = $this->db->prepare("SELECT COUNT(*) FROM apps WHERE database_id = ?");
            $stmt->execute([$id]);
            $count = $stmt->fetchColumn();
            
            if ($count > 0) {
                return ['success' => false, 'message' => "No se puede eliminar: $count aplicación(es) están usando esta base de datos"];
            }
            
            $stmt = $this->db->prepare("DELETE FROM databases WHERE id = ?");
            $stmt->execute([$id]);
            
            return ['success' => true, 'message' => 'Base de datos eliminada exitosamente'];
            
        } catch (PDOException $e) {
            return ['success' => false, 'message' => 'Error: ' . $e->getMessage()];
        }
    }
    
    public function testConnection($id) {
        $database = $this->getDatabase($id);
        if (!$database) {
            return ['success' => false, 'message' => 'Base de datos no encontrada'];
        }
        
        try {
            $password = $this->decryptPassword($database['db_password']);
            
            if ($database['db_type'] === 'pgsql') {
                $dsn = "pgsql:host={$database['db_host']};port={$database['db_port']};dbname=postgres";
                $pdo = new PDO($dsn, $database['db_username'], $password);
            } else {
                $dsn = "mysql:host={$database['db_host']};port={$database['db_port']}";
                $pdo = new PDO($dsn, $database['db_username'], $password);
            }
            
            // Actualizar estado a activo
            $stmt = $this->db->prepare("UPDATE databases SET status = 'active' WHERE id = ?");
            $stmt->execute([$id]);
            
            return ['success' => true, 'message' => 'Conexión exitosa'];
            
        } catch (PDOException $e) {
            // Actualizar estado a error
            $stmt = $this->db->prepare("UPDATE databases SET status = 'error' WHERE id = ?");
            $stmt->execute([$id]);
            
            return ['success' => false, 'message' => 'Error de conexión: ' . $e->getMessage()];
        }
    }
    
    public function createDatabaseAndUser($id) {
        $database = $this->getDatabase($id);
        if (!$database) {
            return ['success' => false, 'message' => 'Base de datos no encontrada'];
        }
        
        $password = $this->decryptPassword($database['db_password']);
        $logContent = "Configurando base de datos: {$database['name']}\n";
        if ($error = $this->identifiersError($database)) {
            return ['success' => false, 'message' => $error];
        }
        // Hasta que swarm la haya creado, una base efímera tiene que ser nueva (base y usuario): al
        // purgar se borran, y no pueden ser unos que ya existían. Si falla a medias, se deshace.
        $database['fresh_only'] = (int)$database['ephemeral'] === 1 && (int)$database['provisioned'] !== 1;
        
        try {
            if ($database['db_type'] === 'pgsql') {
                $result = $this->setupPostgreSQL($database, $password);
            } else {
                $result = $this->setupMariaDB($database, $password);
            }
            
            if ($result['success']) {
                $stmt = $this->db->prepare("UPDATE databases SET status = 'active' WHERE id = ?");
                $stmt->execute([$id]);
                if ($database['fresh_only']) {
                    $this->db->prepare("UPDATE databases SET provisioned = 1 WHERE id = ?")->execute([$id]);
                }
            }
            
            return $result;
            
        } catch (Exception $e) {
            return ['success' => false, 'message' => 'Error: ' . $e->getMessage()];
        }
    }
    
    private function setupPostgreSQL($database, $password) {
        $logContent = "Configurando PostgreSQL...\n";
        $pdo = null;
        $created = ['db' => false, 'user' => false];
        
        try {
            // Conectar como superusuario (postgres)
            $dsn = "pgsql:host={$database['db_host']};port={$database['db_port']};dbname=postgres";
            $pdo = new PDO($dsn, ConfigManager::get('PG_SQL_USER'), ConfigManager::get('PG_SQL_PASS'));
            $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
            if ($database['fresh_only'] && ($error = $this->existsError($pdo, $database, 'pgsql'))) {
                return ['success' => false, 'message' => $error];
            }
            
            // Crear base de datos si no existe
            $stmt = $pdo->prepare("SELECT 1 FROM pg_database WHERE datname = ?");
            $stmt->execute([$database['db_name']]);
            if (!$stmt->fetch()) {
                $pdo->exec("CREATE DATABASE \"{$database['db_name']}\"");
                $created['db'] = true;
                $logContent .= "Base de datos '{$database['db_name']}' creada\n";
            }
            
            // Crear usuario si no existe
            $stmt = $pdo->prepare("SELECT 1 FROM pg_roles WHERE rolname = ?");
            $stmt->execute([$database['db_username']]);
            if (!$stmt->fetch()) {
                $pdo->exec("CREATE USER \"{$database['db_username']}\" WITH PASSWORD " . $pdo->quote($password));
                $created['user'] = true;
                $logContent .= "Usuario '{$database['db_username']}' creado\n";
            }
            
            // Otorgar permisos
            $pdo->exec("GRANT ALL PRIVILEGES ON DATABASE \"{$database['db_name']}\" TO \"{$database['db_username']}\"");
            $logContent .= "Permisos otorgados\n";
            
            return ['success' => true, 'message' => 'PostgreSQL configurado exitosamente', 'logs' => $logContent];
            
        } catch (PDOException $e) {
            $undone = $database['fresh_only'] && $pdo ? $this->undo($pdo, $database, $created, 'pgsql') : '';
            return ['success' => false, 'message' => 'Error PostgreSQL: ' . $e->getMessage() . $undone];
        }
    }
    
    private function setupMariaDB($database, $password) {
        $logContent = "Configurando MariaDB/MySQL...\n";
        $pdo = null;
        $created = ['db' => false, 'user' => false];
        
        try {
            // Conectar como root
            $dsn = "mysql:host={$database['db_host']};port={$database['db_port']}";
            $pdo = new PDO($dsn, ConfigManager::get('MARIA_DB_USER'), ConfigManager::get('MARIA_DB_PASS'));
            $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
            if ($database['fresh_only'] && ($error = $this->existsError($pdo, $database, 'mariadb'))) {
                return ['success' => false, 'message' => $error];
            }
            
            // Crear base de datos si no existe (con fresh_only ya se ha visto que no existían)
            $pdo->exec("CREATE DATABASE IF NOT EXISTS `{$database['db_name']}`");
            $created['db'] = $database['fresh_only'];
            $logContent .= "Base de datos '{$database['db_name']}' verificada/creada\n";
            
            // Crear usuario si no existe
            $pdo->exec("CREATE USER IF NOT EXISTS '{$database['db_username']}'@'localhost' IDENTIFIED BY " . $pdo->quote($password));
            $created['user'] = $database['fresh_only'];
            $logContent .= "Usuario '{$database['db_username']}' verificado/creado\n";
            
            // Otorgar permisos
            $pdo->exec("GRANT ALL PRIVILEGES ON `{$database['db_name']}`.* TO '{$database['db_username']}'@'localhost'");
            $pdo->exec("FLUSH PRIVILEGES");
            $logContent .= "Permisos otorgados\n";
            
            return ['success' => true, 'message' => 'MariaDB/MySQL configurado exitosamente', 'logs' => $logContent];
            
        } catch (PDOException $e) {
            $undone = $database['fresh_only'] && $pdo ? $this->undo($pdo, $database, $created, 'mariadb') : '';
            return ['success' => false, 'message' => 'Error MariaDB/MySQL: ' . $e->getMessage() . $undone];
        }
    }

    /** Deshace lo que una preparación fallida de una base nueva llegó a crear. */
    private function undo(PDO $pdo, array $database, array $created, string $type): string {
        try {
            if ($type === 'pgsql') {
                if ($created['user']) $pdo->exec("DROP USER IF EXISTS \"{$database['db_username']}\"");
                if ($created['db']) $pdo->exec("DROP DATABASE IF EXISTS \"{$database['db_name']}\"");
            } else {
                if ($created['user']) $pdo->exec("DROP USER IF EXISTS '{$database['db_username']}'@'localhost'");
                if ($created['db']) $pdo->exec("DROP DATABASE IF EXISTS `{$database['db_name']}`");
            }
            return ($created['db'] || $created['user']) ? ' (se ha deshecho lo creado)' : '';
        } catch (PDOException $e) {
            return ' (y no se pudo deshacer: ' . $e->getMessage() . ')';
        }
    }
    
    /**
     * DROP de la base y de su usuario. Con $requireEphemeral (peticiones con token de API) solo
     * para bases efímeras: el borrado de una base real queda para la web.
     */
    public function dropDatabaseAndUser($id, bool $requireEphemeral = false) {
        $database = $this->getDatabase($id);
        if (!$database) {
            return ['success' => false, 'message' => 'Base de datos no encontrada'];
        }
        if ($requireEphemeral && (int)$database['ephemeral'] !== 1) {
            return ['success' => false, 'message' => "La base de datos {$database['name']} no es efímera: bórrala desde la web"];
        }
        if ((int)$database['ephemeral'] === 1 && (int)$database['provisioned'] !== 1) {
            return ['success' => false, 'message' => "La base de datos {$database['name']} no la creó swarm: no se borra en el servidor"];
        }
        if ($error = $this->identifiersError($database)) {
            return ['success' => false, 'message' => $error];
        }
        
        $password = $this->decryptPassword($database['db_password']);
        $logContent = "Eliminando base de datos y usuario: {$database['name']}\n";
        
        try {
            if ($database['db_type'] === 'pgsql') {
                $result = $this->dropPostgreSQL($database, $password);
            } else {
                $result = $this->dropMariaDB($database, $password);
            }
            
            if ($result['success']) {
                $stmt = $this->db->prepare("UPDATE databases SET status = 'inactive', provisioned = 0 WHERE id = ?");
                $stmt->execute([$id]);
            }
            
            return $result;
            
        } catch (Exception $e) {
            return ['success' => false, 'message' => 'Error: ' . $e->getMessage()];
        }
    }

    private function dropPostgreSQL($database, $password) {
        $logContent = "Eliminando PostgreSQL...\n";
        
        try {
            // Conectar como superusuario (postgres)
            $dsn = "pgsql:host={$database['db_host']};port={$database['db_port']};dbname=postgres";
            $pdo = new PDO($dsn, ConfigManager::get('PG_SQL_USER'), ConfigManager::get('PG_SQL_PASS'));
            
            // Terminar conexiones activas a la base de datos
            $pdo->prepare("SELECT pg_terminate_backend(pid) FROM pg_stat_activity WHERE datname = ? AND pid <> pg_backend_pid()")->execute([$database['db_name']]);
            $logContent .= "Conexiones activas terminadas\n";
            
            // Eliminar base de datos
            $pdo->exec("DROP DATABASE IF EXISTS \"{$database['db_name']}\"");
            $logContent .= "Base de datos '{$database['db_name']}' eliminada\n";
            
            // Eliminar usuario
            $pdo->exec("DROP USER IF EXISTS \"{$database['db_username']}\"");
            $logContent .= "Usuario '{$database['db_username']}' eliminado\n";
            
            return ['success' => true, 'message' => 'PostgreSQL eliminado exitosamente', 'logs' => $logContent];
            
        } catch (PDOException $e) {
            return ['success' => false, 'message' => 'Error PostgreSQL: ' . $e->getMessage()];
        }
    }

    private function dropMariaDB($database, $password) {
        $logContent = "Eliminando MariaDB/MySQL...\n";
        
        try {
            // Conectar como root
            $dsn = "mysql:host={$database['db_host']};port={$database['db_port']}";
            $pdo = new PDO($dsn, ConfigManager::get('MARIA_DB_USER'), ConfigManager::get('MARIA_DB_PASS'));
            
            // Eliminar base de datos
            $pdo->exec("DROP DATABASE IF EXISTS `{$database['db_name']}`");
            $logContent .= "Base de datos '{$database['db_name']}' eliminada\n";
            
            // Eliminar usuario
            $pdo->exec("DROP USER IF EXISTS '{$database['db_username']}'@'localhost'");
            $pdo->exec("FLUSH PRIVILEGES");
            $logContent .= "Usuario '{$database['db_username']}' eliminado\n";
            
            return ['success' => true, 'message' => 'MariaDB/MySQL eliminado exitosamente', 'logs' => $logContent];
            
        } catch (PDOException $e) {
            return ['success' => false, 'message' => 'Error MariaDB/MySQL: ' . $e->getMessage()];
        }
    }

    public function createBackup($id) {
        $database = $this->getDatabase($id);
        if (!$database) {
            return ['success' => false, 'message' => 'Base de datos no encontrada'];
        }
        
        $password = $this->decryptPassword($database['db_password']);
        $timestamp = date('Y-m-d_H-i-s');
        $backupDir = __DIR__ . '/../data/backups';
        
        // Crear directorio de backups si no existe
        if (!file_exists($backupDir)) {
            mkdir($backupDir, 0755, true);
        }
        
        $backupFile = "{$backupDir}/{$database['db_name']}_{$timestamp}.sql";
        $logContent = "Creando backup de: {$database['name']}\n";
        
        try {
            if ($database['db_type'] === 'pgsql') {
                $result = $this->backupPostgreSQL($database, $password, $backupFile);
            } else {
                $result = $this->backupMariaDB($database, $password, $backupFile);
            }
            
            if ($result['success']) {
                // Comprimir el backup
                $compressedFile = $backupFile . '.gz';
                if (function_exists('gzencode')) {
                    $data = file_get_contents($backupFile);
                    file_put_contents($compressedFile, gzencode($data, 9));
                    unlink($backupFile); // Eliminar archivo sin comprimir
                    $result['backup_file'] = basename($compressedFile);
                    $result['backup_size'] = $this->formatBytes(filesize($compressedFile));
                } else {
                    $result['backup_file'] = basename($backupFile);
                    $result['backup_size'] = $this->formatBytes(filesize($backupFile));
                }
            }
            
            return $result;
            
        } catch (Exception $e) {
            return ['success' => false, 'message' => 'Error: ' . $e->getMessage()];
        }
    }

    private function backupPostgreSQL($database, $password, $backupFile) {
        $logContent = "Creando backup PostgreSQL...\n";
        
        try {
            // Usar pg_dump para crear el backup
            $pgDumpCmd = "PGPASSWORD='{$password}' pg_dump -h {$database['db_host']} -p {$database['db_port']} -U {$database['db_username']} -d {$database['db_name']} --no-password --clean --if-exists > {$backupFile} 2>&1";
            
            $output = shell_exec($pgDumpCmd);
            $logContent .= "Comando ejecutado: pg_dump\n";
            
            if (file_exists($backupFile) && filesize($backupFile) > 0) {
                $logContent .= "Backup creado exitosamente\n";
                return ['success' => true, 'message' => 'Backup PostgreSQL creado exitosamente', 'logs' => $logContent];
            } else {
                return ['success' => false, 'message' => 'Error creando backup PostgreSQL: ' . $output];
            }
            
        } catch (Exception $e) {
            return ['success' => false, 'message' => 'Error PostgreSQL backup: ' . $e->getMessage()];
        }
    }

    private function backupMariaDB($database, $password, $backupFile) {
        $logContent = "Creando backup MariaDB/MySQL...\n";
        
        try {
            // Usar mysqldump para crear el backup
            $mysqldumpCmd = "mysqldump -h {$database['db_host']} -P {$database['db_port']} -u {$database['db_username']} -p'{$password}' --single-transaction --routines --triggers {$database['db_name']} > {$backupFile} 2>&1";
            
            $output = shell_exec($mysqldumpCmd);
            $logContent .= "Comando ejecutado: mysqldump\n";
            
            if (file_exists($backupFile) && filesize($backupFile) > 0) {
                $logContent .= "Backup creado exitosamente\n";
                return ['success' => true, 'message' => 'Backup MariaDB/MySQL creado exitosamente', 'logs' => $logContent];
            } else {
                return ['success' => false, 'message' => 'Error creando backup MariaDB/MySQL: ' . $output];
            }
            
        } catch (Exception $e) {
            return ['success' => false, 'message' => 'Error MariaDB/MySQL backup: ' . $e->getMessage()];
        }
    }

    public function restoreBackup($id, $backupFileName) {
        $database = $this->getDatabase($id);
        if (!$database) {
            return ['success' => false, 'message' => 'Base de datos no encontrada'];
        }
        
        $backupDir = __DIR__ . '/../data/backups';
        $backupFile = $backupDir . '/' . $backupFileName;
        
        if (!file_exists($backupFile)) {
            return ['success' => false, 'message' => 'Archivo de backup no encontrado'];
        }
        
        $password = $this->decryptPassword($database['db_password']);
        $logContent = "Restaurando backup: {$backupFileName}\n";
        
        try {
            // Descomprimir si es necesario
            $sqlFile = $backupFile;
            if (pathinfo($backupFile, PATHINFO_EXTENSION) === 'gz') {
                $sqlFile = str_replace('.gz', '', $backupFile);
                $compressedData = file_get_contents($backupFile);
                $decompressedData = gzdecode($compressedData);
                file_put_contents($sqlFile, $decompressedData);
                $logContent .= "Archivo descomprimido\n";
            }
            
            if ($database['db_type'] === 'pgsql') {
                $result = $this->restorePostgreSQL($database, $password, $sqlFile);
            } else {
                $result = $this->restoreMariaDB($database, $password, $sqlFile);
            }
            
            // Limpiar archivo temporal si se descomprimió
            if ($sqlFile !== $backupFile && file_exists($sqlFile)) {
                unlink($sqlFile);
            }
            
            return $result;
            
        } catch (Exception $e) {
            return ['success' => false, 'message' => 'Error: ' . $e->getMessage()];
        }
    }

    private function restorePostgreSQL($database, $password, $sqlFile) {
        $logContent = "Restaurando PostgreSQL...\n";
        
        try {
            // Usar psql para restaurar el backup
            $psqlCmd = "PGPASSWORD='{$password}' psql -h {$database['db_host']} -p {$database['db_port']} -U {$database['db_username']} -d {$database['db_name']} -f {$sqlFile} 2>&1";
            
            $output = shell_exec($psqlCmd);
            $logContent .= "Comando ejecutado: psql\n";
            $logContent .= "Salida: " . substr($output, 0, 500) . "\n";
            
            return ['success' => true, 'message' => 'Backup PostgreSQL restaurado exitosamente', 'logs' => $logContent];
            
        } catch (Exception $e) {
            return ['success' => false, 'message' => 'Error PostgreSQL restore: ' . $e->getMessage()];
        }
    }

    private function restoreMariaDB($database, $password, $sqlFile) {
        $logContent = "Restaurando MariaDB/MySQL...\n";
        
        try {
            // Usar mysql para restaurar el backup
            $mysqlCmd = "mysql -h {$database['db_host']} -P {$database['db_port']} -u {$database['db_username']} -p'{$password}' {$database['db_name']} < {$sqlFile} 2>&1";
            
            $output = shell_exec($mysqlCmd);
            $logContent .= "Comando ejecutado: mysql\n";
            $logContent .= "Salida: " . substr($output, 0, 500) . "\n";
            
            return ['success' => true, 'message' => 'Backup MariaDB/MySQL restaurado exitosamente', 'logs' => $logContent];
            
        } catch (Exception $e) {
            return ['success' => false, 'message' => 'Error MariaDB/MySQL restore: ' . $e->getMessage()];
        }
    }

    public function listBackups($id = null) {
        $backupDir = __DIR__ . '/../data/backups';
        
        if (!file_exists($backupDir)) {
            return [];
        }
        
        $backups = [];
        $files = scandir($backupDir);
        
        foreach ($files as $file) {
            if ($file === '.' || $file === '..') continue;
            
            $filePath = $backupDir . '/' . $file;
            if (!is_file($filePath)) continue;
            
            // Extraer información del nombre del archivo
            $parts = explode('_', $file);
            if (count($parts) < 2) continue;
            
            $dbName = $parts[0];
            $timestamp = str_replace(['.sql', '.gz'], '', implode('_', array_slice($parts, 1)));
            
            // Si se especifica un ID, filtrar por nombre de BD
            if ($id !== null) {
                $database = $this->getDatabase($id);
                if (!$database || $database['db_name'] !== $dbName) {
                    continue;
                }
            }
            
            $backups[] = [
                'filename' => $file,
                'database_name' => $dbName,
                'timestamp' => $timestamp,
                'date' => $this->parseBackupDate($timestamp),
                'size' => $this->formatBytes(filesize($filePath)),
                'compressed' => pathinfo($file, PATHINFO_EXTENSION) === 'gz'
            ];
        }
        
        // Ordenar por fecha descendente
        usort($backups, function($a, $b) {
            return strtotime($b['date']) - strtotime($a['date']);
        });
        
        return $backups;
    }

    public function deleteBackup($backupFileName) {
        $backupDir = __DIR__ . '/../data/backups';
        $backupFile = $backupDir . '/' . $backupFileName;
        
        if (!file_exists($backupFile)) {
            return ['success' => false, 'message' => 'Archivo de backup no encontrado'];
        }
        
        try {
            unlink($backupFile);
            return ['success' => true, 'message' => 'Backup eliminado exitosamente'];
        } catch (Exception $e) {
            return ['success' => false, 'message' => 'Error eliminando backup: ' . $e->getMessage()];
        }
    }

    private function formatBytes($size, $precision = 2) {
        $units = ['B', 'KB', 'MB', 'GB', 'TB'];
        
        for ($i = 0; $size > 1024 && $i < count($units) - 1; $i++) {
            $size /= 1024;
        }
        
        return round($size, $precision) . ' ' . $units[$i];
    }

    private function parseBackupDate($timestamp) {
        // Convertir formato Y-m-d_H-i-s a fecha legible
        $dateTime = DateTime::createFromFormat('Y-m-d_H-i-s', $timestamp);
        return $dateTime ? $dateTime->format('Y-m-d H:i:s') : $timestamp;
    }
    
    private function encryptPassword($password) {
        $key = hash('sha256', 'cicd-db-secret-key', true);
        $iv = openssl_random_pseudo_bytes(16);
        $encrypted = openssl_encrypt($password, 'AES-256-CBC', $key, 0, $iv);
        return base64_encode($iv . $encrypted);
    }
    
    public function decryptPassword($encryptedPassword) {
        $key = hash('sha256', 'cicd-db-secret-key', true);
        $data = base64_decode($encryptedPassword);
        $iv = substr($data, 0, 16);
        $encrypted = substr($data, 16);
        return openssl_decrypt($encrypted, 'AES-256-CBC', $key, 0, $iv);
    }
}
?>
