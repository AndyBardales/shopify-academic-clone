<?php \ShopCMS\Core\ThemeManager::renderHeader(get_defined_vars()); ?>

<main class="container" style="max-width: 480px; margin: 60px auto 100px;">
    <div style="background: var(--color-surface, #FFF); padding: 34px; border-radius: 12px; border: 1px solid var(--color-border); box-shadow: 0 4px 16px rgba(0,0,0,0.04);">
        <div style="text-align: center; margin-bottom: 24px;">
            <h1 style="font-size: 22px; font-weight: 700; color: var(--color-text); margin: 0 0 8px;">Restablecer Contraseña</h1>
            <p style="font-size: 13px; color: var(--color-text-light); margin: 0;">Define una nueva contraseña segura para tu cuenta.</p>
        </div>

        <?php if (!empty($error)): ?>
            <div style="background: #FEF2F2; border: 1px solid #FCA5A5; color: #991B1B; padding: 12px 14px; border-radius: 8px; font-size: 13px; margin-bottom: 18px;">
                <?= htmlspecialchars($error) ?>
            </div>
        <?php endif; ?>

        <?php if (!empty($tokenValid)): ?>
            <form method="POST" action="<?= $baseUrl ?>/reset-password" onsubmit="return validateResetPassword();">
                <?= \ShopCMS\Core\Security::csrfField() ?>
                <input type="hidden" name="token" value="<?= htmlspecialchars($token ?? '') ?>">

                <div style="margin-bottom: 14px;">
                    <label for="reset-pass" style="display: block; font-size: 13px; font-weight: 600; color: var(--color-text); margin-bottom: 6px;">Nueva Contraseña *</label>
                    <div style="position: relative;">
                        <input type="password" id="reset-pass" name="password" value="" autocomplete="new-password" required minlength="8" placeholder="Crea una contraseña segura" oninput="evaluateResetPassword()" style="width: 100%; padding: 10px 42px 10px 14px; border: 1px solid var(--color-border); border-radius: 8px; font-size: 14px;">
                        <button type="button" onclick="toggleResetEye('reset-pass', this)" aria-label="Mostrar u ocultar contraseña" style="position: absolute; right: 10px; top: 50%; transform: translateY(-50%); background: none; border: none; color: #6B7280; cursor: pointer; display: inline-flex; padding: 4px;">
                            <svg class="eye-open" width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M1 12s4-8 11-8 11 8 11 8-4 8-11 8-11-8-11-8z"/><circle cx="12" cy="12" r="3"/></svg>
                            <svg class="eye-closed" width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" style="display:none;"><path d="M17.94 17.94A10.07 10.07 0 0 1 12 20c-7 0-11-8-11-8a18.45 18.45 0 0 1 5.06-5.94M9.9 4.24A9.12 9.12 0 0 1 12 4c7 0 11 8 11 8a18.5 18.5 0 0 1-2.16 3.19m-6.72-1.07a3 3 0 1 1-4.24-4.24"/><line x1="1" y1="1" x2="23" y2="23"/></svg>
                        </button>
                    </div>
                    <div style="margin-top: 8px; background: #F9FAFB; border: 1px solid #E5E7EB; border-radius: 8px; padding: 10px 12px;">
                        <div style="display: flex; justify-content: space-between; align-items: center; font-size: 11.5px; margin-bottom: 6px;">
                            <span style="color: #4B5563; font-weight: 600;">Seguridad de contraseña:</span>
                            <strong id="rst-strength-label" style="color: #6B7280;">Escribe una contraseña</strong>
                        </div>
                        <div style="height: 5px; background: #E5E7EB; border-radius: 999px; overflow: hidden; margin-bottom: 8px;">
                            <div id="rst-strength-bar" style="height: 100%; width: 0%; background: #DC2626; transition: width 0.2s, background 0.2s;"></div>
                        </div>
                        <div id="rst-missing-summary" style="font-size: 11.5px; color: #6B7280; margin-bottom: 8px;">Debe cumplir los 5 requisitos mínimos indicados abajo.</div>
                        <div style="display: grid; grid-template-columns: 1fr 1fr; gap: 5px 10px; font-size: 11.5px; color: #6B7280;">
                            <div id="rst-rule-len" style="display: flex; align-items: center; gap: 6px;"><span class="rule-ico"></span><span>Mínimo 8 caracteres</span></div>
                            <div id="rst-rule-upper" style="display: flex; align-items: center; gap: 6px;"><span class="rule-ico"></span><span>Una mayúscula (A-Z)</span></div>
                            <div id="rst-rule-lower" style="display: flex; align-items: center; gap: 6px;"><span class="rule-ico"></span><span>Una minúscula (a-z)</span></div>
                            <div id="rst-rule-num" style="display: flex; align-items: center; gap: 6px;"><span class="rule-ico"></span><span>Un número (0-9)</span></div>
                            <div id="rst-rule-sym" style="grid-column: 1 / -1; display: flex; align-items: center; gap: 6px;"><span class="rule-ico"></span><span>Un carácter especial (ej. ! @ # $ % . _ -)</span></div>
                        </div>
                    </div>
                </div>

                <div style="margin-bottom: 20px;">
                    <label for="reset-pass-confirm" style="display: block; font-size: 13px; font-weight: 600; color: var(--color-text); margin-bottom: 6px;">Confirmar Contraseña *</label>
                    <div style="position: relative;">
                        <input type="password" id="reset-pass-confirm" name="password_confirm" value="" autocomplete="new-password" required minlength="8" placeholder="Repite la nueva contraseña" oninput="evaluateResetPassword()" style="width: 100%; padding: 10px 42px 10px 14px; border: 1px solid var(--color-border); border-radius: 8px; font-size: 14px;">
                        <button type="button" onclick="toggleResetEye('reset-pass-confirm', this)" aria-label="Mostrar u ocultar confirmación" style="position: absolute; right: 10px; top: 50%; transform: translateY(-50%); background: none; border: none; color: #6B7280; cursor: pointer; display: inline-flex; padding: 4px;">
                            <svg class="eye-open" width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M1 12s4-8 11-8 11 8 11 8-4 8-11 8-11-8-11-8z"/><circle cx="12" cy="12" r="3"/></svg>
                            <svg class="eye-closed" width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" style="display:none;"><path d="M17.94 17.94A10.07 10.07 0 0 1 12 20c-7 0-11-8-11-8a18.45 18.45 0 0 1 5.06-5.94M9.9 4.24A9.12 9.12 0 0 1 12 4c7 0 11 8 11 8a18.5 18.5 0 0 1-2.16 3.19m-6.72-1.07a3 3 0 1 1-4.24-4.24"/><line x1="1" y1="1" x2="23" y2="23"/></svg>
                        </button>
                    </div>
                    <div id="rst-match-msg" style="font-size: 11.5px; margin-top: 5px; display: none; font-weight: 600;"></div>
                </div>

                <button type="submit" class="btn-store btn-store-primary" style="width: 100%; padding: 12px; font-size: 14px; font-weight: 600;">
                    Guardar Nueva Contraseña
                </button>
            </form>
            <script>
            (function() {
                var IP = '<svg width="13" height="13" viewBox="0 0 24 24" fill="none" stroke="#9CA3AF" stroke-width="2"><circle cx="12" cy="12" r="9"/></svg>';
                var IO = '<svg width="13" height="13" viewBox="0 0 24 24" fill="none" stroke="#008060" stroke-width="2.5" stroke-linecap="round" stroke-linejoin="round"><circle cx="12" cy="12" r="9"/><polyline points="8.5 12.5 11 15 15.5 9.5"/></svg>';
                window.toggleResetEye = function(id, btn) {
                    var inp = document.getElementById(id);
                    if (!inp) return;
                    var show = inp.type === 'password';
                    inp.type = show ? 'text' : 'password';
                    var o = btn.querySelector('.eye-open'), c = btn.querySelector('.eye-closed');
                    if (o) o.style.display = show ? 'none' : '';
                    if (c) c.style.display = show ? '' : 'none';
                };
                window.evaluateResetPassword = function() {
                    var p = (document.getElementById('reset-pass') || {}).value || '';
                    var c = (document.getElementById('reset-pass-confirm') || {}).value || '';
                    var checks = [
                        { id: 'rst-rule-len', ok: p.length >= 8, m: 'mínimo 8 caracteres' },
                        { id: 'rst-rule-upper', ok: /[A-Z]/.test(p), m: 'una mayúscula (A-Z)' },
                        { id: 'rst-rule-lower', ok: /[a-z]/.test(p), m: 'una minúscula (a-z)' },
                        { id: 'rst-rule-num', ok: /[0-9]/.test(p), m: 'un número (0-9)' },
                        { id: 'rst-rule-sym', ok: /[^A-Za-z0-9]/.test(p), m: 'un carácter especial' }
                    ];
                    var score = 0, miss = [];
                    checks.forEach(function(item) {
                        var el = document.getElementById(item.id);
                        if (el) {
                            el.style.color = item.ok ? '#065F46' : '#6B7280';
                            el.style.fontWeight = item.ok ? '600' : '400';
                            var ico = el.querySelector('.rule-ico');
                            if (ico) ico.innerHTML = item.ok ? IO : IP;
                        }
                        if (item.ok) score++; else miss.push(item.m);
                    });
                    var bar = document.getElementById('rst-strength-bar'), lbl = document.getElementById('rst-strength-label'), sum = document.getElementById('rst-missing-summary');
                    if (bar) bar.style.width = (score * 20) + '%';
                    if (p.length === 0) {
                        if (lbl) { lbl.textContent = 'Escribe una contraseña'; lbl.style.color = '#6B7280'; }
                        if (sum) { sum.textContent = 'Debe cumplir los 5 requisitos mínimos indicados abajo.'; sum.style.color = '#6B7280'; }
                    } else if (score <= 2) {
                        if (bar) bar.style.background = '#DC2626';
                        if (lbl) { lbl.textContent = 'Débil'; lbl.style.color = '#DC2626'; }
                        if (sum) { sum.textContent = 'Te falta: ' + miss.join(', ') + '.'; sum.style.color = '#B91C1C'; }
                    } else if (score <= 4) {
                        if (bar) bar.style.background = '#D97706';
                        if (lbl) { lbl.textContent = 'Media (completa los requisitos)'; lbl.style.color = '#B45309'; }
                        if (sum) { sum.textContent = 'Te falta: ' + miss.join(', ') + '.'; sum.style.color = '#B45309'; }
                    } else {
                        if (bar) bar.style.background = '#008060';
                        if (lbl) { lbl.textContent = 'Segura'; lbl.style.color = '#008060'; }
                        if (sum) { sum.textContent = 'Contraseña segura: cumple todos los requisitos mínimos.'; sum.style.color = '#065F46'; }
                    }
                    var m = document.getElementById('rst-match-msg');
                    if (m) {
                        if (c.length > 0) {
                            m.style.display = 'block';
                            m.style.color = (p === c) ? '#065F46' : '#DC2626';
                            m.textContent = (p === c) ? 'Las contraseñas coinciden.' : 'Las contraseñas aún no coinciden.';
                        } else m.style.display = 'none';
                    }
                    return score === 5 && p === c;
                };
                window.validateResetPassword = function() {
                    var ok = window.evaluateResetPassword();
                    if (!ok) {
                        document.getElementById('reset-pass').focus();
                        return false;
                    }
                    return true;
                };
                window.evaluateResetPassword();
            })();
            </script>
        <?php else: ?>
            <div style="text-align: center; padding: 10px 0;">
                <a href="<?= $baseUrl ?>/forgot-password" class="btn-store btn-store-primary" style="display: inline-block; padding: 10px 18px; text-decoration: none;">
                    Solicitar nuevo enlace
                </a>
            </div>
        <?php endif; ?>

        <div style="margin-top: 22px; padding-top: 16px; border-top: 1px solid var(--color-border); text-align: center;">
            <a href="<?= $baseUrl ?>/login" style="color: var(--color-primary, #008060); font-size: 13.5px; font-weight: 600; text-decoration: none;">
                &larr; Volver a Iniciar Sesión
            </a>
        </div>
    </div>
</main>

<?php \ShopCMS\Core\ThemeManager::renderFooter(get_defined_vars()); ?>
