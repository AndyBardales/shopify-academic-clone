<?php
namespace ShopCMS\Controllers;

use ShopCMS\Core\Database;
use ShopCMS\Core\Auth;
use ShopCMS\Core\PluginManager;
use ShopCMS\Core\ThemeManager;
use ShopCMS\Core\OrderWorkflow;
use ShopCMS\Core\InventoryManager;
use ShopCMS\Core\Settings;
use ShopCMS\Core\ThemeCustomizer;
use ShopCMS\Core\Security;
use ShopCMS\Core\StorefrontExperience;
use ShopCMS\Core\DemoDataManager;
use Exception;

class AdminController {
    public function __construct() {
        // Verificar autenticación salvo en rutas de login (normalizando barras iniciales/finales)
        $route = trim((string)($_GET['route'] ?? ''), '/');
        if ($route !== 'admin/login' && !Auth::isAdmin()) {
            Security::auditLog('admin_access_denied', ['target_route' => (string)$route]);
            header('Location: ' . (defined('APP_URL') ? APP_URL : '') . '/admin/login');
            exit;
        }
    }

    private function generateUniqueSlug(string $table, string $rawSlug, string $fallbackName, ?int $excludeId = null): string {
        $base = trim($rawSlug !== '' ? $rawSlug : $fallbackName);
        $base = strtolower($base);
        $base = preg_replace('/[^a-z0-9_-]+/', '-', $base);
        $base = trim((string)$base, '-_');
        if ($base === '') {
            $base = 'item-' . substr(bin2hex(random_bytes(3)), 0, 6);
        }
        $base = substr($base, 0, 180);

        $candidate = $base;
        $suffix = 2;
        while (true) {
            if ($excludeId !== null && $excludeId > 0) {
                $exists = Database::fetch(
                    "SELECT id FROM " . Database::table($table) . " WHERE slug = ? AND id != ? LIMIT 1",
                    [$candidate, $excludeId]
                );
            } else {
                $exists = Database::fetch(
                    "SELECT id FROM " . Database::table($table) . " WHERE slug = ? LIMIT 1",
                    [$candidate]
                );
            }
            if (!$exists) {
                return $candidate;
            }
            $candidate = $base . '-' . $suffix;
            $suffix++;
            if ($suffix > 50) {
                $candidate = $base . '-' . substr(bin2hex(random_bytes(3)), 0, 6);
                return $candidate;
            }
        }
    }

    private function render(string $view, array $data = []): void {
        extract($data);
        $user = Auth::user();
        $storeName = Database::fetch("SELECT setting_value FROM " . Database::table('settings') . " WHERE setting_key = 'store_name'")['setting_value'] ?? 'ShopCMS';
        $currentRoute = $_GET['route'] ?? 'admin';
        
        require dirname(__DIR__) . '/Views/admin/layout.php';
    }

    // ==========================================
    // LOGIN & LOGOUT
    // ==========================================
    public function loginForm(): void {
        if (Auth::isAdmin()) {
            header('Location: ' . (defined('APP_URL') ? APP_URL : '') . '/admin');
            exit;
        }
        $error = $_SESSION['flash_error'] ?? null;
        $success = $_SESSION['flash_success'] ?? null;
        $lockoutSeconds = (int)($_SESSION['admin_lockout_seconds'] ?? 0);
        unset($_SESSION['flash_error'], $_SESSION['flash_success'], $_SESSION['admin_lockout_seconds']);

        if ($lockoutSeconds <= 0) {
            $lastEmail = (string)($_SESSION['admin_last_attempt_email'] ?? '');
            $lock = Security::checkLoginLockout('admin', $lastEmail);
            if ($lock['locked']) {
                $lockoutSeconds = $lock['remaining_seconds'];
                $error = 'Demasiados intentos fallidos. Acceso bloqueado temporalmente por seguridad. Intenta nuevamente en ' . Security::formatWaitTime($lockoutSeconds) . '.';
            }
        }
        require dirname(__DIR__) . '/Views/admin/login.php';
    }

    public function loginSubmit(): void {
        $email = trim($_POST['email'] ?? '');
        $password = $_POST['password'] ?? '';
        $_SESSION['admin_last_attempt_email'] = $email;

        $lock = Security::checkLoginLockout('admin', $email);
        if ($lock['locked']) {
            http_response_code(429);
            $_SESSION['admin_lockout_seconds'] = $lock['remaining_seconds'];
            $_SESSION['flash_error'] = 'Demasiados intentos fallidos. Acceso bloqueado temporalmente. Espera ' . Security::formatWaitTime($lock['remaining_seconds']) . ' antes de volver a intentarlo.';
            session_write_close();
            header('Location: ' . (defined('APP_URL') ? APP_URL : '') . '/admin/login');
            exit;
        }

        if (Auth::attempt($email, $password)) {
            Security::clearLoginAttempts('admin', $email);
            unset($_SESSION['admin_last_attempt_email'], $_SESSION['admin_lockout_seconds']);
            @session_regenerate_id(true);
            session_write_close();
            header('Location: ' . (defined('APP_URL') ? APP_URL : '') . '/admin');
            exit;
        }

        $res = Security::recordFailedLogin('admin', $email);
        if ($res['locked']) {
            Security::auditLog('admin_login_locked', ['email_hash' => substr(sha1(strtolower(trim($email))), 0, 12)]);
            http_response_code(429);
            $_SESSION['admin_lockout_seconds'] = $res['remaining_seconds'];
            $_SESSION['flash_error'] = 'Alcanzaste el máximo de ' . Security::MAX_ACCOUNT_ATTEMPTS . ' intentos fallidos. Inicio de sesión bloqueado durante ' . Security::formatWaitTime($res['remaining_seconds']) . '.';
        } else {
            $rem = $res['remaining_attempts'];
            $_SESSION['flash_error'] = 'Credenciales incorrectas. Te ' . ($rem === 1 ? 'queda 1 intento' : "quedan {$rem} intentos") . ' antes del bloqueo temporal.';
        }
        session_write_close();
        header('Location: ' . (defined('APP_URL') ? APP_URL : '') . '/admin/login');
        exit;
    }

    public function logout(): void {
        Auth::logout();
        session_write_close();
        header('Location: ' . (defined('APP_URL') ? APP_URL : '') . '/admin/login');
        exit;
    }

    // ==========================================
    // DASHBOARD
    // ==========================================
    public function dashboard(): void {
        $period = \ShopCMS\Core\DashboardAnalytics::normalizePeriod($_GET['period'] ?? '30d');
        $analytics = \ShopCMS\Core\DashboardAnalytics::getSummaryAndCharts($period);

        $totalProducts = Database::fetch("SELECT COUNT(*) as count_products FROM " . Database::table('products') . " WHERE is_active = 1")['count_products'] ?? 0;
        $lowStockNotify = Settings::getBool('inventory_low_stock_notification', true);
        if ($lowStockNotify) {
            $lowStockCount = Database::fetch("
                SELECT COUNT(*) as count_low FROM " . Database::table('products') . " p
                WHERE p.is_active = 1 AND p.track_quantity = 1 AND (
                    p.quantity <= p.low_stock_threshold
                    OR (p.has_variants = 1 AND EXISTS(SELECT 1 FROM " . Database::table('product_variants') . " v WHERE v.product_id = p.id AND v.quantity <= p.low_stock_threshold))
                )
            ")['count_low'] ?? 0;

            $recentOrders = Database::fetchAll("SELECT * FROM " . Database::table('orders') . " ORDER BY id DESC LIMIT 5");
            $lowStockItems = Database::fetchAll("
                SELECT p.* FROM " . Database::table('products') . " p
                WHERE p.is_active = 1 AND p.track_quantity = 1 AND (
                    p.quantity <= p.low_stock_threshold
                    OR (p.has_variants = 1 AND EXISTS(SELECT 1 FROM " . Database::table('product_variants') . " v WHERE v.product_id = p.id AND v.quantity <= p.low_stock_threshold))
                )
                ORDER BY p.quantity ASC LIMIT 6
            ");
        } else {
            $lowStockCount = 0;
            $lowStockItems = [];
            $recentOrders = Database::fetchAll("SELECT * FROM " . Database::table('orders') . " ORDER BY id DESC LIMIT 5");
        }

        $currency = Database::fetch("SELECT setting_value FROM " . Database::table('settings') . " WHERE setting_key = 'store_currency_symbol'")['setting_value'] ?? '$';
        $summary = $analytics['summary'];

        $this->render('dashboard', [
            'totalSales'      => number_format((float)$summary['gross_sales'], 2),
            'paidSales'       => number_format((float)$summary['paid_sales'], 2),
            'pendingSales'    => number_format((float)$summary['pending_sales'], 2),
            'avgTicket'       => number_format((float)$summary['avg_ticket'], 2),
            'totalOrders'     => (int)$summary['total_orders'],
            'activeOrders'    => (int)$summary['active_orders'],
            'cancelledOrders' => (int)$summary['cancelled_orders'],
            'totalProducts'   => $totalProducts,
            'lowStockCount'   => $lowStockCount,
            'recentOrders'    => $recentOrders,
            'lowStockItems'   => $lowStockItems,
            'currency'        => $currency,
            'analytics'       => $analytics,
        ]);
    }

    public function salesReportExport(): void {
        $period = \ShopCMS\Core\DashboardAnalytics::normalizePeriod($_GET['period'] ?? '30d');
        $orders = \ShopCMS\Core\DashboardAnalytics::getExportOrders($period);

        header('Content-Type: text/csv; charset=utf-8');
        header('Content-Disposition: attachment; filename="reporte-ventas-' . $period . '-' . date('Ymd-His') . '.csv"');
        echo "\xEF\xBB\xBF";
        $out = fopen('php://output', 'w');
        fputcsv($out, ['Nro Pedido', 'Fecha', 'Cliente', 'Correo', 'Metodo Pago', 'Estado Pago', 'Estado Logistico', 'Subtotal', 'Descuento', 'Envio', 'Impuesto', 'Total']);
        foreach ($orders as $ord) {
            $stMeta = OrderWorkflow::getStatusMeta((string)$ord['status']);
            $payMeta = OrderWorkflow::getPaymentMeta((string)$ord['payment_status']);
            fputcsv($out, [
                Security::sanitizeCsvCell($ord['order_number']),
                Security::sanitizeCsvCell($ord['created_at']),
                Security::sanitizeCsvCell($ord['customer_name']),
                Security::sanitizeCsvCell($ord['customer_email']),
                Security::sanitizeCsvCell(OrderWorkflow::paymentMethodLabel((string)$ord['payment_method'])),
                Security::sanitizeCsvCell($payMeta['label']),
                Security::sanitizeCsvCell($stMeta['short']),
                number_format((float)$ord['subtotal'], 2, '.', ''),
                number_format((float)$ord['discount_amount'], 2, '.', ''),
                number_format((float)($ord['shipping_amount'] ?? 0), 2, '.', ''),
                number_format((float)($ord['tax_amount'] ?? 0), 2, '.', ''),
                number_format((float)$ord['total'], 2, '.', ''),
            ]);
        }
        fclose($out);
        exit;
    }

    // ==========================================
    // MÓDULO 1: PRODUCTOS Y VARIANTES
    // ==========================================
    public function products(): void {
        $search = trim($_GET['q'] ?? '');
        $statusFilter = $_GET['status'] ?? '';
        $page = max(1, (int)($_GET['page'] ?? 1));
        $perPage = 25;

        $whereSql = " WHERE 1=1";
        $params = [];

        if (!empty($search)) {
            $whereSql .= " AND (p.name LIKE ? OR p.sku LIKE ?)";
            $params[] = "%{$search}%";
            $params[] = "%{$search}%";
        }

        if ($statusFilter === 'active') {
            $whereSql .= " AND p.is_active = 1";
        } elseif ($statusFilter === 'disabled') {
            $whereSql .= " AND p.is_active = 0";
        }

        $totalFiltered = (int)(Database::fetch(
            "SELECT COUNT(*) AS cnt FROM " . Database::table('products') . " p" . $whereSql,
            $params
        )['cnt'] ?? 0);
        $totalPages = max(1, (int)ceil($totalFiltered / $perPage));
        $page = min($page, $totalPages);
        $offset = ($page - 1) * $perPage;

        $products = Database::fetchAll(
            "SELECT p.*, c.name AS category_name
             FROM " . Database::table('products') . " p
             LEFT JOIN " . Database::table('categories') . " c ON p.category_id = c.id"
            . $whereSql
            . " ORDER BY p.id DESC LIMIT {$perPage} OFFSET {$offset}",
            $params
        );

        // Conteo de variantes por lote solo para la página actual
        $varCounts = [];
        if (!empty($products)) {
            $pIds = array_map(static fn($r) => (int)$r['id'], $products);
            $ph = implode(',', array_fill(0, count($pIds), '?'));
            $vRows = Database::fetchAll(
                "SELECT product_id, COUNT(*) AS cnt FROM " . Database::table('product_variants') . " WHERE product_id IN ({$ph}) GROUP BY product_id",
                $pIds
            );
            foreach ($vRows as $vr) {
                $varCounts[(int)$vr['product_id']] = (int)$vr['cnt'];
            }
        }
        foreach ($products as &$pr) {
            $pr['variants_count'] = $varCounts[(int)$pr['id']] ?? 0;
        }
        unset($pr);

        $currency = Settings::get('store_currency_symbol', '$');

        $statusRows = Database::fetchAll("SELECT is_active, COUNT(*) AS cnt FROM " . Database::table('products') . " GROUP BY is_active");
        $totalActive = 0;
        $totalDisabled = 0;
        foreach ($statusRows as $sr) {
            if (!empty($sr['is_active'])) {
                $totalActive += (int)$sr['cnt'];
            } else {
                $totalDisabled += (int)$sr['cnt'];
            }
        }

        $this->render('products/index', [
            'products' => $products,
            'search' => $search,
            'statusFilter' => $statusFilter,
            'totalActive' => $totalActive,
            'totalDisabled' => $totalDisabled,
            'currency' => $currency,
            'pagination' => [
                'page' => $page,
                'per_page' => $perPage,
                'total' => $totalFiltered,
                'total_pages' => $totalPages,
                'param' => 'page',
            ],
        ]);
    }

    private const MAX_IMAGE_BYTES = 2097152; // 2 MB
    private const MAX_GALLERY_IMAGES = 6;

    private function uploadProductImageFile(string $tmpName, string $originalName, string $prefix = 'prod_', ?array &$errors = null, int $fileSize = 0): ?string {
        $ext = strtolower(pathinfo($originalName, PATHINFO_EXTENSION));
        $allowedExt = ['webp', 'jpg', 'jpeg', 'png'];
        if ($ext === '' || !in_array($ext, $allowedExt, true)) {
            if ($errors !== null) {
                $errors[] = "Formato no permitido en '" . basename($originalName) . "'. Usa WebP (recomendado), JPG o PNG.";
            }
            return null;
        }

        $actualSize = $fileSize > 0 ? $fileSize : (is_file($tmpName) ? (int)filesize($tmpName) : 0);
        if ($actualSize <= 0 || $actualSize > self::MAX_IMAGE_BYTES) {
            if ($errors !== null) {
                $errors[] = "La imagen '" . basename($originalName) . "' supera el límite máximo de 2 MB.";
            }
            return null;
        }

        // Validación real de contenido de imagen / MIME
        $allowedMimes = ['image/webp', 'image/jpeg', 'image/png'];
        $mime = '';
        if (function_exists('finfo_open') && is_file($tmpName)) {
            $finfo = @finfo_open(FILEINFO_MIME_TYPE);
            if ($finfo) {
                $mime = (string)@finfo_file($finfo, $tmpName);
                @finfo_close($finfo);
            }
        }
        if ($mime !== '' && !in_array($mime, $allowedMimes, true)) {
            if ($errors !== null) {
                $errors[] = "El archivo '" . basename($originalName) . "' no es una imagen válida WebP, JPG o PNG.";
            }
            return null;
        }
        if (function_exists('getimagesize') && is_file($tmpName)) {
            $imgInfo = @getimagesize($tmpName);
            if ($imgInfo === false) {
                if ($errors !== null) {
                    $errors[] = "No se pudo verificar '" . basename($originalName) . "' como imagen válida.";
                }
                return null;
            }
        }

        $uploadDir = dirname(__DIR__, 2) . '/uploads/products/';
        if (!is_dir($uploadDir)) {
            @mkdir($uploadDir, 0777, true);
        }
        $fileName = uniqid($prefix) . '.' . $ext;
        if (move_uploaded_file($tmpName, $uploadDir . $fileName)) {
            return 'uploads/products/' . $fileName;
        }
        return null;
    }

    private function uploadProductGalleryFiles(string $fieldName = 'gallery_images', ?array &$errors = null, int $maxAllowed = self::MAX_GALLERY_IMAGES): array {
        $paths = [];
        if (empty($_FILES[$fieldName]) || !is_array($_FILES[$fieldName]['name'] ?? null)) {
            return $paths;
        }
        $names = $_FILES[$fieldName]['name'];
        $tmps = $_FILES[$fieldName]['tmp_name'] ?? [];
        $errs = $_FILES[$fieldName]['error'] ?? [];
        $sizes = $_FILES[$fieldName]['size'] ?? [];
        $count = count($names);
        for ($i = 0; $i < $count; $i++) {
            if (empty($names[$i])) continue;
            $errCode = $errs[$i] ?? UPLOAD_ERR_NO_FILE;
            if ($errCode === UPLOAD_ERR_NO_FILE) continue;
            if ($errCode === UPLOAD_ERR_INI_SIZE || $errCode === UPLOAD_ERR_FORM_SIZE) {
                if ($errors !== null) $errors[] = "La imagen '" . basename($names[$i]) . "' supera el límite máximo de 2 MB.";
                continue;
            }
            if ($errCode !== UPLOAD_ERR_OK || empty($tmps[$i])) {
                continue;
            }
            if (count($paths) >= $maxAllowed) {
                if ($errors !== null) {
                    $errors[] = "Solo se permiten hasta " . self::MAX_GALLERY_IMAGES . " imágenes adicionales en la galería.";
                }
                break;
            }
            $saved = $this->uploadProductImageFile($tmps[$i], $names[$i], 'prod_gal_', $errors, (int)($sizes[$i] ?? 0));
            if ($saved !== null) {
                $paths[] = $saved;
            }
        }
        return $paths;
    }

    private function saveProductGalleryItems(int $productId, array $uploadedPaths, array $urlInputs, ?array &$errors = null): void {
        if ($productId <= 0) return;
        $existing = Database::fetchAll("SELECT image_url, sort_order FROM " . Database::table('product_images') . " WHERE product_id = ?", [$productId]);
        $seen = [];
        $maxOrder = 0;
        $currentCount = count($existing);
        foreach ($existing as $row) {
            $seen[trim((string)$row['image_url'])] = true;
            $ord = (int)($row['sort_order'] ?? 0);
            if ($ord > $maxOrder) $maxOrder = $ord;
        }

        $sanitizeImageRef = static function (string $raw): ?string {
            $u = trim(str_replace('\\', '/', $raw));
            if ($u === '' || preg_match('/[\x00-\x1F\x7F]/', $u)) {
                return null;
            }
            if (preg_match('#^https?://#i', $u)) {
                return filter_var($u, FILTER_VALIDATE_URL) ? $u : null;
            }
            if (preg_match('#^[a-z][a-z0-9+\-.]*:#i', $u)) {
                return null;
            }
            if (preg_match('#(^|/)\.\.(/|$)#', $u) || str_contains($u, '..')) {
                return null;
            }
            $u = ltrim($u, '/');
            if ($u === '') {
                return null;
            }
            return $u;
        };

        $candidates = [];
        foreach ($uploadedPaths as $p) {
            $clean = $sanitizeImageRef((string)$p);
            if ($clean !== null) $candidates[] = $clean;
        }
        foreach ($urlInputs as $u) {
            $clean = $sanitizeImageRef((string)$u);
            if ($clean !== null) $candidates[] = $clean;
        }

        foreach ($candidates as $path) {
            if (isset($seen[$path])) continue;
            if ($currentCount >= self::MAX_GALLERY_IMAGES) {
                if ($errors !== null) {
                    $errors[] = "Límite alcanzado: máximo " . self::MAX_GALLERY_IMAGES . " fotos adicionales en galería.";
                }
                break;
            }
            $seen[$path] = true;
            $maxOrder += 1;
            $currentCount += 1;
            Database::insert('product_images', [
                'product_id' => $productId,
                'image_url' => $path,
                'sort_order' => $maxOrder
            ]);
        }
    }

    private function processBulkVariantImages(array &$errors): array {
        $map = [];
        if (empty($_FILES['bulk_variant_files']['name']) || !is_array($_FILES['bulk_variant_files']['name'])) {
            return $map;
        }
        $keys = $_POST['bulk_variant_keys'] ?? [];
        foreach ($_FILES['bulk_variant_files']['name'] as $idx => $name) {
            $bKey = trim((string)($keys[$idx] ?? ''));
            if ($bKey === '' || empty($name)) continue;
            $errCode = $_FILES['bulk_variant_files']['error'][$idx] ?? UPLOAD_ERR_NO_FILE;
            if ($errCode === UPLOAD_ERR_INI_SIZE || $errCode === UPLOAD_ERR_FORM_SIZE) {
                $errors[] = "Una foto masiva de variante supera el límite máximo de 2 MB.";
                continue;
            }
            if ($errCode === UPLOAD_ERR_OK && !empty($_FILES['bulk_variant_files']['tmp_name'][$idx])) {
                $uploaded = $this->uploadProductImageFile(
                    $_FILES['bulk_variant_files']['tmp_name'][$idx],
                    $name,
                    'prod_var_',
                    $errors,
                    (int)($_FILES['bulk_variant_files']['size'][$idx] ?? 0)
                );
                if ($uploaded !== null) {
                    $map[$bKey] = $uploaded;
                }
            }
        }
        return $map;
    }

    private function resolveVariantImageAtIndex(int $idx, string $existingImg, bool $clearFlag, ?array &$errors = null, array $bulkImageMap = [], string $bulkRef = ''): ?string {
        if (!empty($_FILES['variant_image_file']['name'][$idx])) {
            $errCode = $_FILES['variant_image_file']['error'][$idx] ?? UPLOAD_ERR_NO_FILE;
            if ($errCode === UPLOAD_ERR_INI_SIZE || $errCode === UPLOAD_ERR_FORM_SIZE) {
                if ($errors !== null) {
                    $errors[] = "La foto de la variante supera el límite máximo de 2 MB.";
                }
            } elseif ($errCode === UPLOAD_ERR_OK && !empty($_FILES['variant_image_file']['tmp_name'][$idx])) {
                $uploaded = $this->uploadProductImageFile(
                    $_FILES['variant_image_file']['tmp_name'][$idx],
                    $_FILES['variant_image_file']['name'][$idx],
                    'prod_var_',
                    $errors,
                    (int)($_FILES['variant_image_file']['size'][$idx] ?? 0)
                );
                if ($uploaded !== null) {
                    return $uploaded;
                }
            }
        }
        if ($clearFlag) {
            return null;
        }
        if ($bulkRef !== '' && isset($bulkImageMap[$bulkRef])) {
            return $bulkImageMap[$bulkRef];
        }
        $existingTrim = trim($existingImg);
        if ($existingTrim !== '') {
            return $existingTrim;
        }
        $urlFallback = trim((string)($_POST['variant_image_url'][$idx] ?? ''));
        return $urlFallback !== '' ? $urlFallback : null;
    }

    private function deleteProductGalleryItems(int $productId, array $deleteIds): void {
        $cleanIds = array_values(array_unique(array_filter(array_map('intval', $deleteIds), fn($n) => $n > 0)));
        if ($productId <= 0 || empty($cleanIds)) return;

        $placeholders = implode(',', array_fill(0, count($cleanIds), '?'));
        $params = array_merge([$productId], $cleanIds);
        $rows = Database::fetchAll(
            "SELECT id, image_url FROM " . Database::table('product_images') . " WHERE product_id = ? AND id IN ({$placeholders})",
            $params
        );
        if (empty($rows)) return;

        Database::query(
            "DELETE FROM " . Database::table('product_images') . " WHERE product_id = ? AND id IN ({$placeholders})",
            $params
        );

        $uploadsProductsReal = realpath(dirname(__DIR__, 2) . '/uploads/products');
        foreach ($rows as $row) {
            $img = trim(str_replace('\\', '/', (string)($row['image_url'] ?? '')));
            if ($img !== '' && str_starts_with($img, 'uploads/products/') && !str_contains($img, '..') && $uploadsProductsReal !== false) {
                $usedElsewhere = Database::fetch(
                    "SELECT 1 FROM " . Database::table('products') . " WHERE featured_image = ? LIMIT 1",
                    [$img]
                ) || Database::fetch(
                    "SELECT 1 FROM " . Database::table('product_variants') . " WHERE image_url = ? LIMIT 1",
                    [$img]
                ) || Database::fetch(
                    "SELECT 1 FROM " . Database::table('product_images') . " WHERE image_url = ? LIMIT 1",
                    [$img]
                );
                if (!$usedElsewhere) {
                    $abs = dirname(__DIR__, 2) . '/' . $img;
                    $absReal = realpath($abs);
                    if ($absReal !== false && str_starts_with($absReal, $uploadsProductsReal . DIRECTORY_SEPARATOR) && is_file($absReal)) {
                        @unlink($absReal);
                    }
                }
            }
        }
    }

    public function productCreate(): void {
        StorefrontExperience::ensureVariantRichColumns();
        $categories = Database::fetchAll("
            SELECT c.*, p.name as parent_name 
            FROM " . Database::table('categories') . " c 
            LEFT JOIN " . Database::table('categories') . " p ON c.parent_id = p.id 
            WHERE c.is_active = 1
            ORDER BY COALESCE(c.parent_id, c.id) ASC, c.parent_id ASC, c.name ASC
        ");
        $attributes = Database::fetchAll("SELECT * FROM " . Database::table('product_attributes') . " ORDER BY name ASC");
        $currency = Database::fetch("SELECT setting_value FROM " . Database::table('settings') . " WHERE setting_key = 'store_currency_symbol'")['setting_value'] ?? '$';
        $industry = Database::fetch("SELECT setting_value FROM " . Database::table('settings') . " WHERE setting_key = 'store_industry'")['setting_value'] ?? 'fashion';

        $this->render('products/create', [
            'categories' => $categories,
            'attributes' => $attributes,
            'currency' => $currency,
            'industry' => $industry
        ]);
    }

    public function productStore(): void {
        StorefrontExperience::ensureVariantRichColumns();
        $name = trim($_POST['name'] ?? '');
        if ($name === '') {
            $_SESSION['flash_error'] = 'El nombre del producto es obligatorio.';
            header('Location: ' . (defined('APP_URL') ? APP_URL : '') . '/admin/products/create');
            exit;
        }
        $slug = $this->generateUniqueSlug('products', trim($_POST['slug'] ?? ''), $name);
        $price = min(99999999.99, max(0, (float)($_POST['price'] ?? 0)));
        $comparePrice = !empty($_POST['compare_price']) ? min(99999999.99, max(0, (float)$_POST['compare_price'])) : null;
        $costPrice = !empty($_POST['cost_price']) ? min(99999999.99, max(0, (float)$_POST['cost_price'])) : null;
        $sku = trim($_POST['sku'] ?? '');
        $barcode = trim($_POST['barcode'] ?? '');
        $quantity = min(99999999, max(0, (int)($_POST['quantity'] ?? 0)));
        $lowThreshold = min(99999999, max(0, (int)($_POST['low_stock_threshold'] ?? 5)));
        $categoryId = !empty($_POST['category_id']) ? (int)$_POST['category_id'] : null;
        if ($categoryId !== null && !Database::fetch("SELECT id FROM " . Database::table('categories') . " WHERE id = ?", [$categoryId])) {
            $categoryId = null;
        }
        $description = trim($_POST['description'] ?? '');
        $shortDescription = trim($_POST['short_description'] ?? '');
        $specs = trim($_POST['specs'] ?? '');
        $hasVariants = isset($_POST['has_variants']) ? 1 : 0;
        $option1Name = !empty($_POST['option1_name']) ? trim($_POST['option1_name']) : 'Color';
        $option2Name = !empty($_POST['option2_name']) ? trim($_POST['option2_name']) : 'Talla';
        $option3Name = !empty($_POST['option3_name']) ? trim($_POST['option3_name']) : null;
        $isActive = isset($_POST['is_active']) ? (int)$_POST['is_active'] : 1;

        if ($hasVariants) {
            $missingBase = [];
            if ($name === '') $missingBase[] = 'Nombre';
            if ($shortDescription === '') $missingBase[] = 'Descripción corta';
            if ($description === '') $missingBase[] = 'Descripción completa';
            if ($price <= 0) $missingBase[] = 'Precio base (> 0)';
            if ($sku === '') $missingBase[] = 'SKU base';
            if (empty($categoryId)) $missingBase[] = 'Categoría';

            if (!empty($missingBase)) {
                $_SESSION['flash_error'] = 'Para crear un producto con variantes debes completar todos los datos del producto base: ' . implode(', ', $missingBase) . '.';
                header('Location: ' . (defined('APP_URL') ? APP_URL : '') . '/admin/products/create');
                exit;
            }
        }

        // Subida de imagen destacada y galería adicional con validación de formato/peso
        $imageErrors = [];
        $featuredImage = null;
        if (!empty($_FILES['featured_image']['name'])) {
            $errMain = $_FILES['featured_image']['error'] ?? UPLOAD_ERR_NO_FILE;
            if ($errMain === UPLOAD_ERR_INI_SIZE || $errMain === UPLOAD_ERR_FORM_SIZE) {
                $imageErrors[] = "La imagen principal supera el límite máximo de 2 MB.";
            } elseif ($errMain === UPLOAD_ERR_OK) {
                $featuredImage = $this->uploadProductImageFile(
                    $_FILES['featured_image']['tmp_name'],
                    $_FILES['featured_image']['name'],
                    'prod_',
                    $imageErrors,
                    (int)($_FILES['featured_image']['size'] ?? 0)
                );
            }
        } elseif (!empty($_POST['featured_image_url'])) {
            $featuredImage = trim($_POST['featured_image_url']);
        }
        $galleryUploads = $this->uploadProductGalleryFiles('gallery_images', $imageErrors, self::MAX_GALLERY_IMAGES);
        $galleryUrls = is_array($_POST['gallery_urls'] ?? null) ? $_POST['gallery_urls'] : [];
        if (($featuredImage === null || $featuredImage === '') && !empty($galleryUploads)) {
            $featuredImage = $galleryUploads[0];
        }

        // Procesar Variantes y sincronizar precio/stock maestro si tiene variantes habilitadas
        $firstVariantPrice = null;
        $firstVariantComparePrice = null;
        $totalVariantStock = 0;
        $validVariants = [];

        if ($hasVariants && !empty($_POST['variant_title'])) {
            $bulkImageMap = $this->processBulkVariantImages($imageErrors);
            $variantTitles = $_POST['variant_title'];
            $variantSkus = $_POST['variant_sku'] ?? [];
            $variantPrices = $_POST['variant_price'] ?? [];
            $variantComparePrices = $_POST['variant_compare_price'] ?? [];
            $variantQtys = $_POST['variant_qty'] ?? [];
            $variantExistingImages = $_POST['variant_existing_image'] ?? [];
            $variantClearImages = $_POST['variant_clear_image'] ?? [];
            $variantBulkRefs = $_POST['variant_bulk_ref'] ?? [];
            $variantShortDescs = $_POST['variant_short_description'] ?? [];
            $variantDescs = $_POST['variant_description'] ?? [];
            $variantSpecs = $_POST['variant_specs'] ?? [];

            for ($i = 0; $i < count($variantTitles); $i++) {
                $vTitle = trim($variantTitles[$i]);
                if ($vTitle !== '') {
                    $vPrice = (isset($variantPrices[$i]) && trim((string)$variantPrices[$i]) !== '') ? min(99999999.99, max(0, (float)$variantPrices[$i])) : $price;
                    $vCompare = (!empty($variantComparePrices[$i]) && trim((string)$variantComparePrices[$i]) !== '') ? min(99999999.99, max(0, (float)$variantComparePrices[$i])) : null;
                    $vQty = (isset($variantQtys[$i]) && trim((string)$variantQtys[$i]) !== '') ? min(99999999, max(0, (int)$variantQtys[$i])) : 0;
                    $vSku = trim($variantSkus[$i] ?? '');
                    $vImg = $this->resolveVariantImageAtIndex(
                        $i,
                        (string)($variantExistingImages[$i] ?? ''),
                        !empty($variantClearImages[$i]),
                        $imageErrors,
                        $bulkImageMap,
                        trim((string)($variantBulkRefs[$i] ?? ''))
                    );
                    $vShort = trim((string)($variantShortDescs[$i] ?? ''));
                    $vDesc = trim((string)($variantDescs[$i] ?? ''));
                    $vSpec = trim((string)($variantSpecs[$i] ?? ''));

                    if ($firstVariantPrice === null) {
                        $firstVariantPrice = $vPrice;
                        $firstVariantComparePrice = $vCompare;
                    }
                    $totalVariantStock += $vQty;

                    $validVariants[] = [
                        'title' => $vTitle,
                        'sku' => $vSku,
                        'price' => $vPrice,
                        'compare_price' => $vCompare,
                        'quantity' => $vQty,
                        'image_url' => $vImg,
                        'short_description' => $vShort !== '' ? $vShort : null,
                        'description' => $vDesc !== '' ? $vDesc : null,
                        'specs' => $vSpec !== '' ? $vSpec : null,
                    ];
                }
            }

            // Sincronizar automáticamente precio base y stock desde las variantes
            if ($firstVariantPrice !== null) {
                $price = $firstVariantPrice;
                $comparePrice = $firstVariantComparePrice;
                $quantity = $totalVariantStock;
            }
        }

        try {
            $productId = Database::insert('products', [
                'name' => $name,
                'slug' => $slug,
                'short_description' => $shortDescription,
                'description' => $description,
                'specs' => $specs !== '' ? $specs : null,
                'price' => $price,
                'compare_price' => $comparePrice,
                'cost_price' => $costPrice,
                'sku' => $sku,
                'barcode' => $barcode,
                'track_quantity' => 1,
                'quantity' => $quantity,
                'low_stock_threshold' => $lowThreshold,
                'is_active' => $isActive,
                'has_variants' => $hasVariants,
                'option1_name' => $option1Name,
                'option2_name' => $option2Name,
                'option3_name' => $option3Name,
                'category_id' => $categoryId,
                'featured_image' => $featuredImage
            ]);
        } catch (\PDOException $e) {
            $_SESSION['flash_error'] = "No se pudo guardar el producto (verifica que el slug '{$slug}' o los datos no estén duplicados).";
            header('Location: ' . (defined('APP_URL') ? APP_URL : '') . '/admin/products/create');
            exit;
        }

        // Insertar variantes validadas y registrar stock inicial en Kardex
        if (!empty($validVariants)) {
            foreach ($validVariants as $varData) {
                $newVid = Database::insert('product_variants', [
                    'product_id' => $productId,
                    'title' => $varData['title'],
                    'sku' => $varData['sku'],
                    'price' => $varData['price'],
                    'compare_price' => $varData['compare_price'],
                    'quantity' => $varData['quantity'],
                    'image_url' => $varData['image_url'],
                    'short_description' => $varData['short_description'],
                    'description' => $varData['description'],
                    'specs' => $varData['specs'],
                ]);
                if ((int)$varData['quantity'] > 0) {
                    InventoryManager::logMovement((int)$productId, (int)$newVid, 0, (int)$varData['quantity'], 'catalog_sync', 'Catálogo', 'Stock inicial al crear variante');
                }
            }
        } elseif ($quantity > 0) {
            InventoryManager::logMovement((int)$productId, null, 0, (int)$quantity, 'catalog_sync', 'Catálogo', 'Stock inicial al crear producto');
        }

        // Guardar galería múltiple de imágenes
        $this->saveProductGalleryItems((int)$productId, $galleryUploads, $galleryUrls, $imageErrors);

        if (!empty($imageErrors)) {
            $_SESSION['flash_error'] = implode(' ', array_unique($imageErrors));
        }
        $_SESSION['flash_success'] = 'Producto creado exitosamente.';
        header('Location: ' . (defined('APP_URL') ? APP_URL : '') . '/admin/products');
        exit;
    }

    public function productEdit(string $id): void {
        StorefrontExperience::ensureVariantRichColumns();
        $product = Database::fetch("
            SELECT p.*, c.name as category_name 
            FROM " . Database::table('products') . " p 
            LEFT JOIN " . Database::table('categories') . " c ON p.category_id = c.id 
            WHERE p.id = ?
        ", [(int)$id]);

        if (!$product) {
            $_SESSION['flash_error'] = 'El producto no fue encontrado.';
            header('Location: ' . (defined('APP_URL') ? APP_URL : '') . '/admin/products');
            exit;
        }

        $variants = Database::fetchAll("SELECT * FROM " . Database::table('product_variants') . " WHERE product_id = ? ORDER BY id ASC", [(int)$id]);
        $galleryImages = Database::fetchAll("SELECT * FROM " . Database::table('product_images') . " WHERE product_id = ? ORDER BY sort_order ASC, id ASC", [(int)$id]);
        $categories = Database::fetchAll("
            SELECT c.*, p.name as parent_name 
            FROM " . Database::table('categories') . " c 
            LEFT JOIN " . Database::table('categories') . " p ON c.parent_id = p.id 
            WHERE c.is_active = 1 OR c.id = ?
            ORDER BY COALESCE(c.parent_id, c.id) ASC, c.parent_id ASC, c.name ASC
        ", [(int)($product['category_id'] ?? 0)]);
        $currency = Database::fetch("SELECT setting_value FROM " . Database::table('settings') . " WHERE setting_key = 'store_currency_symbol'")['setting_value'] ?? '$';
        $industry = Database::fetch("SELECT setting_value FROM " . Database::table('settings') . " WHERE setting_key = 'store_industry'")['setting_value'] ?? 'fashion';

        $this->render('products/edit', [
            'product' => $product,
            'variants' => $variants,
            'galleryImages' => $galleryImages,
            'categories' => $categories,
            'currency' => $currency,
            'industry' => $industry
        ]);
    }

    public function productUpdate(string $id): void {
        StorefrontExperience::ensureVariantRichColumns();
        $productId = (int)$id;
        $product = Database::fetch("SELECT * FROM " . Database::table('products') . " WHERE id = ?", [$productId]);
        if (!$product) {
            $_SESSION['flash_error'] = 'El producto no existe.';
            header('Location: ' . (defined('APP_URL') ? APP_URL : '') . '/admin/products');
            exit;
        }

        $name = trim($_POST['name'] ?? '');
        if ($name === '') {
            $_SESSION['flash_error'] = 'El nombre del producto es obligatorio.';
            header('Location: ' . (defined('APP_URL') ? APP_URL : '') . '/admin/products/edit/' . $productId);
            exit;
        }
        $slug = $this->generateUniqueSlug('products', trim($_POST['slug'] ?? ''), $name, $productId);
        $price = min(99999999.99, max(0, (float)($_POST['price'] ?? 0)));
        $comparePrice = !empty($_POST['compare_price']) ? min(99999999.99, max(0, (float)$_POST['compare_price'])) : null;
        $costPrice = !empty($_POST['cost_price']) ? min(99999999.99, max(0, (float)$_POST['cost_price'])) : null;
        $sku = trim($_POST['sku'] ?? '');
        $barcode = trim($_POST['barcode'] ?? '');
        $quantity = min(99999999, max(0, (int)($_POST['quantity'] ?? 0)));
        $lowThreshold = min(99999999, max(0, (int)($_POST['low_stock_threshold'] ?? 5)));
        $categoryId = !empty($_POST['category_id']) ? (int)$_POST['category_id'] : null;
        if ($categoryId !== null && !Database::fetch("SELECT id FROM " . Database::table('categories') . " WHERE id = ?", [$categoryId])) {
            $categoryId = null;
        }
        $description = trim($_POST['description'] ?? '');
        $shortDescription = trim($_POST['short_description'] ?? '');
        $specs = trim($_POST['specs'] ?? '');
        $hasVariants = isset($_POST['has_variants']) ? 1 : 0;
        $option1Name = !empty($_POST['option1_name']) ? trim($_POST['option1_name']) : ($product['option1_name'] ?? 'Color');
        $option2Name = !empty($_POST['option2_name']) ? trim($_POST['option2_name']) : ($product['option2_name'] ?? 'Talla');
        $option3Name = !empty($_POST['option3_name']) ? trim($_POST['option3_name']) : ($product['option3_name'] ?? null);
        $isActive = isset($_POST['is_active']) ? (int)$_POST['is_active'] : 0;

        // Subida, limpieza o conservación de imagen destacada
        $imageErrors = [];
        $featuredImage = !empty($_POST['clear_featured_image']) ? null : $product['featured_image'];
        if (!empty($_FILES['featured_image']['name'])) {
            $errMain = $_FILES['featured_image']['error'] ?? UPLOAD_ERR_NO_FILE;
            if ($errMain === UPLOAD_ERR_INI_SIZE || $errMain === UPLOAD_ERR_FORM_SIZE) {
                $imageErrors[] = "La imagen principal supera el límite máximo de 2 MB.";
            } elseif ($errMain === UPLOAD_ERR_OK) {
                $uploadedMain = $this->uploadProductImageFile(
                    $_FILES['featured_image']['tmp_name'],
                    $_FILES['featured_image']['name'],
                    'prod_',
                    $imageErrors,
                    (int)($_FILES['featured_image']['size'] ?? 0)
                );
                if ($uploadedMain !== null) {
                    $featuredImage = $uploadedMain;
                }
            }
        } elseif (empty($_POST['clear_featured_image']) && isset($_POST['featured_image_url']) && trim($_POST['featured_image_url']) !== '') {
            $featuredImage = trim($_POST['featured_image_url']);
        } elseif (empty($_POST['clear_featured_image']) && !empty($_POST['existing_featured_image'])) {
            $featuredImage = trim($_POST['existing_featured_image']);
        }

        // Gestión de galería múltiple de imágenes (eliminar, reordenar, promover, añadir nuevas)
        $deleteGalleryIds = is_array($_POST['delete_gallery_ids'] ?? null) ? $_POST['delete_gallery_ids'] : [];
        $this->deleteProductGalleryItems($productId, $deleteGalleryIds);

        if (!empty($_POST['existing_gallery_order']) && is_array($_POST['existing_gallery_order'])) {
            foreach ($_POST['existing_gallery_order'] as $gid => $ord) {
                $gidInt = (int)$gid;
                if ($gidInt > 0 && !in_array((string)$gidInt, array_map('strval', $deleteGalleryIds), true)) {
                    Database::query(
                        "UPDATE " . Database::table('product_images') . " SET sort_order = ? WHERE id = ? AND product_id = ?",
                        [(int)$ord, $gidInt, $productId]
                    );
                }
            }
        }

        if (!empty($_POST['promote_gallery_id'])) {
            $promoteRow = Database::fetch(
                "SELECT image_url FROM " . Database::table('product_images') . " WHERE id = ? AND product_id = ?",
                [(int)$_POST['promote_gallery_id'], $productId]
            );
            if ($promoteRow && !empty($promoteRow['image_url'])) {
                $featuredImage = trim((string)$promoteRow['image_url']);
            }
        }

        $existingGalCount = (int)(Database::fetch("SELECT COUNT(*) as c FROM " . Database::table('product_images') . " WHERE product_id = ?", [$productId])['c'] ?? 0);
        $remainingSlots = max(0, self::MAX_GALLERY_IMAGES - $existingGalCount);
        $galleryUploads = $this->uploadProductGalleryFiles('gallery_images', $imageErrors, $remainingSlots);
        $galleryUrls = is_array($_POST['gallery_urls'] ?? null) ? $_POST['gallery_urls'] : [];
        $this->saveProductGalleryItems($productId, $galleryUploads, $galleryUrls, $imageErrors);

        // Gestión y sincronización de Variantes
        $totalVariantStock = 0;
        if ($hasVariants && !empty($_POST['variant_title'])) {
            $bulkImageMap = $this->processBulkVariantImages($imageErrors);
            $variantIds = $_POST['variant_id'] ?? [];
            $variantTitles = $_POST['variant_title'] ?? [];
            $variantSkus = $_POST['variant_sku'] ?? [];
            $variantPrices = $_POST['variant_price'] ?? [];
            $variantComparePrices = $_POST['variant_compare_price'] ?? [];
            $variantQtys = $_POST['variant_qty'] ?? [];
            $variantExistingImages = $_POST['variant_existing_image'] ?? [];
            $variantClearImages = $_POST['variant_clear_image'] ?? [];
            $variantBulkRefs = $_POST['variant_bulk_ref'] ?? [];
            $variantShortDescs = $_POST['variant_short_description'] ?? [];
            $variantDescs = $_POST['variant_description'] ?? [];
            $variantSpecs = $_POST['variant_specs'] ?? [];

            $savedVariantIds = [];
            $firstVariantPrice = null;
            $firstVariantComparePrice = null;

            for ($i = 0; $i < count($variantTitles); $i++) {
                $title = trim($variantTitles[$i]);
                if ($title === '') continue;

                $vId = !empty($variantIds[$i]) ? (int)$variantIds[$i] : 0;
                $vSku = trim($variantSkus[$i] ?? '');
                $vPrice = (isset($variantPrices[$i]) && trim((string)$variantPrices[$i]) !== '') ? min(99999999.99, max(0, (float)$variantPrices[$i])) : $price;
                $vComparePrice = (!empty($variantComparePrices[$i]) && trim((string)$variantComparePrices[$i]) !== '') ? min(99999999.99, max(0, (float)$variantComparePrices[$i])) : null;
                $vQty = isset($variantQtys[$i]) && trim((string)$variantQtys[$i]) !== '' ? min(99999999, max(0, (int)$variantQtys[$i])) : 0;
                $vImg = $this->resolveVariantImageAtIndex(
                    $i,
                    (string)($variantExistingImages[$i] ?? ''),
                    !empty($variantClearImages[$i]),
                    $imageErrors,
                    $bulkImageMap,
                    trim((string)($variantBulkRefs[$i] ?? ''))
                );
                $vShort = trim((string)($variantShortDescs[$i] ?? ''));
                $vDesc = trim((string)($variantDescs[$i] ?? ''));
                $vSpec = trim((string)($variantSpecs[$i] ?? ''));
                $totalVariantStock += $vQty;

                if ($firstVariantPrice === null) {
                    $firstVariantPrice = $vPrice;
                    $firstVariantComparePrice = $vComparePrice;
                }

                $variantRecord = [
                    'title' => $title,
                    'sku' => $vSku,
                    'price' => $vPrice,
                    'compare_price' => $vComparePrice,
                    'quantity' => $vQty,
                    'image_url' => $vImg,
                    'short_description' => $vShort !== '' ? $vShort : null,
                    'description' => $vDesc !== '' ? $vDesc : null,
                    'specs' => $vSpec !== '' ? $vSpec : null,
                ];

                if ($vId > 0) {
                    $oldVarRow = Database::fetch(
                        "SELECT id, quantity FROM " . Database::table('product_variants') . " WHERE id = ? AND product_id = ?",
                        [$vId, $productId]
                    );
                    if (!$oldVarRow) {
                        continue;
                    }
                    $oldVarQty = (int)($oldVarRow['quantity'] ?? 0);
                    Database::update('product_variants', $variantRecord, "id = :id AND product_id = :product_id", [
                        'id' => $vId,
                        'product_id' => $productId
                    ]);
                    if ($oldVarQty !== (int)$vQty) {
                        InventoryManager::logMovement($productId, $vId, $oldVarQty, (int)$vQty, 'catalog_sync', 'Catálogo', 'Ajuste desde ficha de producto');
                    }
                    $savedVariantIds[] = $vId;
                } else {
                    $newVid = Database::insert('product_variants', array_merge(['product_id' => $productId], $variantRecord));
                    if ((int)$vQty > 0) {
                        InventoryManager::logMovement($productId, (int)$newVid, 0, (int)$vQty, 'catalog_sync', 'Catálogo', 'Nueva variante creada');
                    }
                    $savedVariantIds[] = (int)$newVid;
                }
            }

            // Variantes eliminadas en el formulario
            $existingVariants = Database::fetchAll("SELECT id FROM " . Database::table('product_variants') . " WHERE product_id = ?", [$productId]);
            foreach ($existingVariants as $ev) {
                $eid = (int)$ev['id'];
                if (!in_array($eid, $savedVariantIds)) {
                    // Verificar si tiene referencias en order_items para no romper FK
                    $orderCount = Database::fetch("SELECT COUNT(*) as count FROM " . Database::table('order_items') . " WHERE variant_id = ?", [$eid])['count'] ?? 0;
                    if ($orderCount > 0) {
                        Database::update('product_variants', ['quantity' => 0], "id = :id", ['id' => $eid]);
                    } else {
                        Database::delete('product_variants', "id = ?", [$eid]);
                    }
                }
            }

            if (count($savedVariantIds) > 0) {
                $quantity = $totalVariantStock;
                if ($firstVariantPrice !== null) {
                    $price = $firstVariantPrice;
                    $comparePrice = $firstVariantComparePrice;
                }
            }
        } elseif (!$hasVariants) {
            $existingVariants = Database::fetchAll("SELECT id FROM " . Database::table('product_variants') . " WHERE product_id = ?", [$productId]);
            foreach ($existingVariants as $ev) {
                $eid = (int)$ev['id'];
                $orderCount = Database::fetch("SELECT COUNT(*) as count FROM " . Database::table('order_items') . " WHERE variant_id = ?", [$eid])['count'] ?? 0;
                if ($orderCount == 0) {
                    Database::delete('product_variants', "id = ?", [$eid]);
                } else {
                    Database::update('product_variants', ['quantity' => 0], "id = :id", ['id' => $eid]);
                }
            }
        }

        if (!$hasVariants && (int)$product['quantity'] !== (int)$quantity) {
            InventoryManager::logMovement($productId, null, (int)$product['quantity'], (int)$quantity, 'catalog_sync', 'Catálogo', 'Ajuste desde ficha de producto');
        }

        try {
            Database::update('products', [
                'name' => $name,
                'slug' => $slug,
                'short_description' => $shortDescription,
                'description' => $description,
                'specs' => $specs !== '' ? $specs : null,
                'price' => $price,
                'compare_price' => $comparePrice,
                'cost_price' => $costPrice,
                'sku' => $sku,
                'barcode' => $barcode,
                'quantity' => $quantity,
                'low_stock_threshold' => $lowThreshold,
                'is_active' => $isActive,
                'has_variants' => $hasVariants,
                'option1_name' => $option1Name,
                'option2_name' => $option2Name,
                'option3_name' => $option3Name,
                'category_id' => $categoryId,
                'featured_image' => $featuredImage
            ], "id = :id", ['id' => $productId]);
        } catch (\PDOException $e) {
            $_SESSION['flash_error'] = "No se pudo actualizar el producto (verifica que el slug '{$slug}' no esté duplicado).";
            header('Location: ' . (defined('APP_URL') ? APP_URL : '') . '/admin/products/edit/' . $productId);
            exit;
        }

        $finalProd = Database::fetch("SELECT quantity FROM " . Database::table('products') . " WHERE id = ?", [$productId]);
        $newTotalQty = (int)($finalProd['quantity'] ?? $quantity);
        if ((int)$product['quantity'] <= 0 && $newTotalQty > 0) {
            PluginManager::doAction('stock_replenished', $productId, $newTotalQty);
        }
        $extraNotice = $_SESSION['flash_plugin_notice'] ?? '';
        unset($_SESSION['flash_plugin_notice']);

        if (!empty($imageErrors)) {
            $_SESSION['flash_error'] = implode(' ', array_unique($imageErrors));
        }
        $_SESSION['flash_success'] = 'Producto y variantes actualizados correctamente.' . ($extraNotice ? ' ' . $extraNotice : '');
        header('Location: ' . (defined('APP_URL') ? APP_URL : '') . '/admin/products/edit/' . $productId);
        exit;
    }

    public function productToggle(string $id): void {
        $product = Database::fetch("SELECT id, is_active, name FROM " . Database::table('products') . " WHERE id = ?", [(int)$id]);
        if ($product) {
            $newStatus = $product['is_active'] ? 0 : 1;
            Database::update('products', ['is_active' => $newStatus], "id = :id", ['id' => (int)$id]);
            $_SESSION['flash_success'] = $newStatus 
                ? 'Producto "' . $product['name'] . '" activado y visible en la tienda.' 
                : 'Producto "' . $product['name'] . '" deshabilitado y oculto del catálogo (borrado lógico aplicado).';
        }
        header('Location: ' . (defined('APP_URL') ? APP_URL : '') . '/admin/products');
        exit;
    }

    public function productDelete(string $id): void {
        // Borrado lógico: desactivar el producto en lugar de destruir registros para proteger pedidos históricos
        Database::update('products', ['is_active' => 0], "id = :id", ['id' => (int)$id]);
        $_SESSION['flash_success'] = 'Producto deshabilitado del catálogo (borrado lógico: el historial de pedidos y clientes permanece protegido).';
        header('Location: ' . (defined('APP_URL') ? APP_URL : '') . '/admin/products');
        exit;
    }

    // ==========================================
    // MÓDULO: GESTIÓN DE CATEGORÍAS JERÁRQUICAS
    // ==========================================
    public function categories(): void {
        $search = trim($_GET['q'] ?? '');
        $statusFilter = $_GET['status'] ?? '';

        $sql = "SELECT c.*, p.name as parent_name, 
                       (SELECT COUNT(*) FROM " . Database::table('products') . " pr WHERE pr.category_id = c.id) as products_count 
                FROM " . Database::table('categories') . " c 
                LEFT JOIN " . Database::table('categories') . " p ON c.parent_id = p.id
                WHERE 1=1";
        $params = [];

        if (!empty($search)) {
            $sql .= " AND (c.name LIKE ? OR c.slug LIKE ?)";
            $params[] = "%{$search}%";
            $params[] = "%{$search}%";
        }

        if ($statusFilter === 'active') {
            $sql .= " AND c.is_active = 1";
        } elseif ($statusFilter === 'disabled') {
            $sql .= " AND c.is_active = 0";
        }

        $sql .= " ORDER BY COALESCE(c.parent_id, c.id) ASC, c.parent_id ASC, c.name ASC";

        $categories = Database::fetchAll($sql, $params);
        $parentCategories = Database::fetchAll("SELECT * FROM " . Database::table('categories') . " WHERE parent_id IS NULL AND is_active = 1 ORDER BY name ASC");
        $industry = Database::fetch("SELECT setting_value FROM " . Database::table('settings') . " WHERE setting_key = 'store_industry'")['setting_value'] ?? 'fashion';

        $totalActive = Database::fetch("SELECT COUNT(*) as count FROM " . Database::table('categories') . " WHERE is_active = 1")['count'] ?? 0;
        $totalDisabled = Database::fetch("SELECT COUNT(*) as count FROM " . Database::table('categories') . " WHERE is_active = 0")['count'] ?? 0;

        $this->render('categories/index', [
            'categories' => $categories,
            'parentCategories' => $parentCategories,
            'search' => $search,
            'statusFilter' => $statusFilter,
            'totalActive' => (int)$totalActive,
            'totalDisabled' => (int)$totalDisabled,
            'industry' => $industry
        ]);
    }

    public function categoryStore(): void {
        $name = trim($_POST['name'] ?? '');
        if ($name === '') {
            $_SESSION['flash_error'] = 'El nombre de la categoría es obligatorio.';
            header('Location: ' . (defined('APP_URL') ? APP_URL : '') . '/admin/categories');
            exit;
        }
        $slug = $this->generateUniqueSlug('categories', trim($_POST['slug'] ?? ''), $name);
        $description = trim($_POST['description'] ?? '');
        $parentId = !empty($_POST['parent_id']) ? (int)$_POST['parent_id'] : null;
        if ($parentId !== null && !Database::fetch("SELECT id FROM " . Database::table('categories') . " WHERE id = ?", [$parentId])) {
            $parentId = null;
        }
        $imageUrl = trim($_POST['image_url'] ?? '');

        try {
            Database::insert('categories', [
                'name' => $name,
                'slug' => $slug,
                'description' => $description,
                'parent_id' => $parentId,
                'image_url' => $imageUrl,
                'is_active' => 1
            ]);
            $_SESSION['flash_success'] = "Categoría '{$name}' creada correctamente.";
        } catch (\PDOException $e) {
            $_SESSION['flash_error'] = "No se pudo crear la categoría porque el slug '{$slug}' ya está en uso.";
        }
        header('Location: ' . (defined('APP_URL') ? APP_URL : '') . '/admin/categories');
        exit;
    }

    public function categoryUpdate(string $id): void {
        $catId = (int)$id;
        $category = Database::fetch("SELECT * FROM " . Database::table('categories') . " WHERE id = ?", [$catId]);
        if (!$category) {
            $_SESSION['flash_error'] = "La categoría no existe.";
            header('Location: ' . (defined('APP_URL') ? APP_URL : '') . '/admin/categories');
            exit;
        }

        $name = trim($_POST['name'] ?? '');
        if ($name === '') {
            $_SESSION['flash_error'] = 'El nombre de la categoría es obligatorio.';
            header('Location: ' . (defined('APP_URL') ? APP_URL : '') . '/admin/categories');
            exit;
        }
        $slug = $this->generateUniqueSlug('categories', trim($_POST['slug'] ?? ''), $name, $catId);
        $description = trim($_POST['description'] ?? '');
        $parentId = !empty($_POST['parent_id']) ? (int)$_POST['parent_id'] : null;
        if ($parentId !== null && !Database::fetch("SELECT id FROM " . Database::table('categories') . " WHERE id = ?", [$parentId])) {
            $parentId = null;
        }
        $imageUrl = trim($_POST['image_url'] ?? '');

        if ($parentId === $catId) {
            $parentId = null;
        }

        try {
            Database::update('categories', [
                'name' => $name,
                'slug' => $slug,
                'description' => $description,
                'parent_id' => $parentId,
                'image_url' => $imageUrl
            ], "id = :id", ['id' => $catId]);
            $_SESSION['flash_success'] = "Categoría '{$name}' actualizada correctamente.";
        } catch (\PDOException $e) {
            $_SESSION['flash_error'] = "No se pudo actualizar la categoría porque el slug '{$slug}' ya está en uso.";
        }
        header('Location: ' . (defined('APP_URL') ? APP_URL : '') . '/admin/categories');
        exit;
    }

    public function categoryToggle(string $id): void {
        $catId = (int)$id;
        $category = Database::fetch("SELECT id, is_active, name FROM " . Database::table('categories') . " WHERE id = ?", [$catId]);
        if ($category) {
            $newStatus = !empty($category['is_active']) ? 0 : 1;
            Database::update('categories', ['is_active' => $newStatus], "id = :id", ['id' => $catId]);
            $_SESSION['flash_success'] = $newStatus
                ? "Categoría '{$category['name']}' activada y visible en el catálogo."
                : "Categoría '{$category['name']}' deshabilitada (borrado lógico). Se conservan sus productos y estructura.";
        }
        header('Location: ' . (defined('APP_URL') ? APP_URL : '') . '/admin/categories');
        exit;
    }

    public function categoryDelete(string $id): void {
        // Borrado lógico: deshabilitar la categoría en lugar de destruir registros para conservar relaciones e historial
        $catId = (int)$id;
        $category = Database::fetch("SELECT * FROM " . Database::table('categories') . " WHERE id = ?", [$catId]);
        if ($category) {
            Database::update('categories', ['is_active' => 0], "id = :id", ['id' => $catId]);
            $_SESSION['flash_success'] = "Categoría '{$category['name']}' deshabilitada (borrado lógico). No aparecerá en la tienda, pero sus productos e historial permanecen intactos.";
        }
        header('Location: ' . (defined('APP_URL') ? APP_URL : '') . '/admin/categories');
        exit;
    }

    public function categorySeedPreset(): void {
        $industry = trim($_POST['industry'] ?? ($_GET['industry'] ?? ''));
        if (empty($industry)) {
            $industry = Database::fetch("SELECT setting_value FROM " . Database::table('settings') . " WHERE setting_key = 'store_industry'")['setting_value'] ?? 'fashion';
        }

        $presets = [
            'fashion' => [
                'name' => 'Moda, Ropa y Calzado',
                'categories' => [
                    ['name' => 'Prendas Superiores', 'slug' => 'prendas-superiores', 'children' => [
                        ['name' => 'Camisetas & Tops', 'slug' => 'camisetas-tops'],
                        ['name' => 'Camisas & Blusas', 'slug' => 'camisas-blusas'],
                        ['name' => 'Abrigos, Casacas & Suéteres', 'slug' => 'abrigos-casacas-sueteres']
                    ]],
                    ['name' => 'Prendas Inferiores', 'slug' => 'prendas-inferiores', 'children' => [
                        ['name' => 'Pantalones & Jeans', 'slug' => 'pantalones-jeans'],
                        ['name' => 'Faldas & Shorts', 'slug' => 'faldas-shorts'],
                        ['name' => 'Leggins & Joggers', 'slug' => 'leggins-joggers']
                    ]],
                    ['name' => 'Ropa Interior & Descanso', 'slug' => 'ropa-interior-descanso', 'children' => [
                        ['name' => 'Pijamas & Batas', 'slug' => 'pijamas-batas'],
                        ['name' => 'Lencería & Ropa Térmica', 'slug' => 'lenceria-termica']
                    ]],
                    ['name' => 'Calzado Urbano & Formal', 'slug' => 'calzado', 'children' => [
                        ['name' => 'Zapatillas Deportivas & Urbanas', 'slug' => 'zapatillas-urbanas'],
                        ['name' => 'Zapatos Formales & Mocasines', 'slug' => 'zapatos-formales'],
                        ['name' => 'Botas & Sandalias', 'slug' => 'botas-sandalias']
                    ]],
                    ['name' => 'Accesorios & Bolsos', 'slug' => 'accesorios', 'children' => [
                        ['name' => 'Bolsos, Mochilas & Billeteras', 'slug' => 'bolsos-mochilas'],
                        ['name' => 'Gorras, Cinturones & Bufandas', 'slug' => 'gorras-cinturones']
                    ]]
                ]
            ],
            'electronics' => [
                'name' => 'Tecnología y Gadgets',
                'categories' => [
                    ['name' => 'Dispositivos Móviles', 'slug' => 'dispositivos-moviles', 'children' => [
                        ['name' => 'Smartphones & Teléfonos', 'slug' => 'smartphones'],
                        ['name' => 'Tablets & iPads', 'slug' => 'tablets'],
                        ['name' => 'Smartwatches & Pulseras', 'slug' => 'smartwatches']
                    ]],
                    ['name' => 'Computación & Laptops', 'slug' => 'computacion', 'children' => [
                        ['name' => 'Laptops Ultraligeras & Gaming', 'slug' => 'laptops'],
                        ['name' => 'Monitores & Pantallas', 'slug' => 'monitores'],
                        ['name' => 'Teclados, Mouse & Periféricos', 'slug' => 'teclados-mouse']
                    ]],
                    ['name' => 'Audio & Video', 'slug' => 'audio-video', 'children' => [
                        ['name' => 'Audífonos Bluetooth & Noise Cancelling', 'slug' => 'audifonos'],
                        ['name' => 'Parlantes Portátiles & Soundbars', 'slug' => 'parlantes'],
                        ['name' => 'Smart TVs & Proyectores', 'slug' => 'televisores']
                    ]],
                    ['name' => 'Accesorios & Carga', 'slug' => 'accesorios-carga', 'children' => [
                        ['name' => 'Cargadores Rápidos & Cables USB-C', 'slug' => 'cargadores-cables'],
                        ['name' => 'Baterías Portátiles (Power Banks)', 'slug' => 'power-banks'],
                        ['name' => 'Fundas, Protectores & Soportes', 'slug' => 'fundas-soportes']
                    ]],
                    ['name' => 'Hogar Inteligente & Seguridad', 'slug' => 'hogar-inteligente', 'children' => [
                        ['name' => 'Cámaras de Seguridad WiFi', 'slug' => 'camaras-seguridad'],
                        ['name' => 'Iluminación & Focos Smart', 'slug' => 'iluminacion-smart'],
                        ['name' => 'Asistentes de Voz & Enchufes', 'slug' => 'asistentes-voz']
                    ]]
                ]
            ],
            'food' => [
                'name' => 'Alimentos, Bebidas y Gourmet',
                'categories' => [
                    ['name' => 'Frutas & Verduras Frescas', 'slug' => 'frutas-verduras', 'children' => [
                        ['name' => 'Frutas Seleccionadas', 'slug' => 'frutas-seleccionadas'],
                        ['name' => 'Verduras & Hortalizas del Campo', 'slug' => 'verduras-hortalizas']
                    ]],
                    ['name' => 'Panadería & Repostería Artesanal', 'slug' => 'panaderia-artesanal', 'children' => [
                        ['name' => 'Panes de Masa Madre', 'slug' => 'panes-masa-madre'],
                        ['name' => 'Pasteles & Repostería Dulce', 'slug' => 'pasteles-reposteria']
                    ]],
                    ['name' => 'Lácteos & Quesos Madurados', 'slug' => 'lacteos-quesos', 'children' => [
                        ['name' => 'Leches & Yogures Naturales', 'slug' => 'leches-yogures'],
                        ['name' => 'Quesos Artesanales & Tablas', 'slug' => 'quesos-artesanales']
                    ]],
                    ['name' => 'Bebidas, Cafés & Tés', 'slug' => 'bebidas-cafes', 'children' => [
                        ['name' => 'Cafés de Especialidad en Grano', 'slug' => 'cafes-especialidad'],
                        ['name' => 'Infusiones & Tés Orgánicos', 'slug' => 'infusiones-tes'],
                        ['name' => 'Jugos Prensados en Frío', 'slug' => 'jugos-naturales']
                    ]],
                    ['name' => 'Snacks, Frutos Secos & Gourmet', 'slug' => 'snacks-gourmet', 'children' => [
                        ['name' => 'Frutos Secos & Semillas', 'slug' => 'frutos-secos'],
                        ['name' => 'Chocolates & Dulces Selectos', 'slug' => 'chocolates-selectos']
                    ]]
                ]
            ]
        ];

        $selectedPreset = $presets[$industry] ?? $presets['fashion'];
        $createdCount = 0;

        foreach ($selectedPreset['categories'] as $cat) {
            $existingParent = Database::fetch("SELECT id FROM " . Database::table('categories') . " WHERE slug = ?", [$cat['slug']]);
            if ($existingParent) {
                $parentId = (int)$existingParent['id'];
            } else {
                $parentId = (int)Database::insert('categories', [
                    'name' => $cat['name'],
                    'slug' => $cat['slug'],
                    'description' => "Categoría principal de {$cat['name']}",
                    'parent_id' => null,
                    'is_active' => 1
                ]);
                $createdCount++;
            }

            if (!empty($cat['children'])) {
                foreach ($cat['children'] as $sub) {
                    $existingSub = Database::fetch("SELECT id FROM " . Database::table('categories') . " WHERE slug = ?", [$sub['slug']]);
                    if (!$existingSub) {
                        Database::insert('categories', [
                            'name' => $sub['name'],
                            'slug' => $sub['slug'],
                            'description' => "Subcategoría de {$sub['name']}",
                            'parent_id' => $parentId,
                            'is_active' => 1
                        ]);
                        $createdCount++;
                    }
                }
            }
        }

        Database::query("UPDATE " . Database::table('settings') . " SET setting_value = ? WHERE setting_key = 'store_industry'", [$industry]);

        $_SESSION['flash_success'] = "Estructura de categorías para '{$selectedPreset['name']}' sincronizada ({$createdCount} nuevas agregadas). Puedes personalizarlas a tu gusto.";
        header('Location: ' . (defined('APP_URL') ? APP_URL : '') . '/admin/categories');
        exit;
    }

    // ==========================================
    // MÓDULO 3: GESTIÓN DE PEDIDOS
    // ==========================================
    public function orders(): void {
        $statusFilter = $_GET['status'] ?? '';
        $paymentFilter = $_GET['payment'] ?? '';
        $search = trim($_GET['q'] ?? '');
        $page = max(1, (int)($_GET['page'] ?? 1));
        $perPage = 25;

        $whereSql = " WHERE 1=1";
        $params = [];

        if ($statusFilter === 'delivered') {
            $whereSql .= " AND o.status IN ('delivered', 'completed')";
        } elseif (!empty($statusFilter) && isset(OrderWorkflow::statuses()[$statusFilter])) {
            $whereSql .= " AND o.status = ?";
            $params[] = $statusFilter;
        }

        if (in_array($paymentFilter, ['unpaid', 'paid', 'refunded'], true)) {
            $whereSql .= " AND o.payment_status = ?";
            $params[] = $paymentFilter;
        }

        if ($search !== '') {
            $whereSql .= " AND (o.order_number LIKE ? OR o.customer_name LIKE ? OR o.customer_email LIKE ? OR o.tracking_number LIKE ? OR o.carrier LIKE ?)";
            $like = "%{$search}%";
            $params = array_merge($params, [$like, $like, $like, $like, $like]);
        }

        $ordersTable = Database::table('orders');
        $totalFiltered = (int)(Database::fetch("SELECT COUNT(*) AS cnt FROM {$ordersTable} o" . $whereSql, $params)['cnt'] ?? 0);
        $totalPages = max(1, (int)ceil($totalFiltered / $perPage));
        $page = min($page, $totalPages);
        $offset = ($page - 1) * $perPage;

        $orders = Database::fetchAll(
            "SELECT o.* FROM {$ordersTable} o" . $whereSql . " ORDER BY o.id DESC LIMIT {$perPage} OFFSET {$offset}",
            $params
        );

        // Calcular total_items en una sola consulta agrupada SOLO para los IDs de la página actual
        if (!empty($orders)) {
            $oIds = array_map(static fn($r) => (int)$r['id'], $orders);
            $ph = implode(',', array_fill(0, count($oIds), '?'));
            $itemRows = Database::fetchAll(
                "SELECT order_id, COALESCE(SUM(quantity), 0) AS total_items FROM " . Database::table('order_items') . " WHERE order_id IN ({$ph}) GROUP BY order_id",
                $oIds
            );
            $itemsMap = [];
            foreach ($itemRows as $ir) {
                $itemsMap[(int)$ir['order_id']] = (int)$ir['total_items'];
            }
            foreach ($orders as &$ord) {
                $ord['total_items'] = $itemsMap[(int)$ord['id']] ?? 0;
            }
            unset($ord);
        }

        $currency = Settings::get('store_currency_symbol', '$');

        // KPIs globales agregados directamente en SQL (evita cargar 150k+ filas en PHP)
        $aggRows = Database::fetchAll("
            SELECT status, payment_status, COUNT(*) AS cnt, COALESCE(SUM(total), 0) AS amt
            FROM {$ordersTable}
            GROUP BY status, payment_status
        ");
        $counts = [
            'all' => 0,
            'pending' => 0,
            'processing' => 0,
            'packing' => 0,
            'shipped' => 0,
            'out_for_delivery' => 0,
            'delivered' => 0,
            'cancelled' => 0,
            'returned' => 0,
        ];
        $inProgressCount = 0;
        $totalRevenue = 0.0;

        foreach ($aggRows as $row) {
            $cnt = (int)$row['cnt'];
            $amt = (float)$row['amt'];
            $counts['all'] += $cnt;
            $st = $row['status'] === 'completed' ? 'delivered' : (string)$row['status'];
            if (isset($counts[$st])) {
                $counts[$st] += $cnt;
            }
            if (in_array($st, ['pending', 'processing', 'packing', 'shipped', 'out_for_delivery'], true)) {
                $inProgressCount += $cnt;
            }
            if (!in_array($st, ['cancelled', 'returned'], true)) {
                $totalRevenue += $amt;
            }
        }

        $this->render('orders/index', [
            'orders' => $orders,
            'currentFilter' => $statusFilter,
            'paymentFilter' => $paymentFilter,
            'search' => $search,
            'counts' => $counts,
            'inProgressCount' => $inProgressCount,
            'totalRevenue' => $totalRevenue,
            'currency' => $currency,
            'pageTitle' => 'Gestión de Pedidos y Logística',
            'pagination' => [
                'page' => $page,
                'per_page' => $perPage,
                'total' => $totalFiltered,
                'total_pages' => $totalPages,
                'param' => 'page',
            ],
        ]);
    }

    public function orderView(string $id): void {
        OrderWorkflow::ensurePaymentProofSchema();
        $orderId = (int)$id;
        $order = Database::fetch("SELECT * FROM " . Database::table('orders') . " WHERE id = ?", [$orderId]);
        if (!$order) {
            header('Location: ' . (defined('APP_URL') ? APP_URL : '') . '/admin/orders');
            exit;
        }

        $items = Database::fetchAll("
            SELECT oi.*, p.featured_image, p.slug as product_slug
            FROM " . Database::table('order_items') . " oi
            LEFT JOIN " . Database::table('products') . " p ON oi.product_id = p.id
            WHERE oi.order_id = ?
        ", [$orderId]);

        $history = Database::fetchAll("SELECT * FROM " . Database::table('order_history') . " WHERE order_id = ? ORDER BY id DESC", [$orderId]);
        if (empty($history)) {
            $meta = OrderWorkflow::getStatusMeta($order['status']);
            $history = [[
                'status' => $order['status'],
                'comment' => $meta['desc'],
                'actor' => 'system',
                'created_at' => $order['updated_at'] ?? $order['created_at']
            ]];
        }

        $currency = Database::fetch("SELECT setting_value FROM " . Database::table('settings') . " WHERE setting_key = 'store_currency_symbol'")['setting_value'] ?? '$';

        $this->render('orders/view', [
            'order' => $order,
            'items' => $items,
            'history' => $history,
            'currency' => $currency,
            'pageTitle' => 'Pedido ' . $order['order_number']
        ]);
    }

    public function orderUpdateStatus(string $id): void {
        $orderId = (int)$id;
        $order = Database::fetch("SELECT * FROM " . Database::table('orders') . " WHERE id = ?", [$orderId]);
        if (!$order) {
            $_SESSION['flash_error'] = 'El pedido no existe.';
            header('Location: ' . (defined('APP_URL') ? APP_URL : '') . '/admin/orders');
            exit;
        }

        $validStatuses = array_keys(OrderWorkflow::statuses());
        $status = in_array($_POST['status'] ?? '', $validStatuses, true) ? $_POST['status'] : $order['status'];
        if ($status === 'completed') {
            $status = 'delivered';
        }

        $paymentStatus = in_array($_POST['payment_status'] ?? '', ['unpaid', 'paid', 'refunded'], true)
            ? $_POST['payment_status']
            : $order['payment_status'];

        $carrier = trim($_POST['carrier'] ?? ($order['carrier'] ?? ''));
        $trackingNumber = trim($_POST['tracking_number'] ?? ($order['tracking_number'] ?? ''));
        $estimatedDeliveryRaw = trim((string)($_POST['estimated_delivery'] ?? ($order['estimated_delivery'] ?? '')));
        $estimatedDelivery = '';
        if ($estimatedDeliveryRaw !== '') {
            if (preg_match('/^(\d{4})-(\d{2})-(\d{2})$/', $estimatedDeliveryRaw, $dm) && checkdate((int)$dm[2], (int)$dm[3], (int)$dm[1])) {
                $estimatedDelivery = $estimatedDeliveryRaw;
            } elseif (!empty($order['estimated_delivery'])) {
                $estimatedDelivery = (string)$order['estimated_delivery'];
            }
        }
        $cancelReason = trim($_POST['cancel_reason'] ?? ($order['cancel_reason'] ?? ''));
        $comment = trim($_POST['comment'] ?? '');

        // Reglas automáticas coherentes entre pago y logística
        if ($status === 'delivered' && $order['payment_method'] === 'cod' && $paymentStatus === 'unpaid') {
            $paymentStatus = 'paid';
        }
        if ($status === 'returned' && $order['payment_status'] === 'paid' && !isset($_POST['payment_status'])) {
            $paymentStatus = 'refunded';
        }

        Database::update('orders', [
            'status' => $status,
            'payment_status' => $paymentStatus,
            'carrier' => $carrier !== '' ? $carrier : null,
            'tracking_number' => $trackingNumber !== '' ? $trackingNumber : null,
            'estimated_delivery' => $estimatedDelivery !== '' ? $estimatedDelivery : null,
            'cancel_reason' => in_array($status, ['cancelled', 'returned'], true) && $cancelReason !== '' ? $cancelReason : ($order['cancel_reason'] ?? null),
        ], "id = :id", ['id' => $orderId]);

        $stockAdjusted = OrderWorkflow::syncInventoryForStatus($orderId, $status);

        $statusMeta = OrderWorkflow::getStatusMeta($status);
        $payMeta = OrderWorkflow::getPaymentMeta($paymentStatus);

        if ($comment === '') {
            $parts = ["Fase actualizada a: {$statusMeta['label']}"];
            if ($paymentStatus !== $order['payment_status']) {
                $parts[] = "Pago: {$payMeta['label']}";
            }
            if (in_array($status, ['shipped', 'out_for_delivery'], true) && ($carrier !== '' || $trackingNumber !== '')) {
                $trackInfo = trim($carrier . ($trackingNumber !== '' ? " (Guía: {$trackingNumber})" : ''));
                $parts[] = "Despacho: {$trackInfo}";
            }
            if (!empty($estimatedDelivery) && in_array($status, ['shipped', 'out_for_delivery'], true)) {
                $parts[] = "Entrega estimada: " . date('d/m/Y', strtotime($estimatedDelivery));
            }
            if (in_array($status, ['cancelled', 'returned'], true) && $cancelReason !== '') {
                $parts[] = "Motivo: {$cancelReason}";
            }
            if ($stockAdjusted) {
                $parts[] = in_array($status, ['cancelled', 'returned'], true)
                    ? "Inventario repuesto automáticamente al catálogo"
                    : "Inventario reservado nuevamente";
            }
            $comment = implode(' · ', $parts);
        }

        OrderWorkflow::recordHistory($orderId, $status, $comment, 'admin');

        $_SESSION['flash_success'] = "Pedido {$order['order_number']} actualizado a '{$statusMeta['short']}'" . ($stockAdjusted ? " (inventario sincronizado)." : ".");
        header('Location: ' . (defined('APP_URL') ? APP_URL : '') . '/admin/orders/view/' . $orderId);
        exit;
    }

    public function orderReceipt(string $id): void {
        OrderWorkflow::ensurePaymentProofSchema();
        $orderId = (int)$id;
        $order = Database::fetch("SELECT * FROM " . Database::table('orders') . " WHERE id = ?", [$orderId]);
        if (!$order) {
            $_SESSION['flash_error'] = 'El pedido no existe.';
            header('Location: ' . (defined('APP_URL') ? APP_URL : '') . '/admin/orders');
            exit;
        }

        $items = Database::fetchAll("SELECT * FROM " . Database::table('order_items') . " WHERE order_id = ?", [$orderId]);
        $baseUrl = defined('APP_URL') ? APP_URL : '';
        $backUrl = $baseUrl . '/admin/orders/view/' . $orderId;
        $currencySymbol = Settings::get('store_currency_symbol', '$');

        require dirname(__DIR__) . '/Views/shared/order_receipt.php';
    }

    // ==========================================
    // MÓDULO 4: CUPONES Y DESCUENTOS
    // ==========================================
    public function coupons(): void {
        $statusFilter = $_GET['status'] ?? '';
        $search = trim($_GET['q'] ?? '');
        $today = date('Y-m-d');
        $page = max(1, (int)($_GET['page'] ?? 1));
        $perPage = 25;

        $whereSql = " WHERE 1=1";
        $params = [];

        if (!empty($search)) {
            $whereSql .= " AND (code LIKE ? OR description LIKE ?)";
            $params[] = "%{$search}%";
            $params[] = "%{$search}%";
        }

        if ($statusFilter === 'active') {
            $whereSql .= " AND is_active = 1 AND (expires_at IS NULL OR expires_at >= ?) AND (usage_limit IS NULL OR usage_count < usage_limit)";
            $params[] = $today;
        } elseif ($statusFilter === 'expired') {
            $whereSql .= " AND is_active = 1 AND ((expires_at IS NOT NULL AND expires_at < ?) OR (usage_limit IS NOT NULL AND usage_count >= usage_limit))";
            $params[] = $today;
        } elseif ($statusFilter === 'disabled') {
            $whereSql .= " AND is_active = 0";
        }

        $couponsTable = Database::table('coupons');
        $totalFiltered = (int)(Database::fetch("SELECT COUNT(*) AS cnt FROM {$couponsTable}" . $whereSql, $params)['cnt'] ?? 0);
        $totalPages = max(1, (int)ceil($totalFiltered / $perPage));
        $page = min($page, $totalPages);
        $offset = ($page - 1) * $perPage;

        $coupons = Database::fetchAll(
            "SELECT * FROM {$couponsTable}" . $whereSql . " ORDER BY id DESC LIMIT {$perPage} OFFSET {$offset}",
            $params
        );
        $currency = Settings::get('store_currency_symbol', '$');

        $cStats = Database::fetch("
            SELECT
                COUNT(*) AS total_all,
                COALESCE(SUM(usage_count), 0) AS total_uses,
                COALESCE(SUM(CASE WHEN is_active = 0 THEN 1 ELSE 0 END), 0) AS total_disabled,
                COALESCE(SUM(CASE WHEN is_active = 1 AND ((expires_at IS NOT NULL AND expires_at < ?) OR (usage_limit IS NOT NULL AND usage_count >= usage_limit)) THEN 1 ELSE 0 END), 0) AS total_expired,
                COALESCE(SUM(CASE WHEN is_active = 1 AND (expires_at IS NULL OR expires_at >= ?) AND (usage_limit IS NULL OR usage_count < usage_limit) THEN 1 ELSE 0 END), 0) AS total_active
            FROM {$couponsTable}
        ", [$today, $today]);

        $discountStats = Database::fetch("
            SELECT COALESCE(SUM(discount_amount), 0) AS total_discounted, COUNT(*) AS orders_with_coupon
            FROM " . Database::table('orders') . "
            WHERE coupon_code IS NOT NULL AND coupon_code != '' AND discount_amount > 0 AND status NOT IN ('cancelled', 'returned')
        ");

        $this->render('coupons/index', [
            'coupons' => $coupons,
            'currency' => $currency,
            'search' => $search,
            'statusFilter' => $statusFilter,
            'totalActive' => (int)($cStats['total_active'] ?? 0),
            'totalExpired' => (int)($cStats['total_expired'] ?? 0),
            'totalDisabled' => (int)($cStats['total_disabled'] ?? 0),
            'totalAll' => (int)($cStats['total_all'] ?? 0),
            'totalUses' => (int)($cStats['total_uses'] ?? 0),
            'totalDiscounted' => (float)($discountStats['total_discounted'] ?? 0),
            'ordersWithCoupon' => (int)($discountStats['orders_with_coupon'] ?? 0),
            'today' => $today,
            'pageTitle' => 'Cupones y Descuentos',
            'pagination' => [
                'page' => $page,
                'per_page' => $perPage,
                'total' => $totalFiltered,
                'total_pages' => $totalPages,
                'param' => 'page',
            ],
        ]);
    }

    private function parseAndValidateCouponInput(?int $excludeId = null): ?array {
        $code = strtoupper(preg_replace('/[^A-Z0-9_-]/i', '', trim($_POST['code'] ?? '')));
        $description = trim($_POST['description'] ?? '');
        $type = in_array($_POST['type'] ?? 'percent', ['percent', 'fixed'], true) ? $_POST['type'] : 'percent';
        $value = min(99999999.99, max(0, (float)($_POST['value'] ?? 0)));
        $spendRule = in_array($_POST['spend_rule'] ?? 'min', ['min', 'exact', 'range'], true) ? $_POST['spend_rule'] : 'min';
        $minSpend = min(99999999.99, max(0, (float)($_POST['min_spend'] ?? 0)));
        $maxSpendRaw = trim((string)($_POST['max_spend'] ?? ''));
        $maxSpend = ($spendRule === 'range' && $maxSpendRaw !== '') ? min(99999999.99, max(0, (float)$maxSpendRaw)) : null;
        $usageLimitRaw = trim((string)($_POST['usage_limit'] ?? ''));
        $usageLimit = ($usageLimitRaw !== '' && (int)$usageLimitRaw > 0) ? min(99999999, (int)$usageLimitRaw) : null;
        $singleUsePerUser = isset($_POST['single_use_per_user']) ? 1 : 0;
        $expiresAtRaw = trim((string)($_POST['expires_at'] ?? ''));
        $expiresAt = null;
        if ($expiresAtRaw !== '') {
            if (!preg_match('/^(\d{4})-(\d{2})-(\d{2})$/', $expiresAtRaw, $dm) || !checkdate((int)$dm[2], (int)$dm[3], (int)$dm[1])) {
                $_SESSION['flash_error'] = 'La fecha de expiración ingresada no es válida (usa el formato AAAA-MM-DD).';
                return null;
            }
            $expiresAt = $expiresAtRaw;
        }

        if ($code === '' || $value <= 0) {
            $_SESSION['flash_error'] = 'Ingresa un código válido y un valor de descuento mayor a 0.';
            return null;
        }

        if ($type === 'percent' && $value > 100) {
            $_SESSION['flash_error'] = 'El descuento porcentual no puede superar el 100%.';
            return null;
        }

        if ($spendRule === 'exact' && $minSpend <= 0) {
            $_SESSION['flash_error'] = 'Para la regla de monto exacto, especifica el monto requerido mayor a 0.';
            return null;
        }

        if ($spendRule === 'range' && ($maxSpend === null || $maxSpend <= $minSpend)) {
            $_SESSION['flash_error'] = 'Para un rango de compra, el monto máximo debe ser mayor al monto mínimo.';
            return null;
        }

        $dupSql = "SELECT id FROM " . Database::table('coupons') . " WHERE code = ?";
        $dupParams = [$code];
        if ($excludeId !== null) {
            $dupSql .= " AND id != ?";
            $dupParams[] = $excludeId;
        }
        if (Database::fetch($dupSql, $dupParams)) {
            $_SESSION['flash_error'] = "Ya existe un cupón con el código '{$code}'. Usa otro código o edita el existente.";
            return null;
        }

        return [
            'code' => $code,
            'description' => $description !== '' ? $description : null,
            'type' => $type,
            'value' => $value,
            'min_spend' => $minSpend,
            'spend_rule' => $spendRule,
            'max_spend' => $spendRule === 'range' ? $maxSpend : null,
            'usage_limit' => $usageLimit,
            'single_use_per_user' => $singleUsePerUser,
            'expires_at' => $expiresAt
        ];
    }

    public function couponStore(): void {
        $data = $this->parseAndValidateCouponInput(null);
        if ($data !== null) {
            $data['is_active'] = 1;
            Database::insert('coupons', $data);
            $_SESSION['flash_success'] = "Cupón '{$data['code']}' creado y activado con éxito.";
        }

        header('Location: ' . (defined('APP_URL') ? APP_URL : '') . '/admin/coupons');
        exit;
    }

    public function couponUpdate(string $id): void {
        $couponId = (int)$id;
        $coupon = Database::fetch("SELECT * FROM " . Database::table('coupons') . " WHERE id = ?", [$couponId]);
        if (!$coupon) {
            $_SESSION['flash_error'] = 'El cupón solicitado no existe.';
            header('Location: ' . (defined('APP_URL') ? APP_URL : '') . '/admin/coupons');
            exit;
        }

        $data = $this->parseAndValidateCouponInput($couponId);
        if ($data !== null) {
            $data['is_active'] = isset($_POST['is_active']) ? ((int)$_POST['is_active'] ? 1 : 0) : (int)$coupon['is_active'];
            Database::update('coupons', $data, "id = :id", ['id' => $couponId]);
            $_SESSION['flash_success'] = "Cupón '{$data['code']}' actualizado correctamente.";
        }

        header('Location: ' . (defined('APP_URL') ? APP_URL : '') . '/admin/coupons');
        exit;
    }

    public function couponToggle(string $id): void {
        $couponId = (int)$id;
        $coupon = Database::fetch("SELECT id, is_active, code FROM " . Database::table('coupons') . " WHERE id = ?", [$couponId]);
        if ($coupon) {
            $newStatus = !empty($coupon['is_active']) ? 0 : 1;
            Database::update('coupons', ['is_active' => $newStatus], "id = :id", ['id' => $couponId]);
            $_SESSION['flash_success'] = $newStatus
                ? "Cupón '{$coupon['code']}' activado y disponible en la tienda."
                : "Cupón '{$coupon['code']}' deshabilitado (borrado lógico). Ya no podrá usarse en compras, pero se conserva su historial.";
        }
        header('Location: ' . (defined('APP_URL') ? APP_URL : '') . '/admin/coupons');
        exit;
    }

    public function couponDelete(string $id): void {
        // Borrado lógico: deshabilitar el cupón en lugar de destruir el registro histórico
        $couponId = (int)$id;
        $coupon = Database::fetch("SELECT id, code FROM " . Database::table('coupons') . " WHERE id = ?", [$couponId]);
        if ($coupon) {
            Database::update('coupons', ['is_active' => 0], "id = :id", ['id' => $couponId]);
            $_SESSION['flash_success'] = "Cupón '{$coupon['code']}' deshabilitado (borrado lógico). Ya no podrá usarse en la tienda.";
        }
        header('Location: ' . (defined('APP_URL') ? APP_URL : '') . '/admin/coupons');
        exit;
    }

    // ==========================================
    // MÓDULO 5: INVENTARIO Y ALERTAS DE STOCK
    // ==========================================
    public function inventory(): void {
        $alertFilter = $_GET['alert'] ?? '';
        $categoryFilter = isset($_GET['category']) && $_GET['category'] !== '' ? (int)$_GET['category'] : 0;
        $search = trim($_GET['q'] ?? '');
        $page = max(1, (int)($_GET['page'] ?? 1));
        $perPage = 25;

        $pTable = Database::table('products');
        $vTable = Database::table('product_variants');
        $cTable = Database::table('categories');

        // Métricas globales en UNA sola pasada agregada (sin subconsultas correlacionadas EXISTS)
        $varAggSub = "(SELECT product_id, MIN(quantity) AS min_vqty, SUM(price * GREATEST(0, quantity)) AS var_retail FROM {$vTable} GROUP BY product_id)";
        $kpi = Database::fetch("
            SELECT
                COUNT(*) AS total_all,
                COALESCE(SUM(CASE
                    WHEN p.quantity <= 0 OR (p.has_variants = 1 AND vs.min_vqty IS NOT NULL AND vs.min_vqty <= 0)
                    THEN 1 ELSE 0 END), 0) AS total_out,
                COALESCE(SUM(CASE
                    WHEN NOT (p.quantity <= 0 OR (p.has_variants = 1 AND vs.min_vqty IS NOT NULL AND vs.min_vqty <= 0))
                         AND (p.quantity <= p.low_stock_threshold OR (p.has_variants = 1 AND vs.min_vqty IS NOT NULL AND vs.min_vqty <= p.low_stock_threshold))
                    THEN 1 ELSE 0 END), 0) AS total_low,
                COALESCE(SUM(GREATEST(0, p.quantity)), 0) AS total_units,
                COALESCE(SUM(CASE WHEN p.has_variants = 1 THEN COALESCE(vs.var_retail, 0) ELSE p.price * GREATEST(0, p.quantity) END), 0) AS retail_value,
                COALESCE(SUM(COALESCE(p.cost_price, 0) * GREATEST(0, p.quantity)), 0) AS cost_value
            FROM {$pTable} p
            LEFT JOIN {$varAggSub} vs ON vs.product_id = p.id
            WHERE p.track_quantity = 1 AND p.is_active = 1
        ") ?: [];

        $totalAll = (int)($kpi['total_all'] ?? 0);
        $totalOut = (int)($kpi['total_out'] ?? 0);
        $totalLow = (int)($kpi['total_low'] ?? 0);
        $counts = [
            'all' => $totalAll,
            'low' => $totalLow,
            'out' => $totalOut,
            'ok'  => max(0, $totalAll - $totalOut - $totalLow),
            'total_units' => (int)($kpi['total_units'] ?? 0),
            'retail_value' => (float)($kpi['retail_value'] ?? 0),
            'cost_value' => (float)($kpi['cost_value'] ?? 0),
        ];

        $outCond = "(p.quantity <= 0 OR (p.has_variants = 1 AND vs.min_vqty IS NOT NULL AND vs.min_vqty <= 0))";
        $lowCond = "(NOT {$outCond} AND (p.quantity <= p.low_stock_threshold OR (p.has_variants = 1 AND vs.min_vqty IS NOT NULL AND vs.min_vqty <= p.low_stock_threshold)))";

        $whereSql = " WHERE p.track_quantity = 1 AND p.is_active = 1";
        $params = [];

        if ($alertFilter === 'out') {
            $whereSql .= " AND {$outCond}";
        } elseif ($alertFilter === 'low') {
            $whereSql .= " AND {$lowCond}";
        } elseif ($alertFilter === 'ok') {
            $whereSql .= " AND NOT {$outCond} AND NOT {$lowCond}";
        }

        if ($categoryFilter > 0) {
            $whereSql .= " AND p.category_id = ?";
            $params[] = $categoryFilter;
        }

        if ($search !== '') {
            $whereSql .= " AND (p.name LIKE ? OR p.sku LIKE ? OR c.name LIKE ? OR EXISTS(SELECT 1 FROM {$vTable} vsrc WHERE vsrc.product_id = p.id AND (vsrc.title LIKE ? OR vsrc.sku LIKE ?)))";
            $like = "%{$search}%";
            $params = array_merge($params, [$like, $like, $like, $like, $like]);
        }

        $joinClause = " LEFT JOIN {$cTable} c ON p.category_id = c.id";
        if ($alertFilter !== '') {
            $joinClause .= " LEFT JOIN {$varAggSub} vs ON vs.product_id = p.id";
        }

        $totalFiltered = (int)(Database::fetch(
            "SELECT COUNT(*) AS cnt FROM {$pTable} p{$joinClause}" . $whereSql,
            $params
        )['cnt'] ?? 0);
        $totalPages = max(1, (int)ceil($totalFiltered / $perPage));
        $page = min($page, $totalPages);
        $offset = ($page - 1) * $perPage;

        $pageProducts = Database::fetchAll(
            "SELECT p.*, c.name AS category_name
             FROM {$pTable} p{$joinClause}"
            . $whereSql
            . " ORDER BY (p.quantity <= p.low_stock_threshold) DESC, p.quantity ASC, p.id DESC
                LIMIT {$perPage} OFFSET {$offset}",
            $params
        );

        // Traer variantes ÚNICAMENTE para los productos de la página actual
        $variantsByProduct = [];
        $varProdIds = [];
        foreach ($pageProducts as $pp) {
            if (!empty($pp['has_variants'])) {
                $varProdIds[] = (int)$pp['id'];
            }
        }
        if (!empty($varProdIds)) {
            $ph = implode(',', array_fill(0, count($varProdIds), '?'));
            $pageVars = Database::fetchAll("SELECT * FROM {$vTable} WHERE product_id IN ({$ph}) ORDER BY id ASC", $varProdIds);
            foreach ($pageVars as $v) {
                $variantsByProduct[(int)$v['product_id']][] = $v;
            }
        }

        $filteredProducts = [];
        foreach ($pageProducts as $p) {
            $pid = (int)$p['id'];
            $pVariants = (!empty($p['has_variants']) && !empty($variantsByProduct[$pid])) ? $variantsByProduct[$pid] : [];
            $p['variants'] = $pVariants;
            $threshold = max(0, (int)$p['low_stock_threshold']);
            $qty = max(0, (int)$p['quantity']);
            $hasZeroVariant = false;
            $hasLowVariant = false;
            foreach ($pVariants as $v) {
                $vq = (int)$v['quantity'];
                if ($vq <= 0) {
                    $hasZeroVariant = true;
                } elseif ($vq <= $threshold) {
                    $hasLowVariant = true;
                }
            }
            if ($qty <= 0 || $hasZeroVariant) {
                $p['alert_state'] = 'out';
            } elseif ($qty <= $threshold || $hasLowVariant) {
                $p['alert_state'] = 'low';
            } else {
                $p['alert_state'] = 'ok';
            }
            $filteredProducts[] = $p;
        }

        $movements = [];
        try {
            $movements = Database::fetchAll("
                SELECT m.*, p.name as product_name, p.sku as product_sku, v.title as variant_title, v.sku as variant_sku
                FROM " . Database::table('inventory_movements') . " m
                INNER JOIN {$pTable} p ON m.product_id = p.id
                LEFT JOIN {$vTable} v ON m.variant_id = v.id
                ORDER BY m.id DESC
                LIMIT 20
            ");
        } catch (\Throwable $e) {
            $movements = [];
        }

        $categories = Database::fetchAll("SELECT id, name FROM {$cTable} WHERE is_active = 1 ORDER BY name ASC");
        $currency = Settings::get('store_currency_symbol', '$');
        $globalLimit = (int)Settings::get('inventory_low_stock_limit', '5');

        $this->render('inventory/index', [
            'products' => $filteredProducts,
            'counts' => $counts,
            'movements' => $movements,
            'categories' => $categories,
            'alertFilter' => $alertFilter,
            'categoryFilter' => $categoryFilter,
            'search' => $search,
            'currency' => $currency,
            'globalLimit' => $globalLimit,
            'pageTitle' => 'Inventario y Alertas de Stock',
            'pagination' => [
                'page' => $page,
                'per_page' => $perPage,
                'total' => $totalFiltered,
                'total_pages' => $totalPages,
                'param' => 'page',
            ],
        ]);
    }

    public function inventoryUpdate(): void {
        $movType = in_array($_POST['movement_type'] ?? 'adjustment', array_keys(InventoryManager::movementTypes()), true)
            ? $_POST['movement_type']
            : 'adjustment';
        $movNote = trim($_POST['movement_note'] ?? '');
        if ($movNote === '') {
            $movNote = InventoryManager::getTypeMeta($movType)['label'];
        }

        $updatedItems = 0;

        // 1. Modo Lote (tabla unificada con productos, variantes y umbrales)
        if (isset($_POST['products_qty']) || isset($_POST['variants_qty']) || isset($_POST['thresholds'])) {
            $productsQty = $_POST['products_qty'] ?? [];
            $variantsQty = $_POST['variants_qty'] ?? [];
            $thresholds = $_POST['thresholds'] ?? [];
            $parentsToSync = [];

            if (is_array($thresholds)) {
                foreach ($thresholds as $pid => $thVal) {
                    $prodId = (int)$pid;
                    $newTh = max(0, (int)$thVal);
                    $cur = Database::fetch("SELECT id, low_stock_threshold FROM " . Database::table('products') . " WHERE id = ?", [$prodId]);
                    if ($cur && (int)$cur['low_stock_threshold'] !== $newTh) {
                        Database::update('products', ['low_stock_threshold' => $newTh], "id = :id", ['id' => $prodId]);
                        $updatedItems++;
                    }
                }
            }

            if (is_array($productsQty)) {
                foreach ($productsQty as $pid => $qVal) {
                    $prodId = (int)$pid;
                    $newQty = max(0, (int)$qVal);
                    $cur = Database::fetch("SELECT id, quantity, has_variants FROM " . Database::table('products') . " WHERE id = ?", [$prodId]);
                    if ($cur && empty($cur['has_variants']) && (int)$cur['quantity'] !== $newQty) {
                        $prevQty = (int)$cur['quantity'];
                        Database::update('products', ['quantity' => $newQty], "id = :id", ['id' => $prodId]);
                        InventoryManager::logMovement($prodId, null, $prevQty, $newQty, $movType, 'Panel Inventario', $movNote);
                        if ($prevQty <= 0 && $newQty > 0) {
                            PluginManager::doAction('stock_replenished', $prodId, $newQty);
                        }
                        $updatedItems++;
                    }
                }
            }

            if (is_array($variantsQty)) {
                foreach ($variantsQty as $vid => $qVal) {
                    $varId = (int)$vid;
                    $newQty = max(0, (int)$qVal);
                    $curVar = Database::fetch("SELECT id, product_id, quantity FROM " . Database::table('product_variants') . " WHERE id = ?", [$varId]);
                    if ($curVar && (int)$curVar['quantity'] !== $newQty) {
                        $prevQty = (int)$curVar['quantity'];
                        $prodId = (int)$curVar['product_id'];
                        Database::update('product_variants', ['quantity' => $newQty], "id = :id", ['id' => $varId]);
                        InventoryManager::logMovement($prodId, $varId, $prevQty, $newQty, $movType, 'Panel Inventario', $movNote);
                        if (!isset($parentsToSync[$prodId])) {
                            $par = Database::fetch("SELECT quantity FROM " . Database::table('products') . " WHERE id = ?", [$prodId]);
                            $parentsToSync[$prodId] = (int)($par['quantity'] ?? 0);
                        }
                        $updatedItems++;
                    }
                }
            }

            foreach ($parentsToSync as $prodId => $prevParentQty) {
                $newParentQty = InventoryManager::syncParentProductStock((int)$prodId);
                if ($prevParentQty <= 0 && $newParentQty > 0) {
                    PluginManager::doAction('stock_replenished', (int)$prodId, $newParentQty);
                }
            }
        } elseif (!empty($_POST['product_id'])) {
            // 2. Modo Individual (compatibilidad hacia atrás)
            $productId = (int)$_POST['product_id'];
            $quantity = max(0, (int)($_POST['quantity'] ?? 0));
            $threshold = max(0, (int)($_POST['low_stock_threshold'] ?? 5));
            $cur = Database::fetch("SELECT id, quantity FROM " . Database::table('products') . " WHERE id = ?", [$productId]);
            if ($cur) {
                $prevQty = (int)$cur['quantity'];
                Database::update('products', [
                    'quantity' => $quantity,
                    'low_stock_threshold' => $threshold
                ], "id = :id", ['id' => $productId]);
                InventoryManager::logMovement($productId, null, $prevQty, $quantity, $movType, 'Panel Inventario', $movNote);
                if ($prevQty <= 0 && $quantity > 0) {
                    PluginManager::doAction('stock_replenished', $productId, $quantity);
                }
                $updatedItems++;
            }
        }

        $extraNotice = $_SESSION['flash_plugin_notice'] ?? '';
        unset($_SESSION['flash_plugin_notice']);
        $_SESSION['flash_success'] = ($updatedItems > 0
            ? "Inventario actualizado ({$updatedItems} cambio(s) registrados en el Kardex)."
            : "No se detectaron cambios en las cantidades de inventario.") . ($extraNotice ? ' ' . $extraNotice : '');
        header('Location: ' . (defined('APP_URL') ? APP_URL : '') . '/admin/inventory');
        exit;
    }

    // ==========================================
    // MÓDULO 6: RESEÑAS Y CALIFICACIONES
    // ==========================================
    public function reviews(): void {
        \ShopCMS\Core\StorefrontExperience::ensureReviewsSchema();
        $statusFilter = $_GET['status'] ?? '';
        $ratingFilter = isset($_GET['rating']) && $_GET['rating'] !== '' ? (int)$_GET['rating'] : 0;
        $search = trim($_GET['q'] ?? '');
        $page = max(1, (int)($_GET['page'] ?? 1));
        $perPage = 25;

        $rTable = Database::table('reviews');
        $pTable = Database::table('products');
        $oTable = Database::table('orders');
        $oiTable = Database::table('order_items');

        $whereSql = " WHERE 1=1";
        $params = [];

        if (in_array($statusFilter, ['pending', 'approved', 'rejected', 'hidden'], true)) {
            $whereSql .= " AND r.status = ?";
            $params[] = $statusFilter;
        }
        if ($ratingFilter >= 1 && $ratingFilter <= 5) {
            $whereSql .= " AND r.rating = ?";
            $params[] = $ratingFilter;
        }
        $needSearchJoins = ($search !== '');
        if ($needSearchJoins) {
            $whereSql .= " AND (p.name LIKE ? OR r.customer_name LIKE ? OR r.customer_email LIKE ? OR r.title LIKE ? OR r.comment LIKE ? OR r.followup_comment LIKE ? OR ord.order_number LIKE ?)";
            $like = "%{$search}%";
            $params = array_merge($params, [$like, $like, $like, $like, $like, $like, $like]);
        }

        $countJoin = $needSearchJoins
            ? " LEFT JOIN {$pTable} p ON r.product_id = p.id LEFT JOIN {$oTable} ord ON ord.id = r.order_id"
            : "";
        $totalFiltered = (int)(Database::fetch("SELECT COUNT(*) AS cnt FROM {$rTable} r{$countJoin}" . $whereSql, $params)['cnt'] ?? 0);
        $totalPages = max(1, (int)ceil($totalFiltered / $perPage));
        $page = min($page, $totalPages);
        $offset = ($page - 1) * $perPage;

        // Deferred join: paginar primero sobre idx_reviews_featured_id (25 filas) y luego unir producto/pedido
        if (!$needSearchJoins) {
            $pageIds = array_map(
                static fn($row) => (int)$row['id'],
                Database::fetchAll(
                    "SELECT r.id FROM {$rTable} r" . $whereSql . " ORDER BY r.is_featured DESC, r.id DESC LIMIT {$perPage} OFFSET {$offset}",
                    $params
                )
            );
            $reviews = [];
            if (!empty($pageIds)) {
                $ph = implode(',', array_fill(0, count($pageIds), '?'));
                $reviews = Database::fetchAll(
                    "SELECT r.*, p.name AS product_name, p.slug AS product_slug, ord.order_number, ord.status AS linked_order_status
                     FROM {$rTable} r
                     LEFT JOIN {$pTable} p ON r.product_id = p.id
                     LEFT JOIN {$oTable} ord ON ord.id = r.order_id
                     WHERE r.id IN ({$ph})
                     ORDER BY r.is_featured DESC, r.id DESC",
                    $pageIds
                );
            }
        } else {
            $reviews = Database::fetchAll(
                "SELECT r.*, p.name AS product_name, p.slug AS product_slug, ord.order_number, ord.status AS linked_order_status
                 FROM {$rTable} r
                 LEFT JOIN {$pTable} p ON r.product_id = p.id
                 LEFT JOIN {$oTable} ord ON ord.id = r.order_id"
                . $whereSql
                . " ORDER BY r.is_featured DESC, r.id DESC
                    LIMIT {$perPage} OFFSET {$offset}",
                $params
            );
        }

        // Verificar compra confirmada SOLO sobre las 25 filas visibles (sin OR correlacionado sobre 150k pedidos)
        foreach ($reviews as &$revItem) {
            if (!empty($revItem['order_id']) && in_array((string)($revItem['linked_order_status'] ?? ''), ['delivered', 'completed'], true)) {
                $revItem['is_verified_buyer'] = 1;
            } else {
                $vHit = Database::fetch("
                    SELECT 1 AS ok
                    FROM {$oTable} o
                    INNER JOIN {$oiTable} oi ON oi.order_id = o.id
                    WHERE o.customer_email = ? AND oi.product_id = ? AND o.status IN ('delivered', 'completed')
                    LIMIT 1
                ", [(string)($revItem['customer_email'] ?? ''), (int)$revItem['product_id']]);
                $revItem['is_verified_buyer'] = $vHit ? 1 : 0;
            }
        }
        unset($revItem);

        // KPIs globales usando índice covering idx_reviews_status_rating_created
        $statRows = Database::fetchAll("SELECT status, rating, COUNT(*) AS cnt FROM {$rTable} GROUP BY status, rating");
        $repliedRow = Database::fetch("SELECT COUNT(*) AS cnt FROM {$rTable} WHERE status != 'hidden' AND admin_reply IS NOT NULL AND admin_reply != ''");
        $counts = ['all' => 0, 'approved' => 0, 'pending' => 0, 'rejected' => 0, 'hidden' => 0];
        $starBreakdown = [5 => 0, 4 => 0, 3 => 0, 2 => 0, 1 => 0];
        $ratingSum = 0;
        $activeRatingCount = 0;
        $repliedCount = (int)($repliedRow['cnt'] ?? 0);
        $positiveCount = 0;

        foreach ($statRows as $row) {
            $st = (string)$row['status'];
            $cnt = (int)$row['cnt'];
            $counts['all'] += $cnt;
            if (isset($counts[$st])) {
                $counts[$st] += $cnt;
            }
            if ($st !== 'hidden') {
                $rt = max(1, min(5, (int)$row['rating']));
                $starBreakdown[$rt] += $cnt;
                $ratingSum += ($rt * $cnt);
                $activeRatingCount += $cnt;
                if ($rt >= 4) {
                    $positiveCount += $cnt;
                }
            }
        }

        $avgRating = $activeRatingCount > 0 ? round($ratingSum / $activeRatingCount, 1) : 0.0;
        $satisfactionPct = $activeRatingCount > 0 ? (int)round(($positiveCount / $activeRatingCount) * 100) : 0;

        $this->render('reviews/index', [
            'reviews' => $reviews,
            'statusFilter' => $statusFilter,
            'ratingFilter' => $ratingFilter,
            'search' => $search,
            'counts' => $counts,
            'starBreakdown' => $starBreakdown,
            'activeRatingCount' => $activeRatingCount,
            'avgRating' => $avgRating,
            'satisfactionPct' => $satisfactionPct,
            'repliedCount' => $repliedCount,
            'pageTitle' => 'Reseñas y Calificaciones',
            'pagination' => [
                'page' => $page,
                'per_page' => $perPage,
                'total' => $totalFiltered,
                'total_pages' => $totalPages,
                'param' => 'page',
            ],
        ]);
    }

    public function reviewUpdateStatus(string $id): void {
        $status = $_POST['status'] ?? 'approved';
        if ($status === 'delete') {
            $status = 'hidden';
        }
        $allowed = ['pending', 'approved', 'rejected', 'hidden'];
        if (in_array($status, $allowed, true)) {
            Database::update('reviews', ['status' => $status], "id = :id", ['id' => (int)$id]);
            $_SESSION['flash_success'] = ($status === 'hidden')
                ? 'Reseña deshabilitada y ocultada de la tienda (borrado lógico: el registro se conserva en la base de datos).'
                : 'Estado de la reseña actualizado.';
        }

        header('Location: ' . (defined('APP_URL') ? APP_URL : '') . '/admin/reviews');
        exit;
    }

    public function reviewReply(string $id): void {
        $reviewId = (int)$id;
        $review = Database::fetch("SELECT id, status FROM " . Database::table('reviews') . " WHERE id = ?", [$reviewId]);
        if (!$review) {
            $_SESSION['flash_error'] = 'La reseña no existe.';
            header('Location: ' . (defined('APP_URL') ? APP_URL : '') . '/admin/reviews');
            exit;
        }

        $reply = trim($_POST['admin_reply'] ?? '');
        $approveOnReply = !empty($_POST['approve_on_reply']);
        $updateData = [
            'admin_reply' => $reply !== '' ? $reply : null,
            'admin_replied_at' => $reply !== '' ? date('Y-m-d H:i:s') : null
        ];
        if ($approveOnReply && $review['status'] === 'pending') {
            $updateData['status'] = 'approved';
        }

        Database::update('reviews', $updateData, "id = :id", ['id' => $reviewId]);
        $_SESSION['flash_success'] = $reply !== ''
            ? 'Respuesta oficial guardada correctamente.'
            : 'Respuesta eliminada de la reseña.';

        header('Location: ' . (defined('APP_URL') ? APP_URL : '') . '/admin/reviews');
        exit;
    }

    public function reviewToggleFeatured(string $id): void {
        $reviewId = (int)$id;
        $review = Database::fetch("SELECT id, is_featured FROM " . Database::table('reviews') . " WHERE id = ?", [$reviewId]);
        if ($review) {
            $next = !empty($review['is_featured']) ? 0 : 1;
            Database::update('reviews', ['is_featured' => $next], "id = :id", ['id' => $reviewId]);
            $_SESSION['flash_success'] = $next
                ? 'Reseña fijada como Destacada. Aparecerá primero en la página del producto.'
                : 'Se quitó la marca de Reseña Destacada.';
        }

        header('Location: ' . (defined('APP_URL') ? APP_URL : '') . '/admin/reviews');
        exit;
    }

    // ==========================================
    // GESTIÓN DE PLUGINS (SUBIDA ZIP)
    // ==========================================
    public function plugins(): void {
        $plugins = PluginManager::all();

        $this->render('plugins/index', [
            'plugins' => $plugins
        ]);
    }

    public function pluginUpload(): void {
        if (!empty($_FILES['plugin_zip']['name'])) {
            try {
                $res = PluginManager::installZip($_FILES['plugin_zip']);
                $_SESSION['flash_success'] = $res['message'];
            } catch (Exception $e) {
                $_SESSION['flash_error'] = $e->getMessage();
            }
        }
        header('Location: ' . (defined('APP_URL') ? APP_URL : '') . '/admin/plugins');
        exit;
    }

    public function pluginToggle(string $slug): void {
        $plugin = Database::fetch("SELECT is_active FROM " . Database::table('plugins') . " WHERE slug = ?", [$slug]);
        if ($plugin) {
            try {
                $newStatus = $plugin['is_active'] ? 0 : 1;
                PluginManager::toggle($slug, (bool)$newStatus);
                $_SESSION['flash_success'] = "Estado del plugin modificado.";
            } catch (Exception $e) {
                $_SESSION['flash_error'] = $e->getMessage();
            }
        }
        header('Location: ' . (defined('APP_URL') ? APP_URL : '') . '/admin/plugins');
        exit;
    }

    public function pluginDelete(string $slug): void {
        try {
            PluginManager::delete($slug);
            $_SESSION['flash_success'] = "Plugin eliminado correctamente.";
        } catch (Exception $e) {
            $_SESSION['flash_error'] = $e->getMessage();
        }
        header('Location: ' . (defined('APP_URL') ? APP_URL : '') . '/admin/plugins');
        exit;
    }

    // ==========================================
    // GESTIÓN DE TEMAS
    // ==========================================
    public function themes(): void {
        $themes = ThemeManager::all();
        $activeTheme = ThemeManager::getActiveTheme();

        $this->render('themes/index', [
            'themes' => $themes,
            'activeTheme' => $activeTheme
        ]);
    }

    public function themeUpload(): void {
        if (!empty($_FILES['theme_zip']['name'])) {
            try {
                $res = ThemeManager::installZip($_FILES['theme_zip']);
                $_SESSION['flash_success'] = $res['message'];
            } catch (Exception $e) {
                $_SESSION['flash_error'] = $e->getMessage();
            }
        }
        header('Location: ' . (defined('APP_URL') ? APP_URL : '') . '/admin/themes');
        exit;
    }

    public function themeActivate(string $slug): void {
        try {
            ThemeManager::setActiveTheme($slug);
            $_SESSION['flash_success'] = "Tema '{$slug}' activado exitosamente.";
        } catch (Exception $e) {
            $_SESSION['flash_error'] = $e->getMessage();
        }
        header('Location: ' . (defined('APP_URL') ? APP_URL : '') . '/admin/themes');
        exit;
    }

    public function themeDelete(string $slug): void {
        try {
            ThemeManager::delete($slug);
            $_SESSION['flash_success'] = "Tema '{$slug}' eliminado correctamente.";
        } catch (Exception $e) {
            $_SESSION['flash_error'] = $e->getMessage();
        }
        header('Location: ' . (defined('APP_URL') ? APP_URL : '') . '/admin/themes');
        exit;
    }

    public function themeCustomize(string $slug): void {
        $cleanSlug = preg_replace('/[^a-zA-Z0-9\-_]/', '', $slug);
        $themes = ThemeManager::all();
        $themeMeta = null;
        foreach ($themes as $t) {
            if ($t['slug'] === $cleanSlug) {
                $themeMeta = $t;
                break;
            }
        }
        if (!$themeMeta) {
            $_SESSION['flash_error'] = "La plantilla '{$cleanSlug}' no existe.";
            header('Location: ' . (defined('APP_URL') ? APP_URL : '') . '/admin/themes');
            exit;
        }

        $activeTheme = ThemeManager::getActiveTheme();
        $themeConfig = ThemeCustomizer::getConfig($cleanSlug, true);
        $blockTypes = ThemeCustomizer::availableBlockTypes();
        $sampleProduct = Database::fetch("SELECT slug FROM " . Database::table('products') . " WHERE is_active = 1 ORDER BY id ASC LIMIT 1");
        $sampleProductSlug = $sampleProduct['slug'] ?? '';
        $allCategories = Database::fetchAll("SELECT id, name, slug, parent_id FROM " . Database::table('categories') . " WHERE is_active = 1 ORDER BY COALESCE(parent_id, id) ASC, parent_id ASC, name ASC");
        $storeName = Settings::get('store_name', 'ShopCMS Store');
        $baseUrl = defined('APP_URL') ? APP_URL : '';

        require dirname(__DIR__) . '/Views/admin/themes/customize.php';
    }

    public function themeCustomizeSave(string $slug): void {
        header('Content-Type: application/json; charset=utf-8');
        $cleanSlug = preg_replace('/[^a-zA-Z0-9\-_]/', '', $slug);
        $raw = file_get_contents('php://input');
        $payload = json_decode($raw ?: '{}', true);
        if (!is_array($payload)) {
            http_response_code(400);
            echo json_encode(['ok' => false, 'error' => 'Payload JSON inválido.']);
            exit;
        }

        $saved = ThemeCustomizer::saveConfig($cleanSlug, $payload);
        echo json_encode(['ok' => true, 'config' => $saved, 'message' => 'Diseño guardado correctamente.']);
        exit;
    }

    public function themeCustomizeReset(string $slug): void {
        header('Content-Type: application/json; charset=utf-8');
        $cleanSlug = preg_replace('/[^a-zA-Z0-9\-_]/', '', $slug);
        $defaults = ThemeCustomizer::resetConfig($cleanSlug);
        echo json_encode(['ok' => true, 'config' => $defaults, 'message' => 'Diseño restablecido a valores de fábrica.']);
        exit;
    }

    public function themeCustomizeUploadAsset(string $slug): void {
        header('Content-Type: application/json; charset=utf-8');
        if (empty($_FILES['asset_file']['tmp_name']) || $_FILES['asset_file']['error'] !== UPLOAD_ERR_OK) {
            http_response_code(400);
            echo json_encode(['ok' => false, 'error' => 'No se recibió una imagen válida.']);
            exit;
        }

        $tmpPath = (string)$_FILES['asset_file']['tmp_name'];
        $origName = (string)($_FILES['asset_file']['name'] ?? 'asset');
        $rawSize = (int)($_FILES['asset_file']['size'] ?? 0);
        $assetKind = (($_POST['asset_kind'] ?? '') === 'logo') ? 'logo' : 'banner';
        $ext = strtolower(pathinfo($origName, PATHINFO_EXTENSION));
        $allowed = ['png', 'jpg', 'jpeg', 'webp', 'svg'];

        if (!in_array($ext, $allowed, true)) {
            http_response_code(400);
            echo json_encode(['ok' => false, 'error' => 'Formato permitido: PNG, JPG, JPEG, WEBP o SVG.']);
            exit;
        }

        // Regla 2: Máximo 5 MB de entrada
        if ($rawSize <= 0 || $rawSize > 5 * 1024 * 1024) {
            http_response_code(400);
            echo json_encode(['ok' => false, 'error' => 'La imagen original no debe superar los 5 MB.']);
            exit;
        }

        // Validar MIME real por contenido
        $detectedMime = '';
        if (function_exists('finfo_open')) {
            $finfo = @finfo_open(FILEINFO_MIME_TYPE);
            if ($finfo) {
                $detectedMime = (string)@finfo_file($finfo, $tmpPath);
                @finfo_close($finfo);
            }
        }

        $cleanSlug = preg_replace('/[^a-zA-Z0-9\-_]/', '', $slug) ?: 'theme';
        $uploadDir = dirname(__DIR__, 2) . '/uploads/themes';
        if (!is_dir($uploadDir)) {
            mkdir($uploadDir, 0775, true);
        }

        $prefix = $assetKind === 'logo' ? 'logo-' : 'asset-';

        // Caso SVG vectorial sanitizado
        if ($ext === 'svg' || str_contains($detectedMime, 'svg')) {
            $svgRaw = (string)file_get_contents($tmpPath);
            if (stripos($svgRaw, '<svg') === false) {
                http_response_code(400);
                echo json_encode(['ok' => false, 'error' => 'El archivo SVG no es válido.']);
                exit;
            }
            $svgClean = preg_replace('#<script\b[^>]*>.*?</script>#is', '', $svgRaw);
            $svgClean = preg_replace('#<foreignObject\b[^>]*>.*?</foreignObject>#is', '', (string)$svgClean);
            $svgClean = preg_replace('/\bon[a-z]+\s*=\s*(?:"[^"]*"|\'[^\']*\'|[^\s>]+)/i', '', (string)$svgClean);
            $svgClean = preg_replace('/javascript\s*:/i', '', (string)$svgClean);

            $maxSvgBytes = $assetKind === 'logo' ? 500 * 1024 : 2 * 1024 * 1024;
            if (strlen((string)$svgClean) > $maxSvgBytes) {
                http_response_code(400);
                echo json_encode(['ok' => false, 'error' => 'El archivo SVG optimizado excede el límite permitido (' . ($assetKind === 'logo' ? '500 KB' : '2 MB') . ').']);
                exit;
            }

            $filename = $prefix . $cleanSlug . '-' . time() . '-' . bin2hex(random_bytes(3)) . '.svg';
            $dest = $uploadDir . '/' . $filename;
            if (file_put_contents($dest, $svgClean) === false) {
                http_response_code(500);
                echo json_encode(['ok' => false, 'error' => 'No se pudo guardar el SVG en el servidor.']);
                exit;
            }

            echo json_encode([
                'ok' => true,
                'path' => 'uploads/themes/' . $filename,
                'format' => 'svg',
                'width' => null,
                'height' => null,
                'bytes' => filesize($dest) ?: strlen((string)$svgClean),
                'converted_webp' => false,
            ]);
            exit;
        }

        // Casos raster (PNG / JPG / JPEG / WEBP)
        $imgInfo = @getimagesize($tmpPath);
        if (!$imgInfo || !in_array((int)$imgInfo[2], [IMAGETYPE_PNG, IMAGETYPE_JPEG, IMAGETYPE_WEBP], true)) {
            http_response_code(400);
            echo json_encode(['ok' => false, 'error' => 'El contenido binario no corresponde a una imagen PNG, JPG o WEBP válida.']);
            exit;
        }

        $srcW = (int)$imgInfo[0];
        $srcH = (int)$imgInfo[1];
        $srcType = (int)$imgInfo[2];
        if ($srcW <= 0 || $srcH <= 0 || $srcW > 4096 || $srcH > 4096) {
            http_response_code(400);
            echo json_encode(['ok' => false, 'error' => 'La imagen debe medir máximo 4096 x 4096 píxeles.']);
            exit;
        }

        $maxW = $assetKind === 'logo' ? 480 : 1600;
        $maxH = $assetKind === 'logo' ? 160 : 900;
        $maxOutBytes = $assetKind === 'logo' ? 500 * 1024 : 4 * 1024 * 1024;

        $finalExt = $srcType === IMAGETYPE_WEBP ? 'webp' : ($srcType === IMAGETYPE_PNG ? 'png' : 'jpg');
        $finalW = $srcW;
        $finalH = $srcH;
        $savedViaGd = false;

        // Si PHP GD con WebP está habilitado y (no es WebP o excede dimensiones objetivo), normalizar y convertir en backend
        if (function_exists('imagewebp') && ($srcType !== IMAGETYPE_WEBP || $srcW > $maxW || $srcH > $maxH)) {
            $srcImg = null;
            if ($srcType === IMAGETYPE_PNG && function_exists('imagecreatefrompng')) {
                $srcImg = @imagecreatefrompng($tmpPath);
            } elseif ($srcType === IMAGETYPE_JPEG && function_exists('imagecreatefromjpeg')) {
                $srcImg = @imagecreatefromjpeg($tmpPath);
            } elseif ($srcType === IMAGETYPE_WEBP && function_exists('imagecreatefromwebp')) {
                $srcImg = @imagecreatefromwebp($tmpPath);
            }

            if ($srcImg) {
                $scale = min($maxW / $srcW, $maxH / $srcH, 1.0);
                $finalW = max(1, (int)round($srcW * $scale));
                $finalH = max(1, (int)round($srcH * $scale));

                $dstImg = imagecreatetruecolor($finalW, $finalH);
                imagealphablending($dstImg, false);
                imagesavealpha($dstImg, true);
                $transparent = imagecolorallocatealpha($dstImg, 0, 0, 0, 127);
                imagefilledrectangle($dstImg, 0, 0, $finalW, $finalH, $transparent);
                imagecopyresampled($dstImg, $srcImg, 0, 0, 0, 0, $finalW, $finalH, $srcW, $srcH);

                $filename = $prefix . $cleanSlug . '-' . time() . '-' . bin2hex(random_bytes(3)) . '.webp';
                $dest = $uploadDir . '/' . $filename;
                if (@imagewebp($dstImg, $dest, 90)) {
                    $finalExt = 'webp';
                    $savedViaGd = true;
                }
                imagedestroy($srcImg);
                imagedestroy($dstImg);
            }
        }

        if (!$savedViaGd) {
            if ($assetKind === 'logo' && $rawSize > $maxOutBytes) {
                http_response_code(400);
                echo json_encode(['ok' => false, 'error' => 'El logotipo final optimizado no debe superar los 500 KB.']);
                exit;
            }
            $filename = $prefix . $cleanSlug . '-' . time() . '-' . bin2hex(random_bytes(3)) . '.' . $finalExt;
            $dest = $uploadDir . '/' . $filename;
            if (!move_uploaded_file($tmpPath, $dest) && !@copy($tmpPath, $dest)) {
                http_response_code(500);
                echo json_encode(['ok' => false, 'error' => 'No se pudo guardar el archivo en el servidor.']);
                exit;
            }
        }

        $outBytes = filesize($dest) ?: $rawSize;
        if ($assetKind === 'logo' && $outBytes > $maxOutBytes) {
            @unlink($dest);
            http_response_code(400);
            echo json_encode(['ok' => false, 'error' => 'El logotipo convertido superó el límite de 500 KB.']);
            exit;
        }

        echo json_encode([
            'ok' => true,
            'path' => 'uploads/themes/' . $filename,
            'format' => $finalExt,
            'width' => $finalW,
            'height' => $finalH,
            'bytes' => $outBytes,
            'converted_webp' => ($finalExt === 'webp'),
        ]);
        exit;
    }

    // ==========================================
    // AJUSTES GENERALES
    // ==========================================
    public function settings(): void {
        $settings = Settings::all(true);
        $hasPaymentPlugin = false;
        try {
            $pg = Database::fetch("SELECT id FROM " . Database::table('plugins') . " WHERE slug = 'payment-gateway' AND is_active = 1");
            $hasPaymentPlugin = !empty($pg);
        } catch (Exception $e) {}

        $dataStats = [];
        try {
            $dataStats = DemoDataManager::fromApp()->getStoreStats();
        } catch (\Throwable $e) {
            $dataStats = [
                'categories' => 0, 'products' => 0, 'variants' => 0, 'customers' => 0,
                'orders' => 0, 'coupons' => 0, 'reviews' => 0, 'kardex' => 0,
                'subscribers' => 0, 'pages' => 0, 'total_rows' => 0,
            ];
        }

        $this->render('settings/index', [
            'pageTitle' => 'Ajustes de la Tienda',
            'settings' => $settings,
            'hasPaymentPlugin' => $hasPaymentPlugin,
            'dataStats' => $dataStats,
            'demoPresets' => DemoDataManager::presets(),
            'initialTab' => (string)($_GET['tab'] ?? ''),
        ]);
    }

    // ==========================================
    // HERRAMIENTAS DE DATOS (DEMO ROPA / EXPORTAR / IMPORTAR / LIMPIAR)
    // ==========================================
    public function dataToolsSeedStep(): void {
        header('Content-Type: application/json; charset=utf-8');
        try {
            $scale = (string)($_POST['scale'] ?? 'medium');
            $stage = (string)($_POST['stage'] ?? 'clear');
            $offset = max(0, (int)($_POST['offset'] ?? 0));

            $dm = DemoDataManager::fromApp();
            $res = $dm->runSeedStep($scale, $stage, $offset, true);
            if (!empty($res['done'])) {
                Settings::clearCache();
                Security::auditLog('admin_demo_fashion_seeded', [
                    'scale' => $res['scale'] ?? $scale,
                    'products' => $res['stats']['products'] ?? 0,
                    'orders' => $res['stats']['orders'] ?? 0,
                ]);
            }
            echo json_encode($res, JSON_UNESCAPED_UNICODE);
        } catch (\Throwable $e) {
            http_response_code(500);
            echo json_encode([
                'ok' => false,
                'error' => 'Error al generar datos de Tienda de Ropa: ' . $e->getMessage(),
            ], JSON_UNESCAPED_UNICODE);
        }
        exit;
    }

    public function dataToolsExport(): void {
        $includeTx = (($_GET['include_transactions'] ?? '1') !== '0');
        $tmpFile = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'shopcms_export_' . date('Ymd_His') . '_' . bin2hex(random_bytes(4)) . '.zip';
        try {
            $dm = DemoDataManager::fromApp();
            $dm->exportStorePackage($tmpFile, $includeTx);

            $storeSlug = DemoDataManager::slugify(Settings::get('store_name', 'tienda-shopcms'));
            $downloadName = $storeSlug . '-datos-' . date('Ymd') . '.zip';

            Security::auditLog('admin_store_data_exported', ['include_transactions' => $includeTx]);

            header('Content-Type: application/zip');
            header('Content-Disposition: attachment; filename="' . $downloadName . '"');
            header('Content-Length: ' . (string)filesize($tmpFile));
            header('Cache-Control: no-store, no-cache, must-revalidate');
            readfile($tmpFile);
            @unlink($tmpFile);
            exit;
        } catch (\Throwable $e) {
            @unlink($tmpFile);
            $_SESSION['flash_error'] = 'No se pudo exportar el paquete de datos: ' . $e->getMessage();
            header('Location: ' . (defined('APP_URL') ? APP_URL : '') . '/admin/settings?tab=data');
            exit;
        }
    }

    public function dataToolsImport(): void {
        $baseUrl = defined('APP_URL') ? APP_URL : '';
        $up = $_FILES['store_package_file'] ?? null;
        if (!$up || !isset($up['error']) || (int)$up['error'] === UPLOAD_ERR_NO_FILE) {
            $_SESSION['flash_error'] = 'Debes seleccionar un archivo .ZIP o .JSON exportado desde ShopCMS.';
            header('Location: ' . $baseUrl . '/admin/settings?tab=data');
            exit;
        }
        if ((int)$up['error'] !== UPLOAD_ERR_OK) {
            $_SESSION['flash_error'] = 'Error al subir el archivo (código PHP: ' . (int)$up['error'] . ').';
            header('Location: ' . $baseUrl . '/admin/settings?tab=data');
            exit;
        }

        $mode = (($_POST['import_mode'] ?? 'replace') === 'merge') ? 'merge' : 'replace';
        try {
            $dm = DemoDataManager::fromApp();
            $res = $dm->importStorePackage((string)$up['tmp_name'], (string)($up['name'] ?? ''), $mode, true);
            Settings::clearCache();
            $c = $res['imported'] ?? [];
            Security::auditLog('admin_store_data_imported', ['mode' => $mode, 'imported' => $c]);
            $_SESSION['flash_success'] = sprintf(
                'Importación completada (%s): %s categorías, %s productos, %s variantes, %s clientes, %s pedidos y %s reseñas. Tu cuenta de administrador se mantuvo intacta.',
                $mode === 'merge' ? 'modo combinar' : 'modo reemplazar',
                number_format((int)($c['categories'] ?? 0)),
                number_format((int)($c['products'] ?? 0)),
                number_format((int)($c['variants'] ?? 0)),
                number_format((int)($c['customers'] ?? 0)),
                number_format((int)($c['orders'] ?? 0)),
                number_format((int)($c['reviews'] ?? 0))
            );
        } catch (\Throwable $e) {
            $_SESSION['flash_error'] = 'Error al importar el paquete: ' . $e->getMessage();
        }
        header('Location: ' . $baseUrl . '/admin/settings?tab=data');
        exit;
    }

    public function dataToolsClear(): void {
        $baseUrl = defined('APP_URL') ? APP_URL : '';
        try {
            $dm = DemoDataManager::fromApp();
            $dm->clearStoreData(false);
            Settings::clearCache();
            Security::auditLog('admin_store_data_cleared', []);
            $_SESSION['flash_success'] = 'Todos los datos comerciales (productos, variantes, categorías, clientes, pedidos, cupones, reseñas y Kardex) fueron vaciados. Tu cuenta de administrador, temas, plugins y ajustes se conservaron.';
        } catch (\Throwable $e) {
            $_SESSION['flash_error'] = 'No se pudieron limpiar los datos: ' . $e->getMessage();
        }
        header('Location: ' . $baseUrl . '/admin/settings?tab=data');
        exit;
    }

    public function settingsSave(): void {
        $defaults = Settings::defaults();
        $boolKeys = [
            'tax_included',
            'enable_payment_cod',
            'enable_payment_bank',
            'reviews_auto_approve',
            'inventory_low_stock_notification',
            'allow_backorder',
            'announcement_enabled',
            'whatsapp_widget_enabled',
            'maintenance_mode',
        ];
        $floatKeys = [
            'tax_rate',
            'shipping_flat_rate',
            'shipping_free_threshold',
            'order_min_amount',
        ];

        $toSave = [];
        foreach ($defaults as $key => $defaultVal) {
            if (in_array($key, $boolKeys, true)) {
                $toSave[$key] = !empty($_POST[$key]) && $_POST[$key] !== '0' ? '1' : '0';
                continue;
            }

            if (!array_key_exists($key, $_POST)) {
                continue;
            }

            $raw = trim((string)$_POST[$key]);

            if (in_array($key, $floatKeys, true)) {
                $num = is_numeric($raw) ? max(0.0, (float)$raw) : (float)$defaultVal;
                if ($key === 'tax_rate') {
                    $num = min(100.0, $num);
                }
                $toSave[$key] = rtrim(rtrim(number_format($num, 2, '.', ''), '0'), '.') ?: '0';
            } elseif ($key === 'inventory_low_stock_limit' || $key === 'reviews_window_days') {
                $toSave[$key] = (string)max(0, (int)$raw);
            } elseif ($key === 'order_prefix') {
                $clean = preg_replace('/[^A-Za-z0-9#\-_]/', '', $raw);
                $toSave[$key] = $clean !== '' ? substr($clean, 0, 12) : '#ORD-';
            } elseif ($key === 'store_currency') {
                $clean = strtoupper(preg_replace('/[^A-Za-z]/', '', $raw));
                $toSave[$key] = $clean !== '' ? substr($clean, 0, 5) : 'USD';
            } elseif ($key === 'store_currency_symbol') {
                $toSave[$key] = $raw !== '' ? mb_substr($raw, 0, 6) : '$';
            } elseif ($key === 'store_industry') {
                $allowedIndustries = ['fashion', 'electronics', 'food', 'general'];
                $toSave[$key] = in_array($raw, $allowedIndustries, true) ? $raw : 'general';
            } elseif ($key === 'announcement_bg') {
                $toSave[$key] = preg_match('/^#[0-9A-Fa-f]{6}$/', $raw) ? $raw : '#008060';
            } elseif (in_array($key, ['social_instagram', 'social_facebook', 'social_tiktok'], true)) {
                if ($raw === '') {
                    $toSave[$key] = '';
                } elseif (preg_match('#^https?://#i', $raw) && filter_var($raw, FILTER_VALIDATE_URL)) {
                    $toSave[$key] = $raw;
                } else {
                    $_SESSION['flash_error'] = 'Las URLs de redes sociales deben iniciar con https:// o http://.';
                    $toSave[$key] = '';
                }
            } else {
                $toSave[$key] = $raw;
            }
        }

        // Salvaguarda: asegurar al menos 1 método de pago si no hay plugin de pasarela activo
        $notice = '';
        $hasPaymentPlugin = false;
        try {
            $pg = Database::fetch("SELECT id FROM " . Database::table('plugins') . " WHERE slug = 'payment-gateway' AND is_active = 1");
            $hasPaymentPlugin = !empty($pg);
        } catch (Exception $e) {}

        if (($toSave['enable_payment_cod'] ?? '0') === '0'
            && ($toSave['enable_payment_bank'] ?? '0') === '0'
            && !$hasPaymentPlugin) {
            $toSave['enable_payment_cod'] = '1';
            $notice = ' Se mantuvo activo Pago Contra Entrega porque no hay otra pasarela habilitada.';
        }

        Settings::saveMany($toSave);

        $_SESSION['flash_success'] = "Configuración guardada correctamente." . $notice;
        header('Location: ' . (defined('APP_URL') ? APP_URL : '') . '/admin/settings');
        exit;
    }

    // ==========================================
    // MÓDULO DE GESTIÓN DE CLIENTES
    // ==========================================
    public function customers(): void {
        $uTable = Database::table('users');
        $oTable = Database::table('orders');

        // Sincronización acotada y barata: solo actúa si existen pedidos huésped sin customer_id
        try {
            $hasUnlinked = Database::fetch("SELECT id FROM {$oTable} WHERE customer_id IS NULL LIMIT 1");
            if ($hasUnlinked) {
                $unlinkedOrders = Database::fetchAll("
                    SELECT o.customer_email, MAX(o.customer_name) AS customer_name, MAX(o.customer_phone) AS customer_phone, MAX(o.shipping_address) AS shipping_address, MIN(o.created_at) AS created_at
                    FROM {$oTable} o
                    LEFT JOIN {$uTable} u ON u.email = o.customer_email
                    WHERE o.customer_id IS NULL AND o.customer_email != '' AND u.id IS NULL
                    GROUP BY o.customer_email
                    LIMIT 200
                ");
                foreach ($unlinkedOrders as $uo) {
                    Database::query(
                        "INSERT IGNORE INTO {$uTable} (name, email, password, phone, address, role, is_active, created_at) VALUES (?, ?, '', ?, ?, 'customer', 1, ?)",
                        [$uo['customer_name'], $uo['customer_email'], $uo['customer_phone'], $uo['shipping_address'], $uo['created_at']]
                    );
                }
                Database::query("
                    UPDATE {$oTable} o
                    INNER JOIN {$uTable} u ON o.customer_email = u.email
                    SET o.customer_id = u.id
                    WHERE o.customer_id IS NULL
                ");
            }
        } catch (\Throwable $e) {
            // Continuar si la BD aún no cuenta con alguna tabla
        }

        $search = trim($_GET['q'] ?? '');
        $statusFilter = $_GET['status'] ?? '';
        $page = max(1, (int)($_GET['page'] ?? 1));
        $perPage = 25;

        $whereSql = " WHERE u.role = 'customer'";
        $params = [];

        if (!empty($search)) {
            $whereSql .= " AND (u.name LIKE ? OR u.email LIKE ? OR u.phone LIKE ?)";
            $params[] = "%{$search}%";
            $params[] = "%{$search}%";
            $params[] = "%{$search}%";
        }

        if ($statusFilter === 'active') {
            $whereSql .= " AND u.is_active = 1";
        } elseif ($statusFilter === 'disabled') {
            $whereSql .= " AND u.is_active = 0";
        }

        $totalFiltered = (int)(Database::fetch("SELECT COUNT(*) AS cnt FROM {$uTable} u" . $whereSql, $params)['cnt'] ?? 0);
        $totalPages = max(1, (int)ceil($totalFiltered / $perPage));
        $page = min($page, $totalPages);
        $offset = ($page - 1) * $perPage;

        $customers = Database::fetchAll(
            "SELECT u.id, u.name, u.email, u.phone, u.address, u.is_active, u.created_at
             FROM {$uTable} u"
            . $whereSql
            . " ORDER BY u.id DESC LIMIT {$perPage} OFFSET {$offset}",
            $params
        );

        // Agregar pedidos y gasto total SOLO para los clientes de la página actual (evita JOIN masivo 25k x 150k)
        $statsByCust = [];
        if (!empty($customers)) {
            $cIds = array_map(static fn($c) => (int)$c['id'], $customers);
            $ph = implode(',', array_fill(0, count($cIds), '?'));
            $oStats = Database::fetchAll("
                SELECT
                    customer_id,
                    COUNT(*) AS total_orders,
                    COALESCE(SUM(CASE WHEN status NOT IN ('cancelled', 'returned') THEN total ELSE 0 END), 0) AS total_spent,
                    MAX(created_at) AS last_order_date
                FROM {$oTable}
                WHERE customer_id IN ({$ph})
                GROUP BY customer_id
            ", $cIds);
            foreach ($oStats as $os) {
                $statsByCust[(int)$os['customer_id']] = $os;
            }
        }
        foreach ($customers as &$cust) {
            $st = $statsByCust[(int)$cust['id']] ?? null;
            $cust['total_orders'] = (int)($st['total_orders'] ?? 0);
            $cust['total_spent'] = (float)($st['total_spent'] ?? 0);
            $cust['last_order_date'] = $st['last_order_date'] ?? null;
        }
        unset($cust);

        $currency = Settings::get('store_currency_symbol', '$');
        $roleStats = Database::fetchAll("SELECT is_active, COUNT(*) AS cnt FROM {$uTable} WHERE role = 'customer' GROUP BY is_active");
        $totalActive = 0;
        $totalDisabled = 0;
        foreach ($roleStats as $rs) {
            if (!empty($rs['is_active'])) {
                $totalActive += (int)$rs['cnt'];
            } else {
                $totalDisabled += (int)$rs['cnt'];
            }
        }

        $globalStats = Database::fetch("
            SELECT
                COUNT(*) AS total_orders,
                COALESCE(SUM(CASE WHEN status NOT IN ('cancelled', 'returned') THEN total ELSE 0 END), 0) AS total_spent
            FROM {$oTable}
        ");

        $this->render('customers/index', [
            'customers' => $customers,
            'search' => $search,
            'statusFilter' => $statusFilter,
            'totalActive' => $totalActive,
            'totalDisabled' => $totalDisabled,
            'totalCustomers' => $totalActive + $totalDisabled,
            'totalOrdersSum' => (int)($globalStats['total_orders'] ?? 0),
            'totalSpentSum' => (float)($globalStats['total_spent'] ?? 0),
            'currency' => $currency,
            'pageTitle' => 'Gestión de Clientes',
            'pagination' => [
                'page' => $page,
                'per_page' => $perPage,
                'total' => $totalFiltered,
                'total_pages' => $totalPages,
                'param' => 'page',
            ],
        ]);
    }

    public function customerStore(): void {
        $name = trim($_POST['name'] ?? '');
        $email = trim($_POST['email'] ?? '');
        $phone = trim($_POST['phone'] ?? '');
        $address = trim($_POST['address'] ?? '');
        $password = $_POST['password'] ?? '';

        if (empty($name) || empty($email) || !filter_var($email, FILTER_VALIDATE_EMAIL)) {
            $_SESSION['flash_error'] = "Ingresa un nombre completo y un correo electrónico válido.";
            header('Location: ' . (defined('APP_URL') ? APP_URL : '') . '/admin/customers');
            exit;
        }

        $existing = Database::fetch("SELECT id FROM " . Database::table('users') . " WHERE email = ?", [$email]);
        if ($existing) {
            $_SESSION['flash_error'] = "Ya existe una cuenta registrada con el correo '{$email}'.";
            header('Location: ' . (defined('APP_URL') ? APP_URL : '') . '/admin/customers');
            exit;
        }

        $hashed = !empty($password) ? password_hash($password, PASSWORD_DEFAULT) : '';
        Database::insert('users', [
            'name' => $name,
            'email' => $email,
            'password' => $hashed,
            'phone' => $phone !== '' ? $phone : null,
            'address' => $address !== '' ? $address : null,
            'role' => 'customer',
            'is_active' => 1
        ]);

        $_SESSION['flash_success'] = "Cliente '{$name}' registrado correctamente.";
        header('Location: ' . (defined('APP_URL') ? APP_URL : '') . '/admin/customers');
        exit;
    }

    public function customerView(string $id): void {
        $custId = (int)$id;
        $customer = Database::fetch("SELECT * FROM " . Database::table('users') . " WHERE id = ? AND role = 'customer'", [$custId]);
        if (!$customer) {
            $_SESSION['flash_error'] = "Cliente no encontrado.";
            header('Location: ' . (defined('APP_URL') ? APP_URL : '') . '/admin/customers');
            exit;
        }

        // Historial de pedidos
        $orders = Database::fetchAll("
            SELECT * FROM " . Database::table('orders') . "
            WHERE customer_id = ? OR (customer_id IS NULL AND customer_email = ?)
            ORDER BY id DESC
        ", [$customer['id'], $customer['email']]);

        // Reseñas hechas por el cliente
        $reviews = Database::fetchAll("
            SELECT r.*, p.name as product_name, p.slug as product_slug
            FROM " . Database::table('reviews') . " r
            INNER JOIN " . Database::table('products') . " p ON r.product_id = p.id
            WHERE r.customer_id = ? OR (r.customer_id IS NULL AND r.customer_email = ?)
            ORDER BY r.id DESC
        ", [$customer['id'], $customer['email']]);

        $totalSpent = 0.0;
        foreach ($orders as $ordRow) {
            if (!in_array((string)($ordRow['status'] ?? ''), ['cancelled', 'returned'], true)) {
                $totalSpent += (float)($ordRow['total'] ?? 0);
            }
        }
        $currency = Database::fetch("SELECT setting_value FROM " . Database::table('settings') . " WHERE setting_key = 'store_currency_symbol'")['setting_value'] ?? '$';

        $this->render('customers/view', [
            'customer' => $customer,
            'orders' => $orders,
            'reviews' => $reviews,
            'totalSpent' => $totalSpent,
            'currency' => $currency,
            'pageTitle' => 'Detalle del Cliente — ' . $customer['name']
        ]);
    }

    public function customerUpdate(string $id): void {
        $custId = (int)$id;
        $customer = Database::fetch("SELECT * FROM " . Database::table('users') . " WHERE id = ? AND role = 'customer'", [$custId]);
        if (!$customer) {
            $_SESSION['flash_error'] = "El cliente no existe.";
            header('Location: ' . (defined('APP_URL') ? APP_URL : '') . '/admin/customers');
            exit;
        }

        $name = trim($_POST['name'] ?? '');
        $email = trim($_POST['email'] ?? '');
        $phone = trim($_POST['phone'] ?? '');
        $address = trim($_POST['address'] ?? '');
        $isActive = isset($_POST['is_active']) ? ((int)$_POST['is_active'] ? 1 : 0) : (int)($customer['is_active'] ?? 1);

        if (empty($name) || empty($email) || !filter_var($email, FILTER_VALIDATE_EMAIL)) {
            $_SESSION['flash_error'] = "El nombre y un correo electrónico válido son obligatorios.";
            header('Location: ' . (defined('APP_URL') ? APP_URL : '') . '/admin/customers/view/' . $custId);
            exit;
        }

        $duplicate = Database::fetch("SELECT id FROM " . Database::table('users') . " WHERE email = ? AND id != ?", [$email, $custId]);
        if ($duplicate) {
            $_SESSION['flash_error'] = "El correo '{$email}' ya está en uso por otro usuario.";
            header('Location: ' . (defined('APP_URL') ? APP_URL : '') . '/admin/customers/view/' . $custId);
            exit;
        }

        $oldEmail = $customer['email'];
        Database::update('users', [
            'name' => $name,
            'email' => $email,
            'phone' => $phone !== '' ? $phone : null,
            'address' => $address !== '' ? $address : null,
            'is_active' => $isActive
        ], "id = :id", ['id' => $custId]);

        // Mantener sincronizados pedidos y reseñas si se actualizó el correo
        if (strcasecmp($oldEmail, $email) !== 0) {
            Database::query("UPDATE " . Database::table('orders') . " SET customer_email = ? WHERE customer_id = ? OR customer_email = ?", [$email, $custId, $oldEmail]);
            Database::query("UPDATE " . Database::table('reviews') . " SET customer_email = ? WHERE customer_email = ?", [$email, $oldEmail]);
        }

        $_SESSION['flash_success'] = "Información del cliente '{$name}' actualizada correctamente.";
        header('Location: ' . (defined('APP_URL') ? APP_URL : '') . '/admin/customers/view/' . $custId);
        exit;
    }

    public function customerToggle(string $id): void {
        $custId = (int)$id;
        $customer = Database::fetch("SELECT id, name, is_active FROM " . Database::table('users') . " WHERE id = ? AND role = 'customer'", [$custId]);
        if ($customer) {
            $newStatus = !empty($customer['is_active']) ? 0 : 1;
            Database::update('users', ['is_active' => $newStatus], "id = :id", ['id' => $custId]);
            $_SESSION['flash_success'] = $newStatus
                ? "Cliente '{$customer['name']}' reactivado. Puede volver a iniciar sesión y comprar."
                : "Cliente '{$customer['name']}' deshabilitado (borrado lógico). Su acceso web fue bloqueado manteniendo intacto su historial de pedidos.";
        }

        $redirectTo = (($_POST['redirect'] ?? ($_GET['redirect'] ?? '')) === 'view') ? '/admin/customers/view/' . $custId : '/admin/customers';
        header('Location: ' . (defined('APP_URL') ? APP_URL : '') . $redirectTo);
        exit;
    }

    public function customerDelete(string $id): void {
        $custId = (int)$id;
        $customer = Database::fetch("SELECT id, name FROM " . Database::table('users') . " WHERE id = ? AND role = 'customer'", [$custId]);
        if ($customer) {
            Database::update('users', ['is_active' => 0], "id = :id", ['id' => $custId]);
            $_SESSION['flash_success'] = "Cliente '{$customer['name']}' deshabilitado (borrado lógico). Sus compras y reseñas históricas permanecen seguras.";
        }
        header('Location: ' . (defined('APP_URL') ? APP_URL : '') . '/admin/customers');
        exit;
    }

    // ==========================================
    // PÁGINAS LEGALES CMS & NEWSLETTER
    // ==========================================
    public function pages(): void {
        \ShopCMS\Core\ContentManager::ensureSchema();
        $pages = \ShopCMS\Core\ContentManager::getAllPages();
        $subPage = max(1, (int)($_GET['sub_page'] ?? 1));
        $subData = \ShopCMS\Core\ContentManager::getSubscribersPaginated($subPage, 25);
        $editingPage = null;
        if (!empty($_GET['edit'])) {
            $editingPage = Database::fetch("SELECT * FROM " . Database::table('pages') . " WHERE id = ?", [(int)$_GET['edit']]);
        }

        $this->render('pages/index', [
            'pageTitle' => 'Páginas Legales y Boletín',
            'pages' => $pages,
            'subscribers' => $subData['items'],
            'subscribersTotal' => $subData['total'],
            'subscribersPagination' => [
                'page' => $subData['page'],
                'per_page' => $subData['per_page'],
                'total' => $subData['total'],
                'total_pages' => $subData['total_pages'],
                'param' => 'sub_page',
            ],
            'editingPage' => $editingPage,
        ]);
    }

    public function pageStore(): void {
        \ShopCMS\Core\ContentManager::ensureSchema();
        $title = trim($_POST['title'] ?? '');
        $rawSlug = trim($_POST['slug'] ?? '');
        $content = trim($_POST['content'] ?? '');
        $isPublished = !empty($_POST['is_published']) ? 1 : 0;
        $showInFooter = !empty($_POST['show_in_footer']) ? 1 : 0;

        if ($title === '' || $content === '') {
            $_SESSION['flash_error'] = 'El título y contenido de la página son obligatorios.';
            header('Location: ' . (defined('APP_URL') ? APP_URL : '') . '/admin/pages');
            exit;
        }

        $slug = \ShopCMS\Core\ContentManager::slugify($rawSlug !== '' ? $rawSlug : $title);
        $dup = Database::fetch("SELECT id FROM " . Database::table('pages') . " WHERE slug = ?", [$slug]);
        if ($dup) {
            $slug .= '-' . substr(uniqid(), -4);
        }

        Database::insert('pages', [
            'title' => $title,
            'slug' => $slug,
            'content' => $content,
            'is_published' => $isPublished,
            'show_in_footer' => $showInFooter,
        ]);

        $_SESSION['flash_success'] = "Página '{$title}' publicada en /page/{$slug}.";
        header('Location: ' . (defined('APP_URL') ? APP_URL : '') . '/admin/pages');
        exit;
    }

    public function pageUpdate(string $id): void {
        \ShopCMS\Core\ContentManager::ensureSchema();
        $pageId = (int)$id;
        $existing = Database::fetch("SELECT * FROM " . Database::table('pages') . " WHERE id = ?", [$pageId]);
        if (!$existing) {
            $_SESSION['flash_error'] = 'Página no encontrada.';
            header('Location: ' . (defined('APP_URL') ? APP_URL : '') . '/admin/pages');
            exit;
        }

        $title = trim($_POST['title'] ?? '');
        $rawSlug = trim($_POST['slug'] ?? '');
        $content = trim($_POST['content'] ?? '');
        $isPublished = !empty($_POST['is_published']) ? 1 : 0;
        $showInFooter = !empty($_POST['show_in_footer']) ? 1 : 0;

        if ($title === '' || $content === '') {
            $_SESSION['flash_error'] = 'El título y contenido son obligatorios.';
            header('Location: ' . (defined('APP_URL') ? APP_URL : '') . '/admin/pages?edit=' . $pageId);
            exit;
        }

        $slug = \ShopCMS\Core\ContentManager::slugify($rawSlug !== '' ? $rawSlug : $title);
        $dup = Database::fetch("SELECT id FROM " . Database::table('pages') . " WHERE slug = ? AND id != ?", [$slug, $pageId]);
        if ($dup) {
            $slug .= '-' . $pageId;
        }

        Database::update('pages', [
            'title' => $title,
            'slug' => $slug,
            'content' => $content,
            'is_published' => $isPublished,
            'show_in_footer' => $showInFooter,
        ], 'id = :id', ['id' => $pageId]);

        $_SESSION['flash_success'] = "Página '{$title}' actualizada correctamente.";
        header('Location: ' . (defined('APP_URL') ? APP_URL : '') . '/admin/pages');
        exit;
    }

    public function pageDelete(string $id): void {
        \ShopCMS\Core\ContentManager::ensureSchema();
        Database::delete('pages', 'id = ?', [(int)$id]);
        $_SESSION['flash_success'] = 'Página eliminada correctamente.';
        header('Location: ' . (defined('APP_URL') ? APP_URL : '') . '/admin/pages');
        exit;
    }

    public function pageSeedLegal(): void {
        $storeName = Settings::get('store_name', 'Nuestra Tienda');
        $created = \ShopCMS\Core\ContentManager::seedRecommendedLegalPages($storeName);
        $_SESSION['flash_success'] = $created > 0
            ? "Se generaron {$created} páginas legales recomendadas y ya aparecen en el footer."
            : 'Todas las plantillas legales recomendadas ya estaban creadas.';
        header('Location: ' . (defined('APP_URL') ? APP_URL : '') . '/admin/pages');
        exit;
    }

    public function newsletterExport(): void {
        $subscribers = \ShopCMS\Core\ContentManager::getSubscribers();
        header('Content-Type: text/csv; charset=utf-8');
        header('Content-Disposition: attachment; filename="suscriptores-newsletter-' . date('Ymd-His') . '.csv"');
        echo "\xEF\xBB\xBF";
        $out = fopen('php://output', 'w');
        fputcsv($out, ['ID', 'Email', 'Origen', 'Estado', 'Fecha Registro']);
        foreach ($subscribers as $s) {
            fputcsv($out, [
                Security::sanitizeCsvCell($s['id']),
                Security::sanitizeCsvCell($s['email']),
                Security::sanitizeCsvCell($s['source'] ?? 'footer'),
                Security::sanitizeCsvCell($s['status'] ?? 'active'),
                Security::sanitizeCsvCell($s['created_at'] ?? ''),
            ]);
        }
        fclose($out);
        exit;
    }

    public function newsletterDelete(string $id): void {
        \ShopCMS\Core\ContentManager::ensureSchema();
        Database::delete('newsletter_subscribers', 'id = ?', [(int)$id]);
        $_SESSION['flash_success'] = 'Suscriptor eliminado del boletín.';
        header('Location: ' . (defined('APP_URL') ? APP_URL : '') . '/admin/pages');
        exit;
    }
}

