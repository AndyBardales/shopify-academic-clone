<?php
namespace ShopCMS\Core;

use PDO;
use ZipArchive;
use Exception;

/**
 * Gestor de datos de demostración (Tienda de Ropa), exportación portátil (.ZIP/.JSON),
 * importación segura (sin SQL crudo) y limpieza de datos comerciales preservando cuentas Admin.
 */
class DemoDataManager {
    public const EXPORT_SCHEMA = 'shopcms-store-export/1.0';
    public const DEFAULT_IMAGE = 'assets/images/default-product.webp';
    public const ORDER_BATCH_SIZE = 1500;
    public const MAX_IMPORT_FILE_BYTES = 52428800; // 50 MB
    public const MAX_IMPORT_JSON_BYTES = 83886080; // 80 MB descomprimido

    private PDO $pdo;
    private string $prefix;

    public function __construct(PDO $pdo, string $prefix = 'shop_') {
        $this->pdo = $pdo;
        $cleanPrefix = preg_replace('/[^a-zA-Z0-9_]/', '', $prefix);
        $this->prefix = $cleanPrefix !== '' ? $cleanPrefix : 'shop_';
    }

    public static function fromApp(): self {
        $prefix = defined('DB_PREFIX') ? (string)DB_PREFIX : 'shop_';
        return new self(Database::getInstance(), $prefix);
    }

    private function t(string $table): string {
        return "`{$this->prefix}{$table}`";
    }

    /**
     * Presets disponibles de generación masiva para Tienda de Ropa.
     */
    public static function presets(): array {
        return [
            'small' => [
                'key' => 'small',
                'label' => 'Demo Rápido (Tienda de Ropa)',
                'badge' => 'Rápido · ~2 seg',
                'approx_rows' => '~7,700 registros',
                'description' => 'Ideal para pruebas ágiles: catálogo completo de moda con variantes, clientes, pedidos e historial.',
                'products' => 150,
                'customers' => 300,
                'coupons' => 15,
                'orders' => 1000,
                'reviews' => 400,
                'kardex' => 400,
                'subscribers' => 200,
            ],
            'medium' => [
                'key' => 'medium',
                'label' => 'Exposición Recomendada (Tienda de Ropa)',
                'badge' => 'Recomendado · ~6 seg',
                'approx_rows' => '~45,000 registros',
                'description' => 'Equilibrio ideal para exponer gráficas ricas, paginación real, inventario y filtros instantáneos.',
                'products' => 500,
                'customers' => 2000,
                'coupons' => 30,
                'orders' => 6000,
                'reviews' => 2500,
                'kardex' => 2500,
                'subscribers' => 1000,
            ],
            'large' => [
                'key' => 'large',
                'label' => 'Alto Volumen / Estrés (Tienda de Ropa)',
                'badge' => 'Alto volumen · ~18 seg',
                'approx_rows' => '~145,000 registros',
                'description' => 'Demuestra la optimización con 24 índices compuestos bajo decenas de miles de pedidos y reseñas.',
                'products' => 1200,
                'customers' => 6000,
                'coupons' => 60,
                'orders' => 20000,
                'reviews' => 8000,
                'kardex' => 8000,
                'subscribers' => 3000,
            ],
        ];
    }

    public static function getPreset(string $scale): array {
        $presets = self::presets();
        return $presets[$scale] ?? $presets['medium'];
    }

    /**
     * Semilla mínima de sistema para instalaciones limpias (Tienda Vacía):
     * Solo ajustes, 4 temas, 6 plugins base y 4 páginas legales. Cero datos comerciales.
     */
    public function seedEssentialSystem(string $storeName, string $storeEmail, string $currency = 'PEN', string $currencySymbol = 'S/', string $industry = 'fashion'): void {
        $settings = [
            'store_name' => $storeName,
            'store_email' => $storeEmail,
            'store_currency' => $currency,
            'store_currency_symbol' => $currencySymbol,
            'active_theme' => 'minimal-shop',
            'inventory_low_stock_notification' => '1',
            'inventory_low_stock_limit' => '5',
            'store_industry' => $industry,
            'store_tagline' => $industry === 'fashion'
                ? 'Moda contemporánea, prendas esenciales y estilo para cada temporada'
                : 'Tu tienda virtual de confianza',
            'tax_rate' => '0',
            'tax_included' => '1',
            'shipping_flat_rate' => '0',
            'shipping_free_threshold' => '0',
            'shipping_estimated_days' => '2 a 4 días hábiles',
            'enable_payment_cod' => '0',
            'enable_payment_bank' => '0',
            'order_min_amount' => '0',
            'order_prefix' => '#ORD-',
            'reviews_auto_approve' => '1',
            'reviews_window_days' => '90',
            'allow_backorder' => '0',
            'announcement_enabled' => '0',
            'announcement_text' => 'Envíos a todo el país con seguimiento en vivo de tu pedido.',
            'announcement_bg' => '#008060',
            'whatsapp_widget_enabled' => '0',
            'maintenance_mode' => '0',
            'maintenance_message' => 'Estamos realizando mejoras en nuestra tienda para atenderte mejor. Volvemos en breve.',
            'site_logo' => '',
            'installed_version' => '1.0.0',
            'schema_soft_delete_v6' => '1',
            'schema_perf_indexes_v1' => '1',
            'schema_perf_indexes_v2' => '1',
            'schema_content_v1' => '1',
        ];

        $setStmt = $this->pdo->prepare(
            "INSERT INTO {$this->t('settings')} (`setting_key`, `setting_value`) VALUES (?, ?)
             ON DUPLICATE KEY UPDATE `setting_value` = VALUES(`setting_value`)"
        );
        foreach ($settings as $k => $v) {
            $setStmt->execute([$k, (string)$v]);
        }

        $themes = [
            ['minimal-shop', 'Minimal Shop', '1.0.0', 'Blanco limpio con enfoque centrado en productos y diseño Shopify.', 'ShopCMS Team', 1],
            ['fashion', 'Fashion', '1.0.0', 'Imágenes grandes de pantalla completa, estilo editorial de alta costura.', 'ShopCMS Team', 0],
            ['electronics', 'Electronics', '1.0.0', 'Grilla densa con filtros laterales y especificaciones técnicas.', 'ShopCMS Team', 0],
            ['food-market', 'Food & Market', '1.0.0', 'Cálido con categorías destacadas en tarjetas visuales para alimentos.', 'ShopCMS Team', 0],
        ];
        $themeStmt = $this->pdo->prepare(
            "INSERT IGNORE INTO {$this->t('themes')} (`slug`, `name`, `version`, `description`, `author`, `is_active`) VALUES (?, ?, ?, ?, ?, ?)"
        );
        foreach ($themes as $th) {
            $themeStmt->execute($th);
        }

        $plugins = [
            ['payment-gateway', 'Payment Gateway (Culqi & PayPal)', '1.0.0', 'Integración de pasarela de pago para aceptar tarjetas vía Culqi y PayPal.', 'Grupo 4 - ShopCMS Team', 1],
            ['wishlist', 'Wishlist - Lista de Deseos', '1.0.0', 'Añade botón para guardar favoritos y compartir lista.', 'Grupo 4 - ShopCMS Team', 1],
            ['product-comparator', 'Product Comparator', '1.0.0', 'Comparador interactivo de especificaciones de hasta 4 productos.', 'Grupo 4 - ShopCMS Team', 1],
            ['stock-notifier', 'Stock Notifier', '1.0.0', 'Alerta email cuando hay reposición de stock en productos agotados.', 'Grupo 4 - ShopCMS Team', 1],
            ['related-products', 'Related Products (Upsell & Cross-sell)', '1.0.0', 'Recomendaciones automáticas de productos para venta cruzada.', 'Grupo 4 - ShopCMS Team', 1],
            ['invoice-generator', 'Invoice Generator', '1.0.0', 'Factura electrónica comercial imprimible con desglose de impuestos.', 'Grupo 4 - ShopCMS Team', 1],
        ];
        $pluginStmt = $this->pdo->prepare(
            "INSERT IGNORE INTO {$this->t('plugins')} (`slug`, `name`, `version`, `description`, `author`, `is_active`) VALUES (?, ?, ?, ?, ?, ?)"
        );
        foreach ($plugins as $pl) {
            $pluginStmt->execute($pl);
        }

        $this->ensureLegalPages($storeName);
    }

    /**
     * Inserta las 4 páginas legales/informativas base si aún no existen.
     */
    public function ensureLegalPages(string $storeName): int {
        $safeStore = trim($storeName) !== '' ? trim($storeName) : 'Nuestra Tienda';
        $templates = [
            [
                'title' => 'Términos y Condiciones',
                'slug' => 'terminos-y-condiciones',
                'content' => "Bienvenido a {$safeStore}. Al acceder y realizar compras en nuestra tienda virtual, aceptas los siguientes términos de uso:\n\n1. Precios y Disponibilidad: Todos los precios mostrados incluyen los impuestos aplicables según la configuración de la tienda y están sujetos a disponibilidad real de inventario.\n\n2. Pedidos y Pagos: Cada pedido genera un número único de seguimiento. Los pagos pueden realizarse a través de los métodos habilitados en el checkout.\n\n3. Modificaciones: {$safeStore} se reserva el derecho de actualizar estas condiciones en cualquier momento.",
            ],
            [
                'title' => 'Política de Privacidad',
                'slug' => 'politica-de-privacidad',
                'content' => "En {$safeStore} protegemos tus datos personales conforme a buenas prácticas de comercio electrónico.\n\n1. Datos recopilados: Nombre, correo electrónico, teléfono y dirección de envío únicamente para gestionar tus pedidos, soporte y comunicaciones autorizadas.\n\n2. Seguridad: Las contraseñas se almacenan cifradas mediante algoritmos seguros y nunca compartimos ni vendemos tus datos a terceros.",
            ],
            [
                'title' => 'Política de Envíos y Devoluciones',
                'slug' => 'envios-y-devoluciones',
                'content' => "1. Tiempos de Despacho: Los pedidos confirmados se preparan y despachan dentro del plazo estimado indicado en el checkout.\n\n2. Seguimiento: Desde la sección Mi Cuenta puedes consultar en tiempo real cada cambio de estado de tu paquete.\n\n3. Cambios de Talla y Devoluciones: Puedes solicitar cambios de talla o devoluciones dentro de los 7 días calendario posteriores a la entrega siempre que la prenda conserve sus etiquetas originales.",
            ],
            [
                'title' => 'Sobre Nosotros',
                'slug' => 'sobre-nosotros',
                'content' => "{$safeStore} es una tienda de moda comprometida con ofrecer prendas seleccionadas de excelente confección, tallas inclusivas, atención cercana y una experiencia de compra rápida y segura.",
            ],
        ];

        $checkStmt = $this->pdo->prepare("SELECT id FROM {$this->t('pages')} WHERE slug = ? LIMIT 1");
        $insStmt = $this->pdo->prepare(
            "INSERT INTO {$this->t('pages')} (`title`, `slug`, `content`, `is_published`, `show_in_footer`) VALUES (?, ?, ?, 1, 1)"
        );
        $inserted = 0;
        foreach ($templates as $tpl) {
            $checkStmt->execute([$tpl['slug']]);
            if (!$checkStmt->fetchColumn()) {
                $insStmt->execute([$tpl['title'], $tpl['slug'], $tpl['content']]);
                $inserted++;
            }
        }
        return $inserted;
    }

    /**
     * Devuelve conteos rápidos actuales de las tablas principales para el panel Admin.
     */
    public function getStoreStats(): array {
        $map = [
            'categories' => "SELECT COUNT(*) FROM {$this->t('categories')}",
            'products' => "SELECT COUNT(*) FROM {$this->t('products')}",
            'variants' => "SELECT COUNT(*) FROM {$this->t('product_variants')}",
            'customers' => "SELECT COUNT(*) FROM {$this->t('users')} WHERE role = 'customer'",
            'orders' => "SELECT COUNT(*) FROM {$this->t('orders')}",
            'order_items' => "SELECT COUNT(*) FROM {$this->t('order_items')}",
            'coupons' => "SELECT COUNT(*) FROM {$this->t('coupons')}",
            'reviews' => "SELECT COUNT(*) FROM {$this->t('reviews')}",
            'kardex' => "SELECT COUNT(*) FROM {$this->t('inventory_movements')}",
            'subscribers' => "SELECT COUNT(*) FROM {$this->t('newsletter_subscribers')}",
            'pages' => "SELECT COUNT(*) FROM {$this->t('pages')}",
        ];
        $stats = [];
        $total = 0;
        foreach ($map as $key => $sql) {
            try {
                $cnt = (int)$this->pdo->query($sql)->fetchColumn();
            } catch (\Throwable $e) {
                $cnt = 0;
            }
            $stats[$key] = $cnt;
            $total += $cnt;
        }
        $stats['total_rows'] = $total;
        return $stats;
    }

    /**
     * Limpia todos los datos comerciales/operativos de la tienda conservando:
     * - Cuentas de administrador (role = 'admin')
     * - Temas, plugins y ajustes principales
     * - Todos los índices de rendimiento
     */
    public function clearStoreData(bool $clearPages = false): array {
        $tablesToTruncate = [
            'order_history',
            'order_items',
            'orders',
            'reviews',
            'inventory_movements',
            'variant_attribute_values',
            'product_variants',
            'product_images',
            'product_attribute_values',
            'product_attributes',
            'products',
            'categories',
            'coupons',
            'newsletter_subscribers',
            'password_resets',
        ];
        if ($clearPages) {
            $tablesToTruncate[] = 'pages';
        }

        $this->pdo->exec("SET FOREIGN_KEY_CHECKS = 0");
        try {
            foreach ($tablesToTruncate as $tbl) {
                try {
                    $this->pdo->exec("TRUNCATE TABLE {$this->t($tbl)}");
                } catch (\Throwable $e) {
                    // Ignorar si una tabla opcional aún no existe
                }
            }
            $this->pdo->exec("DELETE FROM {$this->t('users')} WHERE role != 'admin'");

            // Limpiar posibles metadatos de plugins ligados a clientes anteriores
            try {
                $this->pdo->exec(
                    "DELETE FROM {$this->t('settings')}
                     WHERE setting_key LIKE 'loyalty_user_%'
                        OR setting_key LIKE 'wishlist_user_%'
                        OR setting_key LIKE 'stock_notifier_subs%'"
                );
            } catch (\Throwable $e) {
                // Opcional
            }
        } finally {
            $this->pdo->exec("SET FOREIGN_KEY_CHECKS = 1");
        }

        return $this->getStoreStats();
    }

    /**
     * Ejecuta una etapa del generador masivo de Tienda de Ropa (diseñado para AJAX por lotes).
     * Etapas: clear -> catalog -> users_coupons -> orders_batch (repetible) -> reviews_kardex_nl -> analyze
     */
    public function runSeedStep(string $scale, string $stage, int $offset = 0, bool $clearBefore = true): array {
        @set_time_limit(120);
        @ini_set('memory_limit', '256M');

        $preset = self::getPreset($scale);
        $scaleKey = $preset['key'];
        $t0 = microtime(true);

        if ($stage === 'start' || $stage === 'clear') {
            if ($clearBefore) {
                $this->clearStoreData(false);
            }
            $storeName = $this->getSetting('store_name', 'Tienda de Moda');
            $this->ensureLegalPages($storeName);
            $this->upsertSetting('store_industry', 'fashion');
            $curTagline = $this->getSetting('store_tagline', '');
            if ($curTagline === '' || $curTagline === 'Tu tienda virtual de confianza') {
                $this->upsertSetting('store_tagline', 'Moda contemporánea, prendas esenciales y estilo para cada temporada');
            }
            return [
                'ok' => true,
                'scale' => $scaleKey,
                'stage' => 'clear',
                'next_stage' => 'catalog',
                'next_offset' => 0,
                'percent' => 10,
                'message' => 'Base preparada para el catálogo de Tienda de Ropa...',
                'elapsed_ms' => (int)round((microtime(true) - $t0) * 1000),
                'done' => false,
            ];
        }

        if ($stage === 'catalog') {
            $catResult = $this->seedFashionCatalog((int)$preset['products']);
            return [
                'ok' => true,
                'scale' => $scaleKey,
                'stage' => 'catalog',
                'next_stage' => 'users_coupons',
                'next_offset' => 0,
                'percent' => 30,
                'message' => sprintf(
                    'Catálogo de ropa creado: %d categorías, %d prendas y %d variantes (Color/Talla).',
                    $catResult['categories'],
                    $catResult['products'],
                    $catResult['variants']
                ),
                'elapsed_ms' => (int)round((microtime(true) - $t0) * 1000),
                'done' => false,
            ];
        }

        if ($stage === 'users_coupons') {
            $ucResult = $this->seedFashionCustomersAndCoupons((int)$preset['customers'], (int)$preset['coupons']);
            return [
                'ok' => true,
                'scale' => $scaleKey,
                'stage' => 'users_coupons',
                'next_stage' => 'orders_batch',
                'next_offset' => 0,
                'percent' => 45,
                'message' => sprintf(
                    'Registrados %d clientes y %d cupones promocionales de temporada.',
                    $ucResult['customers'],
                    $ucResult['coupons']
                ),
                'elapsed_ms' => (int)round((microtime(true) - $t0) * 1000),
                'done' => false,
            ];
        }

        if ($stage === 'orders_batch') {
            $totalOrders = (int)$preset['orders'];
            $offset = max(0, $offset);
            $batchCount = min(self::ORDER_BATCH_SIZE, max(0, $totalOrders - $offset));
            if ($batchCount > 0) {
                $this->seedFashionOrdersBatch($offset, $batchCount, $totalOrders);
            }
            $doneOrders = min($totalOrders, $offset + $batchCount);
            $orderPct = $totalOrders > 0 ? ($doneOrders / $totalOrders) : 1.0;
            $percent = (int)round(45 + ($orderPct * 35)); // 45% -> 80%
            $hasMore = $doneOrders < $totalOrders;

            return [
                'ok' => true,
                'scale' => $scaleKey,
                'stage' => 'orders_batch',
                'next_stage' => $hasMore ? 'orders_batch' : 'reviews_kardex_nl',
                'next_offset' => $hasMore ? $doneOrders : 0,
                'percent' => $percent,
                'message' => sprintf(
                    'Generando historial de pedidos de moda: %s / %s pedidos...',
                    number_format($doneOrders),
                    number_format($totalOrders)
                ),
                'elapsed_ms' => (int)round((microtime(true) - $t0) * 1000),
                'done' => false,
            ];
        }

        if ($stage === 'reviews_kardex_nl') {
            $aux = $this->seedFashionReviewsKardexNewsletter(
                (int)$preset['reviews'],
                (int)$preset['kardex'],
                (int)$preset['subscribers']
            );
            return [
                'ok' => true,
                'scale' => $scaleKey,
                'stage' => 'reviews_kardex_nl',
                'next_stage' => 'analyze',
                'next_offset' => 0,
                'percent' => 92,
                'message' => sprintf(
                    'Creadas %s reseñas verificadas, %s movimientos Kardex y %s suscriptores.',
                    number_format($aux['reviews']),
                    number_format($aux['kardex']),
                    number_format($aux['subscribers'])
                ),
                'elapsed_ms' => (int)round((microtime(true) - $t0) * 1000),
                'done' => false,
            ];
        }

        if ($stage === 'analyze') {
            $this->syncCouponUsageCounts();
            $this->analyzeTables();
            $stats = $this->getStoreStats();
            return [
                'ok' => true,
                'scale' => $scaleKey,
                'stage' => 'analyze',
                'next_stage' => null,
                'next_offset' => 0,
                'percent' => 100,
                'message' => sprintf(
                    'Tienda de Ropa lista con %s registros totales e índices optimizados.',
                    number_format($stats['total_rows'])
                ),
                'stats' => $stats,
                'elapsed_ms' => (int)round((microtime(true) - $t0) * 1000),
                'done' => true,
            ];
        }

        throw new Exception('Etapa de generación no válida: ' . $stage);
    }

    /**
     * Genera las 24 categorías de moda, atributos Color/Talla, N productos de ropa y sus variantes.
     */
    private function seedFashionCatalog(int $productCount): array {
        $taxonomy = self::fashionTaxonomy();

        $catIns = $this->pdo->prepare(
            "INSERT INTO {$this->t('categories')} (`name`, `slug`, `description`, `parent_id`, `image_url`, `is_active`)
             VALUES (?, ?, ?, ?, ?, 1)"
        );

        $subCatMap = []; // slug => ['id' => int, 'spec' => array]
        $catCount = 0;

        $this->pdo->beginTransaction();
        try {
            foreach ($taxonomy as $parent) {
                $catIns->execute([$parent['name'], $parent['slug'], $parent['description'], null, self::DEFAULT_IMAGE]);
                $parentId = (int)$this->pdo->lastInsertId();
                $catCount++;

                foreach ($parent['children'] as $child) {
                    $catIns->execute([$child['name'], $child['slug'], $child['description'], $parentId, self::DEFAULT_IMAGE]);
                    $childId = (int)$this->pdo->lastInsertId();
                    $catCount++;
                    $subCatMap[] = [
                        'id' => $childId,
                        'slug' => $child['slug'],
                        'sku_prefix' => $child['sku_prefix'],
                        'kind' => $child['kind'],
                        'price_min' => $child['price_min'],
                        'price_max' => $child['price_max'],
                        'garments' => $child['garments'],
                        'fabrics' => $child['fabrics'],
                    ];
                }
            }

            // Atributos Color y Talla
            $attrIns = $this->pdo->prepare("INSERT INTO {$this->t('product_attributes')} (`name`, `slug`) VALUES (?, ?)");
            $attrIns->execute(['Color', 'color']);
            $colorAttrId = (int)$this->pdo->lastInsertId();
            $attrIns->execute(['Talla', 'talla']);
            $sizeAttrId = (int)$this->pdo->lastInsertId();

            $colors = [
                ['Negro', 'NEG'],
                ['Blanco', 'BLA'],
                ['Azul Marino', 'AZM'],
                ['Beige', 'BEI'],
                ['Verde Oliva', 'VOL'],
                ['Terracota', 'TER'],
                ['Gris Melange', 'GRI'],
                ['Camel', 'CAM'],
                ['Vino', 'VIN'],
                ['Denim Claro', 'DEN'],
            ];
            $clothingSizes = ['XS', 'S', 'M', 'L', 'XL'];
            $shoeSizes = ['38', '39', '40', '41', '42'];
            $accSizes = ['Única', 'Estándar'];

            $valIns = $this->pdo->prepare("INSERT INTO {$this->t('product_attribute_values')} (`attribute_id`, `value`) VALUES (?, ?)");
            $colorValIds = [];
            foreach ($colors as $c) {
                $valIns->execute([$colorAttrId, $c[0]]);
                $colorValIds[$c[0]] = (int)$this->pdo->lastInsertId();
            }
            $sizeValIds = [];
            foreach (array_merge($clothingSizes, $shoeSizes, $accSizes) as $sz) {
                $valIns->execute([$sizeAttrId, $sz]);
                $sizeValIds[$sz] = (int)$this->pdo->lastInsertId();
            }

            $collections = [
                'Esencial', 'Urbano', 'Studio', 'Clásico', 'Atelier', 'Minimal',
                'Vintage', 'Premium', 'Relaxed', 'Contemporáneo', 'Edición Cápsula', 'Nómada',
            ];
            $fits = [
                'Corte Regular', 'Oversize', 'Slim Fit', 'Tailored', 'Tiro Alto', 'Comfort Fit',
            ];
            $seasons = [
                'Otoño/Invierno', 'Primavera/Verano', 'Temporada Atemporal', 'Colección Urbana',
            ];

            $prodRows = [];
            $prodMeta = []; // para crear variantes alineadas al producto
            $subCount = count($subCatMap);

            mt_srand(202604);

            for ($i = 1; $i <= $productCount; $i++) {
                $sub = $subCatMap[($i - 1) % $subCount];
                $garments = $sub['garments'];
                $fabrics = $sub['fabrics'];
                $baseGarment = $garments[($i + (int)floor($i / $subCount)) % count($garments)];
                $collection = $collections[($i * 3) % count($collections)];
                $fabric = $fabrics[($i * 5) % count($fabrics)];
                $fit = $fits[($i * 7) % count($fits)];
                $season = $seasons[$i % count($seasons)];

                $editionSuffix = $i > ($subCount * count($garments)) ? (' Ed. ' . (1 + (int)floor($i / ($subCount * 3)))) : '';
                $name = "{$baseGarment} {$collection}{$editionSuffix}";
                $slug = self::slugify($name) . '-' . $i;
                $sku = sprintf('MOD-%s-%04d', $sub['sku_prefix'], $i);

                $price = round($sub['price_min'] + (mt_rand(0, 1000) / 1000) * ($sub['price_max'] - $sub['price_min']), 2);
                $hasDiscount = ($i % 3 === 0);
                $comparePrice = $hasDiscount ? round($price * (1.15 + (mt_rand(0, 15) / 100)), 2) : null;
                $costPrice = round($price * 0.48, 2);

                // Stock realista: 5% agotado, 10% bajo stock, 85% normal
                $roll = $i % 20;
                $hasVariants = ($sub['kind'] !== 'accessory' || ($i % 2 === 0)) ? 1 : 0;

                if ($roll === 0) {
                    $baseQty = 0;
                } elseif ($roll <= 2) {
                    $baseQty = mt_rand(1, 4);
                } else {
                    $baseQty = mt_rand(15, 85);
                }

                $opt2Name = $sub['kind'] === 'footwear' ? 'Talla (EU)' : ($sub['kind'] === 'accessory' ? 'Formato' : 'Talla');
                $shortDesc = "{$baseGarment} confeccionada en {$fabric}, línea {$collection} ({$season}).";
                $description = "Descubre {$name}, una prenda diseñada para destacar por su caída, durabilidad y confort diario.\n\n"
                    . "Confeccionada en {$fabric} con acabado de alta costura ({$fit}), ideal para combinar en looks casuales o formales durante {$season}. "
                    . "Costuras reforzadas, teñido resistente a lavados frecuentes y tacto suave sobre la piel.";
                $specs = "Material: {$fabric}\nCalce: {$fit}\nColección: {$collection} ({$season})\nCuidados: Lavar en ciclo delicado con agua fría, no usar blanqueador.";

                $createdDaysAgo = mt_rand(1, 120);
                $createdAt = date('Y-m-d H:i:s', time() - ($createdDaysAgo * 86400) - mt_rand(0, 80000));

                $prodRows[] = [
                    $name,
                    $slug,
                    $shortDesc,
                    $description,
                    $specs,
                    $price,
                    $comparePrice,
                    $costPrice,
                    $sku,
                    '775' . str_pad((string)(100000000 + $i), 9, '0', STR_PAD_LEFT),
                    1,
                    $baseQty,
                    5,
                    1,
                    $hasVariants,
                    'Color',
                    $opt2Name,
                    null,
                    $sub['id'],
                    self::DEFAULT_IMAGE,
                    $createdAt,
                ];

                $prodMeta[] = [
                    'idx' => $i,
                    'sku' => $sku,
                    'price' => $price,
                    'compare_price' => $comparePrice,
                    'kind' => $sub['kind'],
                    'has_variants' => $hasVariants,
                    'roll' => $roll,
                    'created_at' => $createdAt,
                ];
            }

            $prodCols = [
                'name', 'slug', 'short_description', 'description', 'specs',
                'price', 'compare_price', 'cost_price', 'sku', 'barcode',
                'track_quantity', 'quantity', 'low_stock_threshold', 'is_active',
                'has_variants', 'option1_name', 'option2_name', 'option3_name',
                'category_id', 'featured_image', 'created_at',
            ];
            $this->bulkInsert('products', $prodCols, $prodRows, 250);

            // Leer IDs reales insertados en orden
            $prodIds = $this->pdo->query("SELECT id, sku FROM {$this->t('products')} ORDER BY id ASC")->fetchAll(PDO::FETCH_ASSOC);
            $skuToProdId = [];
            foreach ($prodIds as $pr) {
                $skuToProdId[(string)$pr['sku']] = (int)$pr['id'];
            }

            $variantRows = [];
            $variantLinksMeta = []; // para variant_attribute_values y sumar stock por producto
            $qtyByProductId = [];

            foreach ($prodMeta as $pm) {
                $pid = $skuToProdId[$pm['sku']] ?? 0;
                if ($pid <= 0 || !$pm['has_variants']) {
                    continue;
                }

                $sizePool = $pm['kind'] === 'footwear'
                    ? $shoeSizes
                    : ($pm['kind'] === 'accessory' ? $accSizes : $clothingSizes);

                // 3 a 4 variantes realistas por producto (media ~3.1)
                $cStart = $pm['idx'] % count($colors);
                $chosenColors = [
                    $colors[$cStart],
                    $colors[($cStart + 2) % count($colors)],
                ];
                $vCount = ($pm['kind'] === 'accessory') ? 2 : (($pm['idx'] % 3 === 0) ? 4 : 3);

                $prodSumQty = 0;
                for ($v = 0; $v < $vCount; $v++) {
                    $col = $chosenColors[$v % count($chosenColors)];
                    $sz = $sizePool[($pm['idx'] + $v) % count($sizePool)];
                    $vTitle = "{$col[0]} / {$sz}";
                    $vSku = "{$pm['sku']}-{$col[1]}-" . strtoupper(self::slugify($sz));
                    $vPrice = $pm['price'] + (($v === 3) ? 5.00 : 0.00);
                    $vCompare = $pm['compare_price'] !== null ? ($pm['compare_price'] + (($v === 3) ? 5.00 : 0.00)) : null;

                    if ($pm['roll'] === 0) {
                        $vQty = 0;
                    } elseif ($pm['roll'] <= 2) {
                        $vQty = ($v === 0) ? mt_rand(1, 3) : 0;
                    } else {
                        $vQty = mt_rand(5, 32);
                    }
                    $prodSumQty += $vQty;

                    $variantRows[] = [
                        $pid,
                        $vTitle,
                        $vSku,
                        $vPrice,
                        $vCompare,
                        $vQty,
                        self::DEFAULT_IMAGE,
                        $pm['created_at'],
                    ];
                    $variantLinksMeta[] = [
                        'sku' => $vSku,
                        'color_val_id' => $colorValIds[$col[0]],
                        'size_val_id' => $sizeValIds[$sz],
                    ];
                }
                $qtyByProductId[$pid] = $prodSumQty;
            }

            if (!empty($variantRows)) {
                $this->bulkInsert(
                    'product_variants',
                    ['product_id', 'title', 'sku', 'price', 'compare_price', 'quantity', 'image_url', 'created_at'],
                    $variantRows,
                    500
                );

                // Sincronizar quantity total del producto con la suma de sus variantes
                $updProdQty = $this->pdo->prepare("UPDATE {$this->t('products')} SET quantity = ? WHERE id = ?");
                foreach ($qtyByProductId as $pid => $sumQty) {
                    $updProdQty->execute([$sumQty, $pid]);
                }

                // Asociar atributos Color y Talla a cada variante
                $varIdMap = [];
                foreach ($this->pdo->query("SELECT id, sku FROM {$this->t('product_variants')}")->fetchAll(PDO::FETCH_ASSOC) as $vr) {
                    $varIdMap[(string)$vr['sku']] = (int)$vr['id'];
                }
                $vavRows = [];
                foreach ($variantLinksMeta as $vm) {
                    $vid = $varIdMap[$vm['sku']] ?? 0;
                    if ($vid > 0) {
                        $vavRows[] = [$vid, $vm['color_val_id']];
                        $vavRows[] = [$vid, $vm['size_val_id']];
                    }
                }
                if (!empty($vavRows)) {
                    $this->bulkInsert('variant_attribute_values', ['variant_id', 'attribute_value_id'], $vavRows, 1000, true);
                }
            }

            $this->pdo->commit();

            return [
                'categories' => $catCount,
                'products' => $productCount,
                'variants' => count($variantRows),
            ];
        } catch (\Throwable $e) {
            if ($this->pdo->inTransaction()) {
                $this->pdo->rollBack();
            }
            throw $e;
        }
    }

    /**
     * Genera clientes realistas y cupones de campaña para Tienda de Ropa.
     */
    private function seedFashionCustomersAndCoupons(int $customerCount, int $couponCount): array {
        $firstNames = [
            'Sofía', 'Valentina', 'Camila', 'Lucía', 'Martina', 'Daniela', 'Gabriela', 'Fernanda', 'Mariana', 'Paula',
            'Andrea', 'Valeria', 'Natalia', 'Isabella', 'Elena', 'Mateo', 'Sebastián', 'Diego', 'Alejandro', 'Nicolás',
            'Lucas', 'Rodrigo', 'Gabriel', 'Joaquín', 'Andrés', 'Carlos', 'Luis', 'Jorge', 'Renato', 'Bruno',
            'Ximena', 'Ariana', 'Claudia', 'Rosa', 'Patricia', 'Miguel', 'Ricardo', 'Alonso', 'Fabrizio', 'Enzo',
        ];
        $lastNames = [
            'García', 'Rodríguez', 'Mendoza', 'Chávez', 'Quispe', 'Flores', 'Vargas', 'Rojas', 'Castillo', 'Salazar',
            'Paredes', 'Morales', 'Sánchez', 'Torres', 'Ramírez', 'Gutiérrez', 'Díaz', 'Silva', 'Navarro', 'Reyes',
            'Herrera', 'Medina', 'Aguilar', 'Delgado', 'Ríos', 'Vega', 'Cabrera', 'Campos', 'Cárdenas', 'Ortega',
        ];
        $streets = [
            'Av. Larco', 'Av. Primavera', 'Calle Los Pinos', 'Av. Benavides', 'Jr. Unión', 'Av. Arequipa',
            'Av. Pardo', 'Av. Javier Prado', 'Calle Las Begonias', 'Av. Angamos', 'Av. La Marina', 'Calle Berlín',
        ];
        $districts = [
            'Miraflores, Lima', 'San Isidro, Lima', 'Santiago de Surco, Lima', 'Barranco, Lima',
            'San Borja, Lima', 'Magdalena del Mar, Lima', 'Jesús María, Lima', 'Pueblo Libre, Lima',
            'Yanahuara, Arequipa', 'Cayma, Arequipa', 'Víctor Larco, Trujillo', 'Wanchaq, Cusco', 'Piura Centro, Piura',
        ];

        mt_srand(202605);
        $this->pdo->beginTransaction();
        try {
            $userRows = [];
            $fnCount = count($firstNames);
            $lnCount = count($lastNames);
            $stCount = count($streets);
            $diCount = count($districts);

            for ($i = 1; $i <= $customerCount; $i++) {
                $fn = $firstNames[($i * 7 + 3) % $fnCount];
                $ln1 = $lastNames[($i * 11 + 5) % $lnCount];
                $ln2 = $lastNames[($i * 13 + 1) % $lnCount];
                $fullName = "{$fn} {$ln1} {$ln2}";
                $emailBase = self::slugify("{$fn}.{$ln1}");
                $email = "{$emailBase}.{$i}@moda-cliente.demo";
                $phone = '+51 9' . str_pad((string)(10000000 + (($i * 7919) % 89999999)), 8, '0', STR_PAD_LEFT);
                $addr = $streets[$i % $stCount] . ' ' . (120 + (($i * 37) % 1800)) . ', ' . $districts[$i % $diCount];
                $isActive = ($i % 35 === 0) ? 0 : 1;
                $createdAt = date('Y-m-d H:i:s', time() - (mt_rand(1, 110) * 86400) - mt_rand(0, 86000));

                $userRows[] = [$fullName, $email, '', $phone, $addr, 'customer', $isActive, $createdAt];
            }

            $this->bulkInsert(
                'users',
                ['name', 'email', 'password', 'phone', 'address', 'role', 'is_active', 'created_at'],
                $userRows,
                500,
                true
            );

            // Cupones orientados a moda
            $baseCoupons = [
                ['BIENVENIDO10', '10% de descuento en tu primera compra de moda', 'percent', 10.00, 50.00, 'min', null, 5000, 1],
                ['TEMPORADA15', '15% OFF en colección nueva de temporada', 'percent', 15.00, 120.00, 'min', null, 3000, 1],
                ['MODAVIP20', '20% OFF exclusivo para clientes frecuentes', 'percent', 20.00, 200.00, 'min', null, 1500, 1],
                ['ESTRENAR25', 'S/ 25 de descuento directo en prendas seleccionadas', 'fixed', 25.00, 140.00, 'min', null, 2000, 1],
                ['DENIM15', '15% en toda la línea Jeans & Denim', 'percent', 15.00, 90.00, 'min', null, 2000, 1],
                ['LOOKURBANO', '12% de descuento en outfits urbanos', 'percent', 12.00, 80.00, 'min', null, 2500, 1],
                ['OUTLET30', '30% en prendas de liquidación de temporada', 'percent', 30.00, 250.00, 'min', null, 800, 1],
                ['CYBERMODA', 'S/ 40 de ahorro por compras mayores a 260', 'fixed', 40.00, 260.00, 'min', null, 1200, 1],
                ['PACK2X15', '15% al llevar combinaciones de prendas', 'percent', 15.00, 150.00, 'range', 600.00, 1800, 1],
                ['VESTIDOS10', '10% en vestidos casuales y de noche', 'percent', 10.00, 100.00, 'min', null, 1500, 1],
                ['CALZADO20', 'S/ 20 menos en zapatillas, botas y mocasines', 'fixed', 20.00, 160.00, 'min', null, 1500, 1],
                ['ABRIGO18', '18% en casacas, blazers y abrigos', 'percent', 18.00, 180.00, 'min', null, 1200, 1],
                ['ACCESORIOS10', 'S/ 10 de ahorro en bolsos, gorras y cinturones', 'fixed', 10.00, 60.00, 'min', null, 2000, 1],
                ['WEEKEND15', 'Promo fin de semana de moda -15%', 'percent', 15.00, 110.00, 'min', null, 1000, 1],
                ['EXPOSICION20', 'Cupón especial demo exposición -20%', 'percent', 20.00, 100.00, 'min', null, 5000, 1],
            ];

            $couponRows = [];
            for ($c = 0; $c < $couponCount; $c++) {
                if ($c < count($baseCoupons)) {
                    $tpl = $baseCoupons[$c];
                    $isActive = 1;
                    $expDays = 45 + ($c * 7);
                } else {
                    $num = $c + 1;
                    $isPct = ($c % 2 === 0);
                    $val = $isPct ? (float)(5 + (($c % 5) * 5)) : (float)(15 + (($c % 4) * 10));
                    $isActive = ($c % 6 === 0) ? 0 : 1;
                    $expDays = ($c % 7 === 0) ? -10 : (30 + ($c * 3));
                    $tpl = [
                        sprintf('MODA%02d', $num),
                        "Campaña promocional de moda #{$num}",
                        $isPct ? 'percent' : 'fixed',
                        $val,
                        round(50 + (($c % 6) * 30), 2),
                        'min',
                        null,
                        500 + ($c * 25),
                        $isActive,
                    ];
                }
                $expiresAt = date('Y-m-d', time() + ($expDays * 86400));
                $couponRows[] = [
                    $tpl[0], $tpl[1], $tpl[2], $tpl[3], $tpl[4], $tpl[5], $tpl[6], $tpl[7], 0, 1, $expiresAt, $tpl[8],
                ];
            }

            $this->bulkInsert(
                'coupons',
                ['code', 'description', 'type', 'value', 'min_spend', 'spend_rule', 'max_spend', 'usage_limit', 'usage_count', 'single_use_per_user', 'expires_at', 'is_active'],
                $couponRows,
                200,
                true
            );

            $this->pdo->commit();
            return ['customers' => $customerCount, 'coupons' => count($couponRows)];
        } catch (\Throwable $e) {
            if ($this->pdo->inTransaction()) {
                $this->pdo->rollBack();
            }
            throw $e;
        }
    }

    /**
     * Genera un lote de pedidos + order_items + order_history para evitar timeouts HTTP.
     */
    private function seedFashionOrdersBatch(int $offset, int $count, int $totalOrders): void {
        $customers = $this->pdo->query(
            "SELECT id, name, email, phone, address FROM {$this->t('users')} WHERE role = 'customer' ORDER BY id ASC"
        )->fetchAll(PDO::FETCH_ASSOC);
        if (empty($customers)) {
            return;
        }

        // Cargar catálogo con variante preferida en memoria (máx ~1,200 productos + 3,600 variantes => <4 MB)
        $products = $this->pdo->query(
            "SELECT id, name, sku, price, has_variants FROM {$this->t('products')} ORDER BY id ASC"
        )->fetchAll(PDO::FETCH_ASSOC);
        if (empty($products)) {
            return;
        }

        $variantsByProd = [];
        foreach ($this->pdo->query("SELECT id, product_id, title, sku, price FROM {$this->t('product_variants')} ORDER BY id ASC")->fetchAll(PDO::FETCH_ASSOC) as $vr) {
            $variantsByProd[(int)$vr['product_id']][] = $vr;
        }

        $coupons = $this->pdo->query(
            "SELECT code, type, value, min_spend FROM {$this->t('coupons')} WHERE is_active = 1 ORDER BY id ASC"
        )->fetchAll(PDO::FETCH_ASSOC);

        $orderPrefix = $this->getSetting('order_prefix', '#ORD-');
        $statuses = [
            'completed', 'completed', 'completed', 'completed',
            'delivered', 'delivered', 'delivered',
            'shipped', 'shipped',
            'out_for_delivery',
            'packing', 'processing', 'processing',
            'pending', 'pending',
            'cancelled',
            'returned',
        ];
        $payMethods = ['culqi', 'culqi', 'paypal', 'bank_transfer', 'cod'];
        $carriers = ['Olva Courier', 'Shalom Express', 'Urbano Express', 'Rappi Cargo', 'Delivery Propio'];

        $custCount = count($customers);
        $prodCount = count($products);
        $coupCount = count($coupons);
        $statCount = count($statuses);
        $now = time();

        mt_srand(202606 + $offset);

        $orderRows = [];
        $orderMetaByNumber = [];

        for ($i = 0; $i < $count; $i++) {
            $seq = $offset + $i + 1;
            $cust = $customers[($seq * 17 + mt_rand(0, 29)) % $custCount];
            $status = $statuses[mt_rand(0, $statCount - 1)];
            $payMethod = $payMethods[mt_rand(0, count($payMethods) - 1)];

            if (in_array($status, ['completed', 'delivered', 'shipped', 'out_for_delivery', 'packing'], true)) {
                $payStatus = 'paid';
            } elseif ($status === 'returned') {
                $payStatus = 'refunded';
            } elseif ($status === 'processing') {
                $payStatus = ($payMethod === 'cod') ? 'unpaid' : 'paid';
            } elseif ($status === 'cancelled') {
                $payStatus = (mt_rand(0, 3) === 0) ? 'refunded' : 'unpaid';
            } else {
                $payStatus = 'unpaid';
            }

            // 65% de pedidos en los últimos 30 días para gráficas vivas del Dashboard
            if (mt_rand(1, 100) <= 65) {
                $daysAgo = mt_rand(0, 29);
            } else {
                $daysAgo = mt_rand(30, 89);
            }
            $ts = $now - ($daysAgo * 86400) - mt_rand(0, 82000);
            $createdAt = date('Y-m-d H:i:s', $ts);

            // 1 a 4 prendas por pedido (media ~2.2)
            $rItems = mt_rand(1, 100);
            $itemCount = $rItems <= 35 ? 1 : ($rItems <= 72 ? 2 : ($rItems <= 92 ? 3 : 4));

            $subtotal = 0.0;
            $itemsList = [];
            for ($k = 0; $k < $itemCount; $k++) {
                $prod = $products[mt_rand(0, $prodCount - 1)];
                $pid = (int)$prod['id'];
                $varId = null;
                $varTitle = null;
                $sku = (string)$prod['sku'];
                $unitPrice = (float)$prod['price'];

                if (!empty($variantsByProd[$pid])) {
                    $vList = $variantsByProd[$pid];
                    $v = $vList[mt_rand(0, count($vList) - 1)];
                    $varId = (int)$v['id'];
                    $varTitle = (string)$v['title'];
                    $sku = (string)$v['sku'];
                    $unitPrice = (float)$v['price'];
                }

                $qty = (mt_rand(1, 100) <= 78) ? 1 : ((mt_rand(1, 100) <= 85) ? 2 : 3);
                $lineTotal = round($unitPrice * $qty, 2);
                $subtotal += $lineTotal;

                $itemsList[] = [
                    'product_id' => $pid,
                    'variant_id' => $varId,
                    'product_name' => (string)$prod['name'],
                    'variant_title' => $varTitle,
                    'sku' => $sku,
                    'price' => $unitPrice,
                    'quantity' => $qty,
                    'total' => $lineTotal,
                ];
            }
            $subtotal = round($subtotal, 2);

            $couponCode = null;
            $discount = 0.0;
            if ($coupCount > 0 && mt_rand(1, 100) <= 24) {
                $cp = $coupons[mt_rand(0, $coupCount - 1)];
                if ($subtotal >= (float)$cp['min_spend']) {
                    $couponCode = (string)$cp['code'];
                    $discount = ($cp['type'] === 'percent')
                        ? round($subtotal * ((float)$cp['value'] / 100), 2)
                        : min($subtotal, (float)$cp['value']);
                }
            }

            $shipping = ($subtotal >= 220.0) ? 0.0 : ((mt_rand(0, 2) === 0) ? 0.0 : 14.90);
            $tax = 0.0;
            $total = max(1.0, round($subtotal - $discount + $shipping + $tax, 2));

            $orderNumber = $orderPrefix . 'MOD' . str_pad((string)(100000 + $seq), 6, '0', STR_PAD_LEFT);
            $hasShipment = in_array($status, ['shipped', 'out_for_delivery', 'delivered', 'completed'], true);
            $carrier = $hasShipment ? $carriers[$seq % count($carriers)] : null;
            $tracking = $hasShipment ? ('TRK-' . strtoupper(substr(md5($orderNumber), 0, 8))) : null;
            $estDelivery = $hasShipment ? date('Y-m-d', $ts + (3 * 86400)) : null;
            $cancelReason = ($status === 'cancelled') ? 'Solicitud del cliente antes de despacho' : null;
            $stockRestored = in_array($status, ['cancelled', 'returned'], true) ? 1 : 0;

            $orderRows[] = [
                $orderNumber,
                (int)$cust['id'],
                (string)$cust['name'],
                (string)$cust['email'],
                (string)$cust['phone'],
                (string)$cust['address'],
                $subtotal,
                $discount,
                $couponCode,
                $shipping,
                $tax,
                $total,
                $status,
                $payMethod,
                $payStatus,
                $carrier,
                $tracking,
                $estDelivery,
                $cancelReason,
                $stockRestored,
                $createdAt,
            ];

            $orderMetaByNumber[$orderNumber] = [
                'items' => $itemsList,
                'status' => $status,
                'created_ts' => $ts,
            ];
        }

        $this->pdo->beginTransaction();
        try {
            $orderCols = [
                'order_number', 'customer_id', 'customer_name', 'customer_email', 'customer_phone', 'shipping_address',
                'subtotal', 'discount_amount', 'coupon_code', 'shipping_amount', 'tax_amount', 'total',
                'status', 'payment_method', 'payment_status', 'carrier', 'tracking_number', 'estimated_delivery',
                'cancel_reason', 'stock_restored', 'created_at',
            ];
            $this->bulkInsert('orders', $orderCols, $orderRows, 300);

            // Recuperar los IDs de los pedidos recién insertados
            $minNum = $orderPrefix . 'MOD' . str_pad((string)(100000 + $offset + 1), 6, '0', STR_PAD_LEFT);
            $maxNum = $orderPrefix . 'MOD' . str_pad((string)(100000 + $offset + $count), 6, '0', STR_PAD_LEFT);
            $idStmt = $this->pdo->prepare(
                "SELECT id, order_number FROM {$this->t('orders')} WHERE order_number BETWEEN ? AND ?"
            );
            $idStmt->execute([$minNum, $maxNum]);
            $insertedOrders = $idStmt->fetchAll(PDO::FETCH_ASSOC);

            $itemRows = [];
            $histRows = [];

            foreach ($insertedOrders as $ord) {
                $oid = (int)$ord['id'];
                $oNum = (string)$ord['order_number'];
                $meta = $orderMetaByNumber[$oNum] ?? null;
                if (!$meta) {
                    continue;
                }

                foreach ($meta['items'] as $it) {
                    $itemRows[] = [
                        $oid,
                        $it['product_id'],
                        $it['variant_id'],
                        $it['product_name'],
                        $it['variant_title'],
                        $it['sku'],
                        $it['price'],
                        $it['quantity'],
                        $it['total'],
                    ];
                }

                $ts = $meta['created_ts'];
                $st = $meta['status'];
                $histRows[] = [$oid, 'pending', 'Pedido registrado desde la tienda online.', 'customer', date('Y-m-d H:i:s', $ts)];
                if ($st !== 'pending') {
                    if (in_array($st, ['shipped', 'out_for_delivery', 'delivered', 'completed'], true)) {
                        $histRows[] = [$oid, 'processing', 'Pago confirmado y prendas separadas en almacén.', 'admin', date('Y-m-d H:i:s', $ts + 3600)];
                    }
                    $commentMap = [
                        'processing' => 'Pago verificado, preparando prendas.',
                        'packing' => 'Pedido en proceso de empaque y control de calidad.',
                        'shipped' => 'Paquete despachado con courier asignado.',
                        'out_for_delivery' => 'El repartidor está en camino a la dirección del cliente.',
                        'delivered' => 'Pedido entregado satisfactoriamente.',
                        'completed' => 'Pedido completado y cerrado sin incidencias.',
                        'cancelled' => 'Pedido cancelado y stock liberado.',
                        'returned' => 'Devolución aprobada y reembolso procesado.',
                    ];
                    $histRows[] = [$oid, $st, $commentMap[$st] ?? 'Estado actualizado.', 'admin', date('Y-m-d H:i:s', $ts + 14400)];
                }
            }

            if (!empty($itemRows)) {
                $this->bulkInsert(
                    'order_items',
                    ['order_id', 'product_id', 'variant_id', 'product_name', 'variant_title', 'sku', 'price', 'quantity', 'total'],
                    $itemRows,
                    600
                );
            }
            if (!empty($histRows)) {
                $this->bulkInsert(
                    'order_history',
                    ['order_id', 'status', 'comment', 'actor', 'created_at'],
                    $histRows,
                    800
                );
            }

            $this->pdo->commit();
        } catch (\Throwable $e) {
            if ($this->pdo->inTransaction()) {
                $this->pdo->rollBack();
            }
            throw $e;
        }
    }

    /**
     * Genera reseñas verificadas de moda, movimientos Kardex y suscriptores Newsletter.
     */
    private function seedFashionReviewsKardexNewsletter(int $reviewCount, int $kardexCount, int $subscriberCount): array {
        $products = $this->pdo->query("SELECT id FROM {$this->t('products')} ORDER BY id ASC")->fetchAll(PDO::FETCH_COLUMN);
        $variants = $this->pdo->query("SELECT id, product_id, quantity FROM {$this->t('product_variants')} ORDER BY id ASC")->fetchAll(PDO::FETCH_ASSOC);
        $customers = $this->pdo->query("SELECT id, name, email FROM {$this->t('users')} WHERE role = 'customer' ORDER BY id ASC")->fetchAll(PDO::FETCH_ASSOC);
        $sampleOrders = $this->pdo->query(
            "SELECT o.id AS order_id, o.customer_id, o.customer_name, o.customer_email, oi.product_id, o.created_at
             FROM {$this->t('orders')} o
             INNER JOIN {$this->t('order_items')} oi ON oi.order_id = o.id
             WHERE o.status IN ('delivered', 'completed')
             LIMIT " . max(1000, $reviewCount * 2)
        )->fetchAll(PDO::FETCH_ASSOC);

        $reviewTitles = [
            5 => [
                'Excelente caída y calidad de tela',
                'La talla calza perfecto, súper cómodo',
                'Acabados impecables, tal cual la foto',
                'Mi prenda favorita de esta temporada',
                'Algodón muy suave y fresco',
                'Envío rapidísimo y excelente presentación',
            ],
            4 => [
                'Muy buena relación calidad-precio',
                'Bonito diseño y buen calce',
                'Tela resistente, volvería a comprar',
                'Cumple con lo prometido',
            ],
            3 => [
                'Buena prenda, talla ligeramente justa',
                'Bonito color, envío tomó un día extra',
            ],
            2 => [
                'Sugiero pedir una talla más grande',
            ],
        ];
        $reviewComments = [
            5 => [
                'Me encantó el acabado de las costuras y lo suave que se siente al usarla todo el día. No encogió tras el primer lavado.',
                'La guía de tallas fue súper precisa. El color es exacto y combina muy fácil con jeans o pantalones de vestir.',
                'Excelente compra, el empaque llegó cuidado y la tela tiene muy buen gramaje. Totalmente recomendada.',
                'Compré dos colores distintos y ambos quedaron geniales. Se nota el cuidado en los detalles y el corte.',
            ],
            4 => [
                'Muy buena confección y cómoda para uso diario. Solo recomendaría revisar bien el largo según tu estatura.',
                'Me gustó mucho el estilo y la textura de la tela. Llegó dentro del plazo estimado y bien doblada.',
            ],
            3 => [
                'La prenda es bonita y usable, aunque el calce es un poco más entallado de lo que esperaba.',
            ],
            2 => [
                'El material es aceptable pero tuve que solicitar cambio a una talla mayor porque viene algo reducida.',
            ],
        ];
        $adminReplies = [
            'Muchas gracias por tu reseña y por elegir nuestra colección. Te esperamos pronto.',
            'Nos alegra muchísimo que la prenda te haya quedado perfecta. Gracias por confiar en nosotros.',
            'Agradecemos tus comentarios sobre la talla, los tomamos en cuenta para seguir mejorando nuestra guía.',
        ];

        mt_srand(202607);
        $now = time();

        $this->pdo->beginTransaction();
        try {
            // 1. Reseñas
            $revRows = [];
            $usedPairs = [];
            $soCount = count($sampleOrders);
            $pCount = count($products);
            $cCount = count($customers);

            for ($i = 0; $i < $reviewCount; $i++) {
                if ($soCount > 0 && $i < $soCount) {
                    $so = $sampleOrders[$i];
                    $pid = (int)$so['product_id'];
                    $oid = (int)$so['order_id'];
                    $cid = (int)$so['customer_id'];
                    $cName = (string)$so['customer_name'];
                    $cEmail = (string)$so['customer_email'];
                    $pairKey = "{$oid}_{$pid}";
                    if (isset($usedPairs[$pairKey])) {
                        $oid = null;
                    } else {
                        $usedPairs[$pairKey] = true;
                    }
                } elseif ($pCount > 0 && $cCount > 0) {
                    $pid = (int)$products[mt_rand(0, $pCount - 1)];
                    $oid = null;
                    $cust = $customers[mt_rand(0, $cCount - 1)];
                    $cid = (int)$cust['id'];
                    $cName = (string)$cust['name'];
                    $cEmail = (string)$cust['email'];
                } else {
                    break;
                }

                $rRoll = mt_rand(1, 100);
                $rating = $rRoll <= 62 ? 5 : ($rRoll <= 88 ? 4 : ($rRoll <= 96 ? 3 : 2));
                $titlePool = $reviewTitles[$rating];
                $commPool = $reviewComments[$rating];
                $title = $titlePool[mt_rand(0, count($titlePool) - 1)];
                $comment = $commPool[mt_rand(0, count($commPool) - 1)];

                $stRoll = mt_rand(1, 100);
                $status = $stRoll <= 88 ? 'approved' : ($stRoll <= 96 ? 'pending' : 'hidden');
                $isFeatured = ($rating === 5 && $status === 'approved' && $i < 12) ? 1 : 0;
                $hasReply = ($status === 'approved' && ($i % 5 === 0));
                $createdTs = $now - (mt_rand(0, 75) * 86400) - mt_rand(0, 70000);
                $createdAt = date('Y-m-d H:i:s', $createdTs);
                $reply = $hasReply ? $adminReplies[$i % count($adminReplies)] : null;
                $repliedAt = $hasReply ? date('Y-m-d H:i:s', min($now, $createdTs + 86400)) : null;

                $revRows[] = [
                    $pid, $oid, $cid, $cName, $cEmail, $rating, $title, $comment,
                    $reply, $repliedAt, $status, $isFeatured, $createdAt,
                ];
            }
            if (!empty($revRows)) {
                $this->bulkInsert(
                    'reviews',
                    ['product_id', 'order_id', 'customer_id', 'customer_name', 'customer_email', 'rating', 'title', 'comment', 'admin_reply', 'admin_replied_at', 'status', 'is_featured', 'created_at'],
                    $revRows,
                    500
                );
            }

            // 2. Movimientos Kardex
            $kardexRows = [];
            $vCount = count($variants);
            $kTypes = [
                ['restock', 'Reposición de lote de taller textil'],
                ['sale', 'Salida por venta confirmada en tienda'],
                ['adjustment', 'Ajuste por conteo físico de inventario'],
                ['return', 'Reingreso por cambio de talla verificado'],
            ];
            for ($k = 0; $k < $kardexCount; $k++) {
                if ($vCount > 0 && ($k % 5 !== 0)) {
                    $v = $variants[mt_rand(0, $vCount - 1)];
                    $pid = (int)$v['product_id'];
                    $vid = (int)$v['id'];
                    $curQty = (int)$v['quantity'];
                } elseif ($pCount > 0) {
                    $pid = (int)$products[mt_rand(0, $pCount - 1)];
                    $vid = null;
                    $curQty = mt_rand(5, 45);
                } else {
                    break;
                }
                $kt = $kTypes[$k % count($kTypes)];
                $delta = ($kt[0] === 'sale') ? -mt_rand(1, 5) : (($kt[0] === 'restock') ? mt_rand(10, 40) : mt_rand(-3, 8));
                if ($delta === 0) {
                    $delta = 2;
                }
                $prev = max(0, $curQty - $delta);
                $next = max(0, $prev + $delta);
                $ref = strtoupper($kt[0]) . '-' . str_pad((string)(1000 + $k), 5, '0', STR_PAD_LEFT);
                $createdAt = date('Y-m-d H:i:s', $now - (mt_rand(0, 80) * 86400) - mt_rand(0, 75000));

                $kardexRows[] = [$pid, $vid, $next - $prev, $prev, $next, $kt[0], $ref, $kt[1], $createdAt];
            }
            if (!empty($kardexRows)) {
                $this->bulkInsert(
                    'inventory_movements',
                    ['product_id', 'variant_id', 'change_amount', 'previous_qty', 'new_qty', 'type', 'reference', 'note', 'created_at'],
                    $kardexRows,
                    600
                );
            }

            // 3. Newsletter subscribers
            $nlRows = [];
            $sources = ['footer', 'footer', 'checkout', 'promo_popup'];
            for ($n = 0; $n < $subscriberCount; $n++) {
                if ($n < $cCount && ($n % 2 === 0)) {
                    $cust = $customers[$n];
                    $email = (string)$cust['email'];
                    $cid = (int)$cust['id'];
                } else {
                    $email = sprintf('boletin.moda.%05d@suscriptor.demo', $n + 1);
                    $cid = null;
                }
                $src = $sources[$n % count($sources)];
                $st = ($n % 14 === 0) ? 'unsubscribed' : 'active';
                $createdAt = date('Y-m-d H:i:s', $now - (mt_rand(0, 85) * 86400));
                $nlRows[] = [$email, $cid, $src, $st, $createdAt];
            }
            if (!empty($nlRows)) {
                $this->bulkInsert(
                    'newsletter_subscribers',
                    ['email', 'customer_id', 'source', 'status', 'created_at'],
                    $nlRows,
                    600,
                    true
                );
            }

            $this->pdo->commit();
            return [
                'reviews' => count($revRows),
                'kardex' => count($kardexRows),
                'subscribers' => count($nlRows),
            ];
        } catch (\Throwable $e) {
            if ($this->pdo->inTransaction()) {
                $this->pdo->rollBack();
            }
            throw $e;
        }
    }

    /**
     * Sincroniza coupons.usage_count con los pedidos reales generados.
     */
    private function syncCouponUsageCounts(): void {
        try {
            $this->pdo->exec("
                UPDATE {$this->t('coupons')} c
                LEFT JOIN (
                    SELECT coupon_code, COUNT(*) AS used_cnt
                    FROM {$this->t('orders')}
                    WHERE coupon_code IS NOT NULL AND coupon_code != ''
                    GROUP BY coupon_code
                ) o ON o.coupon_code = c.code
                SET c.usage_count = COALESCE(o.used_cnt, 0)
            ");
        } catch (\Throwable $e) {
            // Ignorar si falla
        }
    }

    /**
     * Actualiza estadísticas del optimizador InnoDB/MariaDB tras cargas masivas.
     */
    public function analyzeTables(): void {
        $tables = [
            'users', 'categories', 'products', 'product_variants', 'orders',
            'order_items', 'order_history', 'coupons', 'reviews',
            'inventory_movements', 'newsletter_subscribers', 'pages',
        ];
        foreach ($tables as $tbl) {
            try {
                $st = $this->pdo->query("ANALYZE TABLE {$this->t($tbl)}");
                if ($st !== false) {
                    $st->fetchAll();
                    $st->closeCursor();
                }
            } catch (\Throwable $e) {
                // Opcional
            }
        }
    }

    /**
     * Exporta la tienda actual a un paquete .ZIP portátil conteniendo store-export.json.
     * Nunca incluye cuentas Admin ni hashes de contraseña por seguridad.
     */
    public function exportStorePackage(string $destZipPath, bool $includeTransactions = true): array {
        @set_time_limit(180);
        @ini_set('memory_limit', '384M');

        if (!class_exists('ZipArchive')) {
            throw new Exception('La extensión PHP ZipArchive no está disponible en el servidor.');
        }

        $safeSettingKeys = [
            'store_tagline', 'store_industry', 'tax_rate', 'tax_included',
            'shipping_flat_rate', 'shipping_free_threshold', 'shipping_estimated_days',
            'enable_payment_cod', 'enable_payment_bank', 'order_min_amount', 'order_prefix',
            'reviews_auto_approve', 'reviews_window_days', 'inventory_low_stock_notification',
            'inventory_low_stock_limit', 'allow_backorder', 'announcement_enabled',
            'announcement_text', 'announcement_bg', 'whatsapp_widget_enabled',
        ];
        $allSettings = $this->pdo->query("SELECT setting_key, setting_value FROM {$this->t('settings')}")->fetchAll(PDO::FETCH_KEY_PAIR) ?: [];
        $exportedSettings = [];
        foreach ($safeSettingKeys as $k) {
            if (array_key_exists($k, $allSettings)) {
                $exportedSettings[$k] = (string)$allSettings[$k];
            }
        }

        $activeThemeSlug = (string)($allSettings['active_theme'] ?? 'minimal-shop');
        $themeSettingsRaw = null;
        try {
            $thRow = $this->pdo->prepare("SELECT settings FROM {$this->t('themes')} WHERE slug = ? LIMIT 1");
            $thRow->execute([$activeThemeSlug]);
            $themeSettingsRaw = $thRow->fetchColumn() ?: null;
        } catch (\Throwable $e) {
            $themeSettingsRaw = null;
        }

        $categories = $this->pdo->query(
            "SELECT id, name, slug, description, parent_id, image_url, is_active FROM {$this->t('categories')} ORDER BY COALESCE(parent_id, 0) ASC, id ASC"
        )->fetchAll(PDO::FETCH_ASSOC);

        $attributes = $this->pdo->query(
            "SELECT id, name, slug FROM {$this->t('product_attributes')} ORDER BY id ASC"
        )->fetchAll(PDO::FETCH_ASSOC);

        $attrValues = $this->pdo->query(
            "SELECT id, attribute_id, value FROM {$this->t('product_attribute_values')} ORDER BY id ASC"
        )->fetchAll(PDO::FETCH_ASSOC);

        $products = $this->pdo->query(
            "SELECT id, name, slug, short_description, description, specs, price, compare_price, cost_price, sku, barcode,
                    track_quantity, quantity, low_stock_threshold, is_active, has_variants, option1_name, option2_name, option3_name,
                    category_id, featured_image, created_at
             FROM {$this->t('products')} ORDER BY id ASC"
        )->fetchAll(PDO::FETCH_ASSOC);

        $variants = $this->pdo->query(
            "SELECT id, product_id, title, sku, price, compare_price, quantity, image_url, short_description, description, specs, created_at
             FROM {$this->t('product_variants')} ORDER BY id ASC"
        )->fetchAll(PDO::FETCH_ASSOC);

        $variantAttrValues = $this->pdo->query(
            "SELECT variant_id, attribute_value_id FROM {$this->t('variant_attribute_values')}"
        )->fetchAll(PDO::FETCH_ASSOC);

        $productImages = $this->pdo->query(
            "SELECT product_id, image_url, sort_order FROM {$this->t('product_images')} ORDER BY id ASC"
        )->fetchAll(PDO::FETCH_ASSOC);

        $coupons = $this->pdo->query(
            "SELECT code, description, type, value, min_spend, spend_rule, max_spend, usage_limit, usage_count, single_use_per_user, expires_at, is_active
             FROM {$this->t('coupons')} ORDER BY id ASC"
        )->fetchAll(PDO::FETCH_ASSOC);

        $pages = $this->pdo->query(
            "SELECT title, slug, content, is_published, show_in_footer FROM {$this->t('pages')} ORDER BY id ASC"
        )->fetchAll(PDO::FETCH_ASSOC);

        $customers = [];
        $orders = [];
        $orderItems = [];
        $orderHistory = [];
        $reviews = [];
        $kardex = [];
        $subscribers = [];

        if ($includeTransactions) {
            $customers = $this->pdo->query(
                "SELECT id, name, email, phone, address, is_active, created_at
                 FROM {$this->t('users')} WHERE role = 'customer' ORDER BY id ASC"
            )->fetchAll(PDO::FETCH_ASSOC);

            $orders = $this->pdo->query(
                "SELECT id, order_number, customer_id, customer_name, customer_email, customer_phone, shipping_address,
                        subtotal, discount_amount, coupon_code, shipping_amount, tax_amount, total, status, payment_method,
                        payment_status, carrier, tracking_number, estimated_delivery, cancel_reason, stock_restored, notes, created_at
                 FROM {$this->t('orders')} ORDER BY id ASC"
            )->fetchAll(PDO::FETCH_ASSOC);

            $orderItems = $this->pdo->query(
                "SELECT order_id, product_id, variant_id, product_name, variant_title, sku, price, quantity, total
                 FROM {$this->t('order_items')} ORDER BY id ASC"
            )->fetchAll(PDO::FETCH_ASSOC);

            $orderHistory = $this->pdo->query(
                "SELECT order_id, status, comment, actor, created_at
                 FROM {$this->t('order_history')} ORDER BY id ASC"
            )->fetchAll(PDO::FETCH_ASSOC);

            $reviews = $this->pdo->query(
                "SELECT product_id, order_id, customer_id, customer_name, customer_email, rating, title, comment,
                        admin_reply, admin_replied_at, status, is_featured, created_at
                 FROM {$this->t('reviews')} ORDER BY id ASC"
            )->fetchAll(PDO::FETCH_ASSOC);

            $kardex = $this->pdo->query(
                "SELECT product_id, variant_id, change_amount, previous_qty, new_qty, type, reference, note, created_at
                 FROM {$this->t('inventory_movements')} ORDER BY id ASC"
            )->fetchAll(PDO::FETCH_ASSOC);

            $subscribers = $this->pdo->query(
                "SELECT email, customer_id, source, status, created_at
                 FROM {$this->t('newsletter_subscribers')} ORDER BY id ASC"
            )->fetchAll(PDO::FETCH_ASSOC);
        }

        $counts = [
            'categories' => count($categories),
            'products' => count($products),
            'variants' => count($variants),
            'coupons' => count($coupons),
            'pages' => count($pages),
            'customers' => count($customers),
            'orders' => count($orders),
            'order_items' => count($orderItems),
            'order_history' => count($orderHistory),
            'reviews' => count($reviews),
            'inventory_movements' => count($kardex),
            'newsletter_subscribers' => count($subscribers),
        ];

        $payload = [
            'schema' => self::EXPORT_SCHEMA,
            'exported_at' => date('c'),
            'cms_version' => (string)($allSettings['installed_version'] ?? '1.0.0'),
            'store_profile' => [
                'store_name' => (string)($allSettings['store_name'] ?? 'ShopCMS Store'),
                'store_industry' => (string)($allSettings['store_industry'] ?? 'fashion'),
                'store_currency' => (string)($allSettings['store_currency'] ?? 'PEN'),
                'include_transactions' => $includeTransactions,
            ],
            'counts' => $counts,
            'settings' => $exportedSettings,
            'theme' => [
                'active_theme' => $activeThemeSlug,
                'settings' => $themeSettingsRaw ? json_decode((string)$themeSettingsRaw, true) : null,
            ],
            'categories' => $categories,
            'attributes' => $attributes,
            'attribute_values' => $attrValues,
            'products' => $products,
            'variants' => $variants,
            'variant_attribute_values' => $variantAttrValues,
            'product_images' => $productImages,
            'coupons' => $coupons,
            'pages' => $pages,
            'customers' => $customers,
            'orders' => $orders,
            'order_items' => $orderItems,
            'order_history' => $orderHistory,
            'reviews' => $reviews,
            'inventory_movements' => $kardex,
            'newsletter_subscribers' => $subscribers,
        ];

        $json = json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE);
        if ($json === false) {
            throw new Exception('No se pudo serializar el paquete de exportación a JSON.');
        }

        $dir = dirname($destZipPath);
        if (!is_dir($dir)) {
            @mkdir($dir, 0775, true);
        }

        $zip = new ZipArchive();
        if ($zip->open($destZipPath, ZipArchive::CREATE | ZipArchive::OVERWRITE) !== true) {
            throw new Exception('No se pudo crear el archivo ZIP de exportación.');
        }
        $zip->addFromString('store-export.json', $json);
        $zip->addFromString(
            'LEEME.txt',
            "Paquete de datos portátil ShopCMS (" . self::EXPORT_SCHEMA . ")\n"
            . "Exportado: " . date('Y-m-d H:i:s') . "\n"
            . "Categorías: {$counts['categories']} | Productos: {$counts['products']} | Variantes: {$counts['variants']}\n"
            . "Clientes: {$counts['customers']} | Pedidos: {$counts['orders']} | Reseñas: {$counts['reviews']}\n"
            . "Importar desde: Instalador Web (Paso 3) o Panel Admin -> Ajustes -> Datos & Importación.\n"
            . "Nota de seguridad: No incluye credenciales ni contraseñas de administradores.\n"
        );
        $zip->close();

        return [
            'path' => $destZipPath,
            'size_bytes' => filesize($destZipPath) ?: 0,
            'counts' => $counts,
        ];
    }

    /**
     * Valida y extrae el arreglo JSON de un paquete .ZIP o .JSON sin tocar aún la base de datos.
     */
    public static function parseAndValidatePackage(string $filePath, string $originalName): array {
        if (!is_file($filePath) || !is_readable($filePath)) {
            throw new Exception('No se pudo leer el archivo subido para importación.');
        }
        $size = filesize($filePath);
        if ($size === false || $size <= 0 || $size > self::MAX_IMPORT_FILE_BYTES) {
            throw new Exception('El archivo excede el tamaño máximo permitido de 50 MB o está vacío.');
        }

        $ext = strtolower(pathinfo($originalName, PATHINFO_EXTENSION));
        $rawJson = '';

        if ($ext === 'zip') {
            if (!class_exists('ZipArchive')) {
                throw new Exception('ZipArchive no está habilitado en PHP para descomprimir archivos .zip.');
            }
            $zip = new ZipArchive();
            if ($zip->open($filePath) !== true) {
                throw new Exception('El archivo .ZIP no es válido o está dañado.');
            }
            try {
                $targetIndex = -1;
                for ($i = 0; $i < $zip->numFiles; $i++) {
                    $stat = $zip->statIndex($i);
                    if (!$stat) {
                        continue;
                    }
                    $entryName = str_replace('\\', '/', (string)$stat['name']);
                    if (str_contains($entryName, '../') || str_starts_with($entryName, '/')) {
                        throw new Exception('Archivo ZIP rechazado por seguridad (ruta relativa inválida).');
                    }
                    if (strtolower(basename($entryName)) === 'store-export.json') {
                        if ((int)($stat['size'] ?? 0) > self::MAX_IMPORT_JSON_BYTES) {
                            throw new Exception('El archivo store-export.json descomprimido supera el límite seguro de 80 MB.');
                        }
                        $targetIndex = $i;
                        break;
                    }
                }
                if ($targetIndex < 0) {
                    throw new Exception('El archivo .ZIP no contiene el manifiesto obligatorio store-export.json.');
                }
                $rawJson = (string)$zip->getFromIndex($targetIndex);
            } finally {
                $zip->close();
            }
        } elseif ($ext === 'json') {
            $rawJson = (string)file_get_contents($filePath);
        } else {
            throw new Exception('Formato no soportado. Sube un paquete .ZIP o un archivo .JSON exportado por ShopCMS.');
        }

        if ($rawJson === '' || strlen($rawJson) > self::MAX_IMPORT_JSON_BYTES) {
            throw new Exception('El contenido JSON está vacío o excede el límite seguro.');
        }

        $data = json_decode($rawJson, true);
        if (!is_array($data) || (($data['schema'] ?? '') !== self::EXPORT_SCHEMA)) {
            throw new Exception('El archivo no corresponde a un paquete válido de ShopCMS (' . self::EXPORT_SCHEMA . ').');
        }
        return $data;
    }

    /**
     * Importa un paquete .ZIP (conteniendo store-export.json) o un archivo .JSON directo.
     * - Valida esquema y tamaños máximos (protección contra Zip-Slip y Zip Bomb)
     * - Inserta 100% con consultas preparadas (sin ejecutar SQL arbitrario)
     * - Preserva SIEMPRE las cuentas de administrador y la identidad base elegida en el instalador
     */
    public function importStorePackage(string $filePath, string $originalName, string $mode = 'replace', bool $preserveIdentitySettings = true): array {
        @set_time_limit(180);
        @ini_set('memory_limit', '384M');

        $data = self::parseAndValidatePackage($filePath, $originalName);

        $mode = ($mode === 'merge') ? 'merge' : 'replace';
        if ($mode === 'replace') {
            $this->clearStoreData(false);
        }

        // Registrar correos de administradores actuales para protegerlos siempre
        $adminEmails = [];
        foreach ($this->pdo->query("SELECT LOWER(email) FROM {$this->t('users')} WHERE role IN ('admin', 'staff')")->fetchAll(PDO::FETCH_COLUMN) as $ae) {
            $adminEmails[(string)$ae] = true;
        }

        // Mapas de remapeo old_id => new_id (funciona tanto en replace como en merge)
        $catIdMap = [];
        $attrIdMap = [];
        $attrValIdMap = [];
        $prodIdMap = [];
        $varIdMap = [];
        $custIdMap = [];
        $orderIdMap = [];

        $imported = [
            'categories' => 0,
            'products' => 0,
            'variants' => 0,
            'coupons' => 0,
            'pages' => 0,
            'customers' => 0,
            'orders' => 0,
            'order_items' => 0,
            'reviews' => 0,
            'kardex' => 0,
            'subscribers' => 0,
        ];

        $this->pdo->beginTransaction();
        try {
            // 1. Ajustes seguros (nunca sobrescribe nombre/correo/moneda si preserveIdentitySettings = true)
            $allowedImportSettings = [
                'store_industry', 'store_tagline', 'tax_rate', 'tax_included',
                'shipping_flat_rate', 'shipping_free_threshold', 'shipping_estimated_days',
                'enable_payment_cod', 'enable_payment_bank', 'order_min_amount', 'order_prefix',
                'reviews_auto_approve', 'reviews_window_days', 'inventory_low_stock_notification',
                'inventory_low_stock_limit', 'allow_backorder', 'announcement_enabled',
                'announcement_text', 'announcement_bg', 'whatsapp_widget_enabled',
            ];
            if (!empty($data['settings']) && is_array($data['settings'])) {
                foreach ($data['settings'] as $sk => $sv) {
                    if (!in_array((string)$sk, $allowedImportSettings, true)) {
                        continue;
                    }
                    if ($preserveIdentitySettings && in_array((string)$sk, ['store_name', 'store_email', 'store_currency', 'store_currency_symbol'], true)) {
                        continue;
                    }
                    $this->upsertSetting((string)$sk, (string)$sv);
                }
            }

            // 2. Categorías (primero padres, luego hijos)
            $existingCatSlugs = $this->fetchMap("SELECT slug, id FROM {$this->t('categories')}");
            $catIns = $this->pdo->prepare(
                "INSERT INTO {$this->t('categories')} (`name`, `slug`, `description`, `parent_id`, `image_url`, `is_active`)
                 VALUES (?, ?, ?, ?, ?, ?)"
            );
            $rawCats = is_array($data['categories'] ?? null) ? $data['categories'] : [];
            $parents = array_filter($rawCats, static fn($c) => empty($c['parent_id']));
            $children = array_filter($rawCats, static fn($c) => !empty($c['parent_id']));

            foreach (array_merge($parents, $children) as $cat) {
                if (!is_array($cat) || empty($cat['name'])) {
                    continue;
                }
                $oldId = (int)($cat['id'] ?? 0);
                $slug = self::slugify((string)($cat['slug'] ?? $cat['name']));
                $parentOld = !empty($cat['parent_id']) ? (int)$cat['parent_id'] : null;
                $parentNew = ($parentOld !== null && isset($catIdMap[$parentOld])) ? $catIdMap[$parentOld] : null;

                if ($mode === 'merge' && isset($existingCatSlugs[$slug])) {
                    if ($oldId > 0) {
                        $catIdMap[$oldId] = (int)$existingCatSlugs[$slug];
                    }
                    continue;
                }
                $uniqueSlug = $this->makeUniqueValue($slug, $existingCatSlugs);
                $catIns->execute([
                    substr((string)$cat['name'], 0, 150),
                    substr($uniqueSlug, 0, 150),
                    isset($cat['description']) ? (string)$cat['description'] : null,
                    $parentNew,
                    $this->sanitizeAssetPath($cat['image_url'] ?? null),
                    !empty($cat['is_active']) ? 1 : 0,
                ]);
                $newId = (int)$this->pdo->lastInsertId();
                $existingCatSlugs[$uniqueSlug] = $newId;
                if ($oldId > 0) {
                    $catIdMap[$oldId] = $newId;
                }
                $imported['categories']++;
            }

            // 3. Atributos y valores
            $existingAttrSlugs = $this->fetchMap("SELECT slug, id FROM {$this->t('product_attributes')}");
            $attrIns = $this->pdo->prepare("INSERT INTO {$this->t('product_attributes')} (`name`, `slug`) VALUES (?, ?)");
            foreach ((array)($data['attributes'] ?? []) as $att) {
                if (!is_array($att) || empty($att['name'])) {
                    continue;
                }
                $oldId = (int)($att['id'] ?? 0);
                $slug = self::slugify((string)($att['slug'] ?? $att['name']));
                if (isset($existingAttrSlugs[$slug])) {
                    if ($oldId > 0) {
                        $attrIdMap[$oldId] = (int)$existingAttrSlugs[$slug];
                    }
                    continue;
                }
                $attrIns->execute([substr((string)$att['name'], 0, 100), substr($slug, 0, 100)]);
                $newId = (int)$this->pdo->lastInsertId();
                $existingAttrSlugs[$slug] = $newId;
                if ($oldId > 0) {
                    $attrIdMap[$oldId] = $newId;
                }
            }

            $existingAttrVals = [];
            foreach ($this->pdo->query("SELECT id, attribute_id, value FROM {$this->t('product_attribute_values')}")->fetchAll(PDO::FETCH_ASSOC) as $av) {
                $existingAttrVals[$av['attribute_id'] . '|' . strtolower((string)$av['value'])] = (int)$av['id'];
            }
            $avIns = $this->pdo->prepare("INSERT INTO {$this->t('product_attribute_values')} (`attribute_id`, `value`) VALUES (?, ?)");
            foreach ((array)($data['attribute_values'] ?? []) as $av) {
                if (!is_array($av) || !isset($av['value'])) {
                    continue;
                }
                $oldId = (int)($av['id'] ?? 0);
                $newAttrId = $attrIdMap[(int)($av['attribute_id'] ?? 0)] ?? 0;
                if ($newAttrId <= 0) {
                    continue;
                }
                $valStr = substr((string)$av['value'], 0, 100);
                $key = $newAttrId . '|' . strtolower($valStr);
                if (isset($existingAttrVals[$key])) {
                    if ($oldId > 0) {
                        $attrValIdMap[$oldId] = $existingAttrVals[$key];
                    }
                    continue;
                }
                $avIns->execute([$newAttrId, $valStr]);
                $newId = (int)$this->pdo->lastInsertId();
                $existingAttrVals[$key] = $newId;
                if ($oldId > 0) {
                    $attrValIdMap[$oldId] = $newId;
                }
            }

            // 4. Productos
            $existingProdSlugs = $this->fetchMap("SELECT slug, id FROM {$this->t('products')}");
            $prodIns = $this->pdo->prepare(
                "INSERT INTO {$this->t('products')}
                 (`name`, `slug`, `short_description`, `description`, `specs`, `price`, `compare_price`, `cost_price`,
                  `sku`, `barcode`, `track_quantity`, `quantity`, `low_stock_threshold`, `is_active`, `has_variants`,
                  `option1_name`, `option2_name`, `option3_name`, `category_id`, `featured_image`, `created_at`)
                 VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)"
            );
            foreach ((array)($data['products'] ?? []) as $pr) {
                if (!is_array($pr) || empty($pr['name'])) {
                    continue;
                }
                $oldId = (int)($pr['id'] ?? 0);
                $baseSlug = self::slugify((string)($pr['slug'] ?? $pr['name']));
                $uniqueSlug = $this->makeUniqueValue($baseSlug, $existingProdSlugs);
                $catNew = !empty($pr['category_id']) ? ($catIdMap[(int)$pr['category_id']] ?? null) : null;

                $prodIns->execute([
                    substr((string)$pr['name'], 0, 255),
                    substr($uniqueSlug, 0, 255),
                    isset($pr['short_description']) ? (string)$pr['short_description'] : null,
                    isset($pr['description']) ? (string)$pr['description'] : null,
                    isset($pr['specs']) ? (string)$pr['specs'] : null,
                    round(max(0.0, (float)($pr['price'] ?? 0)), 2),
                    isset($pr['compare_price']) && $pr['compare_price'] !== null && $pr['compare_price'] !== '' ? round(max(0.0, (float)$pr['compare_price']), 2) : null,
                    isset($pr['cost_price']) && $pr['cost_price'] !== null && $pr['cost_price'] !== '' ? round(max(0.0, (float)$pr['cost_price']), 2) : null,
                    isset($pr['sku']) ? substr((string)$pr['sku'], 0, 100) : null,
                    isset($pr['barcode']) ? substr((string)$pr['barcode'], 0, 100) : null,
                    isset($pr['track_quantity']) ? ((int)$pr['track_quantity'] ? 1 : 0) : 1,
                    max(0, (int)($pr['quantity'] ?? 0)),
                    max(0, (int)($pr['low_stock_threshold'] ?? 5)),
                    isset($pr['is_active']) ? ((int)$pr['is_active'] ? 1 : 0) : 1,
                    !empty($pr['has_variants']) ? 1 : 0,
                    isset($pr['option1_name']) ? substr((string)$pr['option1_name'], 0, 100) : 'Color',
                    isset($pr['option2_name']) ? substr((string)$pr['option2_name'], 0, 100) : 'Talla',
                    isset($pr['option3_name']) && $pr['option3_name'] !== null ? substr((string)$pr['option3_name'], 0, 100) : null,
                    $catNew,
                    $this->sanitizeAssetPath($pr['featured_image'] ?? self::DEFAULT_IMAGE),
                    $this->sanitizeDateTime($pr['created_at'] ?? null),
                ]);
                $newId = (int)$this->pdo->lastInsertId();
                $existingProdSlugs[$uniqueSlug] = $newId;
                if ($oldId > 0) {
                    $prodIdMap[$oldId] = $newId;
                }
                $imported['products']++;
            }

            // 5. Variantes de producto
            $varIns = $this->pdo->prepare(
                "INSERT INTO {$this->t('product_variants')}
                 (`product_id`, `title`, `sku`, `price`, `compare_price`, `quantity`, `image_url`, `short_description`, `description`, `specs`, `created_at`)
                 VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)"
            );
            foreach ((array)($data['variants'] ?? []) as $vr) {
                if (!is_array($vr) || empty($vr['title'])) {
                    continue;
                }
                $newProdId = $prodIdMap[(int)($vr['product_id'] ?? 0)] ?? 0;
                if ($newProdId <= 0) {
                    continue;
                }
                $oldId = (int)($vr['id'] ?? 0);
                $varIns->execute([
                    $newProdId,
                    substr((string)$vr['title'], 0, 255),
                    isset($vr['sku']) ? substr((string)$vr['sku'], 0, 100) : null,
                    round(max(0.0, (float)($vr['price'] ?? 0)), 2),
                    isset($vr['compare_price']) && $vr['compare_price'] !== null && $vr['compare_price'] !== '' ? round(max(0.0, (float)$vr['compare_price']), 2) : null,
                    max(0, (int)($vr['quantity'] ?? 0)),
                    $this->sanitizeAssetPath($vr['image_url'] ?? self::DEFAULT_IMAGE),
                    isset($vr['short_description']) ? (string)$vr['short_description'] : null,
                    isset($vr['description']) ? (string)$vr['description'] : null,
                    isset($vr['specs']) ? (string)$vr['specs'] : null,
                    $this->sanitizeDateTime($vr['created_at'] ?? null),
                ]);
                $newId = (int)$this->pdo->lastInsertId();
                if ($oldId > 0) {
                    $varIdMap[$oldId] = $newId;
                }
                $imported['variants']++;
            }

            // 5b. Relación variante-atributos
            $vavRows = [];
            foreach ((array)($data['variant_attribute_values'] ?? []) as $vav) {
                if (!is_array($vav)) {
                    continue;
                }
                $nv = $varIdMap[(int)($vav['variant_id'] ?? 0)] ?? 0;
                $na = $attrValIdMap[(int)($vav['attribute_value_id'] ?? 0)] ?? 0;
                if ($nv > 0 && $na > 0) {
                    $vavRows[] = [$nv, $na];
                }
            }
            if (!empty($vavRows)) {
                $this->bulkInsert('variant_attribute_values', ['variant_id', 'attribute_value_id'], $vavRows, 1000, true);
            }

            // 5c. Galería de imágenes de producto
            $imgRows = [];
            foreach ((array)($data['product_images'] ?? []) as $pi) {
                if (!is_array($pi)) {
                    continue;
                }
                $np = $prodIdMap[(int)($pi['product_id'] ?? 0)] ?? 0;
                $url = $this->sanitizeAssetPath($pi['image_url'] ?? null);
                if ($np > 0 && $url !== null) {
                    $imgRows[] = [$np, $url, (int)($pi['sort_order'] ?? 0)];
                }
            }
            if (!empty($imgRows)) {
                $this->bulkInsert('product_images', ['product_id', 'image_url', 'sort_order'], $imgRows, 500);
            }

            // 6. Cupones
            $existingCoupons = $this->fetchMap("SELECT UPPER(code), id FROM {$this->t('coupons')}");
            $coupRows = [];
            foreach ((array)($data['coupons'] ?? []) as $cp) {
                if (!is_array($cp) || empty($cp['code'])) {
                    continue;
                }
                $code = strtoupper(preg_replace('/[^A-Za-z0-9_-]/', '', (string)$cp['code']));
                if ($code === '' || isset($existingCoupons[$code])) {
                    continue;
                }
                $existingCoupons[$code] = 1;
                $spendRule = in_array((string)($cp['spend_rule'] ?? 'min'), ['min', 'exact', 'range'], true) ? (string)$cp['spend_rule'] : 'min';
                $type = (($cp['type'] ?? 'percent') === 'fixed') ? 'fixed' : 'percent';
                $coupRows[] = [
                    substr($code, 0, 50),
                    isset($cp['description']) ? substr((string)$cp['description'], 0, 255) : null,
                    $type,
                    round(max(0.0, (float)($cp['value'] ?? 0)), 2),
                    round(max(0.0, (float)($cp['min_spend'] ?? 0)), 2),
                    $spendRule,
                    isset($cp['max_spend']) && $cp['max_spend'] !== null && $cp['max_spend'] !== '' ? round(max(0.0, (float)$cp['max_spend']), 2) : null,
                    isset($cp['usage_limit']) && $cp['usage_limit'] !== null && $cp['usage_limit'] !== '' ? max(0, (int)$cp['usage_limit']) : null,
                    max(0, (int)($cp['usage_count'] ?? 0)),
                    isset($cp['single_use_per_user']) ? ((int)$cp['single_use_per_user'] ? 1 : 0) : 1,
                    !empty($cp['expires_at']) && preg_match('/^\d{4}-\d{2}-\d{2}$/', (string)$cp['expires_at']) ? (string)$cp['expires_at'] : null,
                    isset($cp['is_active']) ? ((int)$cp['is_active'] ? 1 : 0) : 1,
                ];
            }
            if (!empty($coupRows)) {
                $this->bulkInsert(
                    'coupons',
                    ['code', 'description', 'type', 'value', 'min_spend', 'spend_rule', 'max_spend', 'usage_limit', 'usage_count', 'single_use_per_user', 'expires_at', 'is_active'],
                    $coupRows,
                    200,
                    true
                );
                $imported['coupons'] = count($coupRows);
            }

            // 7. Páginas CMS
            $existingPages = $this->fetchMap("SELECT slug, id FROM {$this->t('pages')}");
            $pageIns = $this->pdo->prepare(
                "INSERT INTO {$this->t('pages')} (`title`, `slug`, `content`, `is_published`, `show_in_footer`) VALUES (?, ?, ?, ?, ?)"
            );
            foreach ((array)($data['pages'] ?? []) as $pg) {
                if (!is_array($pg) || empty($pg['title'])) {
                    continue;
                }
                $slug = self::slugify((string)($pg['slug'] ?? $pg['title']));
                if (isset($existingPages[$slug])) {
                    continue;
                }
                $existingPages[$slug] = 1;
                $pageIns->execute([
                    substr((string)$pg['title'], 0, 180),
                    substr($slug, 0, 180),
                    (string)($pg['content'] ?? ''),
                    isset($pg['is_published']) ? ((int)$pg['is_published'] ? 1 : 0) : 1,
                    isset($pg['show_in_footer']) ? ((int)$pg['show_in_footer'] ? 1 : 0) : 1,
                ]);
                $imported['pages']++;
            }

            // 8. Clientes (protegiendo siempre correos de administradores existentes)
            $existingEmails = $this->fetchMap("SELECT LOWER(email), id FROM {$this->t('users')}");
            $custIns = $this->pdo->prepare(
                "INSERT INTO {$this->t('users')} (`name`, `email`, `password`, `phone`, `address`, `role`, `is_active`, `created_at`)
                 VALUES (?, ?, '', ?, ?, 'customer', ?, ?)"
            );
            foreach ((array)($data['customers'] ?? []) as $cu) {
                if (!is_array($cu) || empty($cu['email'])) {
                    continue;
                }
                $oldId = (int)($cu['id'] ?? 0);
                $emailLower = strtolower(trim((string)$cu['email']));
                if (!filter_var($emailLower, FILTER_VALIDATE_EMAIL) || isset($adminEmails[$emailLower])) {
                    continue;
                }
                if (isset($existingEmails[$emailLower])) {
                    if ($oldId > 0) {
                        $custIdMap[$oldId] = (int)$existingEmails[$emailLower];
                    }
                    continue;
                }
                $custIns->execute([
                    substr((string)($cu['name'] ?? 'Cliente'), 0, 150),
                    substr($emailLower, 0, 150),
                    isset($cu['phone']) ? substr((string)$cu['phone'], 0, 50) : null,
                    isset($cu['address']) ? (string)$cu['address'] : null,
                    isset($cu['is_active']) ? ((int)$cu['is_active'] ? 1 : 0) : 1,
                    $this->sanitizeDateTime($cu['created_at'] ?? null),
                ]);
                $newId = (int)$this->pdo->lastInsertId();
                $existingEmails[$emailLower] = $newId;
                if ($oldId > 0) {
                    $custIdMap[$oldId] = $newId;
                }
                $imported['customers']++;
            }

            // 9. Pedidos
            $existingOrderNums = $this->fetchMap("SELECT order_number, id FROM {$this->t('orders')}");
            $validStatuses = ['pending', 'processing', 'packing', 'shipped', 'out_for_delivery', 'delivered', 'completed', 'cancelled', 'returned'];
            $validPayStatuses = ['unpaid', 'paid', 'refunded'];

            $orderIns = $this->pdo->prepare(
                "INSERT INTO {$this->t('orders')}
                 (`order_number`, `customer_id`, `customer_name`, `customer_email`, `customer_phone`, `shipping_address`,
                  `subtotal`, `discount_amount`, `coupon_code`, `shipping_amount`, `tax_amount`, `total`, `status`,
                  `payment_method`, `payment_status`, `carrier`, `tracking_number`, `estimated_delivery`, `cancel_reason`,
                  `stock_restored`, `notes`, `created_at`)
                 VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)"
            );
            foreach ((array)($data['orders'] ?? []) as $or) {
                if (!is_array($or) || empty($or['order_number'])) {
                    continue;
                }
                $oldId = (int)($or['id'] ?? 0);
                $oNum = substr((string)$or['order_number'], 0, 50);
                if (isset($existingOrderNums[$oNum])) {
                    $oNum = substr($oNum, 0, 42) . '-I' . substr(bin2hex(random_bytes(3)), 0, 5);
                }
                $existingOrderNums[$oNum] = 1;
                $newCustId = !empty($or['customer_id']) ? ($custIdMap[(int)$or['customer_id']] ?? null) : null;
                $st = in_array((string)($or['status'] ?? 'pending'), $validStatuses, true) ? (string)$or['status'] : 'pending';
                $pst = in_array((string)($or['payment_status'] ?? 'unpaid'), $validPayStatuses, true) ? (string)$or['payment_status'] : 'unpaid';

                $orderIns->execute([
                    $oNum,
                    $newCustId,
                    substr((string)($or['customer_name'] ?? 'Cliente'), 0, 150),
                    substr((string)($or['customer_email'] ?? 'cliente@ejemplo.com'), 0, 150),
                    isset($or['customer_phone']) ? substr((string)$or['customer_phone'], 0, 50) : null,
                    (string)($or['shipping_address'] ?? 'Dirección registrada'),
                    round(max(0.0, (float)($or['subtotal'] ?? 0)), 2),
                    round(max(0.0, (float)($or['discount_amount'] ?? 0)), 2),
                    !empty($or['coupon_code']) ? substr((string)$or['coupon_code'], 0, 50) : null,
                    round(max(0.0, (float)($or['shipping_amount'] ?? 0)), 2),
                    round(max(0.0, (float)($or['tax_amount'] ?? 0)), 2),
                    round(max(0.0, (float)($or['total'] ?? 0)), 2),
                    $st,
                    substr((string)($or['payment_method'] ?? 'cod'), 0, 100),
                    $pst,
                    isset($or['carrier']) ? substr((string)$or['carrier'], 0, 100) : null,
                    isset($or['tracking_number']) ? substr((string)$or['tracking_number'], 0, 100) : null,
                    !empty($or['estimated_delivery']) && preg_match('/^\d{4}-\d{2}-\d{2}$/', (string)$or['estimated_delivery']) ? (string)$or['estimated_delivery'] : null,
                    isset($or['cancel_reason']) ? substr((string)$or['cancel_reason'], 0, 255) : null,
                    !empty($or['stock_restored']) ? 1 : 0,
                    isset($or['notes']) ? (string)$or['notes'] : null,
                    $this->sanitizeDateTime($or['created_at'] ?? null),
                ]);
                $newId = (int)$this->pdo->lastInsertId();
                if ($oldId > 0) {
                    $orderIdMap[$oldId] = $newId;
                }
                $imported['orders']++;
            }

            // 10. Líneas de pedido
            $itemRows = [];
            foreach ((array)($data['order_items'] ?? []) as $it) {
                if (!is_array($it)) {
                    continue;
                }
                $newOrdId = $orderIdMap[(int)($it['order_id'] ?? 0)] ?? 0;
                if ($newOrdId <= 0) {
                    continue;
                }
                $newProdId = !empty($it['product_id']) ? ($prodIdMap[(int)$it['product_id']] ?? null) : null;
                $newVarId = !empty($it['variant_id']) ? ($varIdMap[(int)$it['variant_id']] ?? null) : null;
                $itemRows[] = [
                    $newOrdId,
                    $newProdId,
                    $newVarId,
                    substr((string)($it['product_name'] ?? 'Prenda'), 0, 255),
                    isset($it['variant_title']) ? substr((string)$it['variant_title'], 0, 255) : null,
                    isset($it['sku']) ? substr((string)$it['sku'], 0, 100) : null,
                    round(max(0.0, (float)($it['price'] ?? 0)), 2),
                    max(1, (int)($it['quantity'] ?? 1)),
                    round(max(0.0, (float)($it['total'] ?? 0)), 2),
                ];
            }
            if (!empty($itemRows)) {
                $this->bulkInsert(
                    'order_items',
                    ['order_id', 'product_id', 'variant_id', 'product_name', 'variant_title', 'sku', 'price', 'quantity', 'total'],
                    $itemRows,
                    600
                );
                $imported['order_items'] = count($itemRows);
            }

            // 11. Historial de pedidos
            $histRows = [];
            foreach ((array)($data['order_history'] ?? []) as $oh) {
                if (!is_array($oh)) {
                    continue;
                }
                $newOrdId = $orderIdMap[(int)($oh['order_id'] ?? 0)] ?? 0;
                if ($newOrdId <= 0) {
                    continue;
                }
                $histRows[] = [
                    $newOrdId,
                    substr((string)($oh['status'] ?? 'pending'), 0, 50),
                    isset($oh['comment']) ? (string)$oh['comment'] : null,
                    substr((string)($oh['actor'] ?? 'system'), 0, 50),
                    $this->sanitizeDateTime($oh['created_at'] ?? null),
                ];
            }
            if (!empty($histRows)) {
                $this->bulkInsert('order_history', ['order_id', 'status', 'comment', 'actor', 'created_at'], $histRows, 800);
            }

            // 12. Reseñas
            $revRows = [];
            $validRevStatuses = ['pending', 'approved', 'rejected', 'hidden'];
            foreach ((array)($data['reviews'] ?? []) as $rv) {
                if (!is_array($rv)) {
                    continue;
                }
                $newProdId = $prodIdMap[(int)($rv['product_id'] ?? 0)] ?? 0;
                if ($newProdId <= 0) {
                    continue;
                }
                $newOrdId = !empty($rv['order_id']) ? ($orderIdMap[(int)$rv['order_id']] ?? null) : null;
                $newCustId = !empty($rv['customer_id']) ? ($custIdMap[(int)$rv['customer_id']] ?? null) : null;
                $rSt = in_array((string)($rv['status'] ?? 'approved'), $validRevStatuses, true) ? (string)$rv['status'] : 'approved';
                $revRows[] = [
                    $newProdId,
                    $newOrdId,
                    $newCustId,
                    substr((string)($rv['customer_name'] ?? 'Cliente'), 0, 150),
                    substr((string)($rv['customer_email'] ?? 'cliente@ejemplo.com'), 0, 150),
                    max(1, min(5, (int)($rv['rating'] ?? 5))),
                    isset($rv['title']) ? substr((string)$rv['title'], 0, 255) : null,
                    (string)($rv['comment'] ?? ''),
                    isset($rv['admin_reply']) ? (string)$rv['admin_reply'] : null,
                    !empty($rv['admin_replied_at']) ? $this->sanitizeDateTime($rv['admin_replied_at']) : null,
                    $rSt,
                    !empty($rv['is_featured']) ? 1 : 0,
                    $this->sanitizeDateTime($rv['created_at'] ?? null),
                ];
            }
            if (!empty($revRows)) {
                $this->bulkInsert(
                    'reviews',
                    ['product_id', 'order_id', 'customer_id', 'customer_name', 'customer_email', 'rating', 'title', 'comment', 'admin_reply', 'admin_replied_at', 'status', 'is_featured', 'created_at'],
                    $revRows,
                    500
                );
                $imported['reviews'] = count($revRows);
            }

            // 13. Movimientos Kardex
            $kRows = [];
            foreach ((array)($data['inventory_movements'] ?? []) as $km) {
                if (!is_array($km)) {
                    continue;
                }
                $newProdId = $prodIdMap[(int)($km['product_id'] ?? 0)] ?? 0;
                if ($newProdId <= 0) {
                    continue;
                }
                $newVarId = !empty($km['variant_id']) ? ($varIdMap[(int)$km['variant_id']] ?? null) : null;
                $kRows[] = [
                    $newProdId,
                    $newVarId,
                    (int)($km['change_amount'] ?? 0),
                    max(0, (int)($km['previous_qty'] ?? 0)),
                    max(0, (int)($km['new_qty'] ?? 0)),
                    substr((string)($km['type'] ?? 'adjustment'), 0, 50),
                    isset($km['reference']) ? substr((string)$km['reference'], 0, 100) : null,
                    isset($km['note']) ? substr((string)$km['note'], 0, 255) : null,
                    $this->sanitizeDateTime($km['created_at'] ?? null),
                ];
            }
            if (!empty($kRows)) {
                $this->bulkInsert(
                    'inventory_movements',
                    ['product_id', 'variant_id', 'change_amount', 'previous_qty', 'new_qty', 'type', 'reference', 'note', 'created_at'],
                    $kRows,
                    600
                );
                $imported['kardex'] = count($kRows);
            }

            // 14. Suscriptores Newsletter
            $nlRows = [];
            foreach ((array)($data['newsletter_subscribers'] ?? []) as $nl) {
                if (!is_array($nl) || empty($nl['email'])) {
                    continue;
                }
                $email = strtolower(trim((string)$nl['email']));
                if (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
                    continue;
                }
                $newCustId = !empty($nl['customer_id']) ? ($custIdMap[(int)$nl['customer_id']] ?? null) : null;
                $st = (($nl['status'] ?? 'active') === 'unsubscribed') ? 'unsubscribed' : 'active';
                $nlRows[] = [
                    substr($email, 0, 180),
                    $newCustId,
                    substr((string)($nl['source'] ?? 'footer'), 0, 60),
                    $st,
                    $this->sanitizeDateTime($nl['created_at'] ?? null),
                ];
            }
            if (!empty($nlRows)) {
                $this->bulkInsert(
                    'newsletter_subscribers',
                    ['email', 'customer_id', 'source', 'status', 'created_at'],
                    $nlRows,
                    600,
                    true
                );
                $imported['subscribers'] = count($nlRows);
            }

            $this->pdo->commit();
        } catch (\Throwable $e) {
            if ($this->pdo->inTransaction()) {
                $this->pdo->rollBack();
            }
            throw $e;
        }

        $this->syncCouponUsageCounts();
        $this->analyzeTables();

        return [
            'ok' => true,
            'mode' => $mode,
            'imported' => $imported,
            'stats' => $this->getStoreStats(),
        ];
    }

    // =========================================================================
    // UTILIDADES INTERNAS
    // =========================================================================

    private function bulkInsert(string $table, array $columns, array $rows, int $chunkSize = 400, bool $ignore = false): void {
        if (empty($rows)) {
            return;
        }
        $colCount = count($columns);
        $colSql = implode(', ', array_map(static fn($c) => "`{$c}`", $columns));
        $rowPh = '(' . implode(',', array_fill(0, $colCount, '?')) . ')';
        $kw = $ignore ? 'INSERT IGNORE INTO' : 'INSERT INTO';
        $tblSql = $this->t($table);

        foreach (array_chunk($rows, $chunkSize) as $chunk) {
            $sql = "{$kw} {$tblSql} ({$colSql}) VALUES " . implode(',', array_fill(0, count($chunk), $rowPh));
            $flat = [];
            foreach ($chunk as $r) {
                foreach ($r as $v) {
                    $flat[] = $v;
                }
            }
            $stmt = $this->pdo->prepare($sql);
            $stmt->execute($flat);
        }
    }

    private function getSetting(string $key, string $default = ''): string {
        try {
            $st = $this->pdo->prepare("SELECT setting_value FROM {$this->t('settings')} WHERE setting_key = ? LIMIT 1");
            $st->execute([$key]);
            $val = $st->fetchColumn();
            return ($val !== false && $val !== null && $val !== '') ? (string)$val : $default;
        } catch (\Throwable $e) {
            return $default;
        }
    }

    private function upsertSetting(string $key, string $value): void {
        $st = $this->pdo->prepare(
            "INSERT INTO {$this->t('settings')} (`setting_key`, `setting_value`) VALUES (?, ?)
             ON DUPLICATE KEY UPDATE `setting_value` = VALUES(`setting_value`)"
        );
        $st->execute([$key, $value]);
    }

    private function fetchMap(string $sql): array {
        $rows = $this->pdo->query($sql)->fetchAll(PDO::FETCH_NUM);
        $map = [];
        foreach ($rows as $r) {
            $map[(string)$r[0]] = $r[1];
        }
        return $map;
    }

    private function makeUniqueValue(string $base, array $existingMap): string {
        if (!isset($existingMap[$base])) {
            return $base;
        }
        $n = 2;
        while (isset($existingMap["{$base}-{$n}"])) {
            $n++;
            if ($n > 500) {
                return $base . '-' . substr(bin2hex(random_bytes(3)), 0, 6);
            }
        }
        return "{$base}-{$n}";
    }

    private function sanitizeAssetPath($path): ?string {
        if (!is_string($path) || trim($path) === '') {
            return self::DEFAULT_IMAGE;
        }
        $clean = str_replace('\\', '/', trim($path));
        if (str_contains($clean, '..') || preg_match('#^(javascript|data):#i', $clean)) {
            return self::DEFAULT_IMAGE;
        }
        if (str_starts_with($clean, 'assets/') || str_starts_with($clean, 'uploads/')) {
            return substr($clean, 0, 255);
        }
        return self::DEFAULT_IMAGE;
    }

    private function sanitizeDateTime($value): string {
        if (is_string($value) && preg_match('/^\d{4}-\d{2}-\d{2}( \d{2}:\d{2}:\d{2})?$/', trim($value))) {
            $v = trim($value);
            return strlen($v) === 10 ? ($v . ' 12:00:00') : $v;
        }
        return date('Y-m-d H:i:s');
    }

    public static function slugify(string $text): string {
        $text = strtolower(trim($text));
        $repl = ['á' => 'a', 'é' => 'e', 'í' => 'i', 'ó' => 'o', 'ú' => 'u', 'ñ' => 'n', 'ü' => 'u'];
        $text = strtr($text, $repl);
        $text = preg_replace('/[^a-z0-9]+/', '-', $text);
        return trim((string)$text, '-') ?: 'item';
    }

    /**
     * Taxonomía jerárquica completa de Tienda de Ropa (6 padres + 18 subcategorías = 24 categorías).
     */
    private static function fashionTaxonomy(): array {
        return [
            [
                'name' => 'Prendas Superiores',
                'slug' => 'prendas-superiores',
                'description' => 'Polos de algodón pima, camisas casuales, blusas fluidas y poleras urbanas.',
                'children' => [
                    [
                        'name' => 'Polos & Camisetas',
                        'slug' => 'polos-camisetas',
                        'description' => 'Polos básicos, cuello redondo, Henley y corte oversize en algodón peruano.',
                        'sku_prefix' => 'POL',
                        'kind' => 'clothing',
                        'price_min' => 39.00,
                        'price_max' => 89.00,
                        'garments' => ['Polo Oversize Algodón Pima', 'Camiseta Cuello Redondo', 'Polo Piqué Manga Corta', 'Top Ribbed Sin Mangas', 'Polo Boxy Fit Heavyweight', 'Camiseta Henley Manga Larga'],
                        'fabrics' => ['100% Algodón Pima 220gsm', 'Algodón Orgánico Peinado 200gsm', 'Jersey Elastizado 95% Algodón 5% Elastano', 'Algodón Flame Ligero'],
                    ],
                    [
                        'name' => 'Camisas & Blusas',
                        'slug' => 'camisas-blusas',
                        'description' => 'Camisas Oxford, de lino y blusas satinadas para oficina o fin de semana.',
                        'sku_prefix' => 'CAM',
                        'kind' => 'clothing',
                        'price_min' => 79.00,
                        'price_max' => 159.00,
                        'garments' => ['Camisa Oxford Slim Fit', 'Camisa de Lino Natural', 'Blusa Fluida Cuello Mao', 'Camisa Denim Lavado Suave', 'Blusa Satinada Manga Abullonada', 'Camisa Guayabera Moderna'],
                        'fabrics' => ['Lino Europeo 55% / Algodón 45%', 'Popelina 100% Algodón Egipcio', 'Seda Viscosa Eco-Friendly', 'Tejido Oxford Peinado'],
                    ],
                    [
                        'name' => 'Poleras & Sudaderas',
                        'slug' => 'poleras-sudaderas',
                        'description' => 'Hoodies con capucha, crewneck franceses y poleras con cierre completo.',
                        'sku_prefix' => 'SUD',
                        'kind' => 'clothing',
                        'price_min' => 99.00,
                        'price_max' => 189.00,
                        'garments' => ['Polera Hoodie French Terry', 'Sudadera Crewneck Minimal', 'Polera Full-Zip Urbana', 'Sweater Tejido Punto Inglés', 'Cárdigan Abierto Acanalado', 'Polera Crop Relaxed'],
                        'fabrics' => ['French Terry 340gsm 100% Algodón', 'Felpa Cardada Térmica 360gsm', 'Tejido de Punto Algodón-Acrílico', 'Algodón Perchado Ultra Suave'],
                    ],
                ],
            ],
            [
                'name' => 'Prendas Inferiores',
                'slug' => 'prendas-inferiores',
                'description' => 'Jeans de denim premium, pantalones chinos, joggers, shorts y faldas.',
                'children' => [
                    [
                        'name' => 'Jeans & Denim',
                        'slug' => 'jeans-denim',
                        'description' => 'Cortes Straight, Mom Fit, Wide Leg y Slim en lavados atemporales.',
                        'sku_prefix' => 'JEA',
                        'kind' => 'clothing',
                        'price_min' => 119.00,
                        'price_max' => 219.00,
                        'garments' => ['Jean Straight Fit Indigo', 'Jean Mom Fit Tiro Alto', 'Jean Wide Leg Vintage', 'Jean Slim Stretch Selvedge', 'Jean Baggy Carpintero', 'Jean Bootcut Negro Lavado'],
                        'fabrics' => ['Denim 12.5oz 99% Algodón 1% Elastano', 'Denim Rígido 13oz 100% Algodón', 'Denim Stretch Comfort 11oz', 'Denim Ecológico Lavado Ozono'],
                    ],
                    [
                        'name' => 'Pantalones & Joggers',
                        'slug' => 'pantalones-joggers',
                        'description' => 'Pantalones chinos, cargo urbanos, sastreros de pinzas y joggers cómodos.',
                        'sku_prefix' => 'PAN',
                        'kind' => 'clothing',
                        'price_min' => 95.00,
                        'price_max' => 195.00,
                        'garments' => ['Pantalón Chino Gabardina', 'Jogger Cargo Bolsillos Laterales', 'Pantalón Sastrero de Pinzas', 'Pantalón Palazzo Lino', 'Jogger French Terry Urbano', 'Pantalón Culotte Tiro Alto'],
                        'fabrics' => ['Gabardina Twill 98% Algodón 2% Spandex', 'Lino-Viscosa Transpirable', 'Crepé Sastrero Caída Fluida', 'Ripstop Algodón Técnico'],
                    ],
                    [
                        'name' => 'Shorts & Faldas',
                        'slug' => 'shorts-faldas',
                        'description' => 'Bermudas de lino, shorts denim y faldas midi para días cálidos.',
                        'sku_prefix' => 'SHF',
                        'kind' => 'clothing',
                        'price_min' => 65.00,
                        'price_max' => 139.00,
                        'garments' => ['Bermuda Chino Clásica', 'Short Denim Desflecado', 'Falda Midi Plisada', 'Short Deportivo Algodón', 'Falda Lápiz Elastizada', 'Bermuda Cargo Ligera'],
                        'fabrics' => ['Twill Ligero 100% Algodón', 'Denim 11oz Suavizado', 'Sarga Viscosa Satinada', 'Lino Lavado a la Piedra'],
                    ],
                ],
            ],
            [
                'name' => 'Vestidos & Conjuntos',
                'slug' => 'vestidos-conjuntos',
                'description' => 'Vestidos de día, opciones elegantes de noche y conjuntos coordinados.',
                'children' => [
                    [
                        'name' => 'Vestidos Casuales',
                        'slug' => 'vestidos-casuales',
                        'description' => 'Vestidos camisero, midi en lino y cortes frescos de uso diario.',
                        'sku_prefix' => 'VCA',
                        'kind' => 'clothing',
                        'price_min' => 109.00,
                        'price_max' => 210.00,
                        'garments' => ['Vestido Camisero de Lino', 'Vestido Midi Cruzado', 'Vestido Ribbed Manga Corta', 'Vestido Boho Estampado', 'Vestido Trapecio Algodón', 'Vestido Halter Verano'],
                        'fabrics' => ['100% Lino Natural Lavado', 'Algodón Pima Canalé', 'Viscosa Fluida Transpirable', 'Muselina Doble Gasa'],
                    ],
                    [
                        'name' => 'Vestidos de Noche',
                        'slug' => 'vestidos-noche',
                        'description' => 'Diseños elegantes en satén, crepé y siluetas estructuradas.',
                        'sku_prefix' => 'VNO',
                        'kind' => 'clothing',
                        'price_min' => 169.00,
                        'price_max' => 349.00,
                        'garments' => ['Vestido Slip Satén Midi', 'Vestido Largo Escote Espalda', 'Vestido Cóctel Drapeado', 'Vestido Asimétrico Crepé', 'Vestido Gala Abertura Lateral', 'Vestido Velvet Noche'],
                        'fabrics' => ['Satén Duchesse Brillante', 'Crepé Elastizado Alta Costura', 'Terciopelo Seda Mix', 'Chiffon Plisado Forrado'],
                    ],
                    [
                        'name' => 'Conjuntos Urbanos',
                        'slug' => 'conjuntos-urbanos',
                        'description' => 'Sets coordinados de dos piezas en punto, lino y estilo athleisure.',
                        'sku_prefix' => 'CON',
                        'kind' => 'clothing',
                        'price_min' => 139.00,
                        'price_max' => 269.00,
                        'garments' => ['Conjunto Lino Camisa + Pantalón', 'Set Athleisure Hoodie + Jogger', 'Conjunto Punto Top + Falda', 'Set Sastrero Chaleco + Pantalón', 'Conjunto Verano Blusa + Short', 'Set Loungewear Algodón'],
                        'fabrics' => ['Lino-Algodón Fresco', 'French Terry Premium 320gsm', 'Punto Acanalado Suave', 'Sarga Sastrera Ligera'],
                    ],
                ],
            ],
            [
                'name' => 'Abrigos & Chaquetas',
                'slug' => 'abrigos-chaquetas',
                'description' => 'Casacas denim y cuero ecológico, blazers estructurados y abrigos de invierno.',
                'children' => [
                    [
                        'name' => 'Casacas Denim & Cuero',
                        'slug' => 'casacas-denim-cuero',
                        'description' => 'Casacas trucker denim, biker efecto cuero y bomber urbanas.',
                        'sku_prefix' => 'CAS',
                        'kind' => 'clothing',
                        'price_min' => 149.00,
                        'price_max' => 319.00,
                        'garments' => ['Casaca Trucker Denim Clásica', 'Casaca Biker Eco-Cuero', 'Chaqueta Bomber Satinada', 'Casaca Sherpa Forrada', 'Sobrecamisa Pana Gruesa', 'Casaca Cortaviento Urbana'],
                        'fabrics' => ['Denim 13.5oz Lavado Vintage', 'Cuero Vegano Premium Forrado', 'Nylon Técnico Repelente al Agua', 'Pana 100% Algodón 12 Bastones'],
                    ],
                    [
                        'name' => 'Blazers & Sacos',
                        'slug' => 'blazers-sacos',
                        'description' => 'Blazers cruzados, cortes oversize y sacos ligeros para oficina.',
                        'sku_prefix' => 'BLA',
                        'kind' => 'clothing',
                        'price_min' => 179.00,
                        'price_max' => 369.00,
                        'garments' => ['Blazer Oversize Doble Botón', 'Saco Sastrero Entallado', 'Blazer de Lino Desestructurado', 'Blazer Tweed Clásico', 'Saco Cruzado Solapa Pico', 'Blazer Corto Moderno'],
                        'fabrics' => ['Paño Sastrero Lana-Viscosa', 'Lino-Algodón con Forro Bemberg', 'Crepé Estructurado Antiarrugas', 'Tweed Tejido Fantasía'],
                    ],
                    [
                        'name' => 'Abrigos & Parkas',
                        'slug' => 'abrigos-parkas',
                        'description' => 'Trench coats impermeables, abrigos largos de paño y parkas térmicas.',
                        'sku_prefix' => 'ABR',
                        'kind' => 'clothing',
                        'price_min' => 219.00,
                        'price_max' => 459.00,
                        'garments' => ['Trench Coat Gabardina Clásico', 'Abrigo Largo Paño de Lana', 'Parka Impermeable Térmica', 'Chaqueta Puffer Ultraligera', 'Abrigo Batín con Cinturón', 'Parka Urbana Capucha Desmontable'],
                        'fabrics' => ['Paño de Lana 70% / Poliéster 30%', 'Gabardina Hidrófuga Premium', 'Relleno Térmico Reciclado Ultraligero', 'Softshell Cortaviento 3 Capas'],
                    ],
                ],
            ],
            [
                'name' => 'Calzado',
                'slug' => 'calzado',
                'description' => 'Zapatillas minimalistas, botas de cuero y calzado cómodo de temporada.',
                'children' => [
                    [
                        'name' => 'Zapatillas Urbanas',
                        'slug' => 'zapatillas-urbanas',
                        'description' => 'Sneakers de cuero, lona orgánica y suelas amortiguadas para ciudad.',
                        'sku_prefix' => 'ZAP',
                        'kind' => 'footwear',
                        'price_min' => 139.00,
                        'price_max' => 289.00,
                        'garments' => ['Zapatillas Court Cuero Blanco', 'Sneakers Retro Runner Gamuza', 'Zapatillas Chunky Plataforma', 'Zapatillas Lona Orgánica Low', 'Sneakers Knit Transpirables', 'Zapatillas Urban Classic'],
                        'fabrics' => ['Cuero Vacuno Genuino + Suela Caucho', 'Gamuza Natural + Malla Respirable', 'Lona 100% Algodón Orgánico', 'Tejido Knit Elástico + Plantilla EVA'],
                    ],
                    [
                        'name' => 'Botas & Botines',
                        'slug' => 'botas-botines',
                        'description' => 'Botines Chelsea, borcegos con suela track y botas urbanas.',
                        'sku_prefix' => 'BOT',
                        'kind' => 'footwear',
                        'price_min' => 189.00,
                        'price_max' => 379.00,
                        'garments' => ['Botín Chelsea Cuero Liso', 'Bota Militar Suela Track', 'Botín Gamuza Taco Bloque', 'Bota Texana Urbana', 'Botín Acordonado Piel Mate', 'Bota Alta Caño Flexible'],
                        'fabrics' => ['Cuero Curtido Vegetal + Suela Antideslizante', 'Gamuza Hidrofugada + Forro Textil', 'Eco-Cuero Alta Resistencia', 'Nubuck Premium + Plantilla Acolchada'],
                    ],
                    [
                        'name' => 'Sandalias & Mocasines',
                        'slug' => 'sandalias-mocasines',
                        'description' => 'Mocasines penny loafer, alpargatas y sandalias anatómicas.',
                        'sku_prefix' => 'MOC',
                        'kind' => 'footwear',
                        'price_min' => 99.00,
                        'price_max' => 229.00,
                        'garments' => ['Mocasín Penny Loafer Cuero', 'Sandalia Anatómica Doble Hebilla', 'Alpargata Lino Suela Yute', 'Mocasín Driver Gamuza', 'Sandalia Tiras Cruzadas Piel', 'Mule Destalonado Minimal'],
                        'fabrics' => ['Cuero Flexible + Plantilla Anatómica', 'Corcho Natural + Gamuza Suave', 'Lino Natural + Trenzado de Yute', 'Piel Napa + Suela Antideslizante'],
                    ],
                ],
            ],
            [
                'name' => 'Accesorios de Moda',
                'slug' => 'accesorios-moda',
                'description' => 'Bolsos, mochilas urbanas, gorras, cinturones de cuero y bufandas.',
                'children' => [
                    [
                        'name' => 'Bolsos & Mochilas',
                        'slug' => 'bolsos-mochilas',
                        'description' => 'Tote bags, bandoleras minimalistas y mochilas urbanas resistentes.',
                        'sku_prefix' => 'BOL',
                        'kind' => 'accessory',
                        'price_min' => 69.00,
                        'price_max' => 219.00,
                        'garments' => ['Tote Bag Lona Heavyweight', 'Mochila Urbana Impermeable 15"', 'Bandolera Crossbody Cuero', 'Bolso Shopper Estructurado', 'Morral Minimalista Diario', 'Riñonera Urbana Nylon'],
                        'fabrics' => ['Lona Encerada 16oz Impermeable', 'Eco-Cuero Grano Fino con Forro', 'Nylon Balístico Reciclado', 'Cuero Vacuno Curtido Artesanal'],
                    ],
                    [
                        'name' => 'Gorras & Sombreros',
                        'slug' => 'gorras-sombreros',
                        'description' => 'Gorras dad cap, bucket hats de algodón y gorros tejidos de lana.',
                        'sku_prefix' => 'GOR',
                        'kind' => 'accessory',
                        'price_min' => 35.00,
                        'price_max' => 89.00,
                        'garments' => ['Gorra Dad Cap Algodón Lavado', 'Bucket Hat Reversible Urbano', 'Beanie Tejido Acanalado', 'Sombrero Fedora Fieltro', 'Gorra Trucker Malla Clásica', 'Boina Francesa Paño'],
                        'fabrics' => ['Sarga 100% Algodón Lavado', 'Fieltro de Lana Merino', 'Tejido Acanalado Lana-Algodón', 'Canvas Ligero Respirable'],
                    ],
                    [
                        'name' => 'Cinturones & Bufandas',
                        'slug' => 'cinturones-bufandas',
                        'description' => 'Cinturones reversibles, bufandas de alpaca y pañuelos estampados.',
                        'sku_prefix' => 'CIN',
                        'kind' => 'accessory',
                        'price_min' => 39.00,
                        'price_max' => 129.00,
                        'garments' => ['Cinturón Cuero Hebilla Cepillada', 'Bufanda Baby Alpaca Clásica', 'Pañuelo Seda Estampado', 'Cinturón Trenzado Elástico', 'Pashmina Tejido Suave', 'Guantes Tejidos Tacto Suave'],
                        'fabrics' => ['100% Cuero Genuino + Hebilla Zamak', 'Mezcla Baby Alpaca 60% / Lana 40%', 'Sarga de Seda Natural', 'Algodón Trenzado Alta Elasticidad'],
                    ],
                ],
            ],
        ];
    }
}
