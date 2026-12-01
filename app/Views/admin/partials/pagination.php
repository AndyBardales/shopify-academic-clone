<?php
/**
 * Componente reutilizable de paginación del lado servidor para vistas del Panel Admin Polaris.
 * Espera $pagination = ['page' => int, 'per_page' => int, 'total' => int, 'total_pages' => int, 'param' => 'page']
 */
if (empty($pagination) || !is_array($pagination)) {
    return;
}

$pPage = max(1, (int)($pagination['page'] ?? 1));
$pPerPage = max(1, (int)($pagination['per_page'] ?? 25));
$pTotal = max(0, (int)($pagination['total'] ?? 0));
$pTotalPages = max(1, (int)($pagination['total_pages'] ?? 1));
$pParam = (string)($pagination['param'] ?? 'page');
$pAnchor = !empty($pagination['anchor']) ? ('#' . ltrim((string)$pagination['anchor'], '#')) : '';

if ($pTotal === 0) {
    return;
}

$pFrom = (($pPage - 1) * $pPerPage) + 1;
$pTo = min($pTotal, $pPage * $pPerPage);

$pQueryBase = $_GET;
unset($pQueryBase['route'], $pQueryBase[$pParam]);
$pBasePath = strtok((string)($_SERVER['REQUEST_URI'] ?? ''), '?') ?: '';

$pBuildUrl = static function (int $targetPage) use ($pBasePath, $pQueryBase, $pParam, $pAnchor): string {
    $q = $pQueryBase;
    $q[$pParam] = $targetPage;
    return $pBasePath . '?' . http_build_query($q) . $pAnchor;
};

$pWindow = [];
if ($pTotalPages <= 7) {
    $pWindow = range(1, $pTotalPages);
} else {
    $pWindow[] = 1;
    $start = max(2, $pPage - 1);
    $end = min($pTotalPages - 1, $pPage + 1);
    if ($start > 2) {
        $pWindow[] = '...';
    }
    for ($i = $start; $i <= $end; $i++) {
        $pWindow[] = $i;
    }
    if ($end < $pTotalPages - 1) {
        $pWindow[] = '...';
    }
    $pWindow[] = $pTotalPages;
}
?>
<div class="polaris-pagination" style="display: flex; justify-content: space-between; align-items: center; gap: 12px; flex-wrap: wrap; padding: 14px 16px; border-top: 1px solid var(--color-border); font-size: 12.5px; color: var(--color-text-secondary);">
    <div>
        Mostrando <strong style="color: var(--color-text-primary);"><?= number_format($pFrom) ?>–<?= number_format($pTo) ?></strong>
        de <strong style="color: var(--color-text-primary);"><?= number_format($pTotal) ?></strong> registros
        <?php if ($pTotalPages > 1): ?>
            <span>(Página <?= number_format($pPage) ?> de <?= number_format($pTotalPages) ?>)</span>
        <?php endif; ?>
    </div>
    <?php if ($pTotalPages > 1): ?>
        <nav aria-label="Paginación de registros" style="display: flex; align-items: center; gap: 6px; flex-wrap: wrap;">
            <?php if ($pPage > 1): ?>
                <a href="<?= htmlspecialchars($pBuildUrl($pPage - 1), ENT_QUOTES, 'UTF-8') ?>" class="btn btn-secondary btn-sm">Anterior</a>
            <?php else: ?>
                <span class="btn btn-secondary btn-sm" style="opacity: 0.45; pointer-events: none;">Anterior</span>
            <?php endif; ?>

            <?php foreach ($pWindow as $item): ?>
                <?php if ($item === '...'): ?>
                    <span style="padding: 0 4px; color: var(--color-text-muted);">...</span>
                <?php elseif ((int)$item === $pPage): ?>
                    <span class="btn btn-primary btn-sm" aria-current="page" style="min-width: 32px; justify-content: center;"><?= $item ?></span>
                <?php else: ?>
                    <a href="<?= htmlspecialchars($pBuildUrl((int)$item), ENT_QUOTES, 'UTF-8') ?>" class="btn btn-secondary btn-sm" style="min-width: 32px; justify-content: center;"><?= $item ?></a>
                <?php endif; ?>
            <?php endforeach; ?>

            <?php if ($pPage < $pTotalPages): ?>
                <a href="<?= htmlspecialchars($pBuildUrl($pPage + 1), ENT_QUOTES, 'UTF-8') ?>" class="btn btn-secondary btn-sm">Siguiente</a>
            <?php else: ?>
                <span class="btn btn-secondary btn-sm" style="opacity: 0.45; pointer-events: none;">Siguiente</span>
            <?php endif; ?>
        </nav>
    <?php endif; ?>
</div>
