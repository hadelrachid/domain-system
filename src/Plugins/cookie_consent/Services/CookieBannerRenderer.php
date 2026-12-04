<?php

declare(strict_types=1);

namespace DomainSystem\Plugins\cookie_consent\Services;

/**
 * Renderizador do Banner de Consentimento de Cookies em conformidade com Google Consent Mode v2, LGPD e GDPR.
 */
class CookieBannerRenderer
{
    public function render(string $baseUrl = ''): string
    {
        $baseUrl = rtrim($baseUrl, '/');
        $privacyUrl = $baseUrl . '/privacidade';
        $termsUrl = $baseUrl . '/termos';

        $bannerHtml = <<<HTML
<!-- Banner de Consentimento de Cookies & Google Consent Mode v2 (RachidD Store / DomainSystem) -->
<style>
    #rachidd_cookie_banner {
        display: none;
        position: fixed;
        bottom: 20px;
        left: 20px;
        right: 20px;
        max-width: 1080px;
        margin: 0 auto;
        z-index: 999999;
        background: linear-gradient(180deg, rgba(12, 17, 29, 0.98) 0%, rgba(6, 9, 14, 0.99) 100%);
        backdrop-filter: blur(16px);
        -webkit-backdrop-filter: blur(16px);
        border: 1px solid rgba(212, 175, 55, 0.4);
        border-radius: 16px;
        box-shadow: 0 16px 48px rgba(0, 0, 0, 0.8), 0 0 24px rgba(212, 175, 55, 0.1);
        padding: 18px 24px;
        color: #e2e8f0;
        font-family: -apple-system, BlinkMacSystemFont, 'Segoe UI', Roboto, Helvetica, Arial, sans-serif;
        font-size: 13.5px;
        box-sizing: border-box;
        transform: translateY(130%);
        opacity: 0;
        pointer-events: none;
        transition: transform 0.55s cubic-bezier(0.175, 0.885, 0.32, 1.15), opacity 0.4s ease;
    }

    #rachidd_cookie_banner * {
        box-sizing: border-box;
    }

    #rachidd_cookie_banner.rachidd-cookie-visible {
        transform: translateY(0);
        opacity: 1;
        pointer-events: auto;
    }

    .rachidd-cookie-inner {
        display: flex;
        align-items: center;
        justify-content: space-between;
        gap: 20px;
    }

    .rachidd-cookie-copy {
        flex: 1 1 auto;
        min-width: 0;
    }

    .rachidd-cookie-head {
        display: flex;
        align-items: center;
        flex-wrap: wrap;
        gap: 8px;
        margin-bottom: 6px;
    }

    .rachidd-cookie-title {
        color: #fff;
        font-size: 14.5px;
        font-weight: 700;
        letter-spacing: 0.1px;
    }

    .rachidd-cookie-badge {
        font-size: 10px;
        font-weight: 700;
        color: #F0D060;
        background: rgba(212, 175, 55, 0.14);
        border: 1px solid rgba(212, 175, 55, 0.35);
        padding: 2px 8px;
        border-radius: 99px;
        text-transform: uppercase;
        letter-spacing: 0.4px;
        white-space: nowrap;
    }

    .rachidd-cookie-desc {
        margin: 0;
        line-height: 1.5;
        color: #94a3b8;
        font-size: 12.5px;
    }

    .rachidd-cookie-desc a {
        color: #F0D060;
        text-decoration: underline;
        font-weight: 600;
    }

    .rachidd-cookie-actions {
        display: flex;
        align-items: center;
        gap: 8px;
        flex-shrink: 0;
    }

    .rachidd-cookie-btn {
        display: inline-flex;
        align-items: center;
        justify-content: center;
        gap: 6px;
        min-height: 40px;
        padding: 9px 16px;
        border-radius: 9px;
        font-size: 13px;
        font-weight: 700;
        cursor: pointer;
        white-space: nowrap;
        transition: transform 0.2s ease, opacity 0.2s ease, background 0.2s ease;
    }
    .rachidd-cookie-btn:hover {
        transform: translateY(-1px);
    }

    .rachidd-cookie-btn--ghost {
        background: rgba(255, 255, 255, 0.06);
        border: 1px solid rgba(255, 255, 255, 0.18);
        color: #cbd5e1;
        font-weight: 600;
    }

    .rachidd-cookie-btn--reject {
        background: rgba(239, 68, 68, 0.12);
        border: 1px solid rgba(239, 68, 68, 0.38);
        color: #fca5a5;
    }

    .rachidd-cookie-btn--accept {
        background: linear-gradient(135deg, #F0D060 0%, #D4AF37 100%);
        border: none;
        color: #0b0f17;
        font-weight: 800;
        padding: 9px 20px;
        box-shadow: 0 4px 14px rgba(212, 175, 55, 0.3);
    }

    #rachidd_cookie_modal {
        display: none;
        position: fixed;
        top: 0; left: 0; right: 0; bottom: 0;
        z-index: 1000000;
        background: rgba(0, 0, 0, 0.78);
        backdrop-filter: blur(8px);
        -webkit-backdrop-filter: blur(8px);
        align-items: center;
        justify-content: center;
        padding: 14px;
        opacity: 0;
        pointer-events: none;
        transition: opacity 0.3s ease;
    }
    #rachidd_cookie_modal.rachidd-modal-visible {
        opacity: 1;
        pointer-events: auto;
    }
    #rachidd_cookie_modal .rachidd-modal-card {
        background: #0d121d;
        border: 1px solid rgba(212, 175, 55, 0.45);
        border-radius: 16px;
        max-width: 560px;
        width: 100%;
        max-height: 90vh;
        overflow-y: auto;
        padding: 20px;
        box-shadow: 0 25px 60px rgba(0,0,0,0.85);
        color: #e2e8f0;
        box-sizing: border-box;
        transform: translateY(30px) scale(0.97);
        transition: transform 0.35s cubic-bezier(0.175, 0.885, 0.32, 1.15);
    }
    #rachidd_cookie_modal.rachidd-modal-visible .rachidd-modal-card {
        transform: translateY(0) scale(1);
    }

    @media (max-width: 860px) {
        #rachidd_cookie_banner {
            bottom: 10px;
            left: 10px;
            right: 10px;
            padding: 15px 14px;
            border-radius: 14px;
            transform: translateY(140%);
        }
        .rachidd-cookie-inner {
            flex-direction: column;
            align-items: stretch;
            gap: 12px;
        }
        .rachidd-cookie-head {
            gap: 6px;
            margin-bottom: 5px;
        }
        .rachidd-cookie-title {
            font-size: 13.5px;
        }
        .rachidd-cookie-badge {
            font-size: 9.5px;
            padding: 2px 6px;
        }
        .rachidd-cookie-desc {
            font-size: 12px;
            line-height: 1.45;
        }
        .rachidd-cookie-actions {
            display: grid;
            grid-template-columns: 1fr 1fr;
            gap: 8px;
            width: 100%;
        }
        #rachidd_cookie_btn_accept {
            grid-column: 1 / -1;
            order: -1;
            min-height: 44px;
            font-size: 13.5px;
        }
        .rachidd-cookie-btn {
            width: 100%;
            min-height: 40px;
            padding: 8px 10px;
            font-size: 12px;
        }
    }
</style>

<div id="rachidd_cookie_banner" role="dialog" aria-modal="true" aria-label="Aviso de Privacidade e Cookies">
    <div class="rachidd-cookie-inner">
        <!-- Texto explicativo e links legais -->
        <div class="rachidd-cookie-copy">
            <div class="rachidd-cookie-head">
                <span aria-hidden="true" style="font-size: 17px; line-height: 1;">🍪</span>
                <strong class="rachidd-cookie-title">Privacidade &amp; Cookies</strong>
                <span class="rachidd-cookie-badge">LGPD • GDPR</span>
            </div>
            <p class="rachidd-cookie-desc">
                Usamos cookies essenciais para segurança e opcionais para melhorar sua experiência. Veja a
                <a href="{$privacyUrl}" target="_blank" rel="noopener noreferrer">Política de Privacidade</a> e os
                <a href="{$termsUrl}" target="_blank" rel="noopener noreferrer">Termos de Uso</a>.
            </p>
        </div>

        <!-- Botões de Aceite, Recusa e Personalização -->
        <div class="rachidd-cookie-actions">
            <button type="button" id="rachidd_cookie_btn_customize" class="rachidd-cookie-btn rachidd-cookie-btn--ghost" onclick="window.RachidDCookieConsent.togglePreferencesModal()">
                ⚙️ Personalizar
            </button>
            <button type="button" id="rachidd_cookie_btn_reject" class="rachidd-cookie-btn rachidd-cookie-btn--reject" onclick="window.RachidDCookieConsent.rejectAll()">
                ✕ Recusar Opcionais
            </button>
            <button type="button" id="rachidd_cookie_btn_accept" class="rachidd-cookie-btn rachidd-cookie-btn--accept" onclick="window.RachidDCookieConsent.acceptAll()">
                ✓ Aceitar Todos
            </button>
        </div>
    </div>
</div>

<!-- Modal de Preferências Detalhadas de Cookies (LGPD / GDPR) -->
<div id="rachidd_cookie_modal" role="dialog" aria-modal="true">
    <div class="rachidd-modal-card">
        <div style="display: flex; justify-content: space-between; align-items: center; margin-bottom: 14px; border-bottom: 1px solid rgba(255,255,255,0.08); padding-bottom: 12px;">
            <div style="display: flex; align-items: center; gap: 8px;">
                <span style="font-size: 20px;">🛡️</span>
                <strong style="color: #fff; font-size: 17px;">Preferências de Consentimento de Cookies</strong>
            </div>
            <button type="button" onclick="window.RachidDCookieConsent.togglePreferencesModal()" style="background: none; border: none; color: #94a3b8; font-size: 20px; cursor: pointer; padding: 4px;">✕</button>
        </div>

        <p style="font-size: 13px; color: #94a3b8; margin: 0 0 16px 0; line-height: 1.5;">
            Personalize suas preferências de cookies. Os cookies necessários não podem ser desativados, pois garantem a segurança de checkout, login e navegação.
        </p>

        <div style="display: flex; flex-direction: column; gap: 12px; margin-bottom: 20px;">
            <!-- Categoria: Necessários -->
            <div style="padding: 12px 14px; background: rgba(255,255,255,0.03); border: 1px solid rgba(255,255,255,0.08); border-radius: 8px; display: flex; justify-content: space-between; align-items: center; gap: 12px;">
                <div>
                    <strong style="color: #fff; font-size: 13.5px;">1. Cookies Estritamente Necessários</strong>
                    <div style="font-size: 12px; color: #94a3b8; margin-top: 2px;">Sessão, login, carrinho, checkout seguro e prevenção contra fraudes.</div>
                </div>
                <span style="font-size: 11px; font-weight: 700; color: #00d284; background: rgba(0,210,132,0.12); border: 1px solid rgba(0,210,132,0.3); padding: 3px 8px; border-radius: 6px; white-space: nowrap;">Sempre Ativo</span>
            </div>

            <!-- Categoria: Analíticos -->
            <div style="padding: 12px 14px; background: rgba(255,255,255,0.03); border: 1px solid rgba(255,255,255,0.08); border-radius: 8px; display: flex; justify-content: space-between; align-items: center; gap: 12px;">
                <div style="flex: 1;">
                    <strong style="color: #fff; font-size: 13.5px;">2. Desempenho &amp; Estatísticas (Analytics)</strong>
                    <div style="font-size: 12px; color: #94a3b8; margin-top: 2px;">Google Analytics e métricas para entender como os visitantes usam a loja.</div>
                </div>
                <input type="checkbox" id="rachidd_pref_analytics" checked style="width: 18px; height: 18px; accent-color: #F0D060; cursor: pointer;">
            </div>

            <!-- Categoria: Publicidade & Marketing -->
            <div style="padding: 12px 14px; background: rgba(255,255,255,0.03); border: 1px solid rgba(255,255,255,0.08); border-radius: 8px; display: flex; justify-content: space-between; align-items: center; gap: 12px;">
                <div style="flex: 1;">
                    <strong style="color: #fff; font-size: 13.5px;">3. Publicidade &amp; Google Ads (Marketing)</strong>
                    <div style="font-size: 12px; color: #94a3b8; margin-top: 2px;">Personalização de anúncios relevantes e mensuração de campanhas.</div>
                </div>
                <input type="checkbox" id="rachidd_pref_marketing" checked style="width: 18px; height: 18px; accent-color: #F0D060; cursor: pointer;">
            </div>
        </div>

        <div style="display: flex; justify-content: flex-end; gap: 10px; flex-wrap: wrap;">
            <button type="button" class="rachidd-cookie-btn" onclick="window.RachidDCookieConsent.saveCustomPreferences()" style="padding: 10px 18px; border-radius: 8px; background: linear-gradient(135deg, #F0D060 0%, #D4AF37 100%); border: none; color: #0b0f17; font-weight: 800; font-size: 13px; cursor: pointer;">
                Salvar Minhas Preferências
            </button>
        </div>
    </div>
</div>

<script>
(function() {
    // 1. Google Consent Mode v2 Bootstrap
    window.dataLayer = window.dataLayer || [];
    function gtag() { window.dataLayer.push(arguments); }
    window.gtag = window.gtag || gtag;

    // Define estado padrão bloqueado até o consentimento do visitante (Google Consent Mode v2)
    var savedConsent = null;
    try {
        savedConsent = localStorage.getItem('rachidd_cookie_consent');
    } catch(e) {}

    if (!savedConsent) {
        gtag('consent', 'default', {
            'ad_storage': 'denied',
            'analytics_storage': 'denied',
            'ad_user_data': 'denied',
            'ad_personalization': 'denied',
            'wait_for_update': 500
        });
    }

    // 2. Controlador de Consentimento
    window.RachidDCookieConsent = {
        key: 'rachidd_cookie_consent',

        init: function() {
            var consent = this.getConsent();
            if (!consent) {
                // Pequeno delay para a página renderizar primeiro antes de levantar o popup
                var self = this;
                setTimeout(function() {
                    self.showBanner();
                }, 600);
            } else {
                this.applyConsent(consent.analytics, consent.marketing);
            }
        },

        showBanner: function() {
            var b = document.getElementById('rachidd_cookie_banner');
            if (b) {
                b.style.display = 'block';
                // Força reflow do navegador para engatilhar a transição CSS 'levantando'
                void b.offsetWidth;
                requestAnimationFrame(function() {
                    b.classList.add('rachidd-cookie-visible');
                });
            }
        },

        hideBanner: function() {
            var b = document.getElementById('rachidd_cookie_banner');
            if (b) {
                b.classList.remove('rachidd-cookie-visible');
                setTimeout(function() {
                    b.style.display = 'none';
                }, 600);
            }
        },

        open: function() {
            this.showBanner();
        },

        togglePreferencesModal: function() {
            var m = document.getElementById('rachidd_cookie_modal');
            if (!m) return;
            if (m.style.display === 'none' || !m.style.display) {
                m.style.display = 'flex';
                var cur = this.getConsent();
                if (cur) {
                    var a = document.getElementById('rachidd_pref_analytics');
                    var mk = document.getElementById('rachidd_pref_marketing');
                    if (a) a.checked = !!cur.analytics;
                    if (mk) mk.checked = !!cur.marketing;
                }
                void m.offsetWidth;
                requestAnimationFrame(function() {
                    m.classList.add('rachidd-modal-visible');
                });
            } else {
                m.classList.remove('rachidd-modal-visible');
                setTimeout(function() {
                    m.style.display = 'none';
                }, 350);
            }
        },

        acceptAll: function() {
            this.saveAndApply(true, true);
        },

        rejectAll: function() {
            this.saveAndApply(false, false);
        },

        saveCustomPreferences: function() {
            var a = document.getElementById('rachidd_pref_analytics');
            var mk = document.getElementById('rachidd_pref_marketing');
            var allowAnalytics = a ? a.checked : false;
            var allowMarketing = mk ? mk.checked : false;
            this.togglePreferencesModal();
            this.saveAndApply(allowAnalytics, allowMarketing);
        },

        saveAndApply: function(analytics, marketing) {
            var data = {
                status: (analytics && marketing) ? 'accepted' : ((!analytics && !marketing) ? 'rejected' : 'custom'),
                analytics: !!analytics,
                marketing: !!marketing,
                timestamp: new Date().toISOString()
            };

            try {
                localStorage.setItem(this.key, JSON.stringify(data));
            } catch(e) {}

            // Cookie com validade de 1 ano para compatibilidade server-side
            var expires = new Date();
            expires.setFullYear(expires.getFullYear() + 1);
            document.cookie = 'rachidd_cookie_consent=' + encodeURIComponent(data.status) + '; expires=' + expires.toUTCString() + '; path=/; SameSite=Lax';

            this.applyConsent(analytics, marketing);
            this.hideBanner();
        },

        applyConsent: function(analytics, marketing) {
            var updatePayload = {
                'analytics_storage': analytics ? 'granted' : 'denied',
                'ad_storage': marketing ? 'granted' : 'denied',
                'ad_user_data': marketing ? 'granted' : 'denied',
                'ad_personalization': marketing ? 'granted' : 'denied'
            };

            if (typeof window.gtag === 'function') {
                window.gtag('consent', 'update', updatePayload);
            }

            // Notifica listeners no frontend
            window.dispatchEvent(new CustomEvent('rachidd:consent_updated', { detail: updatePayload }));
        },

        getConsent: function() {
            try {
                var raw = localStorage.getItem(this.key);
                if (raw) {
                    return JSON.parse(raw);
                }
            } catch(e) {}
            return null;
        }
    };

    if (document.readyState === 'loading') {
        document.addEventListener('DOMContentLoaded', function() { window.RachidDCookieConsent.init(); });
    } else {
        window.RachidDCookieConsent.init();
    }
})();
</script>
HTML;

        return $bannerHtml;
    }
}
