<?php
namespace ShopCMS\Core;

use ZipArchive;
use Exception;

class PluginManager {
    private static array $actions = [];
    private static array $filters = [];
    private static array $loadedPlugins = [];

    /**
     * Registra un hook de acción
     */
    public static function addAction(string $tag, callable $callback, int $priority = 10): void {
        self::$actions[$tag][$priority][] = $callback;
    }

    /**
     * Ejecuta las funciones asociadas a una acción
     */
    public static function doAction(string $tag, ...$args): void {
        if (!isset(self::$actions[$tag])) {
            return;
        }

        ksort(self::$actions[$tag]);
        foreach (self::$actions[$tag] as $priority => $callbacks) {
            foreach ($callbacks as $callback) {
                call_user_func_array($callback, $args);
            }
        }
    }

    /**
     * Registra un filtro para modificar datos
     */
    public static function addFilter(string $tag, callable $callback, int $priority = 10): void {
        self::$filters[$tag][$priority][] = $callback;
    }

    /**
     * Aplica los filtros sobre un valor y lo retorna
     */
    public static function applyFilter(string $tag, $value, ...$args) {
        if (!isset(self::$filters[$tag])) {
            return $value;
        }

        ksort(self::$filters[$tag]);
        foreach (self::$filters[$tag] as $priority => $callbacks) {
            foreach ($callbacks as $callback) {
                $value = call_user_func_array($callback, array_merge([$value], $args));
            }
        }
        return $value;
    }

    /**
     * Valida que un slug de plugin sea seguro y no contenga secuencias de traversal
     */
    public static function isValidSlug(string $slug): bool {
        return (bool)preg_match('/^[a-z0-9][a-z0-9_-]{0,63}$/i', $slug);
    }

    /**
     * Resuelve el directorio de un plugin verificando contención estricta dentro de /plugins
     */
    private static function resolveContainedPluginDir(string $slug): ?string {
        if (!self::isValidSlug($slug)) {
            return null;
        }
        $baseReal = realpath(dirname(__DIR__, 2) . '/plugins');
        if ($baseReal === false) {
            return null;
        }
        $candidate = $baseReal . DIRECTORY_SEPARATOR . $slug;
        $resolved = realpath($candidate);
        if ($resolved === false || !is_dir($resolved)) {
            return null;
        }
        if (!str_starts_with($resolved, $baseReal . DIRECTORY_SEPARATOR)) {
            return null;
        }
        return $resolved;
    }

    /**
     * Retorna todos los plugins registrados, auto-descubriendo plugins en disco
     */
    public static function all(): array {
        $pluginsDir = dirname(__DIR__, 2) . '/plugins';
        if (is_dir($pluginsDir)) {
            $folders = array_diff(scandir($pluginsDir), ['.', '..']);
            foreach ($folders as $folder) {
                if (!self::isValidSlug($folder)) continue;
                $pluginPath = $pluginsDir . '/' . $folder;
                if (!is_dir($pluginPath)) continue;

                $metaFile = $pluginPath . '/plugin.json';
                if (file_exists($metaFile)) {
                    $json = @json_decode(file_get_contents($metaFile), true);
                    if ($json && !empty($json['name'])) {
                        $rawSlug = (string)($json['slug'] ?? $folder);
                        $slug = self::isValidSlug($rawSlug) ? $rawSlug : $folder;
                        if ($slug !== $folder && !is_dir($pluginsDir . '/' . $slug)) {
                            $slug = $folder;
                        }
                        try {
                            $existing = Database::fetch("SELECT id FROM " . Database::table('plugins') . " WHERE slug = ?", [$slug]);
                            if (!$existing) {
                                Database::insert('plugins', [
                                    'slug' => $slug,
                                    'name' => $json['name'],
                                    'version' => $json['version'] ?? '1.0.0',
                                    'description' => $json['description'] ?? '',
                                    'author' => $json['author'] ?? '',
                                    'is_active' => 0
                                ]);
                            } else {
                                Database::update('plugins', [
                                    'name' => $json['name'],
                                    'version' => $json['version'] ?? '1.0.0',
                                    'description' => $json['description'] ?? '',
                                    'author' => $json['author'] ?? ''
                                ], "slug = :slug", ['slug' => $slug]);
                            }
                        } catch (Exception $e) {
                            // Ignorar si BD aún no está disponible
                        }
                    }
                }
            }
        }

        try {
            return Database::fetchAll("SELECT * FROM " . Database::table('plugins') . " ORDER BY name ASC");
        } catch (Exception $e) {
            return [];
        }
    }

    /**
     * Carga todos los plugins activos desde la base de datos
     */
    public static function loadActivePlugins(): void {
        try {
            $plugins = Database::fetchAll("SELECT * FROM " . Database::table('plugins') . " WHERE is_active = 1");

            foreach ($plugins as $plugin) {
                $slug = (string)($plugin['slug'] ?? '');
                $pluginDir = self::resolveContainedPluginDir($slug);
                if ($pluginDir === null) {
                    continue;
                }
                $mainFile = $pluginDir . DIRECTORY_SEPARATOR . 'plugin.php';
                $mainReal = realpath($mainFile);

                if ($mainReal !== false && str_starts_with($mainReal, $pluginDir . DIRECTORY_SEPARATOR) && is_file($mainReal)) {
                    require_once $mainReal;
                    self::$loadedPlugins[$slug] = $plugin;
                }
            }
        } catch (Exception $e) {
            // Si la base de datos aún no está lista o tabla no existe, omitir
        }
    }

    /**
     * Flujo de instalación de un plugin desde un archivo .zip (según diagrama de requisitos)
     * 1. Validación (tipo, tamaño, estructura)
     * 2. Extracción con ZipArchive a /plugins/nombre/
     * 3. Lectura de plugin.json para obtener metadata
     * 4. Registro en la BD como plugin instalado
     */
    public static function installZip(array $file): array {
        if (!isset($file['tmp_name']) || $file['error'] !== UPLOAD_ERR_OK) {
            throw new Exception("Error al subir el archivo ZIP del plugin.");
        }

        // 1. Validar extensión y tipo MIME
        $fileName = $file['name'];
        $fileExt = strtolower(pathinfo($fileName, PATHINFO_EXTENSION));
        if ($fileExt !== 'zip') {
            throw new Exception("El archivo debe ser un paquete comprimido en formato .zip.");
        }

        if ($file['size'] > 15 * 1024 * 1024) { // 15MB max
            throw new Exception("El archivo excede el tamaño máximo permitido (15 MB).");
        }

        if (!class_exists('ZipArchive')) {
            throw new Exception("La extensión PHP ZipArchive no está habilitada en el servidor.");
        }

        $zip = new ZipArchive();
        if ($zip->open($file['tmp_name']) !== true) {
            throw new Exception("No se pudo abrir ni procesar el archivo ZIP.");
        }

        // Buscar plugin.json dentro del archivo zip (ignorando metadatos macOS)
        $pluginJsonIndex = -1;
        $originalRootFolder = '';
        $pluginSlug = '';
        $hasSubfolder = false;

        for ($i = 0; $i < $zip->numFiles; $i++) {
            $stat = $zip->statIndex($i);
            $entryName = str_replace('\\', '/', (string)$stat['name']);
            if (str_starts_with($entryName, '__MACOSX/') || basename($entryName) === '.DS_Store') {
                continue;
            }

            if (basename($entryName) === 'plugin.json') {
                $pluginJsonIndex = $i;
                $parts = explode('/', trim($entryName, '/'));
                if (count($parts) > 1) {
                    $originalRootFolder = $parts[0];
                    $pluginSlug = $parts[0];
                    $hasSubfolder = true;
                }
                break;
            }
        }

        if ($pluginJsonIndex === -1) {
            $zip->close();
            throw new Exception("El paquete ZIP no contiene el archivo requerido de metadatos 'plugin.json'.");
        }

        // Leer metadata de plugin.json
        $jsonContent = $zip->getFromIndex($pluginJsonIndex);
        $metadata = json_decode($jsonContent, true);

        if (!$metadata || !isset($metadata['name'])) {
            $zip->close();
            throw new Exception("El archivo 'plugin.json' no contiene un formato JSON válido o carece del campo 'name'.");
        }

        if (empty($pluginSlug)) {
            $pluginSlug = $metadata['slug'] ?? preg_replace('/[^a-z0-9_-]/', '', strtolower($metadata['name']));
        }
        $pluginSlug = strtolower(trim((string)$pluginSlug));
        if (!preg_match('/^[a-z0-9][a-z0-9_-]{0,63}$/', $pluginSlug)) {
            $zip->close();
            throw new Exception("El identificador (slug) del plugin contiene caracteres inválidos.");
        }

        // Validación anti-Zip-Slip: comprobar todas las rutas antes de extraer
        $safeEntries = [];
        for ($i = 0; $i < $zip->numFiles; $i++) {
            $entry = str_replace('\\', '/', (string)$zip->getNameIndex($i));
            if ($entry === '' || str_starts_with($entry, '__MACOSX/') || basename($entry) === '.DS_Store') {
                continue;
            }
            if (str_contains($entry, "\0") || str_starts_with($entry, '/') || preg_match('/^[a-zA-Z]:/', $entry) || preg_match('#(^|/)\.\.(/|$)#', $entry)) {
                $zip->close();
                throw new Exception("El archivo ZIP contiene rutas no seguras y fue rechazado por seguridad.");
            }
            if ($hasSubfolder) {
                $trimmed = ltrim($entry, '/');
                $parts = explode('/', $trimmed, 2);
                $topSeg = $parts[0] ?? '';
                if ($topSeg !== '' && strtolower($topSeg) !== strtolower($originalRootFolder)) {
                    $zip->close();
                    throw new Exception("El archivo ZIP intenta extraer archivos fuera de la carpeta del plugin '{$pluginSlug}'.");
                }
                $relPath = $parts[1] ?? '';
            } else {
                $relPath = ltrim($entry, '/');
            }
            if ($relPath === '') {
                continue;
            }
            $safeEntries[] = [
                'index' => $i,
                'is_dir' => str_ends_with($entry, '/'),
                'rel' => $relPath,
            ];
        }

        $pluginsBaseDir = dirname(__DIR__, 2) . '/plugins';
        $targetDir = $pluginsBaseDir . '/' . $pluginSlug;

        if (!is_dir($targetDir)) {
            mkdir($targetDir, 0755, true);
        }

        // Extraer cada entrada validada de forma segura dentro de $targetDir
        foreach ($safeEntries as $item) {
            $destPath = $targetDir . '/' . $item['rel'];
            if ($item['is_dir']) {
                if (!is_dir($destPath)) {
                    mkdir($destPath, 0755, true);
                }
                continue;
            }
            $parentDir = dirname($destPath);
            if (!is_dir($parentDir)) {
                mkdir($parentDir, 0755, true);
            }
            $stream = $zip->getStream($zip->getNameIndex($item['index']));
            if ($stream !== false) {
                $out = fopen($destPath, 'wb');
                if ($out !== false) {
                    stream_copy_to_stream($stream, $out);
                    fclose($out);
                }
                fclose($stream);
            }
        }
        $zip->close();

        // Registrar o actualizar en la BD
        $existing = Database::fetch("SELECT id FROM " . Database::table('plugins') . " WHERE slug = ?", [$pluginSlug]);
        if ($existing) {
            Database::update('plugins', [
                'name' => $metadata['name'],
                'version' => $metadata['version'] ?? '1.0.0',
                'description' => $metadata['description'] ?? '',
                'author' => $metadata['author'] ?? ''
            ], "slug = :slug", ['slug' => $pluginSlug]);
        } else {
            Database::insert('plugins', [
                'slug' => $pluginSlug,
                'name' => $metadata['name'],
                'version' => $metadata['version'] ?? '1.0.0',
                'description' => $metadata['description'] ?? '',
                'author' => $metadata['author'] ?? '',
                'is_active' => 0
            ]);
        }

        return [
            'slug' => $pluginSlug,
            'name' => $metadata['name'],
            'version' => $metadata['version'] ?? '1.0.0',
            'message' => "Plugin '{$metadata['name']}' instalado correctamente."
        ];
    }

    /**
     * Alternar estado (activar / desactivar)
     */
    public static function toggle(string $slug, bool $activate): bool {
        if (!self::isValidSlug($slug)) {
            throw new Exception("Identificador de plugin inválido.");
        }
        $status = $activate ? 1 : 0;
        Database::update('plugins', ['is_active' => $status], "slug = :slug", ['slug' => $slug]);
        return true;
    }

    /**
     * Eliminar plugin y sus archivos
     */
    public static function delete(string $slug): bool {
        if (!self::isValidSlug($slug)) {
            throw new Exception("Identificador de plugin inválido.");
        }

        // Desactivar y eliminar registro de BD
        Database::delete('plugins', "slug = ?", [$slug]);

        // Eliminar directorio físico solo si está estrictamente contenido en /plugins
        $dir = self::resolveContainedPluginDir($slug);
        if ($dir !== null) {
            self::deleteDirectory($dir);
        }
        return true;
    }

    private static function deleteDirectory(string $dir): void {
        if (!is_dir($dir)) return;
        $files = array_diff(scandir($dir), ['.', '..']);
        foreach ($files as $file) {
            $path = "$dir/$file";
            is_dir($path) ? self::deleteDirectory($path) : unlink($path);
        }
        rmdir($dir);
    }
}