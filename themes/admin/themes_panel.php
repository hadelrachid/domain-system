<div class="wrap">
    <h1 class="wp-heading-inline">Painel de Temas</h1>
    <a href="#" class="page-title-action btn-activate" onclick="document.getElementById('createThemeModal').style.display='block'; return false;">Criar Novo Tema</a>
    <a href="#" class="page-title-action btn-activate" onclick="document.getElementById('uploadThemeModal').style.display='block'; return false;">Instalar Tema (.zip)</a>
    <form method="POST" action="<?= defined('BASE_URL') ? BASE_URL : '' ?>/admin/themes/check-updates" style="display: inline-block; margin-left: 10px;">
        <input type="hidden" name="csrf_token" value="<?= $_SESSION['csrf_token'] ?? '' ?>">
        <button type="submit" class="page-title-action" style="background: transparent; border: 1px solid var(--accent-blue); color: var(--accent-blue); cursor: pointer; display: inline-flex; align-items: center; gap: 6px;">
            <svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M21.5 2v6h-6M2.5 22v-6h6M2 11.5a10 10 0 0 1 18.8-4.3M22 12.5a10 10 0 0 1-18.8 4.2"/></svg>
            Verificar Atualizações
        </button>
    </form>
    <p style="color: var(--text-muted); margin-bottom: 25px;">Gerencie e ative o tema visual do site público. O tema ativo define a identidade visual e os templates do seu domínio.</p>

    <?php if (!empty($pendingThemeUpdatesCount) && $pendingThemeUpdatesCount > 0): ?>
        <div style="background: rgba(88, 166, 255, 0.08); border-left: 4px solid var(--accent-blue); color: var(--text-main); padding: 14px 18px; border-radius: 6px; margin-bottom: 25px; display: flex; align-items: center; justify-content: space-between;">
            <div style="display: flex; align-items: center; gap: 10px;">
                <svg width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="var(--accent-blue)" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M21 15v4a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2v-4"></path><polyline points="7 10 12 15 17 10"></polyline><line x1="12" y1="15" x2="12" y2="3"></line></svg>
                <span><strong><?= $pendingThemeUpdatesCount ?> atualização(ões) de tema disponível(is)!</strong> Uma versão aprimorada foi encontrada no repositório oficial. Você pode atualizar com segurança com um clique abaixo.</span>
            </div>
        </div>
    <?php endif; ?>

    <?php if (!empty($is_coming_soon)): ?>
        <div style="background: rgba(234, 179, 8, 0.12); border: 1px solid rgba(234, 179, 8, 0.35); color: #fef08a; padding: 14px 18px; border-radius: 8px; margin-bottom: 25px; display: flex; align-items: center; justify-content: space-between;">
            <div>
                <strong style="color: #fbbf24; font-size: 14px;">🟡 Site em Modo "Em Breve" (Padrão de Instalação)</strong>
                <p style="margin: 4px 0 0; font-size: 13px; color: #cbd5e1;">A página pública está exibindo a tela padrão de "Em Breve". Clique em <strong>Ativar e Publicar</strong> em qualquer tema abaixo para colocar seu site no ar.</p>
            </div>
        </div>
    <?php endif; ?>

    <div style="display: flex; gap: 20px; flex-wrap: wrap; margin-top: 20px;">
        <?php foreach ($themes as $t): ?>
            <?php if (isset($t['is_add_new']) && $t['is_add_new']): ?>
                <!-- Card de Adicionar Novo -->
                <div class="card" style="flex: 1 1 310px; max-width: 380px; min-width: 280px; box-sizing: border-box; padding: 20px; border: 2px dashed var(--accent-blue) !important; background: rgba(88,166,255,0.05) !important; display: flex; flex-direction: column; align-items: center; justify-content: center; cursor: pointer; text-align: center; transition: all 0.3s;" onclick="document.getElementById('createThemeModal').style.display='block'; return false;" onmouseover="this.style.background='rgba(88,166,255,0.1) !important'; this.style.boxShadow='0 0 15px rgba(88,166,255,0.2)';" onmouseout="this.style.background='rgba(88,166,255,0.05) !important'; this.style.boxShadow='none';">
                    <svg width="48" height="48" viewBox="0 0 24 24" fill="none" stroke="var(--accent-blue)" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" style="margin-bottom: 15px;">
                        <line x1="12" y1="5" x2="12" y2="19"></line>
                        <line x1="5" y1="12" x2="19" y2="12"></line>
                    </svg>
                    <h3 style="margin: 0 0 10px; font-size: 18px; color: var(--accent-blue) !important;">Criar Novo Tema</h3>
                    <p style="margin: 0; font-size: 13px; color: var(--text-muted) !important;">Iniciar um layout totalmente em branco para o projeto.</p>
                </div>
            <?php else: ?>
                <?php 
                    $isActive = !empty($t['is_active']);
                    $cardBorder = $isActive ? 'border: 2px solid #00a32a !important; box-shadow: 0 0 15px rgba(0,163,42,0.25);' : '';
                    $baseUrl = defined('BASE_URL') ? BASE_URL : '';
                ?>
                <!-- Card de Tema -->
                <div class="card" style="flex: 1 1 310px; max-width: 380px; min-width: 280px; box-sizing: border-box; padding: 20px; display: flex; flex-direction: column; position: relative; <?= $cardBorder ?>">
                    
                    <?php if ($isActive): ?>
                        <span style="position: absolute; top: 12px; right: 12px; background: #00a32a; color: #fff; font-weight: 700; font-size: 11px; padding: 4px 10px; border-radius: 20px; text-transform: uppercase; letter-spacing: 0.5px; box-shadow: 0 2px 6px rgba(0,0,0,0.3); z-index: 2;">✓ Ativo</span>
                    <?php endif; ?>

                    <?php
                    $bannerUrl = trim((string)($t['banner_url'] ?? ''));
                    $rawShot = trim((string)($t['screenshot'] ?? ''));
                    $safeShot = ($rawShot !== '' && !str_contains($rawShot, '..') && preg_match('/^[a-zA-Z0-9._\/-]+$/', $rawShot) === 1) ? $rawShot : '';
                    $imgSrc = $bannerUrl !== '' ? $bannerUrl : ($safeShot !== '' ? ($baseUrl . '/themes/' . $t['folder'] . '/' . $safeShot) : '');
                    ?>
                    <?php if ($imgSrc !== ''): ?>
                        <div style="width: 100%; height: 150px; background: #0b1120; border-radius: 6px; margin-bottom: 15px; border: 1px solid var(--border); overflow: hidden;">
                            <img src="<?= htmlspecialchars($imgSrc, ENT_QUOTES, 'UTF-8') ?>" alt="<?= htmlspecialchars($t['name'], ENT_QUOTES, 'UTF-8') ?>" loading="lazy" style="width: 100%; height: 100%; object-fit: cover; display: block;">
                        </div>
                    <?php else: ?>
                        <div style="width: 100%; height: 150px; background: var(--bg-deep); border-radius: 4px; display: flex; align-items: center; justify-content: center; margin-bottom: 15px; border: 1px solid var(--border);">
                            <svg width="40" height="40" viewBox="0 0 24 24" fill="none" stroke="var(--text-muted)" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">
                                <rect x="3" y="3" width="18" height="18" rx="2" ry="2"></rect>
                                <circle cx="8.5" cy="8.5" r="1.5"></circle>
                                <polyline points="21 15 16 10 5 21"></polyline>
                            </svg>
                        </div>
                    <?php endif; ?>

                    <h3 style="margin: 0 0 5px; font-size: 16px; color: var(--text-main) !important; border:none !important;"><?= htmlspecialchars($t['name']) ?> <span style="font-size: 11px; font-weight: normal; color: var(--text-muted);">v<?= htmlspecialchars($t['version']) ?></span></h3>
                    
                    <?php if (!empty($t['author'])): ?>
                        <p style="margin: 0 0 10px; font-size: 12px; color: var(--accent-blue) !important;">Por <?= htmlspecialchars($t['author']) ?></p>
                    <?php endif; ?>

                    <?php if (!empty($t['description'])): ?>
                        <p style="margin: 0 0 15px; font-size: 13px; color: var(--text-muted) !important; line-height: 1.4; flex-grow: 1;"><?= htmlspecialchars($t['description']) ?></p>
                    <?php else: ?>
                        <div style="flex-grow: 1;"></div>
                    <?php endif; ?>

                    <?php if (!empty($t['has_update'])): ?>
                    <div style="margin: 0 0 12px; padding: 8px 10px; background: rgba(88, 166, 255, 0.1); border-left: 3px solid var(--accent-blue); border-radius: 0 4px 4px 0; font-size: 12px; color: var(--text-main);">
                        <strong>🚀 Nova versão disponível:</strong> <span class="badge" style="background: rgba(88,166,255,0.2); border: 1px solid var(--accent-blue); color: var(--accent-blue); padding: 2px 6px; font-weight: bold;">v<?= htmlspecialchars($t['remote_version']) ?></span>
                    </div>
                    <?php endif; ?>

                    <div style="border-top: 1px solid var(--border); padding-top: 14px; margin-top: auto; display: flex; flex-direction: column; gap: 10px;">
                        <div style="display: flex; justify-content: space-between; align-items: center; gap: 8px;">
                            <span style="font-size: 10px; font-weight: 600; padding: 3px 8px; border-radius: 4px; background: rgba(0,0,0,0.3); border: 1px solid var(--border); color: <?= $isActive ? '#00a32a' : ($t['is_core'] ? 'var(--accent-orange)' : ($t['is_bundled'] ? 'var(--accent-green)' : 'var(--accent-blue)')) ?>;">
                                <?= $isActive ? 'TEMA ATIVO' : ($t['is_core'] ? 'SYSTEM CORE' : ($t['is_bundled'] ? 'PLUGIN BUNDLE' : 'TEMA DISPONÍVEL')) ?>
                            </span>
                            <span style="font-size: 11px; color: var(--text-muted);">
                                Pasta: <code style="font-size: 10px; padding: 2px 5px;"><?= htmlspecialchars($t['folder']) ?></code>
                            </span>
                        </div>

                        <div style="display: flex; gap: 6px; flex-wrap: wrap; align-items: center; justify-content: flex-end; width: 100%;">
                            <?php if (!empty($t['settings_url'])): ?>
                                <a href="<?= htmlspecialchars($baseUrl . $t['settings_url'], ENT_QUOTES, 'UTF-8') ?>" class="btn" style="background: rgba(56,189,248,0.14); border: 1px solid rgba(56,189,248,0.5); color: #38bdf8; padding: 5px 10px; font-size: 11px; text-decoration: none; border-radius: 4px; font-weight: 700; display: inline-flex; align-items: center; gap: 4px;" title="Personalizar identidade visual, cores, logo e páginas institucionais deste tema">
                                    ⚙️ Configurações
                                </a>
                            <?php endif; ?>
                            <?php if ($isActive): ?>
                                <a href="<?= $baseUrl !== '' ? $baseUrl : '/' ?>" target="_blank" class="btn" style="background: rgba(0,163,42,0.15); border: 1px solid #00a32a; color: #00a32a; padding: 5px 10px; font-size: 11px; text-decoration: none; border-radius: 4px; font-weight: 600;" title="Ver Site no Navegador">
                                    Ver Site ↗
                                </a>
                            <?php else: ?>
                                <!-- Botão ATIVAR TEMA (Estilo WordPress) -->
                                <form method="POST" action="<?= $baseUrl ?>/admin/themes/activate" style="margin: 0;">
                                    <input type="hidden" name="csrf_token" value="<?= $_SESSION['csrf_token'] ?? '' ?>">
                                    <input type="hidden" name="theme_folder" value="<?= htmlspecialchars($t['folder']) ?>">
                                    <button type="submit" class="btn button-primary" style="padding: 5px 10px !important; font-size: 11px !important; background: #2271b1; color: #fff; border: none; border-radius: 4px; cursor: pointer; font-weight: 600;" title="Ativar este tema no site"><?= !empty($is_coming_soon) ? 'Ativar e Publicar' : 'Ativar' ?></button>
                                </form>

                                <?php if (!empty($t['preview_url'])): ?>
                                    <a href="<?= htmlspecialchars($t['preview_url']) ?>" target="_blank" class="btn btn-activate" style="padding: 5px 8px; font-size: 11px;" title="Visualizar Tema">
                                        Ver
                                    </a>
                                <?php endif; ?>
                            <?php endif; ?>

                            <?php if (!$t['is_core']): ?>
                                <?php if (!empty($t['has_update'])): ?>
                                <form id="form-theme-update-<?= htmlspecialchars($t['folder'], ENT_QUOTES, 'UTF-8') ?>" method="POST" action="<?= htmlspecialchars($baseUrl, ENT_QUOTES, 'UTF-8') ?>/admin/themes/update-remote" style="margin:0;">
                                    <input type="hidden" name="csrf_token" value="<?= htmlspecialchars((string)($_SESSION['csrf_token'] ?? ''), ENT_QUOTES, 'UTF-8') ?>">
                                    <input type="hidden" name="theme_folder" value="<?= htmlspecialchars($t['folder'], ENT_QUOTES, 'UTF-8') ?>">
                                    <button type="button" data-action="update" data-form-id="form-theme-update-<?= htmlspecialchars($t['folder'], ENT_QUOTES, 'UTF-8') ?>" data-name="<?= htmlspecialchars($t['name'], ENT_QUOTES, 'UTF-8') ?>" data-version="<?= htmlspecialchars((string)$t['remote_version'], ENT_QUOTES, 'UTF-8') ?>" onclick="confirmThemeActionBtn(this)" class="btn" style="background: #2271b1; color: #fff; border-color: #2271b1; display: inline-flex; align-items: center; gap: 4px; font-weight: 600; font-size: 11px; padding: 5px 8px; white-space: nowrap;" title="Atualizar tema para a versão mais recente">
                                        <svg width="12" height="12" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M21 15v4a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2v-4"></path><polyline points="7 10 12 15 17 10"></polyline><line x1="12" y1="15" x2="12" y2="3"></line></svg>
                                        Atualizar v<?= htmlspecialchars($t['remote_version']) ?>
                                    </button>
                                </form>
                                <?php else: ?>
                                <button type="button" class="btn" disabled style="opacity: 0.45; cursor: not-allowed; display: inline-flex; align-items: center; gap: 4px; font-size: 11px; padding: 5px 8px; white-space: nowrap;" title="O tema já está na versão mais recente (v<?= htmlspecialchars($t['version']) ?>).">
                                    <svg width="12" height="12" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><polyline points="20 6 9 17 4 12"></polyline></svg>
                                    Atualizado
                                </button>
                                <?php endif; ?>
                            <?php endif; ?>

                            <?php if (!$isActive && !$t['is_core'] && !in_array($t['folder'], ['admin', 'manager', 'subscriber', 'user', 'default'], true)): ?>
                                <form id="form-theme-delete-<?= htmlspecialchars($t['folder'], ENT_QUOTES, 'UTF-8') ?>" method="POST" action="<?= htmlspecialchars($baseUrl, ENT_QUOTES, 'UTF-8') ?>/admin/themes/delete" style="margin: 0;">
                                    <input type="hidden" name="csrf_token" value="<?= htmlspecialchars((string)($_SESSION['csrf_token'] ?? ''), ENT_QUOTES, 'UTF-8') ?>">
                                    <input type="hidden" name="theme_folder" value="<?= htmlspecialchars($t['folder'], ENT_QUOTES, 'UTF-8') ?>">
                                    <button type="button" data-action="delete" data-form-id="form-theme-delete-<?= htmlspecialchars($t['folder'], ENT_QUOTES, 'UTF-8') ?>" data-name="<?= htmlspecialchars($t['name'], ENT_QUOTES, 'UTF-8') ?>" onclick="confirmThemeActionBtn(this)" class="btn btn-deactivate" style="padding: 5px 8px !important; font-size: 11px !important;" title="Excluir tema">Excluir</button>
                                </form>
                            <?php endif; ?>
                        </div>
                    </div>
                </div>
            <?php endif; ?>
        <?php endforeach; ?>
    </div>
</div>

<!-- Modal para Criar Tema -->
<div id="createThemeModal" style="display: none; position: fixed; top: 0; left: 0; width: 100%; height: 100%; background: rgba(0,0,0,0.8); backdrop-filter: blur(5px); z-index: 9999;">
    <div class="card" style="width: 400px; margin: 100px auto; padding: 25px;">
        <h2 style="margin-top: 0; color: var(--accent-green) !important;">Criar Novo Tema</h2>
        <form method="POST" action="<?= defined('BASE_URL') ? BASE_URL : '' ?>/admin/themes/create">
            <div style="margin-bottom: 15px;">
                <label style="display: block; font-weight: 600; margin-bottom: 5px;">Nome do Tema <span style="color:var(--accent-orange);">*</span></label>
                <input type="hidden" name="csrf_token" value="<?= $_SESSION['csrf_token'] ?? '' ?>">
                <input type="text" name="theme_name" required style="width: 100%; box-sizing: border-box;">
                <p style="font-size: 11px; margin-top: 4px;">Isso vai gerar a pasta e o nome de exibição.</p>
            </div>
            <div style="margin-bottom: 15px;">
                <label style="display: block; font-weight: 600; margin-bottom: 5px;">Descrição</label>
                <textarea name="theme_description" rows="3" style="width: 100%; box-sizing: border-box;"></textarea>
            </div>
            <div style="margin-bottom: 20px;">
                <label style="display: block; font-weight: 600; margin-bottom: 5px;">Autor</label>
                <input type="text" name="theme_author" style="width: 100%; box-sizing: border-box;">
            </div>
            <div style="display: flex; justify-content: space-between; margin-top: 25px;">
                <button type="button" class="btn" onclick="document.getElementById('createThemeModal').style.display='none';">Cancelar</button>
                <button type="submit" class="btn button-primary">Gerar Scaffold</button>
            </div>
        </form>
    </div>
</div>

<!-- Modal para Instalar Tema via ZIP -->
<div id="uploadThemeModal" style="display: none; position: fixed; top: 0; left: 0; width: 100%; height: 100%; background: rgba(0,0,0,0.8); backdrop-filter: blur(5px); z-index: 9999;">
    <div class="card" style="width: 400px; margin: 100px auto; padding: 25px;">
        <h2 style="margin-top: 0; color: var(--accent-blue) !important;">Fazer Upload de Tema</h2>
        <p style="font-size: 13px;">Se você tem um tema em formato .zip contendo um arquivo <code>theme.json</code>, você pode instalá-lo aqui.</p>
        
        <form method="POST" action="<?= defined('BASE_URL') ? BASE_URL : '' ?>/admin/themes/upload" enctype="multipart/form-data">
            <input type="hidden" name="csrf_token" value="<?= $_SESSION['csrf_token'] ?? '' ?>">
            <div style="margin: 20px 0;">
                <input type="file" name="theme_zip" accept=".zip" required style="width: 100%;">
            </div>
            <div style="display: flex; justify-content: space-between; margin-top: 25px;">
                <button type="button" class="btn" onclick="document.getElementById('uploadThemeModal').style.display='none';">Cancelar</button>
                <button type="submit" class="btn button-primary">Instalar Agora</button>
            </div>
        </form>
    </div>
</div>

<script>
function confirmThemeActionBtn(btn) {
    if (!btn || !btn.dataset) return;
    confirmThemeAction(btn.dataset.action || '', btn.dataset.formId || '', btn.dataset.name || '', btn.dataset.version || '');
}
function confirmThemeAction(action, formId, name, version) {
    const form = document.getElementById(formId);
    if (!form) return;

    if (action === 'update') {
        const msg = `Deseja atualizar o tema "${name}" para a versão v${version}? O processo baixará e substituirá os arquivos pelo pacote estável oficial do repositório.`;
        if (window.OS && typeof window.OS.confirm === 'function') {
            window.OS.confirm(msg, () => form.submit(), {
                title: '🚀 Atualizar Tema',
                confirmText: 'Atualizar Agora',
                confirmBg: '#2271b1'
            });
        } else if (confirm(msg)) {
            form.submit();
        }
    } else if (action === 'delete') {
        const msg = `Deseja realmente excluir permanentemente o tema "${name}"? Esta ação removerá a pasta do tema e não poderá ser desfeita.`;
        if (window.OS && typeof window.OS.confirm === 'function') {
            window.OS.confirm(msg, () => form.submit(), {
                title: '⚠️ Excluir Tema',
                confirmText: 'Excluir Permanentemente',
                confirmBg: '#ef4444'
            });
        } else if (confirm(msg)) {
            form.submit();
        }
    } else {
        form.submit();
    }
}
</script>
