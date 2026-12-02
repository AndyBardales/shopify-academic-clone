<?php
/**
 * ShopCMS - Asistente de Instalación y Reparación Web
 * Estilo guiado (WordPress-like) con diseño Polaris Shopify
 */

if (session_status() === PHP_SESSION_NONE) {
    @ini_set('session.use_strict_mode', '1');
    @ini_set('session.use_only_cookies', '1');
    session_set_cookie_params([
        'lifetime' => 0,
        'path' => '/',
        'secure' => (!empty($_SERVER['HTTPS']) && strtolower((string)$_SERVER['HTTPS']) !== 'off'),
        'httponly' => true,
        'samesite' => 'Lax',
    ]);
    session_start();
}

if (!headers_sent()) {
    header('X-Content-Type-Options: nosniff');
    header('X-Frame-Options: DENY');
    header('Referrer-Policy: strict-origin-when-cross-origin');
}

if (empty($_SESSION['install_csrf'])) {
    $_SESSION['install_csrf'] = bin2hex(random_bytes(32));
}
$installCsrf = $_SESSION['install_csrf'];

require_once dirname(__DIR__) . '/app/Core/DemoDataManager.php';
use ShopCMS\Core\DemoDataManager;

$configFile = dirname(__DIR__) . '/config.php';
$rawStep = (string)($_GET['step'] ?? '1');
$isSeedStep = ($rawStep === 'seed');
$step = $isSeedStep ? 4 : (int)$rawStep;
if ($step < 1 || $step > 4) {
    $step = 1;
}
$action = ($_SERVER['REQUEST_METHOD'] === 'POST') ? (string)($_POST['action'] ?? ($_GET['action'] ?? '')) : (string)($_GET['action'] ?? '');
$reason = $_GET['reason'] ?? '';
$error = isset($_GET['error']) ? urldecode($_GET['error']) : null;
$success = null;
$demoPresets = DemoDataManager::presets();

// =========================================================================
// MODO REPARACIÓN AUTOMÁTICA
// Si config.php ya existe, verificar el estado real de la base de datos
// =========================================================================
$configExists = file_exists($configFile);
$dbHealthy = false;
$missingTables = false;
$dbConnectionError = null;

if ($configExists) {
    require_once $configFile;
    if (defined('DB_HOST') && defined('DB_NAME')) {
        try {
            $testDsn = "mysql:host=" . DB_HOST . ";port=" . (defined('DB_PORT') ? DB_PORT : '3306') . ";dbname=" . DB_NAME . ";charset=utf8mb4";
            $testPdo = new PDO($testDsn, DB_USER, DB_PASS, [
                PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
                PDO::ATTR_TIMEOUT => 4
            ]);
            
            // Verificar si las tablas principales existen
            $prefix = defined('DB_PREFIX') ? DB_PREFIX : 'shop_';
            $checkTable = $testPdo->query("SHOW TABLES LIKE '{$prefix}settings'")->fetch();
            if ($checkTable) {
                $dbHealthy = true;
            } else {
                $missingTables = true;
            }
        } catch (PDOException $e) {
            $dbConnectionError = $e->getMessage();
        }
    }
}

$isInstallerAdmin = (($_SESSION['user_role'] ?? '') === 'admin' && !empty($_SESSION['user_id']));
$hasPendingSeed = !empty($_SESSION['install_pending_seed']) && is_array($_SESSION['install_pending_seed']);
$allowPendingSeedFlow = ($configExists && $dbHealthy && $isInstallerAdmin && $hasPendingSeed);
$isInstalledLocked = ($configExists && $dbHealthy && !($allowPendingSeedFlow && ($isSeedStep || $action === 'seed_step')));
$validInstallPost = ($_SERVER['REQUEST_METHOD'] === 'POST')
    && is_string($_POST['_csrf'] ?? null)
    && hash_equals($installCsrf, (string)$_POST['_csrf']);

// =========================================================================
// ACCIÓN AJAX: EJECUTAR LOTE DE SEMILLA DE TIENDA DE ROPA TRAS PASO 3
// =========================================================================
if ($action === 'seed_step') {
    header('Content-Type: application/json; charset=utf-8');
    if (!$allowPendingSeedFlow || !$validInstallPost) {
        http_response_code(403);
        echo json_encode(['ok' => false, 'error' => 'Sesión de instalación inválida o expirada.']);
        exit;
    }
    try {
        $pending = $_SESSION['install_pending_seed'];
        $scale = (string)($pending['scale'] ?? 'medium');
        $stage = (string)($_POST['stage'] ?? 'clear');
        $offset = max(0, (int)($_POST['offset'] ?? 0));

        $dsn = "mysql:host=" . DB_HOST . ";port=" . (defined('DB_PORT') ? DB_PORT : '3306') . ";dbname=" . DB_NAME . ";charset=utf8mb4";
        $seedPdo = new PDO($dsn, DB_USER, DB_PASS, [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
        ]);
        $seedPrefix = defined('DB_PREFIX') ? (string)DB_PREFIX : 'shop_';
        $dm = new DemoDataManager($seedPdo, $seedPrefix);
        $res = $dm->runSeedStep($scale, $stage, $offset, false);

        if (!empty($res['done'])) {
            $st = $res['stats'] ?? [];
            $_SESSION['flash_success'] = sprintf(
                '¡Instalación completada con éxito! Tu Tienda de Ropa se cargó con %s productos, %s variantes, %s clientes y %s pedidos listos para explorar.',
                number_format((int)($st['products'] ?? 0)),
                number_format((int)($st['variants'] ?? 0)),
                number_format((int)($st['customers'] ?? 0)),
                number_format((int)($st['orders'] ?? 0))
            );
            unset($_SESSION['install_pending_seed']);
        }
        echo json_encode($res, JSON_UNESCAPED_UNICODE);
        exit;
    } catch (\Throwable $e) {
        http_response_code(500);
        echo json_encode([
            'ok' => false,
            'error' => 'Error generando datos de demostración: ' . $e->getMessage(),
        ], JSON_UNESCAPED_UNICODE);
        exit;
    }
}

// =========================================================================
// ACCIÓN: REINSTALACIÓN TOTAL (Protegida por POST + CSRF + Admin si ya está instalada)
// =========================================================================
if ($action === 'force_reinstall') {
    if (!$validInstallPost) {
        http_response_code(403);
        $error = 'Solicitud no autorizada para reiniciar la instalación (se requiere confirmación POST válida).';
    } elseif ($isInstalledLocked && !$isInstallerAdmin) {
        http_response_code(403);
        $error = 'ShopCMS ya está instalado y operativo. Debes iniciar sesión como Administrador para reinstalar.';
    } else {
        if (file_exists($configFile)) {
            @unlink($configFile);
        }
        unset($_SESSION['install_db'], $_SESSION['installed_store']);
        header('Location: index.php?step=1');
        exit;
    }
}

// =========================================================================
// ACCIÓN: REPARAR TABLAS (Solo vía POST + CSRF cuando faltan tablas, sin autologin admin)
// =========================================================================
if ($action === 'execute_repair' && $configExists && ($missingTables || $dbConnectionError)) {
    if (!$validInstallPost) {
        http_response_code(403);
        $error = 'Solicitud de reparación inválida. Usa el botón de confirmación del asistente.';
    } else {
        try {
            $dsnHost = "mysql:host=" . DB_HOST . ";port=" . (defined('DB_PORT') ? DB_PORT : '3306') . ";charset=utf8mb4";
            $pdo = new PDO($dsnHost, DB_USER, DB_PASS, [
                PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION
            ]);

            $dbName = preg_replace('/[^a-zA-Z0-9_]/', '', (string)DB_NAME);
            $pdo->exec("CREATE DATABASE IF NOT EXISTS `{$dbName}` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;");
            $pdo->exec("USE `{$dbName}`;");

            $prefix = preg_replace('/[^a-zA-Z0-9_]/', '', (string)(defined('DB_PREFIX') ? DB_PREFIX : 'shop_'));
            executeSqlStatements($pdo, __DIR__ . '/schema.sql', ['{prefix}' => $prefix]);
            executeSqlStatements($pdo, __DIR__ . '/seeds.sql', [
                '{prefix}' => $prefix,
                '{store_name}' => 'Mi Tienda ShopCMS',
                '{store_email}' => 'contacto@mitienda.com'
            ], true);

            $adminCheck = $pdo->query("SELECT id FROM `{$prefix}users` WHERE role = 'admin' LIMIT 1")->fetch(PDO::FETCH_ASSOC);
            if (!$adminCheck) {
                $tempPass = 'Adm-' . bin2hex(random_bytes(5)) . '!';
                $hash = password_hash($tempPass, PASSWORD_BCRYPT);
                $stmt = $pdo->prepare("INSERT INTO `{$prefix}users` (`name`, `email`, `password`, `role`) VALUES (?, ?, ?, 'admin')");
                $stmt->execute(['Administrador', 'admin@shopcms.local', $hash]);
                $_SESSION['flash_success'] = 'Base de datos restaurada. Se creó el administrador inicial (admin@shopcms.local) con clave temporal única: ' . $tempPass . ' — cámbiala al iniciar sesión.';
            } else {
                $_SESSION['flash_success'] = 'Base de datos restaurada correctamente. Inicia sesión con tu cuenta administrativa.';
            }

            header('Location: ../admin/login');
            exit;
        } catch (Exception $e) {
            $error = "Error al reparar la base de datos: " . ((defined('APP_DEBUG') && APP_DEBUG) ? $e->getMessage() : 'Verifica la conexión a MySQL.');
        }
    }
}

// =========================================================================
// FUNCIÓN ROBUSTA DE EJECUCIÓN SQL (Parser sensible a comillas)
// =========================================================================
function splitSqlStatements(string $sql): array {
    $statements = [];
    $current = '';
    $len = strlen($sql);
    $inSingle = false;
    $inDouble = false;
    $inBacktick = false;
    $inLineComment = false;
    $inBlockComment = false;

    for ($i = 0; $i < $len; $i++) {
        $ch = $sql[$i];
        $next = ($i + 1 < $len) ? $sql[$i + 1] : '';

        if ($inLineComment) {
            if ($ch === "\n") {
                $inLineComment = false;
                $current .= "\n";
            }
            continue;
        }

        if ($inBlockComment) {
            if ($ch === '*' && $next === '/') {
                $inBlockComment = false;
                $i++;
            }
            continue;
        }

        if (!$inSingle && !$inDouble && !$inBacktick) {
            if ($ch === '-' && $next === '-' && ($i + 2 >= $len || ctype_space($sql[$i + 2]))) {
                $inLineComment = true;
                $i++;
                continue;
            }
            if ($ch === '/' && $next === '*') {
                $inBlockComment = true;
                $i++;
                continue;
            }
            if ($ch === ';') {
                $trimmed = trim($current);
                if ($trimmed !== '') {
                    $statements[] = $trimmed;
                }
                $current = '';
                continue;
            }
        }

        if ($ch === '\\' && ($inSingle || $inDouble)) {
            $current .= $ch;
            if ($i + 1 < $len) {
                $current .= $sql[$i + 1];
                $i++;
            }
            continue;
        }

        if ($ch === "'" && !$inDouble && !$inBacktick) {
            if ($inSingle && $next === "'") {
                $current .= "''";
                $i++;
                continue;
            }
            $inSingle = !$inSingle;
        } elseif ($ch === '"' && !$inSingle && !$inBacktick) {
            if ($inDouble && $next === '"') {
                $current .= '""';
                $i++;
                continue;
            }
            $inDouble = !$inDouble;
        } elseif ($ch === '`' && !$inSingle && !$inDouble) {
            $inBacktick = !$inBacktick;
        }

        $current .= $ch;
    }

    $trimmed = trim($current);
    if ($trimmed !== '') {
        $statements[] = $trimmed;
    }

    return $statements;
}

function executeSqlStatements(PDO $pdo, string $filePath, array $replacements = [], bool $ignoreDuplicates = false): void {
    if (!file_exists($filePath)) {
        throw new Exception("Archivo SQL no encontrado: " . basename($filePath));
    }

    $sqlContent = file_get_contents($filePath);
    foreach ($replacements as $search => $replace) {
        $sqlContent = str_replace($search, $replace, $sqlContent);
    }

    // Normalizar saltos de línea a \n
    $sqlContent = str_replace(["\r\n", "\r"], "\n", $sqlContent);

    // Desactivar temporalmente foreign keys
    $pdo->exec("SET FOREIGN_KEY_CHECKS = 0;");

    try {
        $statements = splitSqlStatements($sqlContent);
        foreach ($statements as $stmt) {
            if ($ignoreDuplicates) {
                $stmt = preg_replace('/^INSERT\s+INTO\b/i', 'INSERT IGNORE INTO', $stmt);
            }
            if (!empty($stmt)) {
                $pdo->exec($stmt);
            }
        }
    } finally {
        $pdo->exec("SET FOREIGN_KEY_CHECKS = 1;");
    }
}

// =========================================================================
// PASO 1: Comprobación de Requisitos
// =========================================================================
$requirements = [
    'php' => [
        'name' => 'PHP 8.0 o superior',
        'status' => version_compare(PHP_VERSION, '8.0.0', '>='),
        'current' => PHP_VERSION,
        'required' => '>= 8.0.0'
    ],
    'pdo' => [
        'name' => 'Extensión PDO',
        'status' => extension_loaded('pdo'),
        'current' => extension_loaded('pdo') ? 'Instalado' : 'No disponible',
        'required' => 'Habilitado'
    ],
    'pdo_mysql' => [
        'name' => 'Driver PDO MySQL (MariaDB)',
        'status' => extension_loaded('pdo_mysql'),
        'current' => extension_loaded('pdo_mysql') ? 'Instalado' : 'No disponible',
        'required' => 'Habilitado'
    ],
    'zip' => [
        'name' => 'Extensión ZipArchive (para Plugins .ZIP)',
        'status' => class_exists('ZipArchive'),
        'current' => class_exists('ZipArchive') ? 'Instalado' : 'No disponible',
        'required' => 'Habilitado'
    ],
    'writable_root' => [
        'name' => 'Permiso de escritura en directorio raíz',
        'status' => is_writable(dirname(__DIR__)),
        'current' => is_writable(dirname(__DIR__)) ? 'Escritura permitida' : 'Solo lectura',
        'required' => 'Lectura / Escritura'
    ],
    'writable_uploads' => [
        'name' => 'Directorio /uploads',
        'status' => is_writable(dirname(__DIR__) . '/uploads'),
        'current' => is_writable(dirname(__DIR__) . '/uploads') ? 'Escritura permitida' : 'No disponible',
        'required' => 'Lectura / Escritura'
    ],
    'writable_plugins' => [
        'name' => 'Directorio /plugins',
        'status' => is_writable(dirname(__DIR__) . '/plugins'),
        'current' => is_writable(dirname(__DIR__) . '/plugins') ? 'Escritura permitida' : 'No disponible',
        'required' => 'Lectura / Escritura'
    ]
];

$allRequirementsPassed = true;
foreach ($requirements as $req) {
    if (!$req['status']) {
        $allRequirementsPassed = false;
        break;
    }
}

// =========================================================================
// VALIDACIONES DE SEGURIDAD DEL INSTALADOR (BD Y CONTRASEÑA)
// =========================================================================
function validateInstallerDatabaseTarget(PDO $pdo, string $safeDbName, string $safePrefix): array {
    $reserved = ['information_schema', 'mysql', 'performance_schema', 'sys', 'phpmyadmin'];
    if (in_array(strtolower($safeDbName), $reserved, true)) {
        throw new Exception("El nombre '{$safeDbName}' corresponde a una base de datos reservada del sistema MySQL. Elige otro nombre (por ejemplo: shopcms_db).");
    }

    $schemaStmt = $pdo->prepare("SELECT SCHEMA_NAME FROM INFORMATION_SCHEMA.SCHEMATA WHERE SCHEMA_NAME = ?");
    $schemaStmt->execute([$safeDbName]);
    $exists = (bool)$schemaStmt->fetchColumn();

    if (!$exists) {
        return ['exists' => false, 'tables' => []];
    }

    $tblStmt = $pdo->prepare("SELECT TABLE_NAME FROM INFORMATION_SCHEMA.TABLES WHERE TABLE_SCHEMA = ? ORDER BY TABLE_NAME ASC");
    $tblStmt->execute([$safeDbName]);
    $tables = $tblStmt->fetchAll(PDO::FETCH_COLUMN) ?: [];

    if (!empty($tables)) {
        $count = count($tables);
        $sampleList = implode(', ', array_slice($tables, 0, 4)) . ($count > 4 ? '...' : '');
        $hasShopTables = false;
        foreach ($tables as $tName) {
            if ($safePrefix !== '' && str_starts_with((string)$tName, $safePrefix)) {
                $hasShopTables = true;
                break;
            }
        }
        if ($hasShopTables) {
            throw new Exception(
                "La base de datos '{$safeDbName}' ya existe y contiene {$count} tabla(s) de una instalación previa de ShopCMS ({$sampleList}). "
                . "Por seguridad, el instalador no sobrescribe datos existentes. Usa un nombre nuevo (ej. {$safeDbName}_2) o vacíala manualmente desde phpMyAdmin."
            );
        }
        throw new Exception(
            "La base de datos '{$safeDbName}' ya existe en MySQL y contiene {$count} tabla(s) con otros datos ({$sampleList}). "
            . "Por seguridad, no se permite instalar ShopCMS sobre una base de datos con contenido de otro proyecto. Escribe un nombre diferente o selecciona una base de datos vacía."
        );
    }

    return ['exists' => true, 'tables' => []];
}

function validateStrongAdminPassword(string $password): ?string {
    if (strlen($password) < 8) {
        return 'La contraseña debe tener al menos 8 caracteres.';
    }
    if (!preg_match('/[A-Z]/', $password)) {
        return 'La contraseña debe incluir al menos una letra mayúscula (A-Z).';
    }
    if (!preg_match('/[a-z]/', $password)) {
        return 'La contraseña debe incluir al menos una letra minúscula (a-z).';
    }
    if (!preg_match('/[0-9]/', $password)) {
        return 'La contraseña debe incluir al menos un número (0-9).';
    }
    if (!preg_match('/[^A-Za-z0-9]/', $password)) {
        return 'La contraseña debe incluir al menos un carácter especial (ej. ! @ # $ % . _ -).';
    }
    return null;
}

// =========================================================================
// GUARDA DE INSTALACIÓN: Bloquear pasos 2/3 si ShopCMS ya está instalado y sano
// =========================================================================
if ($isInstalledLocked && $action !== 'force_reinstall') {
    if ($_SERVER['REQUEST_METHOD'] === 'POST') {
        http_response_code(403);
        $error = 'ShopCMS ya está instalado y protegido. Inicia sesión como Administrador si deseas reinstalar.';
    }
}

// =========================================================================
// PASO 2: Procesar Conexión y Verificación de BD
// =========================================================================
if (!$isInstalledLocked && $step === 2 && $_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!$validInstallPost) {
        http_response_code(403);
        $error = 'Token de seguridad CSRF inválido. Recarga el asistente e inténtalo de nuevo.';
    } else {
        $dbHost = trim($_POST['db_host'] ?? 'localhost');
        $dbPort = trim($_POST['db_port'] ?? '3306');
        $dbName = trim($_POST['db_name'] ?? 'shopcms_db');
        $dbUser = trim($_POST['db_user'] ?? 'root');
        $dbPass = $_POST['db_pass'] ?? '';
        $dbPrefix = trim($_POST['db_prefix'] ?? 'shop_');

        if (empty($dbHost) || empty($dbName) || empty($dbUser)) {
            $error = 'Por favor completa todos los campos requeridos de la base de datos.';
        } elseif (!preg_match('/^[a-zA-Z0-9_]{1,64}$/', $dbName)) {
            $error = 'El nombre de la base de datos solo puede contener letras, números y guion bajo (_), sin espacios ni símbolos.';
        } elseif (!preg_match('/^[a-zA-Z0-9_]{1,20}$/', $dbPrefix)) {
            $error = 'El prefijo de tablas solo puede contener letras, números y guion bajo (_).';
        } elseif (!preg_match('/^[0-9]{1,5}$/', $dbPort)) {
            $error = 'El puerto de MySQL debe ser un número válido (ej. 3306).';
        } else {
            try {
                // 1. Probar conexión al servidor MySQL
                $dsn = "mysql:host={$dbHost};port={$dbPort};charset=utf8mb4";
                $pdo = new PDO($dsn, $dbUser, $dbPass, [
                    PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
                    PDO::ATTR_TIMEOUT => 5
                ]);

                // 2. Validar que no exista colisión con una BD que ya tenga tablas o datos previos
                validateInstallerDatabaseTarget($pdo, $dbName, $dbPrefix);

                // Guardar configuración validada en la sesión (la BD se creará al finalizar el Paso 3)
                $_SESSION['install_db'] = [
                    'host' => $dbHost,
                    'port' => $dbPort,
                    'name' => $dbName,
                    'user' => $dbUser,
                    'pass' => $dbPass,
                    'prefix' => $dbPrefix
                ];

                header('Location: index.php?step=3');
                exit;
            } catch (PDOException $e) {
                $error = 'Error de conexión MySQL: ' . $e->getMessage() . '. Verifica que el módulo MySQL esté iniciado en XAMPP.';
            } catch (Exception $e) {
                $error = $e->getMessage();
            }
        }
    }
}

// =========================================================================
// PASO 3: Procesar Instalación Completa
// =========================================================================
if (!$isInstalledLocked && $step === 3 && $_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!$validInstallPost) {
        http_response_code(403);
        $error = 'Token de seguridad CSRF inválido. Recarga el asistente e inténtalo de nuevo.';
    } else {
        $storeName = trim($_POST['store_name'] ?? 'Mi Tienda ShopCMS');
        $storeEmail = trim($_POST['store_email'] ?? 'contacto@mitienda.com');
        $currencySymbols = [
            'USD' => '$',
            'PEN' => 'S/',
            'EUR' => '€',
            'MXN' => '$',
            'COP' => '$',
        ];
        $storeCurrency = strtoupper(trim((string)($_POST['store_currency'] ?? 'PEN')));
        if (!isset($currencySymbols[$storeCurrency])) {
            $storeCurrency = 'PEN';
        }
        $storeCurrencySymbol = $currencySymbols[$storeCurrency];
        $adminName = trim($_POST['admin_name'] ?? 'Administrador');
        $adminEmail = trim($_POST['admin_email'] ?? 'admin@shopcms.local');
        $adminPass = $_POST['admin_password'] ?? '';
        $adminPassConfirm = $_POST['admin_password_confirm'] ?? '';
        $seedMode = (string)($_POST['initial_data_mode'] ?? 'empty');
        if (!in_array($seedMode, ['empty', 'fashion_demo', 'import_file'], true)) {
            $seedMode = 'empty';
        }
        $seedScale = (string)($_POST['demo_scale'] ?? 'medium');
        if (!isset($demoPresets[$seedScale])) {
            $seedScale = 'medium';
        }

        $passStrengthErr = validateStrongAdminPassword($adminPass);
        $importUploadTmp = null;
        $importUploadName = '';

        if (empty($storeName) || empty($storeEmail) || empty($adminName) || empty($adminEmail) || empty($adminPass)) {
            $error = 'Todos los campos marcados con (*) son obligatorios.';
        } elseif (!filter_var($storeEmail, FILTER_VALIDATE_EMAIL)) {
            $error = 'El correo de contacto de la tienda no es válido.';
        } elseif (!filter_var($adminEmail, FILTER_VALIDATE_EMAIL)) {
            $error = 'El correo electrónico del administrador no es válido.';
        } elseif ($passStrengthErr !== null) {
            $error = $passStrengthErr;
        } elseif ($adminPass !== $adminPassConfirm) {
            $error = 'Las contraseñas no coinciden.';
        } elseif (!isset($_SESSION['install_db'])) {
            $error = 'Faltan los datos de conexión de la base de datos. Por favor regresa al paso 2.';
        } elseif ($seedMode === 'import_file') {
            $up = $_FILES['store_package_file'] ?? null;
            if (!$up || !isset($up['error']) || (int)$up['error'] === UPLOAD_ERR_NO_FILE) {
                $error = 'Seleccionaste importar un paquete de tienda, pero no adjuntaste ningún archivo .ZIP o .JSON.';
            } elseif ((int)$up['error'] !== UPLOAD_ERR_OK) {
                $error = 'Error al subir el paquete de datos (código PHP: ' . (int)$up['error'] . '). Verifica que no exceda el límite de subida.';
            } else {
                $importUploadName = (string)($up['name'] ?? '');
                $ext = strtolower(pathinfo($importUploadName, PATHINFO_EXTENSION));
                if (!in_array($ext, ['zip', 'json'], true)) {
                    $error = 'Formato de paquete no soportado. Adjunta un archivo .ZIP o .JSON exportado desde ShopCMS.';
                } elseif ((int)($up['size'] ?? 0) > DemoDataManager::MAX_IMPORT_FILE_BYTES) {
                    $error = 'El paquete de datos supera el tamaño máximo permitido de 50 MB.';
                } else {
                    $importUploadTmp = (string)$up['tmp_name'];
                    try {
                        DemoDataManager::parseAndValidatePackage($importUploadTmp, $importUploadName);
                    } catch (\Throwable $valEx) {
                        $error = 'Paquete inválido: ' . $valEx->getMessage();
                    }
                }
            }
        }

        if ($error === null) {
            $db = $_SESSION['install_db'];

            try {
                // 1. Conectar a MySQL
                $dsn = "mysql:host={$db['host']};port={$db['port']};charset=utf8mb4";
                $pdo = new PDO($dsn, $db['user'], $db['pass'], [
                    PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
                    PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
                ]);

                // 2. Reverificar que la BD siga libre/vacía antes de crear tablas
                $safeDbName = preg_replace('/[^a-zA-Z0-9_]/', '', (string)$db['name']);
                $safePrefix = preg_replace('/[^a-zA-Z0-9_]/', '', (string)$db['prefix']);
                if ($safePrefix === '') {
                    $safePrefix = 'shop_';
                }
                validateInstallerDatabaseTarget($pdo, $safeDbName, $safePrefix);

                $pdo->exec("CREATE DATABASE IF NOT EXISTS `{$safeDbName}` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;");
                $pdo->exec("USE `{$safeDbName}`;");

                // 3. Ejecutar schema.sql (incluye las 20 tablas y los 24 índices de alto rendimiento)
                executeSqlStatements($pdo, __DIR__ . '/schema.sql', ['{prefix}' => $safePrefix]);

                // 4. Semilla esencial de sistema (ajustes, 4 temas, 6 plugins base y 4 páginas legales; 0 datos comerciales)
                $dm = new DemoDataManager($pdo, $safePrefix);
                $dm->seedEssentialSystem($storeName, $storeEmail, $storeCurrency, $storeCurrencySymbol, 'fashion');

                // 5. Insertar / Actualizar cuenta de Administrador creada por el usuario
                $passwordHash = password_hash($adminPass, PASSWORD_BCRYPT);
                $userCheck = $pdo->prepare("SELECT id FROM `{$safePrefix}users` WHERE email = ?");
                $userCheck->execute([$adminEmail]);
                $existingAdmin = $userCheck->fetch();
                if ($existingAdmin) {
                    $stmt = $pdo->prepare("UPDATE `{$safePrefix}users` SET `name` = ?, `password` = ?, `role` = 'admin', `is_active` = 1 WHERE `email` = ?");
                    $stmt->execute([$adminName, $passwordHash, $adminEmail]);
                    $adminId = (int)$existingAdmin['id'];
                } else {
                    $stmt = $pdo->prepare("INSERT INTO `{$safePrefix}users` (`name`, `email`, `password`, `role`, `is_active`) VALUES (?, ?, ?, 'admin', 1)");
                    $stmt->execute([$adminName, $adminEmail, $passwordHash]);
                    $adminId = (int)$pdo->lastInsertId();
                }

                // 5b. Si el usuario subió un paquete .ZIP/.JSON, importarlo preservando su cuenta Admin y datos comerciales elegidos
                $importSummaryMsg = null;
                if ($seedMode === 'import_file' && $importUploadTmp !== null) {
                    $impRes = $dm->importStorePackage($importUploadTmp, $importUploadName, 'replace', true);
                    $impCounts = $impRes['imported'] ?? [];
                    $importSummaryMsg = sprintf(
                        '¡Instalación e importación completadas! Se cargaron %s productos, %s variantes, %s clientes y %s pedidos preservando tu cuenta de administrador.',
                        number_format((int)($impCounts['products'] ?? 0)),
                        number_format((int)($impCounts['variants'] ?? 0)),
                        number_format((int)($impCounts['customers'] ?? 0)),
                        number_format((int)($impCounts['orders'] ?? 0))
                    );
                }

                // 6. Verificar que las tablas realmente existen ANTES de escribir config.php
                $verifyTable = $pdo->query("SHOW TABLES LIKE '{$safePrefix}products'")->fetch();
                if (!$verifyTable) {
                    throw new Exception("Error crítico: Las tablas no pudieron crearse en la base de datos.");
                }

                // 7. Generar config.php con var_export() para evitar inyección/corrupción de PHP
                $protocol = (!empty($_SERVER['HTTPS']) && strtolower((string)$_SERVER['HTTPS']) !== 'off') ? "https://" : "http://";
                $rawHost = (string)($_SERVER['HTTP_HOST'] ?? 'localhost');
                $host = preg_match('/^[a-zA-Z0-9.\-:]+$/', $rawHost) ? $rawHost : 'localhost';
                $scriptDir = str_replace('\\', '/', dirname(dirname((string)($_SERVER['SCRIPT_NAME'] ?? ''))));
                $scriptDir = ($scriptDir === '/' || $scriptDir === '.') ? '' : rtrim($scriptDir, '/');
                $baseUrl = rtrim($protocol . $host . $scriptDir, '/');
                $appKey = bin2hex(random_bytes(16));

                $configContent = "<?php\n";
                $configContent .= "/**\n * ShopCMS Configuration File\n * Generado automáticamente el " . date('Y-m-d H:i:s') . "\n */\n\n";
                $configContent .= "define('SHOPCMS_INSTALLED', true);\n";
                $configContent .= "define('APP_KEY', " . var_export($appKey, true) . ");\n";
                $configContent .= "define('APP_URL', " . var_export($baseUrl, true) . ");\n\n";
                $configContent .= "// Credenciales de la Base de Datos\n";
                $configContent .= "define('DB_HOST', " . var_export((string)$db['host'], true) . ");\n";
                $configContent .= "define('DB_PORT', " . var_export((string)$db['port'], true) . ");\n";
                $configContent .= "define('DB_NAME', " . var_export($safeDbName, true) . ");\n";
                $configContent .= "define('DB_USER', " . var_export((string)$db['user'], true) . ");\n";
                $configContent .= "define('DB_PASS', " . var_export((string)$db['pass'], true) . ");\n";
                $configContent .= "define('DB_PREFIX', " . var_export($safePrefix, true) . ");\n\n";
                $configContent .= "// Configuración de Entorno\n";
                $configContent .= "define('APP_ENV', 'development');\n";
                $configContent .= "define('APP_DEBUG', false);\n";

                file_put_contents($configFile, $configContent);

                // Iniciar sesión automáticamente como Administrador tras instalación limpia
                @session_regenerate_id(true);
                $_SESSION['user_id'] = $adminId;
                $_SESSION['user_name'] = $adminName;
                $_SESSION['user_email'] = $adminEmail;
                $_SESSION['user_role'] = 'admin';
                $_SESSION['installed_store'] = [
                    'store_name' => $storeName,
                    'admin_email' => $adminEmail,
                    'seed_mode' => $seedMode,
                ];
                unset($_SESSION['install_db']);

                // Si el usuario eligió generar datos masivos de Tienda de Ropa, ir a pantalla de progreso por lotes AJAX
                if ($seedMode === 'fashion_demo') {
                    $_SESSION['install_pending_seed'] = [
                        'scale' => $seedScale,
                        'store_name' => $storeName,
                        'admin_email' => $adminEmail,
                        'started_at' => time(),
                    ];
                    header('Location: index.php?step=seed');
                    exit;
                }

                $_SESSION['flash_success'] = $importSummaryMsg
                    ?? '¡Instalación completada con éxito! Tu tienda vacía está lista: crea tus primeros productos o importa datos cuando desees desde Ajustes -> Datos & Importación.';

                // Redirigir directamente al panel admin
                header('Location: ../admin');
                exit;

            } catch (Exception $e) {
                $error = 'Error durante la instalación: ' . $e->getMessage();
            }
        }
    }
}

if ($isSeedStep && !$allowPendingSeedFlow) {
    $isSeedStep = false;
    $step = 1;
} elseif (!$isSeedStep && $step === 4 && empty($_SESSION['installed_store'])) {
    $step = 1;
}

// Icono SVG Check reutilizable para pasos
$iconCheck = '<svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5" stroke-linecap="round" stroke-linejoin="round"><polyline points="20 6 9 17 4 12"></polyline></svg>';
?>
<!DOCTYPE html>
<html lang="es">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Instalador de ShopCMS</title>
    <link rel="stylesheet" href="assets/install.css">
</head>
<body>

<!-- MODAL DE CONFIRMACIÓN DEL INSTALADOR -->
<div id="scms-install-confirm-modal" role="dialog" aria-modal="true" aria-hidden="true" aria-labelledby="scms-icm-title" onclick="if(event.target===this) scmsCloseInstallModal();" style="display: none; position: fixed; inset: 0; z-index: 10050; background: rgba(15, 23, 42, 0.58); backdrop-filter: blur(4px); align-items: center; justify-content: center; padding: 18px;">
    <div style="position: relative; width: 100%; max-width: 440px; background: #FFFFFF; color: #111827; border: 1px solid #E5E7EB; border-radius: 14px; padding: 24px 24px 20px; box-shadow: 0 24px 56px rgba(15, 23, 42, 0.28); text-align: left;">
        <button type="button" onclick="scmsCloseInstallModal()" aria-label="Cerrar" style="position: absolute; top: 12px; right: 12px; width: 30px; height: 30px; border: none; border-radius: 8px; background: transparent; color: #6B7280; font-size: 20px; line-height: 1; cursor: pointer;">&times;</button>
        <div style="display: flex; align-items: flex-start; gap: 14px; margin-bottom: 12px; padding-right: 20px;">
            <div style="width: 42px; height: 42px; border-radius: 11px; background: #FEE2E2; color: #DC2626; display: inline-flex; align-items: center; justify-content: center; flex-shrink: 0;">
                <svg width="21" height="21" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.1" stroke-linecap="round" stroke-linejoin="round">
                    <path d="M10.29 3.86L1.82 18a2 2 0 0 0 1.71 3h16.94a2 2 0 0 0 1.71-3L13.71 3.86a2 2 0 0 0-3.42 0z"></path>
                    <line x1="12" y1="9" x2="12" y2="13"></line>
                    <line x1="12" y1="17" x2="12.01" y2="17"></line>
                </svg>
            </div>
            <div>
                <span style="display: inline-block; font-size: 11px; font-weight: 700; text-transform: uppercase; letter-spacing: 0.3px; padding: 2px 8px; border-radius: 999px; background: #FEE2E2; color: #991B1B; margin-bottom: 4px;">Reinstalación</span>
                <h3 id="scms-icm-title" style="margin: 0; font-size: 16.5px; font-weight: 700; color: #111827;">¿Reiniciar instalador?</h3>
            </div>
        </div>
        <p id="scms-icm-msg" style="margin: 0 0 14px; font-size: 13.5px; line-height: 1.55; color: #4B5563;"></p>
        <div style="margin-bottom: 18px; padding: 10px 12px; border-radius: 8px; background: #F9FAFB; border: 1px solid #E5E7EB; font-size: 12.5px; color: #374151; line-height: 1.45;">
            Se eliminará la configuración actual de <code>config.php</code> y volverás al paso 1 del asistente.
        </div>
        <div style="display: flex; justify-content: flex-end; gap: 10px; padding-top: 14px; border-top: 1px solid #E5E7EB;">
            <button type="button" onclick="scmsCloseInstallModal()" class="btn btn-secondary">Cancelar</button>
            <button type="button" id="scms-icm-ok" onclick="scmsConfirmInstallReset()" style="padding: 9px 16px; border-radius: 8px; border: none; background: #DC2626; color: #FFFFFF; font-size: 13.5px; font-weight: 600; cursor: pointer;">Sí, reiniciar</button>
        </div>
    </div>
</div>
<script>
(function() {
    var pendingInstallForm = null;
    window.scmsOpenInstallResetModal = function(form, title, message) {
        if (form && form.dataset && form.dataset.scmsConfirmed === '1') {
            delete form.dataset.scmsConfirmed;
            return true;
        }
        pendingInstallForm = form;
        var modal = document.getElementById('scms-install-confirm-modal');
        var tEl = document.getElementById('scms-icm-title');
        var mEl = document.getElementById('scms-icm-msg');
        if (!modal) return false;
        if (tEl) tEl.textContent = title || '¿Reiniciar instalador?';
        if (mEl) mEl.textContent = message || '';
        modal.style.display = 'flex';
        modal.setAttribute('aria-hidden', 'false');
        var ok = document.getElementById('scms-icm-ok');
        if (ok) setTimeout(function() { try { ok.focus(); } catch (e) {} }, 20);
        return false;
    };
    window.scmsCloseInstallModal = function() {
        var modal = document.getElementById('scms-install-confirm-modal');
        if (!modal) return;
        modal.style.display = 'none';
        modal.setAttribute('aria-hidden', 'true');
        pendingInstallForm = null;
    };
    window.scmsConfirmInstallReset = function() {
        var f = pendingInstallForm;
        window.scmsCloseInstallModal();
        if (f) {
            f.dataset.scmsConfirmed = '1';
            HTMLFormElement.prototype.submit.call(f);
        }
    };
    document.addEventListener('keydown', function(e) {
        var modal = document.getElementById('scms-install-confirm-modal');
        if (e.key === 'Escape' && modal && modal.style.display === 'flex') {
            e.preventDefault();
            window.scmsCloseInstallModal();
        }
    });
})();
</script>

<div class="installer-container">
    <div class="installer-header">
        <div class="installer-logo">
            <svg viewBox="0 0 24 24">
                <path d="M19 6h-2c0-2.76-2.24-5-5-5S7 3.24 7 6H5c-1.1 0-2 .9-2 2v12c0 1.1.9 2 2 2h14c1.1 0 2-.9 2-2V8c0-1.1-.9-2-2-2zm-7-3c1.66 0 3 1.34 3 3H9c0-1.66 1.34-3 3-3zm7 17H5V8h14v12z"/>
            </svg>
            <h1>ShopCMS</h1>
        </div>
        <div class="installer-subtitle">Asistente de Configuración, Reparación e Instalación</div>
    </div>

    <!-- CASO ESPECIAL: Si config.php existe y la base de datos está sana (siempre bloqueado sin importar ?step=) -->
    <?php if ($isInstalledLocked): ?>
        <div class="installer-card" style="text-align: center;">
            <?php if ($error): ?>
                <div class="alert-box alert-error" style="text-align: left; margin-bottom: 18px;">
                    <strong>Acceso restringido:</strong> <?= htmlspecialchars($error, ENT_QUOTES, 'UTF-8') ?>
                </div>
            <?php endif; ?>
            <div class="success-icon" style="margin-bottom: 16px;">
                <svg width="32" height="32" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">
                    <path d="M22 11.08V12a10 10 0 1 1-5.93-9.14"></path>
                    <polyline points="22 4 12 14.01 9 11.01"></polyline>
                </svg>
            </div>
            <h2>ShopCMS ya está instalado y funcionando</h2>
            <p class="description">El archivo de configuración y la base de datos están correctamente enlazados.</p>
            
            <div style="display: flex; gap: 12px; justify-content: center; margin-top: 24px;">
                <a href="../admin" class="btn btn-primary">Ir al Panel de Administración</a>
                <a href="../" class="btn btn-secondary">Ver la Tienda</a>
            </div>

            <?php if ($isInstallerAdmin): ?>
                <hr style="border: 0; border-top: 1px solid var(--color-border); margin: 28px 0 16px 0;">
                <form method="POST" action="index.php" onsubmit="return scmsOpenInstallResetModal(this, '¿Reiniciar el instalador?', 'Se eliminará la configuración actual de la tienda y podrás configurar una nueva conexión de base de datos.');" style="font-size: 13px; color: var(--color-text-secondary);">
                    <input type="hidden" name="action" value="force_reinstall">
                    <input type="hidden" name="_csrf" value="<?= htmlspecialchars($installCsrf) ?>">
                    ¿Deseas reiniciar o cambiar la base de datos?
                    <button type="submit" style="background: none; border: none; color: var(--color-error); font-weight: 600; text-decoration: underline; cursor: pointer; font-size: 13px;">
                        Reinstalar desde cero
                    </button>
                </form>
            <?php else: ?>
                <hr style="border: 0; border-top: 1px solid var(--color-border); margin: 28px 0 16px 0;">
                <div style="font-size: 12.5px; color: var(--color-text-secondary);">
                    Instalador protegido: inicia sesión como administrador para realizar cambios de configuración.
                </div>
            <?php endif; ?>
        </div>
        <?php exit; ?>
    <?php endif; ?>

    <!-- CASO DE REPARACIÓN: Si config.php existe pero faltan tablas o falló la BD -->
    <?php if ($configExists && ($missingTables || $dbConnectionError || $reason === 'missing_tables' || $reason === 'db_error') && $step !== 4): ?>
        <div class="installer-card">
            <div style="display: flex; align-items: center; gap: 8px; margin-bottom: 8px;">
                <svg width="24" height="24" viewBox="0 0 24 24" fill="none" stroke="var(--color-error)" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">
                    <circle cx="12" cy="12" r="10"></circle>
                    <line x1="12" y1="8" x2="12" y2="12"></line>
                    <line x1="12" y1="16" x2="12.01" y2="16"></line>
                </svg>
                <h2 style="color: var(--color-error); margin: 0;">Reparación de Base de Datos</h2>
            </div>
            <p class="description">
                Se detectó el archivo <code>config.php</code>, pero la base de datos presenta inconsistencias:
            </p>

            <div class="alert-box alert-error">
                <?php if ($missingTables || $reason === 'missing_tables'): ?>
                    <div>
                        <strong>Tablas no encontradas:</strong> La base de datos <code><?= htmlspecialchars(defined('DB_NAME') ? DB_NAME : '') ?></code> existe pero está vacía o le faltan tablas obligatorias (como <code><?= defined('DB_PREFIX') ? DB_PREFIX : 'shop_' ?>products</code>).
                    </div>
                <?php else: ?>
                    <div>
                        <strong>Error de conexión:</strong> <?= htmlspecialchars($dbConnectionError ?? $error ?? 'No se pudo conectar a la BD') ?>
                    </div>
                <?php endif; ?>
            </div>

            <p style="font-size: 14px; margin-bottom: 20px;">
                Puedes restaurar automáticamente todas las tablas con sus datos iniciales con un solo clic, o iniciar una instalación limpia desde cero.
            </p>

            <div style="display: flex; gap: 12px; justify-content: space-between; align-items: center; padding-top: 16px; border-top: 1px solid var(--color-border); flex-wrap: wrap;">
                <form method="POST" action="index.php" onsubmit="return scmsOpenInstallResetModal(this, '¿Reiniciar instalador desde cero?', 'Se borrará la configuración actual de config.php para iniciar una instalación limpia.');">
                    <input type="hidden" name="action" value="force_reinstall">
                    <input type="hidden" name="_csrf" value="<?= htmlspecialchars($installCsrf) ?>">
                    <button type="submit" class="btn btn-secondary">Reinstalar desde cero &rarr;</button>
                </form>
                <form method="POST" action="index.php">
                    <input type="hidden" name="action" value="execute_repair">
                    <input type="hidden" name="_csrf" value="<?= htmlspecialchars($installCsrf) ?>">
                    <button type="submit" class="btn btn-primary" style="padding: 12px 20px; display: inline-flex; align-items: center; gap: 6px;">
                        <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">
                            <path d="M14.7 6.3a1 1 0 0 0 0 1.4l1.6 1.6a1 1 0 0 0 1.4 0l3.77-3.77a6 6 0 0 1-7.94 7.94l-6.91 6.91a2.12 2.12 0 0 1-3-3l6.91-6.91a6 6 0 0 1 7.94-7.94l-3.76 3.76z"></path>
                        </svg>
                        Crear Tablas e Instalar Datos Ahora
                    </button>
                </form>
            </div>
        </div>
        <?php exit; ?>
    <?php endif; ?>

    <!-- Barra de Pasos -->
    <div class="steps-bar">
        <div class="step-item <?= $step >= 1 ? ($step > 1 ? 'completed' : 'active') : '' ?>">
            <div class="step-circle"><?= $step > 1 ? $iconCheck : '1' ?></div>
            <span>Requisitos</span>
        </div>
        <div class="step-item <?= $step >= 2 ? ($step > 2 ? 'completed' : 'active') : '' ?>">
            <div class="step-circle"><?= $step > 2 ? $iconCheck : '2' ?></div>
            <span>Base de Datos</span>
        </div>
        <div class="step-item <?= $step >= 3 ? ($step > 3 ? 'completed' : 'active') : '' ?>">
            <div class="step-circle"><?= $step > 3 ? $iconCheck : '3' ?></div>
            <span>Tienda y Admin</span>
        </div>
        <div class="step-item <?= $step === 4 ? 'active completed' : '' ?>">
            <div class="step-circle"><?= $step === 4 ? $iconCheck : '4' ?></div>
            <span>Listo</span>
        </div>
    </div>

    <div class="installer-card">
        <?php if ($error): ?>
            <div class="alert-box alert-error">
                <strong>Error:</strong> <?= htmlspecialchars($error) ?>
            </div>
        <?php endif; ?>

        <!-- PASO 1: REQUISITOS -->
        <?php if ($step === 1): ?>
            <h2>1. Verificación del Servidor y Entorno</h2>
            <p class="description">Verificando que tu entorno local (XAMPP / PHP) cumpla con los requisitos para ejecutar ShopCMS.</p>

            <table class="check-table">
                <thead>
                    <tr>
                        <th>Requisito</th>
                        <th>Requerido</th>
                        <th>Estado Actual</th>
                        <th>Resultado</th>
                    </tr>
                </thead>
                <tbody>
                    <?php foreach ($requirements as $req): ?>
                        <tr>
                            <td><strong><?= htmlspecialchars($req['name']) ?></strong></td>
                            <td><?= htmlspecialchars($req['required']) ?></td>
                            <td><?= htmlspecialchars($req['current']) ?></td>
                            <td>
                                <?php if ($req['status']): ?>
                                    <span class="badge badge-success">Correcto</span>
                                <?php else: ?>
                                    <span class="badge badge-danger">Falta</span>
                                <?php endif; ?>
                            </td>
                        </tr>
                    <?php endforeach; ?>
                </tbody>
            </table>

            <div class="btn-row">
                <div></div>
                <?php if ($allRequirementsPassed): ?>
                    <a href="index.php?step=2" class="btn btn-primary">Continuar a Base de Datos &rarr;</a>
                <?php else: ?>
                    <button class="btn btn-secondary" onclick="location.reload();">Volver a Comprobar</button>
                <?php endif; ?>
            </div>

        <!-- PASO 2: BASE DE DATOS -->
        <?php elseif ($step === 2): ?>
            <h2>2. Configuración de Base de Datos MySQL</h2>
            <p class="description">Ingresa las credenciales de MySQL en XAMPP. El instalador probará la conexión y creará la base de datos automáticamente si aún no existe.</p>

            <form method="POST" action="index.php?step=2">
                <input type="hidden" name="_csrf" value="<?= htmlspecialchars($installCsrf, ENT_QUOTES, 'UTF-8') ?>">
                <div class="form-row">
                    <div class="form-group">
                        <label for="db_host">Servidor de BD (Host) *</label>
                        <input type="text" id="db_host" name="db_host" class="form-control" value="<?= htmlspecialchars($_POST['db_host'] ?? $_SESSION['install_db']['host'] ?? 'localhost') ?>" required>
                        <div class="help-text">Normalmente <code>localhost</code> en XAMPP.</div>
                    </div>
                    <div class="form-group" style="max-width: 140px;">
                        <label for="db_port">Puerto *</label>
                        <input type="text" id="db_port" name="db_port" class="form-control" value="<?= htmlspecialchars($_POST['db_port'] ?? $_SESSION['install_db']['port'] ?? '3306') ?>" required>
                    </div>
                </div>

                <div class="form-group">
                    <label for="db_name">Nombre de la Base de Datos *</label>
                    <input type="text" id="db_name" name="db_name" class="form-control" value="<?= htmlspecialchars($_POST['db_name'] ?? $_SESSION['install_db']['name'] ?? 'shopcms_db') ?>" required pattern="[a-zA-Z0-9_]+" title="Solo letras, números y guion bajo (_)">
                    <div class="help-text">Debe ser una base de datos <strong>nueva o vacía</strong>. Si ya existe con datos previos, el instalador la rechazará por seguridad.</div>
                </div>

                <div class="form-row">
                    <div class="form-group">
                        <label for="db_user">Usuario de MySQL *</label>
                        <input type="text" id="db_user" name="db_user" class="form-control" value="<?= htmlspecialchars($_POST['db_user'] ?? $_SESSION['install_db']['user'] ?? 'root') ?>" required>
                        <div class="help-text">En XAMPP por defecto es <code>root</code>.</div>
                    </div>
                    <div class="form-group">
                        <label for="db_pass">Contraseña de MySQL</label>
                        <input type="password" id="db_pass" name="db_pass" class="form-control" value="<?= htmlspecialchars($_POST['db_pass'] ?? $_SESSION['install_db']['pass'] ?? '') ?>" placeholder="(vacía en XAMPP por defecto)">
                    </div>
                </div>

                <div class="form-group">
                    <label for="db_prefix">Prefijo de Tablas *</label>
                    <input type="text" id="db_prefix" name="db_prefix" class="form-control" value="<?= htmlspecialchars($_POST['db_prefix'] ?? $_SESSION['install_db']['prefix'] ?? 'shop_') ?>" required pattern="[a-zA-Z0-9_]+">
                    <div class="help-text">Recomendado: <code>shop_</code></div>
                </div>

                <div class="btn-row">
                    <a href="index.php?step=1" class="btn btn-secondary">&larr; Atrás</a>
                    <button type="submit" class="btn btn-primary">Probar y Continuar &rarr;</button>
                </div>
            </form>

        <!-- PASO 3: TIENDA Y ADMIN -->
        <?php elseif ($step === 3):
            $curCurrency = $_POST['store_currency'] ?? 'PEN';
            $curDataMode = $_POST['initial_data_mode'] ?? 'empty';
            $curDemoScale = $_POST['demo_scale'] ?? 'medium';
        ?>
            <h2>3. Datos de la Tienda, Administrador y Datos Iniciales</h2>
            <p class="description">Define los datos comerciales de tu tienda, crea tu cuenta de acceso administrador y elige si iniciar vacía o cargar datos de Tienda de Ropa.</p>

            <form id="install-step3-form" method="POST" action="index.php?step=3" enctype="multipart/form-data" onsubmit="return validateInstallStep3();">
                <input type="hidden" name="_csrf" value="<?= htmlspecialchars($installCsrf, ENT_QUOTES, 'UTF-8') ?>">
                <div class="form-row">
                    <div class="form-group">
                        <label for="store_name">Nombre de la Tienda *</label>
                        <input type="text" id="store_name" name="store_name" class="form-control" value="<?= htmlspecialchars($_POST['store_name'] ?? 'Moda Studio') ?>" required>
                    </div>
                    <div class="form-group">
                        <label for="store_currency">Moneda Principal *</label>
                        <select id="store_currency" name="store_currency" class="form-control">
                            <option value="USD" <?= $curCurrency === 'USD' ? 'selected' : '' ?>>USD ($ - Dólar)</option>
                            <option value="PEN" <?= $curCurrency === 'PEN' ? 'selected' : '' ?>>PEN (S/ - Sol Peruano)</option>
                            <option value="EUR" <?= $curCurrency === 'EUR' ? 'selected' : '' ?>>EUR (€ - Euro)</option>
                            <option value="MXN" <?= $curCurrency === 'MXN' ? 'selected' : '' ?>>MXN ($ - Peso Mexicano)</option>
                            <option value="COP" <?= $curCurrency === 'COP' ? 'selected' : '' ?>>COP ($ - Peso Colombiano)</option>
                        </select>
                    </div>
                </div>

                <div class="form-group">
                    <label for="store_email">Correo de Contacto de la Tienda *</label>
                    <input type="email" id="store_email" name="store_email" class="form-control" value="<?= htmlspecialchars($_POST['store_email'] ?? 'contacto@modastudio.com') ?>" required>
                </div>

                <hr style="border: 0; border-top: 1px solid var(--color-border); margin: 22px 0;">

                <div class="form-group">
                    <label for="admin_name">Nombre del Administrador *</label>
                    <input type="text" id="admin_name" name="admin_name" class="form-control" value="<?= htmlspecialchars($_POST['admin_name'] ?? '') ?>" placeholder="Ej. Tu nombre completo" required>
                </div>

                <div class="form-group">
                    <label for="admin_email">Correo de Acceso del Administrador *</label>
                    <input type="email" id="admin_email" name="admin_email" class="form-control" value="<?= htmlspecialchars($_POST['admin_email'] ?? '') ?>" placeholder="Ej. admin@tutienda.com" required>
                    <div class="help-text">Tú defines tu propio usuario y contraseña para ingresar al panel Polaris.</div>
                </div>

                <div class="form-row">
                    <div class="form-group">
                        <label for="admin_password">Contraseña *</label>
                        <div style="position: relative;">
                            <input type="password" id="admin_password" name="admin_password" class="form-control" value="" autocomplete="new-password" placeholder="Crea una contraseña segura" required minlength="8" oninput="evaluateInstallPassword()" style="padding-right: 40px;">
                            <button type="button" onclick="toggleInstallPass('admin_password', this)" aria-label="Mostrar u ocultar contraseña" title="Mostrar / Ocultar" style="position: absolute; right: 10px; top: 50%; transform: translateY(-50%); background: none; border: none; color: #6B7280; cursor: pointer; display: inline-flex; padding: 4px;">
                                <svg class="eye-open" width="17" height="17" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M1 12s4-8 11-8 11 8 11 8-4 8-11 8-11-8-11-8z"/><circle cx="12" cy="12" r="3"/></svg>
                                <svg class="eye-closed" width="17" height="17" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" style="display:none;"><path d="M17.94 17.94A10.07 10.07 0 0 1 12 20c-7 0-11-8-11-8a18.45 18.45 0 0 1 5.06-5.94M9.9 4.24A9.12 9.12 0 0 1 12 4c7 0 11 8 11 8a18.5 18.5 0 0 1-2.16 3.19m-6.72-1.07a3 3 0 1 1-4.24-4.24"/><line x1="1" y1="1" x2="23" y2="23"/></svg>
                            </button>
                        </div>
                    </div>
                    <div class="form-group">
                        <label for="admin_password_confirm">Confirmar Contraseña *</label>
                        <div style="position: relative;">
                            <input type="password" id="admin_password_confirm" name="admin_password_confirm" class="form-control" value="" autocomplete="new-password" placeholder="Repite tu contraseña" required minlength="8" oninput="evaluateInstallPassword()" style="padding-right: 40px;">
                            <button type="button" onclick="toggleInstallPass('admin_password_confirm', this)" aria-label="Mostrar u ocultar confirmación" title="Mostrar / Ocultar" style="position: absolute; right: 10px; top: 50%; transform: translateY(-50%); background: none; border: none; color: #6B7280; cursor: pointer; display: inline-flex; padding: 4px;">
                                <svg class="eye-open" width="17" height="17" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M1 12s4-8 11-8 11 8 11 8-4 8-11 8-11-8-11-8z"/><circle cx="12" cy="12" r="3"/></svg>
                                <svg class="eye-closed" width="17" height="17" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" style="display:none;"><path d="M17.94 17.94A10.07 10.07 0 0 1 12 20c-7 0-11-8-11-8a18.45 18.45 0 0 1 5.06-5.94M9.9 4.24A9.12 9.12 0 0 1 12 4c7 0 11 8 11 8a18.5 18.5 0 0 1-2.16 3.19m-6.72-1.07a3 3 0 1 1-4.24-4.24"/><line x1="1" y1="1" x2="23" y2="23"/></svg>
                            </button>
                        </div>
                        <div id="inst-pass-match-msg" style="font-size: 12px; margin-top: 6px; display: none; font-weight: 600;"></div>
                    </div>
                </div>

                <!-- REQUISITOS DE CONTRASEÑA SEGURA EN TIEMPO REAL -->
                <div style="margin: -6px 0 22px; background: #F9FAFB; border: 1px solid #E5E7EB; border-radius: 10px; padding: 12px 14px;">
                    <div style="display: flex; justify-content: space-between; align-items: center; font-size: 12px; margin-bottom: 6px;">
                        <span style="color: #374151; font-weight: 600;">Seguridad de la contraseña</span>
                        <strong id="inst-pass-strength-label" style="color: #6B7280;">Escribe una contraseña</strong>
                    </div>
                    <div style="height: 6px; background: #E5E7EB; border-radius: 999px; overflow: hidden; margin-bottom: 8px;">
                        <div id="inst-pass-strength-bar" style="height: 100%; width: 0%; background: #DC2626; transition: width 0.2s ease, background-color 0.2s ease;"></div>
                    </div>
                    <div id="inst-pass-missing" style="font-size: 12px; color: #6B7280; margin-bottom: 10px; line-height: 1.4;">
                        Debe cumplir los 5 requisitos mínimos indicados abajo.
                    </div>
                    <div style="display: grid; grid-template-columns: repeat(auto-fit, minmax(190px, 1fr)); gap: 6px 12px; font-size: 12px;">
                        <div id="inst-rule-len" style="display: flex; align-items: center; gap: 6px; color: #6B7280;"><span class="rule-ico"></span><span>Mínimo 8 caracteres</span></div>
                        <div id="inst-rule-upper" style="display: flex; align-items: center; gap: 6px; color: #6B7280;"><span class="rule-ico"></span><span>Una mayúscula (A-Z)</span></div>
                        <div id="inst-rule-lower" style="display: flex; align-items: center; gap: 6px; color: #6B7280;"><span class="rule-ico"></span><span>Una minúscula (a-z)</span></div>
                        <div id="inst-rule-num" style="display: flex; align-items: center; gap: 6px; color: #6B7280;"><span class="rule-ico"></span><span>Un número (0-9)</span></div>
                        <div id="inst-rule-sym" style="display: flex; align-items: center; gap: 6px; color: #6B7280;"><span class="rule-ico"></span><span>Un carácter especial (! @ # $ % . _ -)</span></div>
                    </div>
                </div>

                <hr style="border: 0; border-top: 1px solid var(--color-border); margin: 22px 0;">

                <!-- SELECTOR DE DATOS INICIALES DE LA TIENDA -->
                <div class="form-group" style="margin-bottom: 8px;">
                    <label style="font-size: 14px; margin-bottom: 4px;">Datos iniciales de la tienda</label>
                    <div class="help-text" style="margin-top: 0; margin-bottom: 12px;">
                        Elige cómo deseas inicializar tu catálogo y registros. También podrás generar, importar o limpiar datos más adelante desde <strong>Ajustes &rarr; Datos &amp; Importación</strong>.
                    </div>

                    <div style="display: flex; flex-direction: column; gap: 10px;">
                        <!-- Opción 1: Tienda vacía -->
                        <label class="inst-data-card" data-mode="empty" style="display: flex; gap: 12px; align-items: flex-start; padding: 14px; border: 1.5px solid #E1E3E5; border-radius: 10px; cursor: pointer; background: #FFFFFF; transition: border-color 0.15s ease, background 0.15s ease;">
                            <input type="radio" name="initial_data_mode" value="empty" <?= $curDataMode === 'empty' ? 'checked' : '' ?> onchange="syncInstallDataMode()" style="margin-top: 3px; accent-color: #008060;">
                            <div style="flex: 1;">
                                <div style="display: flex; justify-content: space-between; align-items: center; gap: 8px; flex-wrap: wrap;">
                                    <span style="font-weight: 700; font-size: 13.5px; color: #111827;">Crear tienda vacía (flujo limpio)</span>
                                    <span style="font-size: 11px; font-weight: 600; padding: 2px 8px; border-radius: 999px; background: #F3F4F6; color: #374151;">0 registros comerciales</span>
                                </div>
                                <div style="font-size: 12.5px; color: #6B7280; margin-top: 3px; line-height: 1.45;">
                                    Instala las 20 tablas, los 24 índices de rendimiento, los 4 temas, los 6 plugins base, 4 páginas legales y tu cuenta de administrador sin productos ni pedidos previos.
                                </div>
                            </div>
                        </label>

                        <!-- Opción 2: Datos masivos de Tienda de Ropa -->
                        <label class="inst-data-card" data-mode="fashion_demo" style="display: flex; gap: 12px; align-items: flex-start; padding: 14px; border: 1.5px solid #E1E3E5; border-radius: 10px; cursor: pointer; background: #FFFFFF; transition: border-color 0.15s ease, background 0.15s ease;">
                            <input type="radio" name="initial_data_mode" value="fashion_demo" <?= $curDataMode === 'fashion_demo' ? 'checked' : '' ?> onchange="syncInstallDataMode()" style="margin-top: 3px; accent-color: #008060;">
                            <div style="flex: 1;">
                                <div style="display: flex; justify-content: space-between; align-items: center; gap: 8px; flex-wrap: wrap;">
                                    <span style="font-weight: 700; font-size: 13.5px; color: #111827;">Generar datos masivos de Tienda de Ropa (Demo Exposición)</span>
                                    <span style="font-size: 11px; font-weight: 600; padding: 2px 8px; border-radius: 999px; background: #ECFDF5; color: #065F46;">Recomendado para exponer</span>
                                </div>
                                <div style="font-size: 12.5px; color: #6B7280; margin-top: 3px; line-height: 1.45;">
                                    Crea 24 categorías de moda, prendas con variantes reales (Color/Talla y tallas de calzado), clientes, cupones de temporada, pedidos con 90 días de historial, reseñas y Kardex.
                                </div>

                                <div id="inst-fashion-scale-box" style="margin-top: 12px; padding-top: 12px; border-top: 1px dashed #D1D5DB; display: none;">
                                    <div style="font-size: 12px; font-weight: 600; color: #374151; margin-bottom: 8px;">Selecciona el volumen de registros a generar:</div>
                                    <div style="display: grid; grid-template-columns: repeat(auto-fit, minmax(175px, 1fr)); gap: 8px;">
                                        <?php foreach ($demoPresets as $pKey => $pr): ?>
                                            <label class="inst-scale-pill" data-scale="<?= htmlspecialchars($pKey) ?>" style="display: block; padding: 10px 11px; border: 1.5px solid #E5E7EB; border-radius: 8px; background: #F9FAFB; cursor: pointer;">
                                                <div style="display: flex; align-items: center; gap: 6px; margin-bottom: 4px;">
                                                    <input type="radio" name="demo_scale" value="<?= htmlspecialchars($pKey) ?>" <?= $curDemoScale === $pKey ? 'checked' : '' ?> onchange="syncInstallScalePills()" style="accent-color: #008060;">
                                                    <strong style="font-size: 12.5px; color: #111827;"><?= htmlspecialchars($pKey === 'small' ? 'Demo Rápido' : ($pKey === 'medium' ? 'Exposición' : 'Alto Volumen')) ?></strong>
                                                </div>
                                                <div style="font-size: 11.5px; font-weight: 600; color: #008060;"><?= htmlspecialchars($pr['approx_rows']) ?></div>
                                                <div style="font-size: 11px; color: #6B7280; margin-top: 2px;"><?= number_format($pr['products']) ?> prendas · <?= number_format($pr['orders']) ?> pedidos</div>
                                            </label>
                                        <?php endforeach; ?>
                                    </div>
                                </div>
                            </div>
                        </label>

                        <!-- Opción 3: Subir paquete .ZIP / .JSON -->
                        <label class="inst-data-card" data-mode="import_file" style="display: flex; gap: 12px; align-items: flex-start; padding: 14px; border: 1.5px solid #E1E3E5; border-radius: 10px; cursor: pointer; background: #FFFFFF; transition: border-color 0.15s ease, background 0.15s ease;">
                            <input type="radio" name="initial_data_mode" value="import_file" <?= $curDataMode === 'import_file' ? 'checked' : '' ?> onchange="syncInstallDataMode()" style="margin-top: 3px; accent-color: #008060;">
                            <div style="flex: 1;">
                                <div style="display: flex; justify-content: space-between; align-items: center; gap: 8px; flex-wrap: wrap;">
                                    <span style="font-weight: 700; font-size: 13.5px; color: #111827;">Importar paquete de datos de tienda (.ZIP o .JSON)</span>
                                    <span style="font-size: 11px; font-weight: 600; padding: 2px 8px; border-radius: 999px; background: #EFF6FF; color: #1D4ED8;">Respaldo portátil</span>
                                </div>
                                <div style="font-size: 12.5px; color: #6B7280; margin-top: 3px; line-height: 1.45;">
                                    Sube un respaldo previamente exportado (por ejemplo <code>demo-paquetes/datos/tienda-ropa-demo.zip</code>). Tu cuenta de administrador y nombre de tienda se conservan intactos.
                                </div>

                                <div id="inst-import-file-box" style="margin-top: 12px; padding-top: 12px; border-top: 1px dashed #D1D5DB; display: none;">
                                    <input type="file" id="store_package_file" name="store_package_file" accept=".zip,.json" class="form-control" style="padding: 8px 10px; background: #F9FAFB;">
                                    <div id="inst-import-file-err" style="display: none; margin-top: 6px; font-size: 12px; color: #DC2626; font-weight: 600;"></div>
                                    <div class="help-text" style="margin-top: 5px;">Máximo 50 MB. Se valida el esquema <code>shopcms-store-export/1.0</code> de forma segura sin ejecutar SQL crudo.</div>
                                </div>
                            </div>
                        </label>
                    </div>
                </div>

                <div class="btn-row">
                    <a href="index.php?step=2" class="btn btn-secondary">&larr; Atrás</a>
                    <button type="submit" id="inst-submit-btn" class="btn btn-primary">Instalar ShopCMS Ahora &rarr;</button>
                </div>
            </form>
            <script>
            (function() {
                var ICON_PENDING = '<svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="#9CA3AF" stroke-width="2"><circle cx="12" cy="12" r="9"/></svg>';
                var ICON_OK = '<svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="#008060" stroke-width="2.5" stroke-linecap="round" stroke-linejoin="round"><circle cx="12" cy="12" r="9"/><polyline points="8.5 12.5 11 15 15.5 9.5"/></svg>';

                window.toggleInstallPass = function(inputId, btn) {
                    var inp = document.getElementById(inputId);
                    if (!inp) return;
                    var show = inp.type === 'password';
                    inp.type = show ? 'text' : 'password';
                    var o = btn.querySelector('.eye-open');
                    var c = btn.querySelector('.eye-closed');
                    if (o) o.style.display = show ? 'none' : '';
                    if (c) c.style.display = show ? '' : 'none';
                };

                function applyRule(id, ok) {
                    var el = document.getElementById(id);
                    if (!el) return;
                    el.style.color = ok ? '#065F46' : '#6B7280';
                    el.style.fontWeight = ok ? '600' : '400';
                    var ico = el.querySelector('.rule-ico');
                    if (ico) ico.innerHTML = ok ? ICON_OK : ICON_PENDING;
                }

                window.evaluateInstallPassword = function() {
                    var p = (document.getElementById('admin_password') || {}).value || '';
                    var c = (document.getElementById('admin_password_confirm') || {}).value || '';
                    var checks = [
                        { id: 'inst-rule-len', ok: p.length >= 8, missing: 'mínimo 8 caracteres' },
                        { id: 'inst-rule-upper', ok: /[A-Z]/.test(p), missing: 'una mayúscula (A-Z)' },
                        { id: 'inst-rule-lower', ok: /[a-z]/.test(p), missing: 'una minúscula (a-z)' },
                        { id: 'inst-rule-num', ok: /[0-9]/.test(p), missing: 'un número (0-9)' },
                        { id: 'inst-rule-sym', ok: /[^A-Za-z0-9]/.test(p), missing: 'un carácter especial' }
                    ];

                    var score = 0;
                    var missingList = [];
                    checks.forEach(function(item) {
                        applyRule(item.id, item.ok);
                        if (item.ok) score++; else missingList.push(item.missing);
                    });

                    var bar = document.getElementById('inst-pass-strength-bar');
                    var lbl = document.getElementById('inst-pass-strength-label');
                    var missEl = document.getElementById('inst-pass-missing');
                    if (bar) bar.style.width = (score * 20) + '%';

                    if (p.length === 0) {
                        if (lbl) { lbl.textContent = 'Escribe una contraseña'; lbl.style.color = '#6B7280'; }
                        if (missEl) { missEl.textContent = 'Debe cumplir los 5 requisitos mínimos indicados abajo.'; missEl.style.color = '#6B7280'; }
                    } else if (score <= 2) {
                        if (bar) bar.style.background = '#DC2626';
                        if (lbl) { lbl.textContent = 'Débil'; lbl.style.color = '#DC2626'; }
                        if (missEl) { missEl.textContent = 'Te falta: ' + missingList.join(', ') + '.'; missEl.style.color = '#B91C1C'; }
                    } else if (score <= 4) {
                        if (bar) bar.style.background = '#D97706';
                        if (lbl) { lbl.textContent = 'Media (faltan requisitos)'; lbl.style.color = '#B45309'; }
                        if (missEl) { missEl.textContent = 'Te falta: ' + missingList.join(', ') + '.'; missEl.style.color = '#B45309'; }
                    } else {
                        if (bar) bar.style.background = '#008060';
                        if (lbl) { lbl.textContent = 'Segura'; lbl.style.color = '#008060'; }
                        if (missEl) { missEl.textContent = 'Contraseña segura: cumple todos los requisitos mínimos.'; missEl.style.color = '#065F46'; }
                    }

                    var matchEl = document.getElementById('inst-pass-match-msg');
                    if (matchEl) {
                        if (c.length > 0) {
                            matchEl.style.display = 'block';
                            if (p === c) {
                                matchEl.style.color = '#065F46';
                                matchEl.textContent = 'Las contraseñas coinciden.';
                            } else {
                                matchEl.style.color = '#DC2626';
                                matchEl.textContent = 'Las contraseñas aún no coinciden.';
                            }
                        } else {
                            matchEl.style.display = 'none';
                        }
                    }

                    return score === 5 && p === c;
                };

                window.syncInstallScalePills = function() {
                    var selected = document.querySelector('input[name="demo_scale"]:checked');
                    var val = selected ? selected.value : 'medium';
                    document.querySelectorAll('.inst-scale-pill').forEach(function(pill) {
                        var active = pill.getAttribute('data-scale') === val;
                        pill.style.borderColor = active ? '#008060' : '#E5E7EB';
                        pill.style.background = active ? '#ECFDF5' : '#F9FAFB';
                    });
                };

                window.syncInstallDataMode = function() {
                    var checked = document.querySelector('input[name="initial_data_mode"]:checked');
                    var mode = checked ? checked.value : 'empty';
                    document.querySelectorAll('.inst-data-card').forEach(function(card) {
                        var active = card.getAttribute('data-mode') === mode;
                        card.style.borderColor = active ? '#008060' : '#E1E3E5';
                        card.style.background = active ? '#F7FCFA' : '#FFFFFF';
                    });
                    var scaleBox = document.getElementById('inst-fashion-scale-box');
                    var fileBox = document.getElementById('inst-import-file-box');
                    var btn = document.getElementById('inst-submit-btn');
                    var fileErr = document.getElementById('inst-import-file-err');
                    if (scaleBox) scaleBox.style.display = (mode === 'fashion_demo') ? 'block' : 'none';
                    if (fileBox) fileBox.style.display = (mode === 'import_file') ? 'block' : 'none';
                    if (fileErr) fileErr.style.display = 'none';
                    if (btn) {
                        if (mode === 'fashion_demo') {
                            btn.textContent = 'Instalar y Generar Tienda de Ropa →';
                        } else if (mode === 'import_file') {
                            btn.textContent = 'Instalar e Importar Paquete →';
                        } else {
                            btn.textContent = 'Instalar Tienda Vacía →';
                        }
                    }
                    window.syncInstallScalePills();
                };

                window.validateInstallStep3 = function() {
                    var ok = window.evaluateInstallPassword();
                    if (!ok) {
                        var p = (document.getElementById('admin_password') || {}).value || '';
                        var c = (document.getElementById('admin_password_confirm') || {}).value || '';
                        if (!(p.length >= 8 && /[A-Z]/.test(p) && /[a-z]/.test(p) && /[0-9]/.test(p) && /[^A-Za-z0-9]/.test(p))) {
                            document.getElementById('admin_password').focus();
                        } else if (p !== c) {
                            document.getElementById('admin_password_confirm').focus();
                        }
                        return false;
                    }
                    var checked = document.querySelector('input[name="initial_data_mode"]:checked');
                    var mode = checked ? checked.value : 'empty';
                    if (mode === 'import_file') {
                        var fileInput = document.getElementById('store_package_file');
                        var fileErr = document.getElementById('inst-import-file-err');
                        if (!fileInput || !fileInput.files || !fileInput.files.length) {
                            if (fileErr) {
                                fileErr.textContent = 'Por favor selecciona un archivo .ZIP o .JSON antes de continuar.';
                                fileErr.style.display = 'block';
                            }
                            if (fileInput) fileInput.focus();
                            return false;
                        }
                        var fname = fileInput.files[0].name.toLowerCase();
                        if (!fname.endsWith('.zip') && !fname.endsWith('.json')) {
                            if (fileErr) {
                                fileErr.textContent = 'Solo se permiten archivos con extensión .zip o .json.';
                                fileErr.style.display = 'block';
                            }
                            return false;
                        }
                    }
                    var btn = document.getElementById('inst-submit-btn');
                    if (btn) {
                        btn.disabled = true;
                        btn.textContent = mode === 'import_file' ? 'Instalando e importando...' : 'Instalando ShopCMS...';
                    }
                    return true;
                };

                window.evaluateInstallPassword();
                window.syncInstallDataMode();
            })();
            </script>

        <!-- PASO 3B / 4: GENERACIÓN MASIVA POR LOTES (TIENDA DE ROPA) -->
        <?php elseif ($isSeedStep && $allowPendingSeedFlow):
            $pending = $_SESSION['install_pending_seed'];
            $pendingPreset = DemoDataManager::getPreset((string)($pending['scale'] ?? 'medium'));
        ?>
            <div style="text-align: center;">
                <div class="success-icon" id="seed-status-icon" style="background: #ECFDF5; color: #008060;">
                    <svg width="32" height="32" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" style="fill: none !important;">
                        <path d="M21 16V8a2 2 0 0 0-1-1.73l-7-4a2 2 0 0 0-2 0l-7 4A2 2 0 0 0 3 8v8a2 2 0 0 0 1 1.73l7 4a2 2 0 0 0 2 0l7-4A2 2 0 0 0 21 16z"></path>
                        <polyline points="3.27 6.96 12 12.01 20.73 6.96"></polyline>
                        <line x1="12" y1="22.08" x2="12" y2="12"></line>
                    </svg>
                </div>
                <h2 id="seed-heading">Generando tu Tienda de Ropa...</h2>
                <p class="description" id="seed-subheading" style="margin-bottom: 20px;">
                    Tienda configurada (<strong><?= htmlspecialchars($pending['store_name'] ?? 'ShopCMS') ?></strong>) · Perfil: <strong><?= htmlspecialchars($pendingPreset['label']) ?></strong> (<?= htmlspecialchars($pendingPreset['approx_rows']) ?>). No cierres esta ventana.
                </p>

                <div style="text-align: left; background: #F9FAFB; border: 1px solid #E5E7EB; border-radius: 10px; padding: 16px 18px; margin-bottom: 18px;">
                    <div style="display: flex; justify-content: space-between; align-items: center; font-size: 13px; margin-bottom: 8px;">
                        <span id="seed-stage-msg" style="font-weight: 600; color: #111827;">Iniciando generación por lotes...</span>
                        <strong id="seed-pct-label" style="color: #008060;">0%</strong>
                    </div>
                    <div style="height: 10px; background: #E5E7EB; border-radius: 999px; overflow: hidden;">
                        <div id="seed-progress-bar" style="height: 100%; width: 4%; background: linear-gradient(90deg, #008060, #10B981); transition: width 0.25s ease;"></div>
                    </div>
                    <div id="seed-log-list" style="margin-top: 12px; font-size: 12px; color: #4B5563; max-height: 140px; overflow-y: auto; display: flex; flex-direction: column; gap: 4px;"></div>
                </div>

                <div id="seed-error-box" class="alert-box alert-error" style="display: none; text-align: left;"></div>

                <div id="seed-summary-grid" style="display: none; grid-template-columns: repeat(auto-fit, minmax(120px, 1fr)); gap: 10px; margin-bottom: 22px; text-align: center;"></div>

                <div id="seed-actions" style="display: none; justify-content: center; gap: 12px; flex-wrap: wrap;">
                    <a href="../admin" class="btn btn-primary" style="padding: 12px 24px;">Ir al Panel de Administración &rarr;</a>
                    <a href="../" class="btn btn-secondary" style="padding: 12px 24px;">Ver Tienda Online</a>
                </div>
            </div>
            <script>
            (function() {
                var csrf = <?= json_encode($installCsrf) ?>;
                var scale = <?= json_encode((string)($pending['scale'] ?? 'medium')) ?>;
                var bar = document.getElementById('seed-progress-bar');
                var pctLbl = document.getElementById('seed-pct-label');
                var stageMsg = document.getElementById('seed-stage-msg');
                var logList = document.getElementById('seed-log-list');
                var errBox = document.getElementById('seed-error-box');
                var summaryGrid = document.getElementById('seed-summary-grid');
                var actions = document.getElementById('seed-actions');
                var heading = document.getElementById('seed-heading');

                function appendLog(text) {
                    if (!logList) return;
                    var row = document.createElement('div');
                    row.textContent = '• ' + text;
                    logList.appendChild(row);
                    logList.scrollTop = logList.scrollHeight;
                }

                async function runStep(stage, offset) {
                    try {
                        var fd = new FormData();
                        fd.append('action', 'seed_step');
                        fd.append('_csrf', csrf);
                        fd.append('scale', scale);
                        fd.append('stage', stage);
                        fd.append('offset', String(offset || 0));

                        var resp = await fetch('index.php?action=seed_step', {
                            method: 'POST',
                            body: fd,
                            credentials: 'same-origin'
                        });
                        var data = await resp.json();
                        if (!resp.ok || !data || !data.ok) {
                            throw new Error((data && data.error) ? data.error : 'Error inesperado en el servidor.');
                        }

                        var pct = Math.max(4, Math.min(100, Number(data.percent || 0)));
                        if (bar) bar.style.width = pct + '%';
                        if (pctLbl) pctLbl.textContent = pct + '%';
                        if (stageMsg) stageMsg.textContent = data.message || 'Procesando...';
                        if (data.message) appendLog(data.message + (data.elapsed_ms ? ' (' + data.elapsed_ms + ' ms)' : ''));

                        if (data.done) {
                            if (heading) heading.textContent = '¡Tienda de Ropa Lista para Exposición!';
                            if (data.stats && summaryGrid) {
                                var cards = [
                                    ['Categorías', data.stats.categories],
                                    ['Prendas', data.stats.products],
                                    ['Variantes', data.stats.variants],
                                    ['Clientes', data.stats.customers],
                                    ['Pedidos', data.stats.orders],
                                    ['Reseñas', data.stats.reviews]
                                ];
                                summaryGrid.innerHTML = cards.map(function(c) {
                                    return '<div style="background:#FFFFFF;border:1px solid #E5E7EB;border-radius:8px;padding:10px;">'
                                        + '<div style="font-size:18px;font-weight:700;color:#008060;">' + Number(c[1] || 0).toLocaleString('es-PE') + '</div>'
                                        + '<div style="font-size:11.5px;color:#6B7280;">' + c[0] + '</div></div>';
                                }).join('');
                                summaryGrid.style.display = 'grid';
                            }
                            if (actions) actions.style.display = 'flex';
                            return;
                        }

                        if (data.next_stage) {
                            setTimeout(function() {
                                runStep(data.next_stage, data.next_offset || 0);
                            }, 60);
                        }
                    } catch (err) {
                        if (errBox) {
                            errBox.style.display = 'flex';
                            errBox.textContent = 'Error: ' + (err && err.message ? err.message : 'Fallo de conexión.');
                        }
                        if (actions) actions.style.display = 'flex';
                    }
                }

                runStep('clear', 0);
            })();
            </script>

        <!-- PASO 4: ÉXITO -->
        <?php elseif ($step === 4): ?>
            <div style="text-align: center;">
                <div class="success-icon">
                    <svg width="32" height="32" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">
                        <path d="M22 11.08V12a10 10 0 1 1-5.93-9.14"></path>
                        <polyline points="22 4 12 14.01 9 11.01"></polyline>
                    </svg>
                </div>
                <h2><?= isset($_GET['repaired']) ? '¡Base de Datos Reparada con Éxito!' : '¡Instalación Completada con Éxito!' ?></h2>
                <p class="description">
                    Se crearon las 20 tablas del sistema, los 6 módulos base, los productos de demostración y la cuenta de administrador.
                </p>

                <div class="alert-box alert-info" style="text-align: left;">
                    <div>
                        <strong>Datos de acceso registrados:</strong><br>
                        • Panel Admin: <code>/admin</code><br>
                        • Correo: <code><?= htmlspecialchars($_SESSION['installed_store']['admin_email'] ?? 'admin@shopcms.local') ?></code><br>
                        • Archivo <code>config.php</code> generado y protegido.
                    </div>
                </div>

                <div style="margin-top: 32px; display: flex; gap: 16px; justify-content: center;">
                    <a href="../admin" class="btn btn-primary" style="padding: 12px 24px;">Acceder al Panel de Administración &rarr;</a>
                    <a href="../" class="btn btn-secondary" style="padding: 12px 24px;">Ver Tienda Online</a>
                </div>
            </div>
        <?php endif; ?>
    </div>
</div>

</body>
</html>
