<?php
/**
 * Plugin Name: Wishlist - Lista de Deseos
 * Description: Lista de favoritos aislada por cuenta de cliente con guardado en base de datos
 */

use ShopCMS\Core\Auth;
use ShopCMS\Core\Database;
use ShopCMS\Core\PluginManager;
use ShopCMS\Core\Settings;
use ShopCMS\Core\StorefrontExperience;
use ShopCMS\Core\ThemeCustomizer;
use ShopCMS\Core\ThemeManager;

if (!function_exists('scms_wishlist_customer_ids')) {
    function scms_wishlist_customer_ids(int $customerId): array {
        if ($customerId <= 0) return [];
        try {
            $raw = Settings::getRaw('customer_wishlist_' . $customerId, '[]');
            $decoded = json_decode($raw, true);
            return is_array($decoded)
                ? array_values(array_unique(array_filter(array_map('intval', $decoded), fn($n) => $n > 0)))
                : [];
        } catch (\Throwable $e) {
            return [];
        }
    }

    function scms_wishlist_customer_products(int $customerId): array {
        $ids = scms_wishlist_customer_ids($customerId);
        if (empty($ids)) return [];
        $placeholders = implode(',', array_fill(0, count($ids), '?'));
        $rows = Database::fetchAll(
            "SELECT p.id, p.name, p.slug, p.price, p.featured_image, p.quantity
             FROM " . Database::table('products') . " p
             WHERE p.is_active = 1 AND p.id IN ({$placeholders})",
            $ids
        );
        $byId = [];
        $baseUrl = defined('APP_URL') ? APP_URL : '';
        $sym = Settings::get('store_currency_symbol', '$');
        foreach ($rows as $r) {
            $byId[(int)$r['id']] = [
                'id' => (int)$r['id'],
                'name' => $r['name'],
                'slug' => $r['slug'],
                'price' => (float)$r['price'],
                'currency' => $sym,
                'image' => ThemeManager::productImageUrl($r['featured_image'] ?? '', $baseUrl),
                'url' => $baseUrl . '/product/' . $r['slug'],
            ];
        }
        $ordered = [];
        foreach ($ids as $id) {
            if (isset($byId[$id])) $ordered[] = $byId[$id];
        }
        return $ordered;
    }
}

PluginManager::addAction('product_page_buttons', function ($product) {
    $prodId = (int)$product['id'];
    $customerId = Auth::customerId();
    $savedIds = $customerId > 0 ? scms_wishlist_customer_ids($customerId) : [];
    $isSaved = in_array($prodId, $savedIds, true);
    $heartTotal = StorefrontExperience::getProductHeartCount($prodId);
    $heartLabel = StorefrontExperience::formatCompactCount($heartTotal);

    echo '
    <div style="margin-top: 12px; margin-bottom: 10px; display: grid; grid-template-columns: 1fr 1fr; gap: 10px;">
        <button type="button" onclick="scmsShareCurrentProduct(this)" class="btn-store btn-store-secondary" style="width: 100%; padding: 10px 12px; font-size: 13.5px; display: flex; align-items: center; justify-content: center; gap: 7px;">
            <svg width="15" height="15" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">
                <circle cx="18" cy="5" r="3"></circle>
                <circle cx="6" cy="12" r="3"></circle>
                <circle cx="18" cy="19" r="3"></circle>
                <line x1="8.59" y1="13.51" x2="15.42" y2="17.49"></line>
                <line x1="15.41" y1="6.51" x2="8.59" y2="10.49"></line>
            </svg>
            <span>Compartir</span>
        </button>
        <button type="button" onclick="toggleWishlist(' . $prodId . ')" id="wishlist_btn_' . $prodId . '" class="btn-store btn-store-secondary" style="width: 100%; padding: 10px 12px; font-size: 13.5px; display: flex; align-items: center; justify-content: center; gap: 7px;">
            <svg id="wishlist_icon_' . $prodId . '" width="16" height="16" viewBox="0 0 24 24" fill="' . ($isSaved ? 'var(--color-primary, #008060)' : 'none') . '" stroke="' . ($isSaved ? 'var(--color-primary, #008060)' : 'currentColor') . '" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">
                <path d="M20.84 4.61a5.5 5.5 0 0 0-7.78 0L12 5.67l-1.06-1.06a5.5 5.5 0 0 0-7.78 7.78l1.06 1.06L12 21.23l7.78-7.78 1.06-1.06a5.5 5.5 0 0 0 0-7.78z"></path>
            </svg>
            <span id="wishlist_text_' . $prodId . '" style="display:none;">' . ($isSaved ? 'Guardado en tus Favoritos' : 'Guardar en Lista de Deseos') . '</span>
            <span id="wishlist_heart_count_' . $prodId . '" style="font-weight: 700;">' . htmlspecialchars($heartLabel) . '</span>
        </button>
    </div>
    <script>
    if (!window.scmsShareCurrentProduct) {
        window.scmsShareCurrentProduct = function(btn) {
            var url = window.location.href;
            var labelEl = btn ? btn.querySelector("span") : null;
            function showCopied() {
                if (labelEl) {
                    var old = labelEl.textContent;
                    labelEl.textContent = "Enlace copiado";
                    setTimeout(function() { labelEl.textContent = old; }, 1800);
                }
            }
            function fallbackCopy(text) {
                try {
                    var ta = document.createElement("textarea");
                    ta.value = text;
                    ta.setAttribute("readonly", "");
                    ta.style.position = "fixed";
                    ta.style.opacity = "0";
                    document.body.appendChild(ta);
                    ta.select();
                    document.execCommand("copy");
                    document.body.removeChild(ta);
                } catch (e) {}
                showCopied();
            }
            if (navigator.share) {
                navigator.share({ title: document.title, url: url }).catch(function() { fallbackCopy(url); });
                return;
            }
            if (navigator.clipboard && navigator.clipboard.writeText) {
                navigator.clipboard.writeText(url).then(showCopied).catch(function() { fallbackCopy(url); });
            } else {
                fallbackCopy(url);
            }
        };
    }
    </script>';
});

PluginManager::addAction('theme_footer', function () {
    if (ThemeCustomizer::isEditorPreview()) {
        return;
    }
    $baseUrl = defined('APP_URL') ? APP_URL : '';
    $customerId = Auth::customerId();
    $initialItems = $customerId > 0 ? scms_wishlist_customer_products($customerId) : [];
    $waBottom = (Settings::getBool('whatsapp_widget_enabled', false) && trim(Settings::get('store_phone', '')) !== '') ? '72px' : '20px';

    $isLoggedIn = $customerId > 0;
    $jsonFlags = JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT;

    echo '
    <!-- BOTÓN DE WISHLIST INTEGRADO EN CABECERA / RESPONSIVO MÓVIL (SOLO USUARIO AUTENTICADO) -->
    ' . ($isLoggedIn ? '
    <button type="button" id="scms-wishlist-fab" class="scms-wishlist-fab" onclick="openWishlistModal(false)" style="display: ' . (count($initialItems) > 0 ? 'inline-flex' : 'none') . ';" aria-label="Favoritos">
        <svg width="16" height="16" viewBox="0 0 24 24" fill="var(--color-primary, #008060)" stroke="var(--color-primary, #008060)" stroke-width="2"><path d="M20.84 4.61a5.5 5.5 0 0 0-7.78 0L12 5.67l-1.06-1.06a5.5 5.5 0 0 0-7.78 7.78l1.06 1.06L12 21.23l7.78-7.78 1.06-1.06a5.5 5.5 0 0 0 0-7.78z"/></svg>
        <span class="scms-wishlist-label">Favoritos</span>
        <span id="scms-wishlist-count" class="scms-wishlist-badge">' . count($initialItems) . '</span>
    </button>' : '') . '

    <!-- MODAL DE LISTA DE DESEOS (PROPIA O COMPARTIDA) -->
    <div id="scms-wishlist-modal" style="display: none; position: fixed; inset: 0; background: rgba(15,23,42,0.55); z-index: 10020; align-items: center; justify-content: center; padding: 20px;">
        <div style="background: var(--color-surface, #FFFFFF); color: var(--color-text, #111827); border: 1px solid var(--color-border, #E5E7EB); max-width: 620px; width: 100%; border-radius: 14px; padding: 24px; box-shadow: 0 20px 44px rgba(0,0,0,0.25); max-height: 88vh; overflow-y: auto;">
            <div style="display: flex; justify-content: space-between; align-items: center; margin-bottom: 16px; border-bottom: 1px solid var(--color-border, #E5E7EB); padding-bottom: 12px;">
                <div>
                    <h3 id="scms-wishlist-modal-title" style="font-size: 18px; font-weight: 700; margin: 0; color: var(--color-text, #111827);">Mi Lista de Deseos</h3>
                    <div id="scms-wishlist-modal-sub" style="font-size: 12px; color: var(--color-text-light, var(--color-text-muted, #6B7280)); margin-top: 2px;">Tus productos favoritos guardados de forma privada en tu cuenta.</div>
                </div>
                <button type="button" onclick="closeWishlistModal()" style="border: none; background: transparent; font-size: 22px; cursor: pointer; color: var(--color-text-light, #6B7280);">&times;</button>
            </div>

            <div id="scms-wishlist-items"></div>

            <div id="scms-wishlist-share-bar" style="margin-top: 18px; padding-top: 14px; border-top: 1px solid var(--color-border, #E5E7EB); display: flex; gap: 8px; flex-wrap: wrap; align-items: center;">
                <button type="button" onclick="copyWishlistShareLink()" style="flex: 1; background: var(--color-primary, #008060); color: #FFFFFF; border: none; border-radius: 7px; padding: 9px 14px; font-size: 12.5px; font-weight: 700; cursor: pointer;">
                    Copiar enlace para compartir
                </button>
                <a id="scms-wishlist-wa-share" href="#" target="_blank" rel="noopener" style="background: #16A34A; color: #FFFFFF; border-radius: 7px; padding: 9px 14px; font-size: 12.5px; font-weight: 700; text-decoration: none;">
                    Compartir por WhatsApp
                </a>
                <button type="button" onclick="clearWishlistAll()" style="background: var(--color-bg, #F3F4F6); color: var(--color-text, #374151); border: 1px solid var(--color-border, #D1D5DB); border-radius: 7px; padding: 9px 12px; font-size: 12.5px; font-weight: 600; cursor: pointer;">
                    Vaciar
                </button>
            </div>
            <div id="scms-wishlist-feedback" style="display: none; margin-top: 10px; font-size: 12px; color: var(--color-primary, #047857); font-weight: 600; background: var(--color-bg, #ECFDF5); border: 1px solid var(--color-border, #A7F3D0); padding: 8px 10px; border-radius: 6px;"></div>
        </div>
    </div>

    <script>
    (function() {
        try {
            localStorage.removeItem("shopcms_wishlist");
            localStorage.removeItem("shopcms_wishlist_items");
        } catch (e) {}

        var BASE = ' . json_encode($baseUrl, $jsonFlags) . ';
        var IS_LOGGED_IN = ' . ($isLoggedIn ? 'true' : 'false') . ';
        var wishlistProducts = ' . json_encode($initialItems, $jsonFlags) . ';

        function getRelativeRedirectPath() {
            var target = window.location.pathname || "/";
            try {
                var basePath = new URL(BASE || "/", window.location.origin).pathname.replace(/\/+$/, "");
                if (basePath && basePath !== "/" && (target === basePath || target.indexOf(basePath + "/") === 0)) {
                    target = target.slice(basePath.length) || "/";
                }
            } catch (e) {}
            if (window.location.search) {
                target += window.location.search;
            }
            return target.charAt(0) === "/" ? target : ("/" + target);
        }

        function buildFullBaseUrl() {
            if (!BASE) return window.location.origin;
            if (/^https?:\/\//i.test(BASE)) return BASE.replace(/\/+$/, "");
            return window.location.origin + "/" + BASE.replace(/^\/+|\/+$/g, "");
        }

        function formatCompactHearts(val) {
            var n = Number(val || 0);
            return n >= 1000 ? (n / 1000).toFixed(1) + "K" : String(n);
        }

        function mountWishlistInHeader() {
            var fab = document.getElementById("scms-wishlist-fab");
            if (!fab) return;
            var actions = document.querySelector("header.site-header .header-actions");
            var cartBtn = actions ? actions.querySelector(".cart-button") : null;
            if (actions && cartBtn) {
                fab.classList.add("in-header");
                var cs = window.getComputedStyle(cartBtn);
                if (cs) {
                    fab.style.background = cs.backgroundColor;
                    fab.style.color = cs.color;
                    fab.style.borderColor = cs.borderColor;
                    fab.style.borderRadius = cs.borderRadius;
                }
                actions.insertBefore(fab, cartBtn);
            }
        }

        function esc(s) {
            return String(s || "").replace(/[&<>"\x27]/g, function(m) {
                return {"&":"&amp;","<":"&lt;",">":"&gt;","\"":"&quot;","\x27":"&#39;"}[m];
            });
        }

        function syncButtons() {
            var ids = wishlistProducts.map(function(p) { return Number(p.id); });
            document.querySelectorAll("[id^=\'wishlist_text_\']").forEach(function(span) {
                var pid = Number(span.id.replace("wishlist_text_", ""));
                var icon = document.getElementById("wishlist_icon_" + pid);
                var saved = ids.indexOf(pid) !== -1;
                span.innerText = saved ? "Guardado en tus Favoritos" : "Guardar en Lista de Deseos";
                if (icon) {
                    icon.setAttribute("fill", saved ? "var(--color-primary, #008060)" : "none");
                    icon.setAttribute("stroke", saved ? "var(--color-primary, #008060)" : "currentColor");
                }
            });
        }

        function updateFab() {
            var fab = document.getElementById("scms-wishlist-fab");
            var countEl = document.getElementById("scms-wishlist-count");
            if (countEl) countEl.textContent = wishlistProducts.length;
            if (fab) fab.style.display = wishlistProducts.length > 0 ? "inline-flex" : "none";
            syncButtons();
        }

        async function syncServer(action, productId) {
            if (!IS_LOGGED_IN) {
                window.location.href = BASE + "/login?auth_msg=wishlist&redirect=" + encodeURIComponent(getRelativeRedirectPath());
                return null;
            }
            var res = await fetch(BASE + "/plugin/wishlist/sync", {
                method: "POST",
                headers: { "Content-Type": "application/json" },
                body: JSON.stringify({ action: action, product_id: Number(productId || 0) })
            });
            var data = await res.json();
            if (res.status === 401 || (data && data.require_login)) {
                window.location.href = BASE + "/login?auth_msg=wishlist&redirect=" + encodeURIComponent(getRelativeRedirectPath());
                return null;
            }
            if (data && data.ok) {
                wishlistProducts = Array.isArray(data.products) ? data.products : [];
                if (typeof data.product_hearts === "number" && Number(productId) > 0) {
                    var compactLabel = formatCompactHearts(data.product_hearts);
                    var hc = document.getElementById("wishlist_heart_count_" + Number(productId));
                    if (hc) {
                        hc.textContent = compactLabel;
                    }
                    var hcTop = document.getElementById("scms_top_heart_count_" + Number(productId));
                    if (hcTop) {
                        hcTop.textContent = compactLabel;
                    }
                }
                updateFab();
            }
            return data;
        }

        window.toggleWishlist = async function(prodId) {
            await syncServer("toggle", prodId);
        };

        function renderModalList(products, isSharedMode) {
            var box = document.getElementById("scms-wishlist-items");
            var shareBar = document.getElementById("scms-wishlist-share-bar");
            if (!box) return;
            if (!products.length) {
                box.innerHTML = "<p style=\'text-align:center;color:#6B7280;padding:24px 10px;font-size:13.5px;\'>"
                    + (isSharedMode ? "No se encontraron productos disponibles en esta lista compartida." : "Aún no tienes productos guardados en tu lista de deseos.")
                    + "</p>";
                if (shareBar) shareBar.style.display = "none";
                return;
            }
            if (shareBar) shareBar.style.display = (isSharedMode || !IS_LOGGED_IN) ? "none" : "flex";
            var ids = products.map(function(p) { return p.id; });
            var shareUrl = buildFullBaseUrl() + "/catalog?wishlist=" + ids.join(",");
            var waEl = document.getElementById("scms-wishlist-wa-share");
            if (waEl) {
                waEl.href = "https://wa.me/?text=" + encodeURIComponent("Mira mi lista de deseos: " + shareUrl);
            }

            box.innerHTML = products.map(function(p) {
                var imgHtml = p.image
                    ? "<img src=\'" + esc(p.image) + "\' style=\'width:54px;height:54px;object-fit:cover;border-radius:8px;border:1px solid #E5E7EB;\'>"
                    : "<div style=\'width:54px;height:54px;border-radius:8px;background:#F3F4F6;\'></div>";
                var removeBtn = isSharedMode
                    ? "<button type=\'button\' onclick=\'saveSharedItem(" + Number(p.id) + ")\' style=\'background:var(--color-surface,#F3F4F6);color:var(--color-text,#111827);border:1px solid var(--color-border,#D1D5DB);border-radius:6px;padding:6px 10px;font-size:12px;font-weight:600;cursor:pointer;\'>Guardar</button>"
                    : "<button type=\'button\' onclick=\'removeWishlistItem(" + Number(p.id) + ")\' style=\'background:var(--color-surface,#F3F4F6);color:var(--color-text,#374151);border:1px solid var(--color-border,#D1D5DB);border-radius:6px;padding:6px 10px;font-size:12px;font-weight:600;cursor:pointer;\'>Quitar</button>";

                return "<div class=\'scms-wishlist-item-row\'>"
                    + imgHtml
                    + "<div style=\'flex:1;min-width:0;\'>"
                    + "<div style=\'font-weight:700;font-size:14px;color:var(--color-text,#111827);word-break:break-word;\'>" + esc(p.name) + "</div>"
                    + "<div style=\'font-size:13px;font-weight:700;color:var(--color-primary,#008060);\'>" + esc(p.currency || "$") + Number(p.price || 0).toFixed(2) + "</div>"
                    + "</div>"
                    + "<div class=\'scms-wishlist-item-actions\'>"
                    + "<a href=\'" + esc(p.url) + "\' style=\'background:var(--color-primary,#008060);color:#FFF;padding:6px 12px;border-radius:6px;font-size:12px;font-weight:600;text-decoration:none;\'>Ver</a>"
                    + removeBtn
                    + "</div>"
                    + "</div>";
            }).join("");
        }

        window.saveSharedItem = async function(id) {
            var res = await syncServer("add", id);
            if (!res) return;
            var fb = document.getElementById("scms-wishlist-feedback");
            if (fb) {
                fb.textContent = "Producto guardado en tu propia lista de deseos.";
                fb.style.display = "block";
            }
        };

        window.removeWishlistItem = async function(id) {
            await syncServer("toggle", id);
            renderModalList(wishlistProducts, false);
        };

        window.openWishlistModal = async function(sharedIds) {
            var modal = document.getElementById("scms-wishlist-modal");
            var title = document.getElementById("scms-wishlist-modal-title");
            var sub = document.getElementById("scms-wishlist-modal-sub");
            var fb = document.getElementById("scms-wishlist-feedback");
            if (fb) fb.style.display = "none";

            if (Array.isArray(sharedIds) && sharedIds.length) {
                if (title) title.textContent = "Lista de Deseos Compartida";
                if (sub) sub.textContent = "Alguien compartió estos productos favoritos contigo.";
                try {
                    var res = await fetch(BASE + "/plugin/wishlist/products?ids=" + sharedIds.join(","));
                    var data = await res.json();
                    renderModalList((data && data.products) ? data.products : [], true);
                } catch (e) {
                    renderModalList([], true);
                }
            } else {
                if (!IS_LOGGED_IN) {
                    window.location.href = BASE + "/login?auth_msg=wishlist&redirect=" + encodeURIComponent(getRelativeRedirectPath());
                    return;
                }
                if (title) title.textContent = "Mi Lista de Deseos";
                if (sub) sub.textContent = "Tus productos favoritos guardados de forma privada en tu cuenta.";
                renderModalList(wishlistProducts, false);
            }
            if (modal) modal.style.display = "flex";
        };

        window.closeWishlistModal = function() {
            var modal = document.getElementById("scms-wishlist-modal");
            if (modal) modal.style.display = "none";
        };

        window.copyWishlistShareLink = function() {
            var ids = wishlistProducts.map(function(p) { return p.id; });
            if (!ids.length) return;
            var url = buildFullBaseUrl() + "/catalog?wishlist=" + ids.join(",");
            function fallbackCopy(text) {
                try {
                    var ta = document.createElement("textarea");
                    ta.value = text;
                    ta.setAttribute("readonly", "");
                    ta.style.position = "fixed";
                    ta.style.opacity = "0";
                    document.body.appendChild(ta);
                    ta.select();
                    document.execCommand("copy");
                    document.body.removeChild(ta);
                } catch (e) {}
            }
            if (navigator.clipboard && navigator.clipboard.writeText) {
                navigator.clipboard.writeText(url).catch(function() { fallbackCopy(url); });
            } else {
                fallbackCopy(url);
            }
            var fb = document.getElementById("scms-wishlist-feedback");
            if (fb) {
                fb.textContent = "Enlace copiado al portapapeles: " + url;
                fb.style.display = "block";
            }
        };

        window.clearWishlistAll = async function() {
            await syncServer("clear", 0);
            renderModalList([], false);
        };

        document.addEventListener("DOMContentLoaded", function() {
            if (IS_LOGGED_IN) {
                mountWishlistInHeader();
                updateFab();
            }
            var params = new URLSearchParams(window.location.search);
            var shared = params.get("wishlist");
            if (shared) {
                var parsed = shared.split(",").map(Number).filter(function(n) { return n > 0; });
                if (parsed.length) window.openWishlistModal(parsed);
            }
        });
    })();
    </script>';
});
