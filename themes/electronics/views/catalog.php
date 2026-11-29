<?php
use ShopCMS\Core\ThemeCustomizer;
use ShopCMS\Core\ThemeManager;
use ShopCMS\Core\CatalogHelper;

ThemeManager::renderHeader(get_defined_vars());

$catCfg = $themeConfig['templates']['catalog']['sections'] ?? [];
$hdrSec = $catCfg['catalog_header'] ?? [];
$fltSec = $catCfg['catalog_filters'] ?? [];

$filters = $filters ?? CatalogHelper::sanitizeFilters(['q' => $search ?? '', 'category' => $activeCategory ?? '']);
$totalProducts = (int)($totalProducts ?? count($products ?? []));
$totalPages = (int)($totalPages ?? 1);
$currentPage = (int)($currentPage ?? 1);
$showingFrom = (int)($showingFrom ?? ($totalProducts > 0 ? 1 : 0));
$showingTo = (int)($showingTo ?? count($products ?? []));

$builtInSections = [];

ob_start(); ?>
<section data-theme-section="catalog_header" data-section-label="Cabecera Tech" style="padding: <?= (int)($hdrSec['padding_y'] ?? 16) ?>px 0;">
    <div class="container">
        <div style="padding-bottom: 16px; border-bottom: 1px solid var(--color-border); display: flex; justify-content: space-between; align-items: flex-end; flex-wrap: wrap; gap: 16px;">
            <div>
                <h1 style="font-family: var(--font-mono); font-size: <?= (int)($hdrSec['title_size'] ?? 24) ?>px; font-weight: 700; text-transform: uppercase;" data-theme-field="title"><?= htmlspecialchars($hdrSec['title'] ?? 'Hardware & Dispositivos (Catálogo)') ?></h1>
                <p style="font-size: 13px; color: var(--color-text-light);" data-theme-field="subtitle"><?= htmlspecialchars($hdrSec['subtitle'] ?? 'Arquitectura técnica, componentes y periféricos de alto rendimiento.') ?></p>
            </div>
            <div style="font-family: var(--font-mono); font-size: 12px; color: var(--color-primary); font-weight: 700;">
                TOTAL ITEMS: <?= $totalProducts ?> REGISTRADOS
            </div>
        </div>
    </div>
</section>
<?php $builtInSections['catalog_header'] = ob_get_clean();

ob_start(); ?>
<section data-theme-section="catalog_filters" data-section-label="Filtros de Búsqueda" style="margin-bottom: 20px;">
    <div class="container">
        <div style="background: #FFFFFF; border: 1px solid var(--color-border); border-radius: 8px; padding: 14px 18px;">
            <?= CatalogHelper::renderFilterFields($filters, $categories ?? [], $fltSec, $currency ?? ['symbol' => '$'], [
                'base_url' => $baseUrl,
                'btn_class' => 'btn-tech',
                'btn_style' => 'padding: 9px 18px;',
                'radius' => '4px',
                'search_placeholder' => 'Buscar modelo o SKU (Pro, Max, SKU-01...)',
                'category_placeholder' => 'Todas las familias',
                'total_products' => $totalProducts,
                'showing_from' => $showingFrom,
                'showing_to' => $showingTo,
                'btn_label' => 'Aplicar Filtros',
            ]) ?>
        </div>
    </div>
</section>
<?php $builtInSections['catalog_filters'] = ob_get_clean();

ob_start(); ?>
<section data-theme-section="catalog_grid" data-section-label="Grilla Densa Tech" style="padding-bottom: 40px;">
    <div class="container">
        <?php if (empty($products)): ?>
            <div style="text-align: center; padding: 60px 20px; background: #FFFFFF; border: 1px solid var(--color-border); border-radius: 8px;">
                <h3 style="font-family: var(--font-mono); font-size: 16px;">NO SE REGISTRAN COMPONENTES CON ESTE FILTRO</h3>
                <p style="font-size: 13px; color: var(--color-text-light); margin-top: 8px;">Modifica los criterios para ver hardware disponible.</p>
                <a href="<?= $baseUrl ?>/catalog" class="btn-tech" style="margin-top: 16px;">Ver Catálogo Completo</a>
            </div>
        <?php else: ?>
            <div class="tech-grid">
                <?php foreach ($products as $p): ?>
                    <div class="tech-card">
                        <div class="tech-card-image">
                            <?php if (!empty($p['featured_image'])): ?>
                                <img src="<?= htmlspecialchars(\ShopCMS\Core\ThemeManager::resolveImageUrl((string)$p['featured_image'], $baseUrl), ENT_QUOTES, 'UTF-8') ?>" alt="<?= htmlspecialchars($p['name']) ?>">
                            <?php else: ?>
                                <svg width="40" height="40" viewBox="0 0 24 24" fill="none" stroke="#94A3B8" stroke-width="1.5">
                                    <rect x="2" y="3" width="20" height="14" rx="2" ry="2"></rect>
                                    <line x1="8" y1="21" x2="16" y2="21"></line>
                                    <line x1="12" y1="17" x2="12" y2="21"></line>
                                </svg>
                            <?php endif; ?>
                        </div>
                        <div class="tech-card-body">
                            <span class="tech-badge"><?= htmlspecialchars($p['category_name'] ?? 'HARDWARE') ?></span>
                            <h3 class="tech-title">
                                <a href="<?= $baseUrl ?>/product/<?= htmlspecialchars($p['slug']) ?>"><?= htmlspecialchars($p['name']) ?></a>
                            </h3>
                            <div style="margin-top: auto;">
                                <div class="tech-specs">
                                    <span>STOCK: <?= (int)$p['quantity'] ?>U</span>
                                    <span>SKU: <?= htmlspecialchars($p['sku'] ?? 'N/A') ?></span>
                                </div>
                                <div class="tech-price"><?= $currency['symbol'] ?><?= number_format($p['price'], 2) ?></div>
                                <a href="<?= $baseUrl ?>/product/<?= htmlspecialchars($p['slug']) ?>" class="btn-tech" style="width: 100%; text-align: center;">Ver Especificaciones</a>
                            </div>
                        </div>
                    </div>
                <?php endforeach; ?>
            </div>
            <?= CatalogHelper::renderPagination($baseUrl, $filters, $currentPage, $totalPages, ['radius' => '4px']) ?>
        <?php endif; ?>
    </div>
</section>
<?php $builtInSections['catalog_grid'] = ob_get_clean();
?>

<main class="scms-template-sections" style="padding-top: 24px; padding-bottom: 50px;">
    <?php ThemeCustomizer::renderOrderedSections($themeSlug ?? 'electronics', 'catalog', $builtInSections, $baseUrl); ?>
</main>

<?php ThemeManager::renderFooter(get_defined_vars()); ?>
