<?php

declare(strict_types=1);

$baseUrl = isset($baseUrl) && is_string($baseUrl)
    ? rtrim($baseUrl, '/')
    : (defined('BASE_URL') ? rtrim((string)BASE_URL, '/') : '');
?>
<footer class="site-footer" style="background: #06090e; border-top: 1px solid rgba(212, 175, 55, 0.2); padding: 60px 0 30px; margin-top: 80px; color: #94a3b8; font-size: 13px;">
    <div class="container" style="max-width: 1200px; margin: 0 auto; padding: 0 15px; box-sizing: border-box;">
        <!-- Footer Grid -->
        <div class="footer-grid" style="display: grid; grid-template-columns: repeat(auto-fit, minmax(220px, 1fr)); gap: 40px; margin-bottom: 50px;">
            
            <!-- Col 1: Brand & Slogan -->
            <div class="footer-col footer-col-brand">
                <div class="footer-brand-logo" style="display: flex; align-items: center; gap: 10px; margin-bottom: 16px;">
                    <img src="<?= $baseUrl ?>/assets/img/site-home/logo-lampada.svg" alt="RachidD" width="42" height="42" loading="lazy" decoding="async" style="height: 42px; width: auto; filter: drop-shadow(0 0 10px rgba(212,175,55,0.4));">
                    <span style="font-size: 1.4rem; font-weight: 800; color: #fff;">Rachid<span style="color: #F0D060;">D.com</span></span>
                </div>
                <p style="line-height: 1.6; margin-bottom: 20px;">
                    Loja online com curadoria especializada e logística integrada a fornecedores parceiros no Brasil e no exterior — produtos selecionados por reputação real, pagamento protegido em Reais e garantia total de entrega.
                </p>
                <div class="footer-contact" style="color: #D4AF37; font-weight: 700;">
                    ✦ Atendimento: contato@rachidd.com
                </div>
            </div>

            <!-- Col 2: Navegação Rápida -->
            <div class="footer-col">
                <h4 style="color: #fff; font-size: 15px; font-weight: 700; margin: 0 0 16px 0; text-transform: uppercase; letter-spacing: 0.5px;">Atendimento ao Cliente</h4>
                <ul class="footer-links" style="list-style: none; padding: 0; margin: 0; display: flex; flex-direction: column; gap: 10px;">
                    <li><a href="<?= $baseUrl ?>/minha-conta" class="footer-link-highlight">Minha Conta &amp; Reclamações</a></li>
                    <li><a href="<?= $baseUrl ?>/cadastro">Criar Conta de Cliente</a></li>
                    <li><a href="<?= $baseUrl ?>/rastrear">Rastrear Meu Pedido</a></li>
                    <li><a href="<?= $baseUrl ?>/termos">Termos de Uso &amp; Compra</a></li>
                    <li><a href="<?= $baseUrl ?>/privacidade">Política de Privacidade</a></li>
                    <li><button type="button" class="footer-link-btn" data-cookie-settings>Preferências de Cookies</button></li>
                    <li><a href="<?= $baseUrl ?>/politica-de-envio">Política de Envio &amp; Prazos</a></li>
                    <li><a href="<?= $baseUrl ?>/sobre">Sobre a RachidD.com</a></li>
                </ul>
            </div>

            <!-- Col 3: Categorias em Alta -->
            <div class="footer-col">
                <h4 style="color: #fff; font-size: 15px; font-weight: 700; margin: 0 0 16px 0; text-transform: uppercase; letter-spacing: 0.5px;">Tendências Globais</h4>
                <ul class="footer-links" style="list-style: none; padding: 0; margin: 0; display: flex; flex-direction: column; gap: 10px;">
                    <li><a href="<?= $baseUrl ?>/loja?cat=Smartwatches">Smartwatches &amp; Pulseiras</a></li>
                    <li><a href="<?= $baseUrl ?>/loja?cat=Audio">Fones Bluetooth TWS</a></li>
                    <li><a href="<?= $baseUrl ?>/loja?cat=Casa">Casa &amp; Organização Inteligente</a></li>
                    <li><a href="<?= $baseUrl ?>/loja?cat=Celular">Acessórios para Celular</a></li>
                    <li><a href="<?= $baseUrl ?>/loja" class="footer-link-highlight">Ver Catálogo Completo ➔</a></li>
                </ul>
            </div>

            <!-- Col 4: Selos de Segurança e Formas de Pagamento -->
            <div class="footer-col">
                <h4 style="color: #fff; font-size: 15px; font-weight: 700; margin: 0 0 16px 0; text-transform: uppercase; letter-spacing: 0.5px;">Pagamento Seguro &amp; Blindado</h4>
                <p style="font-size: 12px; margin-bottom: 14px; line-height: 1.5;">
                    Ambiente criptografado com certificados de segurança de nível bancário:
                </p>
                <div class="footer-payment-badges" style="display: flex; gap: 8px; flex-wrap: wrap; align-items: center; margin-bottom: 18px;">
                    <span class="footer-payment-logo-card" title="Mercado Pago">
                        <img src="<?= $baseUrl ?>/assets/img/payments/mercado-pago.png" alt="Mercado Pago" width="72" height="24" loading="lazy" decoding="async">
                    </span>
                    <span class="footer-payment-logo-card" title="PayPal">
                        <img src="<?= $baseUrl ?>/assets/img/payments/paypal.png" alt="PayPal" width="72" height="24" loading="lazy" decoding="async">
                    </span>
                    <span class="footer-payment-logo-card" title="Stripe">
                        <img src="<?= $baseUrl ?>/assets/img/payments/stripe.png" alt="Stripe" width="72" height="24" loading="lazy" decoding="async">
                    </span>
                    <span style="background: rgba(92,214,125,0.12); border: 1px solid rgba(92,214,125,0.35); padding: 0 10px; height: 32px; border-radius: 6px; font-size: 12px; font-weight: 700; color: #5cd67d; display: inline-flex; align-items: center; box-sizing: border-box;">PIX Instantâneo</span>
                    <span style="background: rgba(255,255,255,0.06); border: 1px solid rgba(255,255,255,0.12); padding: 0 10px; height: 32px; border-radius: 6px; font-size: 12px; font-weight: 700; color: #fff; display: inline-flex; align-items: center; box-sizing: border-box;">Cartões (12x)</span>
                </div>
                <div style="font-size: 12px; color: #D4AF37;">
                    🛡️ Compra Protegida com Garantia de 7 Dias (CDC)
                </div>
            </div>
        </div>

        <!-- Bottom Line -->
        <div class="footer-bottom-line" style="padding-top: 24px; border-top: 1px solid rgba(255,255,255,0.08); text-align: center; font-size: 12px; color: #94a3b8; line-height: 1.6;">
            <div style="margin-bottom: 5px; color: #cbd5e1; font-size: 12px;">
                <strong>67.761.709 MAURA PEREIRA DE AZEVEDO</strong> &bull; CNPJ: <strong>67.761.709/0001-80</strong>
            </div>
            <div style="margin-bottom: 8px; color: #94a3b8; font-size: 12px;">
                Rua Antonio Vaz Santoro, 84, Casa &bull; Residencial Altos do Bosque &bull; São José dos Campos - SP &bull; CEP 12239-853 &bull; Atendimento: <a href="mailto:contato@rachidd.com" style="color: #F0D060; text-decoration: underline;">contato@rachidd.com</a>
            </div>
            <div style="font-size: 12px; color: #94a3b8;">
                &copy; <?= date('Y') ?> RachidD.com. Todos os direitos reservados. Operado com ultraperformance pelo Domain System OS.
            </div>
        </div>
    </div>
</footer>
