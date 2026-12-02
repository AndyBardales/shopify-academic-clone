<?php
$baseUrl = defined('APP_URL') ? APP_URL : '';
?>
<!DOCTYPE html>
<html lang="es">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <?= \ShopCMS\Core\Security::csrfMetaTag() ?>
    <title><?= htmlspecialchars($pageTitle ?? 'Panel de Control') ?> — <?= htmlspecialchars($storeName) ?></title>
    <script>
    (function(){
        try {
            if (localStorage.getItem('scms_admin_theme') === 'dark') {
                document.documentElement.setAttribute('data-admin-theme', 'dark');
            }
        } catch (e) {}
    })();
    </script>
    <link rel="stylesheet" href="<?= $baseUrl ?>/assets/css/polaris.css?v=20261202a">
    <link rel="stylesheet" href="<?= $baseUrl ?>/assets/css/shopcms-guard.css?v=20261202a">
</head>
<body>

<!-- SIDEBAR POLARIS -->
<aside class="polaris-sidebar">
    <div class="sidebar-header">
        <svg width="24" height="24" viewBox="0 0 24 24" fill="#008060">
            <path d="M19 6h-2c0-2.76-2.24-5-5-5S7 3.24 7 6H5c-1.1 0-2 .9-2 2v12c0 1.1.9 2 2 2h14c1.1 0 2-.9 2-2V8c0-1.1-.9-2-2-2zm-7-3c1.66 0 3 1.34 3 3H9c0-1.66 1.34-3 3-3zm7 17H5V8h14v12z"/>
        </svg>
        <h2><?= htmlspecialchars($storeName) ?></h2>
    </div>

    <nav class="sidebar-nav">
        <div class="nav-section-title">Principal</div>
        <a href="<?= $baseUrl ?>/admin" class="nav-item <?= $currentRoute === 'admin' ? 'active' : '' ?>">
            <svg viewBox="0 0 20 20"><path d="M10.707 2.293a1 1 0 00-1.414 0l-7 7a1 1 0 001.414 1.414L4 10.414V17a1 1 0 001 1h2a1 1 0 001-1v-2a1 1 0 011-1h2a1 1 0 011 1v2a1 1 0 001 1h2a1 1 0 001-1v-6.586l.293.293a1 1 0 001.414-1.414l-7-7z"/></svg>
            Inicio
        </a>
        <a href="<?= $baseUrl ?>/admin/orders" class="nav-item <?= str_starts_with($currentRoute, 'admin/orders') ? 'active' : '' ?>">
            <svg viewBox="0 0 20 20"><path d="M9 2a1 1 0 000 2h2a1 1 0 100-2H9z"/><path fill-rule="evenodd" d="M4 5a2 2 0 012-2 3 3 0 003 3h2a3 3 0 003-3 2 2 0 012 2v11a2 2 0 01-2 2H6a2 2 0 01-2-2V5zm3 4a1 1 0 000 2h.01a1 1 0 100-2H7zm3 0a1 1 0 000 2h3a1 1 0 100-2h-3zm-3 4a1 1 0 100 2h.01a1 1 0 100-2H7zm3 0a1 1 0 100 2h3a1 1 0 100-2h-3z" clip-rule="evenodd"/></svg>
            Pedidos
        </a>
        <a href="<?= $baseUrl ?>/admin/products" class="nav-item <?= str_starts_with($currentRoute, 'admin/products') ? 'active' : '' ?>">
            <svg viewBox="0 0 20 20"><path fill-rule="evenodd" d="M10 2a4 4 0 00-4 4v1H5a1 1 0 00-.994.89l-1 9A1 1 0 004 18h12a1 1 0 00.994-1.11l-1-9A1 1 0 0015 7h-1V6a4 4 0 00-4-4zm2 5V6a2 2 0 10-4 0v1h4zm-6 3a1 1 0 112 0 1 1 0 01-2 0zm7-1a1 1 0 100 2 1 1 0 000-2z" clip-rule="evenodd"/></svg>
            Productos & Variantes
        </a>
        <a href="<?= $baseUrl ?>/admin/categories" class="nav-item <?= str_starts_with($currentRoute, 'admin/categories') ? 'active' : '' ?>">
            <svg viewBox="0 0 20 20"><path fill-rule="evenodd" d="M2 5a2 2 0 012-2h12a2 2 0 012 2v2a2 2 0 01-2 2H4a2 2 0 01-2-2V5zm14 1a1 1 0 100-2 1 1 0 000 2zM2 13a2 2 0 012-2h12a2 2 0 012 2v2a2 2 0 01-2 2H4a2 2 0 01-2-2v-2zm14 1a1 1 0 100-2 1 1 0 000 2z" clip-rule="evenodd"/></svg>
            Categorías
        </a>
        <a href="<?= $baseUrl ?>/admin/inventory" class="nav-item <?= str_starts_with($currentRoute, 'admin/inventory') ? 'active' : '' ?>">
            <svg viewBox="0 0 20 20"><path d="M7 3a1 1 0 000 2h6a1 1 0 100-2H7zM4 7a1 1 0 011-1h10a1 1 0 110 2H5a1 1 0 01-1-1zM2 11a2 2 0 012-2h12a2 2 0 012 2v4a2 2 0 01-2 2H4a2 2 0 01-2-2v-4z"/></svg>
            Inventario & Alertas
        </a>

        <div class="nav-section-title">Marketing & Clientes</div>
        <a href="<?= $baseUrl ?>/admin/customers" class="nav-item <?= str_starts_with($currentRoute, 'admin/customers') ? 'active' : '' ?>">
            <svg viewBox="0 0 20 20"><path d="M9 6a3 3 0 11-6 0 3 3 0 016 0zM17 6a3 3 0 11-6 0 3 3 0 016 0zM12.93 17c.046-.327.07-.66.07-1a6.97 6.97 0 00-1.5-4.33A5 5 0 0119 16v1h-6.07zM6 11a5 5 0 015 5v1H1v-1a5 5 0 015-5z"/></svg>
            Clientes
        </a>
        <a href="<?= $baseUrl ?>/admin/coupons" class="nav-item <?= str_starts_with($currentRoute, 'admin/coupons') ? 'active' : '' ?>">
            <svg viewBox="0 0 20 20"><path fill-rule="evenodd" d="M5 2a2 2 0 00-2 2v14l3.5-2 3.5 2 3.5-2 3.5 2V4a2 2 0 00-2-2H5zm2 5a1 1 0 011-1h4a1 1 0 110 2H8a1 1 0 01-1-1zm0 4a1 1 0 011-1h4a1 1 0 110 2H8a1 1 0 01-1-1z" clip-rule="evenodd"/></svg>
            Cupones & Descuentos
        </a>
        <a href="<?= $baseUrl ?>/admin/reviews" class="nav-item <?= str_starts_with($currentRoute, 'admin/reviews') ? 'active' : '' ?>">
            <svg viewBox="0 0 20 20"><path d="M9.049 2.927c.3-.921 1.603-.921 1.902 0l1.07 3.292a1 1 0 00.95.69h3.462c.969 0 1.371 1.24.588 1.81l-2.8 2.034a1 1 0 00-.364 1.118l1.07 3.292c.3.921-.755 1.688-1.54 1.118l-2.8-2.034a1 1 0 00-1.175 0l-2.8 2.034c-.784.57-1.838-.197-1.539-1.118l1.07-3.292a1 1 0 00-.364-1.118L2.98 8.72c-.783-.57-.38-1.81.588-1.81h3.461a1 1 0 00.951-.69l1.07-3.292z"/></svg>
            Reseñas & Valoraciones
        </a>

        <div class="nav-section-title">Canales & Extensibilidad</div>
        <a href="<?= $baseUrl ?>/admin/plugins" class="nav-item <?= str_starts_with($currentRoute, 'admin/plugins') ? 'active' : '' ?>">
            <svg viewBox="0 0 20 20"><path fill-rule="evenodd" d="M11.49 3.17c-.38-1.56-2.6-1.56-2.98 0a1.532 1.532 0 01-2.286.948c-1.372-.836-2.942.734-2.106 2.106.54.886.061 2.042-.947 2.287-1.561.379-1.561 2.6 0 2.978a1.532 1.532 0 01.947 2.287c-.836 1.372.734 2.942 2.106 2.106a1.532 1.532 0 012.287.947c.379 1.561 2.6 1.561 2.978 0a1.533 1.533 0 012.287-.947c1.372.836 2.942-.734 2.106-2.106a1.533 1.533 0 01.947-2.287c1.561-.379 1.561-2.6 0-2.978a1.532 1.532 0 01-.947-2.287c.836-1.372-.734-2.942-2.106-2.106a1.532 1.532 0 01-2.287-.947zM10 13a3 3 0 100-6 3 3 0 000 6z" clip-rule="evenodd"/></svg>
            Plugins (Carga .ZIP)
        </a>
        <a href="<?= $baseUrl ?>/admin/themes" class="nav-item <?= str_starts_with($currentRoute, 'admin/themes') ? 'active' : '' ?>">
            <svg viewBox="0 0 20 20"><path fill-rule="evenodd" d="M4 2a2 2 0 00-2 2v11a3 3 0 106 0V4a2 2 0 00-2-2H4zm1 14a1 1 0 100-2 1 1 0 000 2zm5-1.757l4.9-4.9a2 2 0 000-2.828L13.414 5.03a2 2 0 00-2.828 0L9.172 6.444l2.828 2.829-1 1-2.828-2.829-1.414 1.415 4.242 4.242z" clip-rule="evenodd"/></svg>
            Temas & Plantillas
        </a>
        <a href="<?= $baseUrl ?>/admin/pages" class="nav-item <?= str_starts_with($currentRoute, 'admin/pages') || str_starts_with($currentRoute, 'admin/newsletter') ? 'active' : '' ?>">
            <svg viewBox="0 0 20 20"><path fill-rule="evenodd" d="M4 4a2 2 0 012-2h4.586A2 2 0 0112 2.586L15.414 6A2 2 0 0116 7.414V16a2 2 0 01-2 2H6a2 2 0 01-2-2V4zm2 6a1 1 0 011-1h6a1 1 0 110 2H7a1 1 0 01-1-1zm1 3a1 1 0 100 2h6a1 1 0 100-2H7z" clip-rule="evenodd"/></svg>
            Páginas & Boletín
        </a>
        <a href="<?= $baseUrl ?>/admin/settings" class="nav-item <?= str_starts_with($currentRoute, 'admin/settings') ? 'active' : '' ?>">
            <svg viewBox="0 0 20 20"><path fill-rule="evenodd" d="M11.49 3.17c-.38-1.56-2.6-1.56-2.98 0a1.532 1.532 0 01-2.286.948c-1.372-.836-2.942.734-2.106 2.106.54.886.061 2.042-.947 2.287-1.561.379-1.561 2.6 0 2.978a1.532 1.532 0 01.947 2.287c-.836 1.372.734 2.942 2.106 2.106a1.532 1.532 0 012.287.947c.379 1.561 2.6 1.561 2.978 0a1.533 1.533 0 012.287-.947c1.372.836 2.942-.734 2.106-2.106a1.533 1.533 0 01.947-2.287c1.561-.379 1.561-2.6 0-2.978a1.532 1.532 0 01-.947-2.287c.836-1.372-.734-2.942-2.106-2.106a1.532 1.532 0 01-2.287-.947zM10 13a3 3 0 100-6 3 3 0 000 6z" clip-rule="evenodd"/></svg>
            Ajustes
        </a>
    </nav>

    <div class="sidebar-footer">
        <div>
            <div style="font-weight: 600; color: #FFF;"><?= htmlspecialchars($user['name'] ?? 'Admin') ?></div>
            <div style="font-size: 11px; color: #8C9196;"><?= htmlspecialchars($user['email'] ?? '') ?></div>
        </div>
        <a href="<?= $baseUrl ?>/admin/logout" title="Cerrar sesión">Salir</a>
    </div>
</aside>

<!-- CONTENIDO PRINCIPAL -->
<div class="polaris-layout">
    <!-- BARRA DE GUARDADO CONTEXTUAL (POLARIS CONTEXTUAL SAVE BAR) -->
    <div id="shopcms-contextual-savebar" class="shopcms-savebar" role="region" aria-label="Barra de guardado contextual">
        <div class="shopcms-savebar-content">
            <div class="shopcms-savebar-indicator">
                <span class="shopcms-savebar-dot"></span>
                <span class="shopcms-savebar-text" id="shopcms-savebar-text">Cambios no guardados</span>
            </div>
            <div class="shopcms-savebar-actions">
                <button type="button" class="shopcms-btn-discard" id="shopcms-savebar-discard">
                    Descartar
                </button>
                <button type="button" class="shopcms-btn-save" id="shopcms-savebar-save">
                    <svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5" stroke-linecap="round" stroke-linejoin="round">
                        <polyline points="20 6 9 17 4 12"></polyline>
                    </svg>
                    <span>Guardar</span>
                </button>
            </div>
        </div>
    </div>

    <!-- TOPBAR -->
    <header class="polaris-topbar">
        <div class="topbar-left">
            <a href="<?= $baseUrl ?>/" target="_blank" class="btn btn-secondary btn-sm" style="font-size: 12px;">
                <svg width="14" height="14" viewBox="0 0 20 20" fill="currentColor"><path d="M11 3a1 1 0 100 2h2.586l-6.293 6.293a1 1 0 101.414 1.414L15 6.414V9a1 1 0 102 0V4a1 1 0 00-1-1h-5z"/><path d="M5 5a2 2 0 00-2 2v8a2 2 0 002 2h8a2 2 0 002-2v-3a1 1 0 10-2 0v3H5V7h3a1 1 0 000-2H5z"/></svg>
                Ver Tienda
            </a>
        </div>
        <div class="topbar-right">
            <button type="button" id="scms-admin-theme-toggle" class="admin-theme-toggle" onclick="scmsToggleAdminTheme()" aria-label="Cambiar modo oscuro o claro" aria-pressed="false" title="Alternar entre modo claro y modo oscuro">
                <svg class="icon-moon" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
                    <path d="M21 12.79A9 9 0 1 1 11.21 3 7 7 0 0 0 21 12.79z"></path>
                </svg>
                <svg class="icon-sun" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
                    <circle cx="12" cy="12" r="5"></circle>
                    <line x1="12" y1="1" x2="12" y2="3"></line>
                    <line x1="12" y1="21" x2="12" y2="23"></line>
                    <line x1="4.22" y1="4.22" x2="5.64" y2="5.64"></line>
                    <line x1="18.36" y1="18.36" x2="19.78" y2="19.78"></line>
                    <line x1="1" y1="12" x2="3" y2="12"></line>
                    <line x1="21" y1="12" x2="23" y2="12"></line>
                    <line x1="4.22" y1="19.78" x2="5.64" y2="18.36"></line>
                    <line x1="18.36" y1="5.64" x2="19.78" y2="4.22"></line>
                </svg>
                <span class="theme-toggle-label">Modo Oscuro</span>
            </button>
            <span style="font-size: 13px; color: var(--color-text-secondary);">ShopCMS v1.0.0</span>
        </div>
    </header>

    <!-- CONTENT BODY -->
    <main class="polaris-content">
        <?php if (!empty($_SESSION['flash_success'])): ?>
            <div class="alert-message success">
                <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" style="flex-shrink:0;">
                    <path d="M22 11.08V12a10 10 0 1 1-5.93-9.14"></path>
                    <polyline points="22 4 12 14.01 9 11.01"></polyline>
                </svg>
                <span><?= htmlspecialchars($_SESSION['flash_success']) ?></span>
            </div>
            <?php unset($_SESSION['flash_success']); ?>
        <?php endif; ?>

        <?php if (!empty($_SESSION['flash_error'])): ?>
            <div class="alert-message error">
                <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" style="flex-shrink:0;">
                    <circle cx="12" cy="12" r="10"></circle>
                    <line x1="12" y1="8" x2="12" y2="12"></line>
                    <line x1="12" y1="16" x2="12.01" y2="16"></line>
                </svg>
                <span><?= htmlspecialchars($_SESSION['flash_error']) ?></span>
            </div>
            <?php unset($_SESSION['flash_error']); ?>
        <?php endif; ?>

        <?php
        $viewPath = __DIR__ . '/' . $view . '.php';
        if (file_exists($viewPath)) {
            require $viewPath;
        } else {
            echo "<p>Vista no encontrada: " . htmlspecialchars($view) . "</p>";
        }
        ?>
    </main>
</div>

<!-- MODAL UNIFICADO DE CONFIRMACIÓN Y ALERTAS DEL PANEL ADMIN -->
<div id="scms-action-modal" class="scms-modal-backdrop" role="dialog" aria-modal="true" aria-hidden="true" aria-labelledby="scms-modal-title" onclick="if(event.target===this) scmsCloseActionModal();">
    <div class="scms-modal-dialog">
        <button type="button" class="scms-modal-close" onclick="scmsCloseActionModal()" aria-label="Cerrar">&times;</button>
        <div class="scms-modal-header">
            <div id="scms-modal-icon" class="scms-modal-icon tone-warning"></div>
            <div>
                <span id="scms-modal-badge" class="scms-modal-badge tone-warning">Confirmación</span>
                <h3 id="scms-modal-title" class="scms-modal-title">Confirmar acción</h3>
            </div>
        </div>
        <div id="scms-modal-body" class="scms-modal-body"></div>
        <div id="scms-modal-note" class="scms-modal-note"></div>
        <div class="scms-modal-actions">
            <button type="button" id="scms-confirm-cancel" class="scms-modal-btn scms-modal-btn-cancel" onclick="scmsCloseActionModal()">Cancelar</button>
            <button type="button" id="scms-confirm-ok" class="scms-modal-btn scms-modal-btn-ok tone-warning">Confirmar</button>
        </div>
    </div>
</div>

<script>
(function() {
    var activeOnConfirm = null;
    var lastFocused = null;
    var icons = {
        danger: '<svg width="21" height="21" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.1" stroke-linecap="round" stroke-linejoin="round"><polyline points="3 6 5 6 21 6"></polyline><path d="M19 6v14a2 2 0 0 1-2 2H7a2 2 0 0 1-2-2V6m3 0V4a2 2 0 0 1 2-2h4a2 2 0 0 1 2 2v2"></path><line x1="10" y1="11" x2="10" y2="17"></line><line x1="14" y1="11" x2="14" y2="17"></line></svg>',
        warning: '<svg width="21" height="21" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.1" stroke-linecap="round" stroke-linejoin="round"><path d="M10.29 3.86L1.82 18a2 2 0 0 0 1.71 3h16.94a2 2 0 0 0 1.71-3L13.71 3.86a2 2 0 0 0-3.42 0z"></path><line x1="12" y1="9" x2="12" y2="13"></line><line x1="12" y1="17" x2="12.01" y2="17"></line></svg>',
        primary: '<svg width="21" height="21" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.1" stroke-linecap="round" stroke-linejoin="round"><path d="M14 2H6a2 2 0 0 0-2 2v16a2 2 0 0 0 2 2h12a2 2 0 0 0 2-2V8z"></path><polyline points="14 2 14 8 20 8"></polyline><line x1="12" y1="18" x2="12" y2="12"></line><line x1="9" y1="15" x2="15" y2="15"></line></svg>',
        info: '<svg width="21" height="21" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.1" stroke-linecap="round" stroke-linejoin="round"><circle cx="12" cy="12" r="10"></circle><line x1="12" y1="16" x2="12" y2="12"></line><line x1="12" y1="8" x2="12.01" y2="8"></line></svg>'
    };

    function setToneClass(el, baseClass, tone) {
        if (!el) return;
        el.className = baseClass + ' tone-' + (icons[tone] ? tone : 'warning');
    }

    function renderParagraphs(container, text) {
        container.innerHTML = '';
        String(text || '').split(/\n+/).forEach(function(line) {
            var trimmed = line.trim();
            if (!trimmed) return;
            var p = document.createElement('p');
            p.textContent = trimmed;
            container.appendChild(p);
        });
    }

    window.scmsCloseActionModal = function() {
        var modal = document.getElementById('scms-action-modal');
        if (!modal) return;
        modal.classList.remove('is-open');
        modal.setAttribute('aria-hidden', 'true');
        activeOnConfirm = null;
        if (lastFocused && typeof lastFocused.focus === 'function') {
            try { lastFocused.focus(); } catch (e) {}
        }
        lastFocused = null;
    };

    window.scmsOpenConfirmModal = function(opts) {
        opts = opts || {};
        var modal = document.getElementById('scms-action-modal');
        if (!modal) return;

        var tone = opts.tone || 'warning';
        var iconEl = document.getElementById('scms-modal-icon');
        var badgeEl = document.getElementById('scms-modal-badge');
        var titleEl = document.getElementById('scms-modal-title');
        var bodyEl = document.getElementById('scms-modal-body');
        var noteEl = document.getElementById('scms-modal-note');
        var cancelBtn = document.getElementById('scms-confirm-cancel');
        var okBtn = document.getElementById('scms-confirm-ok');

        lastFocused = document.activeElement;
        setToneClass(iconEl, 'scms-modal-icon', tone);
        iconEl.innerHTML = icons[tone] || icons.warning;

        setToneClass(badgeEl, 'scms-modal-badge', tone);
        if (opts.badge) {
            badgeEl.textContent = opts.badge;
            badgeEl.style.display = 'inline-block';
        } else {
            badgeEl.style.display = 'none';
        }

        titleEl.textContent = opts.title || 'Confirmar acción';
        renderParagraphs(bodyEl, opts.message || '');

        if (opts.note) {
            noteEl.textContent = opts.note;
            noteEl.classList.add('is-visible');
        } else {
            noteEl.textContent = '';
            noteEl.classList.remove('is-visible');
        }

        if (opts.alertOnly) {
            cancelBtn.style.display = 'none';
        } else {
            cancelBtn.style.display = 'inline-flex';
            cancelBtn.textContent = opts.cancelText || 'Cancelar';
        }

        setToneClass(okBtn, 'scms-modal-btn scms-modal-btn-ok', tone);
        okBtn.textContent = opts.confirmText || (opts.alertOnly ? 'Entendido' : 'Confirmar');

        activeOnConfirm = typeof opts.onConfirm === 'function' ? opts.onConfirm : null;

        modal.classList.add('is-open');
        modal.setAttribute('aria-hidden', 'false');
        setTimeout(function() {
            try { okBtn.focus(); } catch (e) {}
        }, 30);
    };

    window.scmsOpenAlertModal = function(opts) {
        opts = opts || {};
        window.scmsOpenConfirmModal({
            title: opts.title || 'Aviso',
            badge: opts.badge || 'Atención',
            message: opts.message || '',
            note: opts.note || '',
            confirmText: opts.buttonText || 'Entendido',
            tone: opts.tone || 'warning',
            alertOnly: true,
            onConfirm: null
        });
    };

    document.addEventListener('DOMContentLoaded', function() {
        var okBtn = document.getElementById('scms-confirm-ok');
        if (okBtn) {
            okBtn.addEventListener('click', function() {
                var cb = activeOnConfirm;
                window.scmsCloseActionModal();
                if (cb) cb();
            });
        }
    });

    document.addEventListener('keydown', function(e) {
        var modal = document.getElementById('scms-action-modal');
        if (e.key === 'Escape' && modal && modal.classList.contains('is-open')) {
            e.preventDefault();
            window.scmsCloseActionModal();
        }
    });

    // Intercepción declarativa para formularios con data-scms-confirm
    document.addEventListener('submit', function(e) {
        var form = e.target;
        if (!form || !form.hasAttribute || !form.hasAttribute('data-scms-confirm')) {
            return;
        }
        if (form.dataset.scmsConfirmed === '1') {
            delete form.dataset.scmsConfirmed;
            return;
        }
        e.preventDefault();
        var submitter = e.submitter || null;
        window.scmsOpenConfirmModal({
            title: form.getAttribute('data-scms-title') || 'Confirmar acción',
            badge: form.getAttribute('data-scms-badge') || '',
            message: form.getAttribute('data-scms-confirm') || '',
            note: form.getAttribute('data-scms-note') || '',
            confirmText: form.getAttribute('data-scms-confirm-text') || 'Confirmar',
            cancelText: form.getAttribute('data-scms-cancel-text') || 'Cancelar',
            tone: form.getAttribute('data-scms-tone') || 'warning',
            onConfirm: function() {
                form.dataset.scmsConfirmed = '1';
                if (typeof form.requestSubmit === 'function') {
                    form.requestSubmit(submitter || undefined);
                } else {
                    HTMLFormElement.prototype.submit.call(form);
                }
            }
        });
    }, true);
})();
</script>

<script>
const SCMS_IMG_ALLOWED_EXT = ['webp', 'jpg', 'jpeg', 'png'];
const SCMS_IMG_ALLOWED_MIME = ['image/webp', 'image/jpeg', 'image/png'];
const SCMS_IMG_MAX_BYTES = 2 * 1024 * 1024; // 2 MB
const SCMS_GALLERY_MAX = 6;
let scmsGalleryQueue = (typeof DataTransfer !== 'undefined') ? new DataTransfer() : null;

function scmsValidateImageFile(file) {
    if (!file) return 'Archivo inválido.';
    const ext = (file.name.split('.').pop() || '').toLowerCase();
    if (!SCMS_IMG_ALLOWED_EXT.includes(ext) && !SCMS_IMG_ALLOWED_MIME.includes(file.type)) {
        return 'Formato no permitido en "' + file.name + '". Usa WebP (recomendado), JPG o PNG.';
    }
    if (file.type && !SCMS_IMG_ALLOWED_MIME.includes(file.type) && !SCMS_IMG_ALLOWED_EXT.includes(ext)) {
        return 'El archivo "' + file.name + '" no es una imagen válida WebP, JPG o PNG.';
    }
    if (file.size > SCMS_IMG_MAX_BYTES) {
        const mb = (file.size / (1024 * 1024)).toFixed(2);
        return 'La imagen "' + file.name + '" pesa ' + mb + ' MB y supera el máximo de 2 MB.';
    }
    return null;
}

function scmsShowMediaAlert(boxId, messages) {
    const box = document.getElementById(boxId);
    if (!box) return;
    if (!messages || !messages.length) {
        box.style.display = 'none';
        box.innerHTML = '';
        return;
    }
    box.innerHTML = messages.map(m => '<div>' + String(m).replace(/</g, '&lt;') + '</div>').join('');
    box.style.display = 'block';
}

function onMainImagePicked(input) {
    scmsShowMediaAlert('featured_image_error', []);
    if (!input || !input.files || !input.files[0]) return;
    const file = input.files[0];
    const err = scmsValidateImageFile(file);
    if (err) {
        input.value = '';
        scmsShowMediaAlert('featured_image_error', [err]);
        return;
    }
    const clr = document.getElementById('clear_featured_image');
    if (clr) clr.value = '0';
    const previewWrap = document.getElementById('featured_image_preview_wrap');
    const previewImg = document.getElementById('featured_image_preview_img');
    const previewMeta = document.getElementById('featured_image_preview_meta');
    if (previewImg) previewImg.src = URL.createObjectURL(file);
    if (previewMeta) {
        const kb = Math.max(1, Math.round(file.size / 1024));
        const ext = (file.name.split('.').pop() || '').toUpperCase();
        previewMeta.textContent = file.name + ' (' + ext + ' · ' + kb + ' KB)';
    }
    if (previewWrap) previewWrap.style.display = 'block';
}

function scmsNotifyFormDirty(el) {
    const form = el ? (el.tagName === 'FORM' ? el : el.closest('form')) : document.querySelector('main form[method="POST"]');
    if (form && window.ShopCMS && typeof window.ShopCMS.markDirty === 'function') {
        window.ShopCMS.markDirty(form);
    }
}

function clearMainImageSelection() {
    scmsShowMediaAlert('featured_image_error', []);
    const fileInp = document.getElementById('featured_image');
    const urlInp = document.getElementById('featured_image_url');
    const clrInp = document.getElementById('clear_featured_image');
    const exInp = document.getElementById('existing_featured_image');
    const wrap = document.getElementById('featured_image_preview_wrap');
    const img = document.getElementById('featured_image_preview_img');
    if (fileInp) fileInp.value = '';
    if (urlInp) urlInp.value = '';
    if (exInp) exInp.value = '';
    if (clrInp) clrInp.value = '1';
    if (img) img.src = '';
    if (wrap) wrap.style.display = 'none';
    scmsNotifyFormDirty(clrInp || fileInp || urlInp);
}

function scmsCountExistingActiveGallery() {
    const boxes = document.querySelectorAll('input[name="delete_gallery_ids[]"]');
    let active = 0;
    boxes.forEach(cb => { if (!cb.checked) active++; });
    return active;
}

function scmsCountUrlInputs() {
    const inps = document.querySelectorAll('#gallery_urls_container input[name="gallery_urls[]"]');
    let cnt = 0;
    inps.forEach(i => { if ((i.value || '').trim() !== '') cnt++; });
    return cnt;
}

function renderGalleryQueue() {
    const fileInput = document.getElementById('gallery_images');
    const box = document.getElementById('gallery_files_preview');
    const counterBadge = document.getElementById('gallery_counter_badge');
    const existingActive = scmsCountExistingActiveGallery();
    const pendingCount = scmsGalleryQueue ? scmsGalleryQueue.files.length : (fileInput && fileInput.files ? fileInput.files.length : 0);
    const totalCount = existingActive + pendingCount + scmsCountUrlInputs();

    if (counterBadge) {
        counterBadge.textContent = totalCount + ' / ' + SCMS_GALLERY_MAX + ' fotos';
        counterBadge.style.background = totalCount >= SCMS_GALLERY_MAX ? '#FEF3C7' : '#EFF6FF';
        counterBadge.style.color = totalCount >= SCMS_GALLERY_MAX ? '#92400E' : '#1D4ED8';
    }

    if (!box) return;
    box.innerHTML = '';
    const files = scmsGalleryQueue ? Array.from(scmsGalleryQueue.files) : (fileInput && fileInput.files ? Array.from(fileInput.files) : []);
    files.forEach((file, idx) => {
        const card = document.createElement('div');
        card.style.cssText = 'position:relative;width:82px;border:1px solid #D1D5DB;border-radius:8px;padding:4px;background:#FFFFFF;display:flex;flex-direction:column;gap:3px;';
        const img = document.createElement('img');
        img.src = URL.createObjectURL(file);
        img.alt = file.name;
        img.style.cssText = 'width:72px;height:66px;object-fit:cover;border-radius:5px;display:block;';
        const meta = document.createElement('span');
        const ext = (file.name.split('.').pop() || '').toUpperCase();
        meta.style.cssText = 'font-size:10px;color:#4B5563;text-align:center;white-space:nowrap;overflow:hidden;text-overflow:ellipsis;';
        meta.textContent = ext + ' · ' + Math.max(1, Math.round(file.size / 1024)) + 'KB';

        const rmBtn = document.createElement('button');
        rmBtn.type = 'button';
        rmBtn.title = 'Quitar esta foto';
        rmBtn.textContent = '×';
        rmBtn.style.cssText = 'position:absolute;top:-7px;right:-7px;width:20px;height:20px;border-radius:999px;border:none;background:#DC2626;color:#FFFFFF;font-size:13px;font-weight:700;cursor:pointer;line-height:1;display:flex;align-items:center;justify-content:center;box-shadow:0 2px 6px rgba(0,0,0,0.2);';
        rmBtn.onclick = () => removePendingGalleryFile(idx);

        card.appendChild(img);
        card.appendChild(meta);
        card.appendChild(rmBtn);
        box.appendChild(card);
    });
}

function previewGalleryFiles(input) {
    scmsShowMediaAlert('gallery_validation_alert', []);
    if (!input || !input.files || !input.files.length) {
        renderGalleryQueue();
        return;
    }
    if (!scmsGalleryQueue) {
        renderGalleryQueue();
        return;
    }

    const errors = [];
    const incoming = Array.from(input.files);
    const existingActive = scmsCountExistingActiveGallery();
    const urlCount = scmsCountUrlInputs();

    incoming.forEach(file => {
        const err = scmsValidateImageFile(file);
        if (err) {
            errors.push(err);
            return;
        }
        const already = Array.from(scmsGalleryQueue.files).some(f => f.name === file.name && f.size === file.size);
        if (already) return;
        if ((existingActive + scmsGalleryQueue.files.length + urlCount) >= SCMS_GALLERY_MAX) {
            errors.push('Máximo ' + SCMS_GALLERY_MAX + ' fotos adicionales por producto (puedes quitar alguna con × para agregar otra).');
            return;
        }
        scmsGalleryQueue.items.add(file);
    });

    input.files = scmsGalleryQueue.files;
    if (errors.length) {
        scmsShowMediaAlert('gallery_validation_alert', Array.from(new Set(errors)));
    }
    renderGalleryQueue();
}

function removePendingGalleryFile(removeIdx) {
    if (!scmsGalleryQueue) return;
    const next = new DataTransfer();
    Array.from(scmsGalleryQueue.files).forEach((f, idx) => {
        if (idx !== removeIdx) next.items.add(f);
    });
    scmsGalleryQueue = next;
    const input = document.getElementById('gallery_images');
    if (input) input.files = scmsGalleryQueue.files;
    scmsShowMediaAlert('gallery_validation_alert', []);
    renderGalleryQueue();
    scmsNotifyFormDirty(input);
}

function addGalleryUrlInput() {
    const cont = document.getElementById('gallery_urls_container');
    if (!cont) return;
    const curTotal = scmsCountExistingActiveGallery() + (scmsGalleryQueue ? scmsGalleryQueue.files.length : 0) + cont.querySelectorAll('input[name="gallery_urls[]"]').length;
    if (curTotal >= SCMS_GALLERY_MAX) {
        scmsShowMediaAlert('gallery_validation_alert', ['Ya alcanzaste el límite de ' + SCMS_GALLERY_MAX + ' fotos adicionales.']);
        return;
    }
    const row = document.createElement('div');
    row.style.cssText = 'display:flex;gap:6px;align-items:center;';
    const inp = document.createElement('input');
    inp.type = 'text';
    inp.name = 'gallery_urls[]';
    inp.className = 'form-control';
    inp.placeholder = 'https://... o uploads/products/...';
    inp.oninput = renderGalleryQueue;
    const rm = document.createElement('button');
    rm.type = 'button';
    rm.className = 'btn btn-secondary btn-sm';
    rm.textContent = '×';
    rm.title = 'Quitar URL';
    rm.style.cssText = 'padding:6px 10px;color:#DC2626;border-color:#FCA5A5;';
    rm.onclick = () => { row.remove(); renderGalleryQueue(); };
    row.appendChild(inp);
    row.appendChild(rm);
    cont.appendChild(row);
    renderGalleryQueue();
}

function removeGalleryUrlRow(btn) {
    const row = btn.closest('div');
    const cont = document.getElementById('gallery_urls_container');
    if (cont && cont.querySelectorAll('input[name="gallery_urls[]"]').length > 1) {
        row.remove();
    } else if (row) {
        const inp = row.querySelector('input[name="gallery_urls[]"]');
        if (inp) inp.value = '';
    }
    renderGalleryQueue();
    scmsNotifyFormDirty(cont || btn);
}

function onVariantImagePicked(input) {
    if (!input || !input.files || !input.files[0]) return;
    const file = input.files[0];
    const err = scmsValidateImageFile(file);
    if (err) {
        input.value = '';
        scmsShowMediaAlert('base-product-validation-alert', ['Error en foto de variante: ' + err]);
        return;
    }
    const box = input.closest('.scms-var-img-picker');
    if (!box) return;
    const thumb = box.querySelector('.scms-var-thumb');
    const clearFlag = box.querySelector('input[name="variant_clear_image[]"]');
    const clearBtn = box.querySelector('.scms-var-clear');
    const lblText = box.querySelector('.scms-var-pick-label');
    if (thumb) {
        thumb.innerHTML = '<img src="' + URL.createObjectURL(file) + '" alt="Variante" style="width:100%;height:100%;object-fit:cover;border-radius:5px;">';
    }
    if (clearFlag) clearFlag.value = '0';
    if (clearBtn) clearBtn.style.display = 'inline-flex';
    if (lblText) lblText.textContent = 'Cambiar';
    scmsNotifyFormDirty(box);
}

function clearVariantImage(btn) {
    const box = btn.closest('.scms-var-img-picker');
    if (!box) return;
    const fileInp = box.querySelector('input[name="variant_image_file[]"]');
    const exInp = box.querySelector('input[name="variant_existing_image[]"]');
    const clearFlag = box.querySelector('input[name="variant_clear_image[]"]');
    const thumb = box.querySelector('.scms-var-thumb');
    const lblText = box.querySelector('.scms-var-pick-label');
    if (fileInp) fileInp.value = '';
    if (exInp) exInp.value = '';
    if (clearFlag) clearFlag.value = '1';
    if (thumb) {
        thumb.innerHTML = '<svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="#9CA3AF" stroke-width="1.8"><rect x="3" y="3" width="18" height="18" rx="2"/><circle cx="8.5" cy="8.5" r="1.5"/><polyline points="21 15 16 10 5 21"/></svg>';
    }
    btn.style.display = 'none';
    if (lblText) lblText.textContent = 'Subir';
    scmsNotifyFormDirty(box);
}

function scmsSyncAdminThemeButton() {
    const isDark = document.documentElement.getAttribute('data-admin-theme') === 'dark';
    const btn = document.getElementById('scms-admin-theme-toggle');
    if (!btn) return;
    btn.setAttribute('aria-pressed', isDark ? 'true' : 'false');
    const lbl = btn.querySelector('.theme-toggle-label');
    if (lbl) lbl.textContent = isDark ? 'Modo Claro' : 'Modo Oscuro';
}

function scmsToggleAdminTheme() {
    const isDark = document.documentElement.getAttribute('data-admin-theme') === 'dark';
    const next = isDark ? 'light' : 'dark';
    if (next === 'dark') {
        document.documentElement.setAttribute('data-admin-theme', 'dark');
    } else {
        document.documentElement.removeAttribute('data-admin-theme');
    }
    try {
        localStorage.setItem('scms_admin_theme', next);
    } catch (e) {}
    scmsSyncAdminThemeButton();
}

document.addEventListener('DOMContentLoaded', () => {
    scmsSyncAdminThemeButton();
    if (document.getElementById('gallery_files_preview')) {
        renderGalleryQueue();
    }
});
</script>
<script src="<?= $baseUrl ?>/assets/js/shopcms-guard.js?v=20261129a"></script>
</body>
</html>

