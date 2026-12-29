<!DOCTYPE html>
<html lang="pt-BR">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Domain-System (Dark OS)</title>
    <base href="<?= defined('BASE_URL') && BASE_URL ? BASE_URL . '/' : '/' ?>">
    <link href="https://fonts.googleapis.com/css2?family=Inter:wght@300;400;500;600&display=swap" rel="stylesheet">
    <style>
        <?php
            // Motor Dinâmico de Skins (Estilo VS Code)
            $skinDir = defined('DOMAIN_SYSTEM_ROOT') ? DOMAIN_SYSTEM_ROOT : dirname(__DIR__, 2);
            $activeSkinFile = $skinDir . '/config/active_skin.json';
            $activeSkinName = 'dark_futurista';
            if (file_exists($activeSkinFile)) {
                $activeData = json_decode(file_get_contents($activeSkinFile), true);
                if (isset($activeData['active'])) $activeSkinName = $activeData['active'];
            }
            
            $skinFile = $skinDir . '/config/skins/' . $activeSkinName . '.json';
            $vars = [
                "--bg-deep" => "#0d1117", "--bg-panel" => "#161b22", "--bg-hover" => "#21262d", 
                "--border" => "#30363d", "--text-main" => "#c9d1d9", "--text-muted" => "#8b949e",
                "--accent-green" => "#00d284", "--accent-orange" => "#f56e28", "--accent-blue" => "#58a6ff"
            ];
            
            if (file_exists($skinFile)) {
                $skinData = json_decode(file_get_contents($skinFile), true);
                if (isset($skinData['variables'])) {
                    $vars = array_merge($vars, $skinData['variables']);
                }
            }
            
            echo ":root {\n";
            foreach ($vars as $key => $val) {
                echo "            {$key}: {$val};\n";
            }
            echo "        }\n";
        ?>

        body { 
            margin: 0; 
            font-family: 'Inter', -apple-system, sans-serif; 
            background: var(--bg-deep); 
            color: var(--text-main);
            display: flex; 
            height: 100vh; 
            /* Subtle grid pattern for futuristic look */
            background-image: 
                linear-gradient(rgba(48, 54, 61, 0.3) 1px, transparent 1px),
                linear-gradient(90deg, rgba(48, 54, 61, 0.3) 1px, transparent 1px);
            background-size: 40px 40px;
        }

        /* SIDEBAR (GLASSMORPHISM / NEON) */
        #adminmenuback { 
            width: 228px; 
            background: rgba(22, 27, 34, 0.9); 
            backdrop-filter: blur(10px);
            color: #fff; 
            height: 100%; 
            position: fixed; 
            border-right: 1px solid var(--border); 
            overflow-y: auto; 
            box-shadow: 4px 0 15px rgba(0,0,0,0.5);
            z-index: 100;
        }

        #adminmenu { padding: 6px 0 24px; margin: 0; list-style: none; }
        #adminmenu li a { 
            display: flex; align-items: center; gap: 9px; 
            padding: 9px 16px; 
            color: var(--text-muted); 
            text-decoration: none; 
            font-size: 13px; 
            transition: all 0.2s ease-in-out; 
            border-left: 3px solid transparent;
        }
        
        #adminmenu li a:hover { 
            background: var(--bg-hover); 
            color: var(--accent-green); 
        }

        #adminmenu li.current > a { 
            background: rgba(0, 210, 132, 0.1); 
            color: var(--accent-green); 
            border-left: 3px solid var(--accent-green);
            text-shadow: 0 0 8px rgba(0, 210, 132, 0.4);
        }

        #adminmenu li.ds-menu-group {
            margin-top: 10px;
            border-top: 1px solid rgba(48, 54, 61, 0.65);
            padding-top: 6px;
        }
        #adminmenu button.ds-menu-group-btn {
            width: 100%;
            display: flex;
            align-items: center;
            justify-content: space-between;
            gap: 6px;
            padding: 6px 14px;
            background: transparent;
            border: none;
            color: #7d8590;
            font-size: 10.5px;
            font-weight: 700;
            text-transform: uppercase;
            letter-spacing: 0.75px;
            cursor: pointer;
            text-align: left;
            transition: color 0.15s ease;
        }
        #adminmenu button.ds-menu-group-btn:hover {
            color: #c9d1d9;
        }
        #adminmenu .ds-menu-group-chevron {
            font-size: 10px;
            opacity: 0.75;
            transition: transform 0.2s ease;
        }
        #adminmenu li.ds-menu-group.group-closed .ds-menu-group-chevron {
            transform: rotate(-90deg);
        }
        #adminmenu ul.ds-menu-group-items {
            list-style: none;
            padding: 0;
            margin: 0;
            background: transparent;
            border-left: none;
        }
        #adminmenu li.ds-menu-group.group-closed > ul.ds-menu-group-items {
            display: none;
        }

        #adminmenu li.has-submenu > a {
            cursor: pointer;
            user-select: none;
        }
        #adminmenu li.has-submenu > a::after {
            content: '▾';
            margin-left: auto;
            font-size: 11px;
            opacity: 0.7;
            transition: transform 0.2s ease;
        }
        #adminmenu li.has-submenu.menu-closed > a::after {
            transform: rotate(-90deg);
        }
        #adminmenu li.has-submenu > ul {
            background: rgba(13, 17, 23, 0.9);
            border-left: 1px solid var(--border);
        }

        /* MAIN CONTENT AREA */
        #wpcontent { 
            margin-left: 228px; 
            padding: 40px; 
            width: calc(100% - 228px); 
            box-sizing: border-box; 
            overflow-y: auto; 
        }

        h1 { 
            font-size: 24px; 
            font-weight: 500; 
            margin: 0 0 25px; 
            color: #fff; 
            letter-spacing: 0.5px;
            text-transform: uppercase;
        }

        .wrap { max-width: 1400px; margin: 0 auto; }

        /* TABLES - FUTURISTIC UI */
        table.wp-list-table { 
            width: 100%; 
            border-collapse: collapse; 
            background: var(--bg-panel); 
            border: 1px solid var(--border); 
            border-radius: 8px;
            overflow: hidden;
            box-shadow: 0 8px 24px rgba(0,0,0,0.4); 
        }
        
        th, td { text-align: left; padding: 12px 15px; border-bottom: 1px solid var(--border); }
        th { font-weight: 600; background: var(--bg-hover); color: #fff; text-transform: uppercase; font-size: 12px; letter-spacing: 1px;}
        
        /* BUTTONS - CYBERPUNK FEEL (GLOBAL OVERRIDE) */
        input[type="submit"], input[type="button"], .btn, .page-title-action, .button { 
            padding: 8px 16px !important; 
            border: 1px solid var(--accent-blue) !important; 
            border-radius: 6px !important; 
            cursor: pointer !important; 
            text-decoration: none !important; 
            font-size: 12px !important; 
            display: inline-flex !important;
            align-items: center !important;
            justify-content: center !important;
            font-weight: 600 !important;
            text-transform: uppercase !important;
            letter-spacing: 1px !important;
            color: #fff !important;
            background: linear-gradient(135deg, rgba(88,166,255,0.1) 0%, rgba(88,166,255,0.3) 100%) !important;
            box-shadow: 0 0 10px rgba(88,166,255,0.2) !important;
            transition: all 0.3s cubic-bezier(0.25, 0.8, 0.25, 1) !important;
            position: relative;
            overflow: hidden;
        }

        input[type="submit"]:hover, .btn:hover, .button:hover, .page-title-action:hover {
            background: linear-gradient(135deg, rgba(88,166,255,0.3) 0%, rgba(88,166,255,0.6) 100%) !important;
            box-shadow: 0 0 20px rgba(88,166,255,0.6), inset 0 0 10px rgba(255,255,255,0.2) !important;
            transform: translateY(-2px);
        }
        
        input[type="submit"]:active, .btn:active, .button:active, .page-title-action:active {
            transform: translateY(1px);
            box-shadow: 0 0 5px rgba(88,166,255,0.4) !important;
        }

        /* Cores Específicas de Ação (Overrides) */
        .button-primary, .btn-activate {
            border-color: var(--accent-green) !important;
            background: linear-gradient(135deg, rgba(0,210,132,0.1) 0%, rgba(0,210,132,0.3) 100%) !important;
            box-shadow: 0 0 10px rgba(0,210,132,0.2) !important;
        }
        .button-primary:hover, .btn-activate:hover {
            background: linear-gradient(135deg, rgba(0,210,132,0.3) 0%, rgba(0,210,132,0.6) 100%) !important;
            box-shadow: 0 0 20px rgba(0,210,132,0.6), inset 0 0 10px rgba(255,255,255,0.2) !important;
        }

        .btn-deactivate, .btn-danger, input[type="submit"][style*="color: #dc2626"] {
            border-color: var(--accent-orange) !important;
            background: linear-gradient(135deg, rgba(245,110,40,0.1) 0%, rgba(245,110,40,0.3) 100%) !important;
            box-shadow: 0 0 10px rgba(245,110,40,0.2) !important;
            color: #fff !important;
        }
        .btn-deactivate:hover, .btn-danger:hover, input[type="submit"][style*="color: #dc2626"]:hover {
            background: linear-gradient(135deg, rgba(245,110,40,0.3) 0%, rgba(245,110,40,0.6) 100%) !important;
            box-shadow: 0 0 20px rgba(245,110,40,0.6), inset 0 0 10px rgba(255,255,255,0.2) !important;
        }

        .btn-core { border-color: var(--border) !important; color: var(--text-muted) !important; background: var(--bg-deep) !important; cursor: not-allowed !important; box-shadow: none !important; }

        .badge { font-size: 11px; padding: 2px 8px; border-radius: 12px; background: var(--border); color: var(--text-main); margin-left: 5px; }

        /* UPLOAD BOXES */
        .upload-box { 
            background: var(--bg-panel); 
            padding: 25px; 
            border: 1px dashed var(--border); 
            border-radius: 8px;
            margin-bottom: 25px; 
        }

        input[type="text"], input[type="password"], select {
            background: var(--bg-deep);
            border: 1px solid var(--border);
            color: var(--text-main);
            padding: 8px 12px;
            border-radius: 4px;
        }
        input:focus, select:focus {
            outline: none;
            border-color: var(--accent-blue);
            box-shadow: 0 0 5px rgba(88,166,255,0.3);
        }

        /* SCROLLBARS */
        ::-webkit-scrollbar { width: 8px; }
        ::-webkit-scrollbar-track { background: var(--bg-deep); }
        ::-webkit-scrollbar-thumb { background: var(--border); border-radius: 4px; }
        ::-webkit-scrollbar-thumb:hover { background: var(--text-muted); }

        /* LEGACY UI OVERRIDES (Forcing Dark Mode on Plugin Views) */
        .postbox, .card, .dashboard-widget, .sys-content { 
            background: var(--bg-panel) !important; 
            border: 1px solid var(--border) !important; 
            border-radius: 8px !important;
            color: var(--text-main) !important;
            box-shadow: 0 4px 15px rgba(0,0,0,0.3) !important;
        }

        /* AGGRESSIVE INLINE STYLE OVERRIDES (Catching <div style="background: #fff">) */
        div[style*="background: #fff"], 
        div[style*="background:#fff"], 
        div[style*="background-color: #fff"],
        div[style*="background: white"],
        div[style*="background: #f0f6fc"],
        div[style*="background: #fafafa"] {
            background: var(--bg-panel) !important;
            border-color: var(--border) !important;
            color: var(--text-main) !important;
        }

        /* Removendo borders antigas hardcoded */
        div[style*="border: 1px solid #c3c4c7"],
        div[style*="border: 1px solid #ccc"] {
            border-color: var(--border) !important;
        }
        
        /* Headers das postboxes ou cards */
        .postbox h2, .postbox h3, .card h2, .card h3 { 
            color: #fff !important; 
            border-bottom: 1px solid var(--border) !important;
            margin-top: 0;
            padding-bottom: 10px;
        }
        
        .inside { padding: 15px !important; }
        
        /* Formulários Legados */
        .form-table th { color: var(--text-main) !important; font-weight: 500; }
        .form-table td { color: var(--text-muted) !important; }
        
        input[type="text"], input[type="password"], input[type="email"], input[type="number"], select, textarea {
            background: var(--bg-deep) !important;
            border: 1px solid var(--border) !important;
            color: var(--text-main) !important;
            padding: 8px 12px !important;
            border-radius: 4px;
        }
        input:focus, select:focus, textarea:focus {
            outline: none !important;
            border-color: var(--accent-blue) !important;
            box-shadow: 0 0 5px rgba(88,166,255,0.3) !important;
        }
        
        /* Textos soltos que ficaram pretos */
        p, label, span, strong, h2, h3, h4 { color: var(--text-main) !important; }
        
        /* Logs e blocos de código */
        pre, code {
            background: var(--bg-deep) !important;
            color: var(--accent-green) !important;
            border: 1px solid var(--border) !important;
        }
        
        /* Abas (Nav-tabs) e Tabelas Hardcoded */
        .nav-tab-wrapper { border-bottom: 1px solid var(--border) !important; }
        .nav-tab { 
            background: var(--bg-panel) !important; 
            border: 1px solid var(--border) !important; 
            color: var(--text-muted) !important; 
        }
        .nav-tab-active { 
            background: var(--bg-hover) !important; 
            color: var(--accent-green) !important; 
            border-bottom-color: var(--bg-hover) !important;
        }
        
        /* Forçando fundos das tabelas */
        table, tr, td, th {
            background-color: transparent !important;
            border-color: var(--border) !important;
            color: var(--text-main) !important;
        }

        /* FORMULÁRIOS E CALENDÁRIOS (GLOBAL OVERRIDE) */
        input[type="text"], input[type="password"], input[type="email"], input[type="date"], input[type="time"], input[type="number"], input[type="url"], textarea, select {
            background: rgba(13, 17, 23, 0.7) !important;
            border: 1px solid var(--border) !important;
            color: var(--text-main) !important;
            border-radius: 4px !important;
            padding: 8px 12px !important;
            font-family: inherit;
            transition: all 0.3s ease !important;
            box-sizing: border-box;
        }
        
        input:focus, textarea:focus, select:focus {
            outline: none !important;
            border-color: var(--accent-blue) !important;
            box-shadow: 0 0 10px rgba(88, 166, 255, 0.3) !important;
            background: var(--bg-deep) !important;
        }

        /* Customização dos ícones nativos (Calendário e Spinners de Números) para Dark Mode */
        ::-webkit-calendar-picker-indicator,
        ::-webkit-inner-spin-button, 
        ::-webkit-outer-spin-button {
            filter: invert(0.8) sepia(1) hue-rotate(180deg) saturate(500%) opacity(0.8);
            cursor: pointer;
            transition: all 0.2s;
        }
        ::-webkit-calendar-picker-indicator:hover,
        ::-webkit-inner-spin-button:hover {
            opacity: 1;
            transform: scale(1.1);
        }

        /* UPLOAD DE ARQUIVOS (Procurar) - CYBERPUNK */
        input[type="file"] {
            box-sizing: border-box !important;
            max-width: 100% !important;
            width: 100% !important;
            display: block !important;
            color: var(--text-muted) !important;
            background: rgba(13, 17, 23, 0.5) !important;
            border: 1px dashed var(--accent-blue) !important;
            padding: 12px 15px !important;
            border-radius: 6px !important;
            cursor: pointer;
            transition: all 0.3s;
            overflow: hidden !important;
            text-overflow: ellipsis !important;
            white-space: nowrap !important;
        }
        input[type="file"]:hover {
            border-color: var(--accent-green) !important;
            background: rgba(0, 210, 132, 0.05) !important;
        }
        input[type="file"]::file-selector-button {
            background: linear-gradient(135deg, rgba(88,166,255,0.1) 0%, rgba(88,166,255,0.3) 100%) !important;
            border: 1px solid var(--accent-blue) !important;
            color: #fff !important;
            padding: 8px 16px !important;
            border-radius: 4px !important;
            cursor: pointer !important;
            text-transform: uppercase !important;
            font-size: 11px !important;
            font-weight: bold !important;
            transition: all 0.3s ease !important;
            margin-right: 15px;
        }
        input[type="file"]::file-selector-button:hover {
            background: linear-gradient(135deg, rgba(88,166,255,0.3) 0%, rgba(88,166,255,0.6) 100%) !important;
            box-shadow: 0 0 15px rgba(88,166,255,0.6) !important;
            transform: translateY(-1px);
        }

        /* ABAS GLOBAIS (sys-tabs) */
        .sys-tabs { 
            border-bottom: 1px solid var(--border) !important; 
            display: flex; gap: 15px; margin-bottom: 25px; padding-bottom: 0 !important;
        }
        .sys-tab { 
            background: transparent !important; 
            border: none !important; 
            color: var(--text-muted) !important; 
            padding: 10px 20px !important; 
            font-size: 13px !important; 
            cursor: pointer !important; 
            transition: all 0.3s ease !important;
            text-transform: uppercase;
            font-weight: 600;
            letter-spacing: 1px;
            border-bottom: 3px solid transparent !important;
            border-radius: 0 !important;
        }
        .sys-tab:hover { 
            color: var(--accent-blue) !important; 
            text-shadow: 0 0 8px rgba(88, 166, 255, 0.4) !important; 
            border-bottom-color: rgba(88, 166, 255, 0.5) !important;
        }
        .sys-tab.active { 
            color: var(--accent-green) !important; 
            border-bottom: 3px solid var(--accent-green) !important;
            text-shadow: 0 0 10px rgba(0, 210, 132, 0.5) !important;
        }
        
        .sys-content { display: none; }
        .sys-content.active { display: block; }

        /* LINKS E DIVISORES UNIVERSAIS */
        a { color: var(--accent-blue); text-decoration: none; transition: color 0.2s ease; }
        a:hover { color: var(--accent-green); text-shadow: 0 0 5px rgba(0, 210, 132, 0.4); }
        hr { border: 0; height: 1px; background: var(--border) !important; margin: 20px 0; }
        
        /* SCROLL E HIGHLIGHT DE SELEÇÃO */
        ::selection { background: var(--accent-blue); color: #fff; }

        /* WIDGETS */
        .widget-card { background: var(--bg-panel); border: 1px solid var(--border); border-radius: 12px; padding: 20px; display: flex; flex-direction: column; gap: 15px; max-height: 380px; min-height: 200px; box-sizing: border-box; box-shadow: 0 4px 6px rgba(0,0,0,0.1); transition: transform 0.2s, box-shadow 0.2s; }
        .widget-card:hover { transform: translateY(-2px); box-shadow: 0 6px 12px rgba(0,0,0,0.15); border-color: var(--accent-blue); }
        .widget-header { border-bottom: 1px solid var(--border); padding-bottom: 10px; margin-bottom: 5px; flex-shrink: 0; }
        .widget-title { margin: 0; font-size: 14px; font-weight: 600; color: var(--text-main); display: flex; align-items: center; gap: 8px; text-transform: uppercase; letter-spacing: 0.5px; }
        .widget-body { flex: 1; font-size: 14px; overflow-y: auto; overflow-x: hidden; padding-right: 5px; }
        
        /* Custom Scrollbar for Widgets */
        .widget-body::-webkit-scrollbar { width: 6px; }
        .widget-body::-webkit-scrollbar-track { background: rgba(0,0,0,0.1); border-radius: 4px; }
        .widget-body::-webkit-scrollbar-thumb { background: var(--border); border-radius: 4px; }
        .widget-body::-webkit-scrollbar-thumb:hover { background: var(--accent-blue); }
    </style>
    <!-- JS Kernel (DS) -->
    <script>window.DS_BASE_URL = '<?= BASE_URL ?>/';</script>
    <script src="<?= BASE_URL ?>/assets/js/core/ds.js"></script>
    <script src="<?= BASE_URL ?>/assets/js/core/events.js"></script>
    <script src="<?= BASE_URL ?>/assets/js/core/api.js"></script>
    <script src="<?= BASE_URL ?>/assets/js/core/toast.js"></script>
    <script src="<?= BASE_URL ?>/assets/js/password-meter.js"></script>
</head>
<body>
    <div id="adminmenuback">
        <div style="padding: 25px 15px; text-align: center; border-bottom: 1px solid var(--border);">
            <img src="<?= BASE_URL ?>/assets/img/logo.png" alt="CockPit OS" style="max-width: 100%; height: auto; max-height: 100px; filter: drop-shadow(0 0 15px rgba(0,210,132,0.1)); border-radius: 8px;">
        </div>
        <ul id="adminmenu">
            <?php 
                $userRole = $_SESSION['user_role'] ?? 'admin';
                
                if ($userRole === 'admin' || $userRole === 'receptionist') {
                    echo '<li><a href="' . BASE_URL . '/admin"><svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><rect x="3" y="3" width="7" height="9"></rect><rect x="14" y="3" width="7" height="5"></rect><rect x="14" y="12" width="7" height="9"></rect><rect x="3" y="16" width="7" height="5"></rect></svg> Painel</a></li>';
                }

                if (isset($this->dispatcher)) { 
                    $rawMenus = $this->dispatcher->applyFilters('admin.menu', [], $userRole);
                    $groupedMenus = \DomainSystem\Core\Navigation\AdminMenuGrouper::group(is_array($rawMenus) ? $rawMenus : []);

                    foreach ($groupedMenus as $groupKey => $groupData) {
                        $safeGroupKey = htmlspecialchars($groupKey, ENT_QUOTES, 'UTF-8');
                        $safeGroupLabel = htmlspecialchars($groupData['icon'] . ' ' . $groupData['label'], ENT_QUOTES, 'UTF-8');
                        echo '<li class="ds-menu-group" data-group-key="' . $safeGroupKey . '">';
                        echo '<button type="button" class="ds-menu-group-btn" onclick="toggleAdminMenuGroup(this)" aria-expanded="true">';
                        echo '<span>' . $safeGroupLabel . '</span>';
                        echo '<span class="ds-menu-group-chevron">▾</span>';
                        echo '</button>';
                        echo '<ul class="ds-menu-group-items">';

                        foreach ($groupData['items'] as $menu) {
                            $icon = $menu['icon'] ?? '';
                            $hasSub = !empty($menu['submenu']) && is_array($menu['submenu']);
                            $menuId = 'menu-' . preg_replace('/[^a-z0-9_-]/i', '', strtolower((string)($menu['title'] ?? 'item')));
                            
                            if ($hasSub) {
                                echo '<li class="has-submenu" data-menu-id="' . htmlspecialchars($menuId, ENT_QUOTES, 'UTF-8') . '">';
                                echo '<a href="javascript:void(0);" class="submenu-toggle" onclick="toggleAdminSubmenu(this, event);" role="button" aria-expanded="false">' . $icon . ' ' . htmlspecialchars((string)$menu['title']) . '</a>';
                                echo '<ul id="' . htmlspecialchars($menuId, ENT_QUOTES, 'UTF-8') . '-sub" style="list-style: none; padding-left: 15px; margin: 0; display: none;">';
                                foreach ($menu['submenu'] as $sub) {
                                    $subIcon = $sub['icon'] ?? '';
                                    $subUrl = htmlspecialchars(ltrim((string)($sub['url'] ?? '#'), '/'), ENT_QUOTES, 'UTF-8');
                                    echo '<li><a href="' . $subUrl . '" onclick="saveSubmenuClick(\'' . htmlspecialchars($menuId, ENT_QUOTES, 'UTF-8') . '\');">' . $subIcon . ' ' . htmlspecialchars((string)$sub['title']) . '</a></li>';
                                }
                                echo '</ul>';
                                echo '</li>';
                            } else {
                                $menuUrl = htmlspecialchars(ltrim((string)($menu['url'] ?? '#'), '/'), ENT_QUOTES, 'UTF-8');
                                echo '<li><a href="' . $menuUrl . '">' . $icon . ' ' . htmlspecialchars((string)$menu['title']) . '</a></li>';
                            }
                        }

                        echo '</ul>';
                        echo '</li>';
                    } 
                }

            ?>
            
            <?php if (isset($_SESSION['user_id'])): ?>
            <li style="margin-top: 40px; border-top: 1px solid var(--border); padding-top: 10px;">
                <a href="javascript:void(0);" style="color: var(--text-muted); cursor: default; font-size: 12px; text-transform: uppercase;">👤 <?= htmlspecialchars($_SESSION['user_name'] ?? 'Admin') ?></a>
            </li>
            <li><a href="logout" style="color: var(--accent-orange);"><svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M9 21H5a2 2 0 0 1-2-2V5a2 2 0 0 1 2-2h4"></path><polyline points="16 17 21 12 16 7"></polyline><line x1="21" y1="12" x2="9" y2="12"></line></svg> Encerrar Sessão</a></li>
            <?php endif; ?>
        </ul>
    </div>
    
    <div id="wpcontent">
        <div class="wrap">
            <?= $content ?? '' ?>
        </div>
    </div>
    
    <script>
        function toggleAdminMenuGroup(btn) {
            const groupLi = btn.closest(".ds-menu-group");
            if (!groupLi) return;
            const key = groupLi.getAttribute("data-group-key") || "default";
            const willClose = !groupLi.classList.contains("group-closed");
            groupLi.classList.toggle("group-closed", willClose);
            btn.setAttribute("aria-expanded", willClose ? "false" : "true");
            try {
                localStorage.setItem("adminMenuGroup_" + key, willClose ? "closed" : "open");
            } catch (_) {}
        }

        function toggleAdminSubmenu(el, event) {
            if (event) {
                event.preventDefault();
                event.stopPropagation();
            }
            const li = el.closest(".has-submenu");
            if (!li) return;
            const ul = li.querySelector("ul");
            if (!ul) return;
            const menuId = li.getAttribute("data-menu-id") || "menu-default";
            
            const isVisible = ul.style.display === "block" || (ul.style.display !== "none" && window.getComputedStyle(ul).display === "block");
            if (isVisible) {
                ul.style.display = "none";
                li.classList.add("menu-closed");
                localStorage.setItem("adminMenu_" + menuId, "closed");
            } else {
                ul.style.display = "block";
                li.classList.remove("menu-closed");
                localStorage.setItem("adminMenu_" + menuId, "open");
            }
        }

        function saveSubmenuClick(menuId) {
            try {
                localStorage.setItem("adminMenu_" + menuId, "open");
            } catch (_) {}
        }

        document.addEventListener("DOMContentLoaded", function() {
            // 0. Aplica estado persistido dos grupos da sidebar
            document.querySelectorAll(".ds-menu-group").forEach(function(groupLi) {
                const key = groupLi.getAttribute("data-group-key") || "default";
                const btn = groupLi.querySelector(".ds-menu-group-btn");
                try {
                    if (localStorage.getItem("adminMenuGroup_" + key) === "closed") {
                        groupLi.classList.add("group-closed");
                        if (btn) btn.setAttribute("aria-expanded", "false");
                    }
                } catch (_) {}
            });

            // 1. Aplica o estado persistido no localStorage (open/closed) para cada submenu
            document.querySelectorAll(".has-submenu").forEach(function(li) {
                const menuId = li.getAttribute("data-menu-id") || "menu-default";
                const ul = li.querySelector("ul");
                if (!ul) return;
                
                const state = localStorage.getItem("adminMenu_" + menuId);
                if (state === "open") {
                    ul.style.display = "block";
                    li.classList.remove("menu-closed");
                } else if (state === "closed") {
                    ul.style.display = "none";
                    li.classList.add("menu-closed");
                }
            });

            // 2. Destaca o link ativo na URL atual e assegura que seu submenu pai esteja expandido
            try {
                const currentPath = window.location.pathname.replace(/\/$/, "");
                document.querySelectorAll("#adminmenu a").forEach(function(link) {
                    const rawHref = link.getAttribute("href");
                    if (!rawHref || rawHref === "#" || rawHref.startsWith("javascript:")) return;
                    
                    let fullHref = rawHref.startsWith("http") ? rawHref : ("<?= BASE_URL ?>/" + rawHref);
                    let linkPath = new URL(fullHref, window.location.origin).pathname.replace(/\/$/, "");
                    
                    if (linkPath === currentPath) {
                        link.parentElement.classList.add("current");
                        const parentGroup = link.closest(".ds-menu-group");
                        if (parentGroup) {
                            parentGroup.classList.remove("group-closed");
                            const gBtn = parentGroup.querySelector(".ds-menu-group-btn");
                            if (gBtn) gBtn.setAttribute("aria-expanded", "true");
                        }
                        const parentUl = link.parentElement.closest("ul");
                        if (parentUl && parentUl.id !== "adminmenu" && !parentUl.classList.contains("ds-menu-group-items")) {
                            parentUl.style.display = "block";
                            const parentLi = parentUl.closest(".has-submenu");
                            if (parentLi) {
                                parentLi.classList.remove("menu-closed");
                                const menuId = parentLi.getAttribute("data-menu-id");
                                if (menuId && localStorage.getItem("adminMenu_" + menuId) !== "closed") {
                                    localStorage.setItem("adminMenu_" + menuId, "open");
                                }
                            }
                        }
                    }
                });
            } catch (err) {
                console.error("[Cockpit Menu] Erro ao sincronizar link ativo:", err);
            }
        });
    </script>
        <?php
        // Notificações agora são injetadas pelo Workspace Wrapper
    if (!isset($unreadNotifs)) $unreadNotifs = [];
    if (!isset($allNotifs)) $allNotifs = [];
    // Nota: O markAsRead() foi transferido ou deve ser gerenciado por API/Background.
    ?>
    <!-- OS Notification System (Hub & Toasts) -->
    <style>
        /* Toast Container */
        #os-toast-container {
            position: fixed;
            top: 20px;
            right: 20px;
            z-index: 999999;
            display: flex;
            flex-direction: column;
            align-items: flex-end;
            gap: 10px;
        }

        /* Notification Hub Button */
        #os-notif-hub-btn {
            position: fixed;
            bottom: 20px;
            right: 20px;
            width: 45px;
            height: 45px;
            border-radius: 50%;
            background: #1e293b;
            border: 1px solid #334155;
            color: #94a3b8;
            display: flex;
            justify-content: center;
            align-items: center;
            cursor: pointer;
            z-index: 99999;
            box-shadow: 0 4px 15px rgba(0,0,0,0.3);
            transition: all 0.2s;
        }
        #os-notif-hub-btn:hover { background: #334155; color: #fff; }
        
        .os-notif-badge {
            position: absolute;
            top: -5px;
            right: -5px;
            background: #ef4444;
            color: white;
            font-size: 11px;
            font-weight: bold;
            padding: 2px 6px;
            border-radius: 10px;
            display: none;
        }

        /* Notification Flyout Panel */
        #os-notif-panel {
            position: fixed;
            bottom: 75px;
            right: 20px;
            width: 350px;
            max-height: 450px;
            background: #0f172a;
            border: 1px solid #334155;
            border-radius: 8px;
            box-shadow: 0 10px 30px rgba(0,0,0,0.5);
            z-index: 99998;
            display: none;
            flex-direction: column;
            overflow: hidden;
            transform: translateY(20px);
            opacity: 0;
            transition: all 0.2s cubic-bezier(0.175, 0.885, 0.32, 1.275);
        }
        #os-notif-panel.open {
            display: flex;
            transform: translateY(0);
            opacity: 1;
        }

        .os-notif-header {
            padding: 15px;
            border-bottom: 1px solid #334155;
            display: flex;
            justify-content: space-between;
            align-items: center;
            background: #1e293b;
        }
        .os-notif-header h3 { margin: 0; font-size: 14px; color: #f8fafc; }
        .os-notif-clear { background: none; border: none; color: #94a3b8; cursor: pointer; font-size: 12px; }
        .os-notif-clear:hover { color: #fff; text-decoration: underline; }

        .os-notif-body {
            padding: 10px;
            overflow-y: auto;
            flex-grow: 1;
            display: flex;
            flex-direction: column;
            gap: 10px;
        }

        .os-notif-item {
            background: #1e293b;
            border-radius: 6px;
            padding: 12px;
            font-size: 13px;
            color: #cbd5e1;
            border-left: 4px solid #3b82f6;
            line-height: 1.4;
        }
        .os-notif-item.success { border-left-color: #10b981; }
        .os-notif-item.error { border-left-color: #ef4444; }
        .os-notif-item.warning { border-left-color: #f59e0b; }
        .os-notif-time { font-size: 11px; color: #64748b; margin-top: 5px; display: block; }

        @keyframes ring-bell {
            0% { transform: rotate(0); }
            10% { transform: rotate(15deg); }
            20% { transform: rotate(-15deg); }
            30% { transform: rotate(10deg); }
            40% { transform: rotate(-10deg); }
            50% { transform: rotate(5deg); }
            60% { transform: rotate(-5deg); }
            70% { transform: rotate(0); }
            100% { transform: rotate(0); }
        }
        .os-ringing {
            animation: ring-bell 0.8s ease-in-out;
            transform-origin: top center;
            color: #ef4444; /* Fica vermelho enquanto bate */
        }
    </style>

    <div id="os-toast-container"></div>
    
    <div id="os-notif-panel">
        <div class="os-notif-header">
            <h3>Notificações</h3>
            <button class="os-notif-clear" onclick="OS.clearHub()">Limpar Fila</button>
        </div>
        <div class="os-notif-body" id="os-notif-list">
            <!-- Items go here -->
        </div>
    </div>

    <button id="os-notif-hub-btn" onclick="OS.toggleHub()">
        <svg id="os-notif-bell" width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M18 8A6 6 0 0 0 6 8c0 7-3 9-3 9h18s-3-2-3-9"></path><path d="M13.73 21a2 2 0 0 1-3.46 0"></path></svg>
        <div class="os-notif-badge" id="os-notif-badge">0</div>
    </button>

    <script>
        window.OS = window.OS || {};
        
        window.OS.confirm = function(message, onConfirm, options = {}) {
            const overlay = document.createElement('div');
            overlay.style = 'position: fixed; top: 0; left: 0; width: 100%; height: 100%; background: rgba(0,0,0,0.65); backdrop-filter: blur(5px); z-index: 999999; display: flex; justify-content: center; align-items: center; opacity: 0; transition: opacity 0.2s ease;';
            
            const box = document.createElement('div');
            box.style = 'background: #181924; border: 1px solid #323248; border-radius: 10px; padding: 25px 28px; max-width: 440px; width: 90%; text-align: center; box-shadow: 0 15px 35px rgba(0,0,0,0.6); transform: scale(0.92); transition: transform 0.2s cubic-bezier(0.175, 0.885, 0.32, 1.275);';
            
            if (options.title) {
                const titleEl = document.createElement('h3');
                titleEl.style = 'color: #fff; font-size: 17px; margin: 0 0 12px 0; font-weight: 600; display: flex; align-items: center; justify-content: center; gap: 8px;';
                titleEl.innerHTML = options.title;
                box.appendChild(titleEl);
            }

            const text = document.createElement('p');
            text.style = 'color: #c9d1d9; font-size: 14px; margin-bottom: 25px; line-height: 1.6;';
            text.innerText = message;
            
            const btnGroup = document.createElement('div');
            btnGroup.style = 'display: flex; justify-content: center; gap: 12px;';
            
            const btnCancel = document.createElement('button');
            btnCancel.innerText = options.cancelText || 'Cancelar';
            btnCancel.style = 'background: transparent; border: 1px solid #4a4a6a; color: #a1a1b5; padding: 8px 18px; border-radius: 6px; cursor: pointer; font-weight: 600; font-size: 13px; transition: all 0.2s;';
            btnCancel.onmouseover = () => { btnCancel.style.borderColor = '#888'; btnCancel.style.color = '#fff'; };
            btnCancel.onmouseout = () => { btnCancel.style.borderColor = '#4a4a6a'; btnCancel.style.color = '#a1a1b5'; };
            btnCancel.onclick = function() {
                overlay.style.opacity = '0';
                box.style.transform = 'scale(0.92)';
                if (typeof options.onCancel === 'function') {
                    try { options.onCancel(); } catch (_) {}
                }
                setTimeout(() => overlay.remove(), 200);
            };
            
            const btnConfirm = document.createElement('button');
            btnConfirm.innerText = options.confirmText || 'Confirmar';
            const confirmBg = options.confirmBg || '#45f3ff';
            const confirmColor = options.confirmColor || (confirmBg === '#45f3ff' ? '#0b0c10' : '#fff');
            btnConfirm.style = `background: ${confirmBg}; border: 1px solid ${confirmBg}; color: ${confirmColor}; padding: 8px 20px; border-radius: 6px; cursor: pointer; font-weight: 600; font-size: 13px; display: inline-flex; align-items: center; gap: 6px; transition: all 0.2s;`;
            btnConfirm.onmouseover = () => btnConfirm.style.filter = 'brightness(1.15)';
            btnConfirm.onmouseout = () => btnConfirm.style.filter = 'brightness(1)';
            btnConfirm.onclick = function() {
                btnConfirm.disabled = true;
                btnCancel.disabled = true;
                btnConfirm.style.opacity = '0.8';
                btnConfirm.innerHTML = '<span style="display:inline-block; animation: spin 1s linear infinite;">↻</span> Processando...';
                if (onConfirm) {
                    try {
                        onConfirm();
                    } catch (err) {
                        console.error('Erro na ação confirmada:', err);
                    }
                }
                setTimeout(() => {
                    overlay.remove();
                }, 300);
            };
            
            btnGroup.appendChild(btnCancel);
            btnGroup.appendChild(btnConfirm);
            box.appendChild(text);
            box.appendChild(btnGroup);
            overlay.appendChild(box);
            document.body.appendChild(overlay);
            
            requestAnimationFrame(() => {
                overlay.style.opacity = '1';
                box.style.transform = 'scale(1)';
            });
        };
        
        let notifQueue = [];
        let unreadCount = <?= !empty($unreadNotifs) ? count($unreadNotifs) : 0 ?>;
        
        // Exibe a badge no load inicial se houver não lidas e abre o painel
        window.addEventListener('DOMContentLoaded', () => {
            if (unreadCount > 0) {
                const b = document.getElementById('os-notif-badge');
                b.innerText = unreadCount;
                b.style.display = 'block';

            }
        });

        // Toggles the flyout panel
        window.OS.toggleHub = function() {
            const panel = document.getElementById('os-notif-panel');
            if (panel.classList.contains('open')) {
                panel.classList.remove('open');
                setTimeout(() => panel.style.display = 'none', 200); // Wait for transition
            } else {
                panel.style.display = 'flex';
                // Reset unread count when opening
                unreadCount = 0;
                document.getElementById('os-notif-badge').style.display = 'none';
                
                requestAnimationFrame(() => {
                    panel.classList.add('open');
                });
            }
        };

        window.OS.clearHub = function() {
            document.getElementById('os-notif-list').innerHTML = '<div style="text-align:center; padding: 20px; color: #64748b;">Nenhuma notificação na fila.</div>';
            notifQueue = [];
            unreadCount = 0;
            document.getElementById('os-notif-badge').style.display = 'none';
            
            // Apaga de verdade no backend
            const fd = new FormData();
            fd.append('csrf_token', '<?= $_SESSION['csrf_token'] ?? '' ?>');
            fetch('<?= BASE_URL ?>/api/os/notifications/clear', {
                method: 'POST',
                headers: { 'X-CSRF-TOKEN': '<?= $_SESSION['csrf_token'] ?? '' ?>' },
                body: fd
            });
        };

        // Adds to hub history
        window.OS.addToHub = function(message, type) {
            const list = document.getElementById('os-notif-list');
            
            // Remove empty state text if present
            if (notifQueue.length === 0) {
                list.innerHTML = '';
            }

            const item = document.createElement('div');
            item.className = 'os-notif-item ' + type;
            item.innerHTML = `<strong>${type.toUpperCase()}</strong><br><span class="os-msg-content"></span><span class="os-notif-time">Agora mesmo</span>`;
            item.querySelector('.os-msg-content').textContent = message;
            
            // Add to top
            list.prepend(item);
            notifQueue.unshift({message, type});
            
            // Limit to 50 items in DOM
            if (list.children.length > 50) {
                list.lastChild.remove();
            }

            // Increment badge se não for carga histórica
            if (!arguments[2]) {
                const panel = document.getElementById('os-notif-panel');
                if (!panel.classList.contains('open')) {
                    unreadCount++;
                    const badge = document.getElementById('os-notif-badge');
                    badge.innerText = unreadCount;
                    badge.style.display = 'block';
                    
                    // Anima o sino!
                    const bell = document.getElementById('os-notif-bell');
                    bell.classList.remove('os-ringing');
                    void bell.offsetWidth; // trigger reflow
                    bell.classList.add('os-ringing');
                }
            }
        };

        window.OS.notify = function(input, type = 'success', skipHub = false) {
            const container = document.getElementById('os-toast-container');
            if (!container) return;

            const isObj = (input !== null && typeof input === 'object');
            const rawLevel = String(isObj ? (input.level || input.type || type || 'info') : (type || 'success')).toLowerCase();
            const level = ['success', 'info', 'warning', 'error'].includes(rawLevel) ? rawLevel : 'info';
            const title = isObj ? String(input.title || '').trim() : '';
            const message = isObj ? String(input.message || '').trim() : String(input || '').trim();
            const hint = isObj ? String(input.hint || '').trim() : '';
            const technical = isObj ? String(input.technical || '').trim() : '';
            const rawAction = (isObj && input.action && input.action.label && input.action.url) ? input.action : null;
            const actionUrl = rawAction ? String(rawAction.url).trim() : '';
            const action = (rawAction && /^(\/(?!\/)|https?:\/\/)/i.test(actionUrl)) ? { label: String(rawAction.label).trim(), url: actionUrl } : null;

            const hubSummary = title ? (title + (message ? ' — ' + message : '')) : message;
            if (!skipHub && hubSummary) {
                window.OS.addToHub(hubSummary, level);
            }

            const palette = {
                success: {
                    accent: '#10b981',
                    bgTint: 'rgba(16, 185, 129, 0.14)',
                    border: 'rgba(16, 185, 129, 0.35)',
                    titleColor: '#6ee7b7',
                    defaultTitle: 'Operação concluída',
                    svg: '<svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="#10b981" stroke-width="2.4" stroke-linecap="round" stroke-linejoin="round"><path d="M22 11.08V12a10 10 0 1 1-5.93-9.14"/><polyline points="22 4 12 14.01 9 11.01"/></svg>',
                    duration: 5500
                },
                info: {
                    accent: '#38bdf8',
                    bgTint: 'rgba(56, 189, 248, 0.14)',
                    border: 'rgba(56, 189, 248, 0.35)',
                    titleColor: '#7dd3fc',
                    defaultTitle: 'Atualização do sistema',
                    svg: '<svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="#38bdf8" stroke-width="2.4" stroke-linecap="round" stroke-linejoin="round"><circle cx="12" cy="12" r="10"/><line x1="12" y1="16" x2="12" y2="12"/><line x1="12" y1="8" x2="12.01" y2="8"/></svg>',
                    duration: 6000
                },
                warning: {
                    accent: '#f59e0b',
                    bgTint: 'rgba(245, 158, 11, 0.14)',
                    border: 'rgba(245, 158, 11, 0.38)',
                    titleColor: '#fcd34d',
                    defaultTitle: 'Atenção operacional',
                    svg: '<svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="#f59e0b" stroke-width="2.4" stroke-linecap="round" stroke-linejoin="round"><path d="M10.29 3.86L1.82 18a2 2 0 0 0 1.71 3h16.94a2 2 0 0 0 1.71-3L13.71 3.86a2 2 0 0 0-3.42 0z"/><line x1="12" y1="9" x2="12" y2="13"/><line x1="12" y1="17" x2="12.01" y2="17"/></svg>',
                    duration: 8500
                },
                error: {
                    accent: '#ef4444',
                    bgTint: 'rgba(239, 68, 68, 0.16)',
                    border: 'rgba(239, 68, 68, 0.42)',
                    titleColor: '#fca5a5',
                    defaultTitle: 'Ação necessária',
                    svg: '<svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="#ef4444" stroke-width="2.4" stroke-linecap="round" stroke-linejoin="round"><circle cx="12" cy="12" r="10"/><line x1="15" y1="9" x2="9" y2="15"/><line x1="9" y1="9" x2="15" y2="15"/></svg>',
                    duration: 0 // Erros permanecem até o operador fechar
                }
            };
            const cfg = palette[level] || palette.info;

            // Limita pilha a 4 toasts simultâneos
            while (container.children.length >= 4) {
                container.firstElementChild.remove();
            }

            const toast = document.createElement('div');
            toast.setAttribute('role', level === 'error' ? 'alert' : 'status');
            toast.setAttribute('aria-live', level === 'error' ? 'assertive' : 'polite');
            toast.style.cssText = 'position:relative; overflow:hidden; width:min(430px, calc(100vw - 32px)); background:rgba(15, 23, 42, 0.96); backdrop-filter:blur(12px); color:#f8fafc; padding:14px 16px 15px; border-radius:12px; box-shadow:0 18px 45px rgba(0,0,0,0.62); border:1px solid ' + cfg.border + '; border-left:4px solid ' + cfg.accent + '; opacity:0; transform:translateY(-10px) scale(0.98); transition:opacity .26s ease, transform .26s cubic-bezier(.22,1,.36,1); font-family:-apple-system,BlinkMacSystemFont,"Segoe UI",Roboto,sans-serif;';

            const row = document.createElement('div');
            row.style.cssText = 'display:flex; align-items:flex-start; gap:12px;';

            const iconWrap = document.createElement('div');
            iconWrap.style.cssText = 'flex-shrink:0; width:34px; height:34px; border-radius:9px; background:' + cfg.bgTint + '; border:1px solid ' + cfg.border + '; display:flex; align-items:center; justify-content:center; margin-top:1px;';
            iconWrap.innerHTML = cfg.svg;
            row.appendChild(iconWrap);

            const body = document.createElement('div');
            body.style.cssText = 'flex:1; min-width:0;';

            const titleEl = document.createElement('div');
            titleEl.style.cssText = 'font-size:13.5px; font-weight:800; color:' + cfg.titleColor + '; line-height:1.3; margin-bottom:3px; letter-spacing:0.1px;';
            titleEl.textContent = title || cfg.defaultTitle;
            body.appendChild(titleEl);

            if (message) {
                const msgEl = document.createElement('div');
                msgEl.style.cssText = 'font-size:13px; color:#e2e8f0; line-height:1.48; word-break:break-word;';
                msgEl.textContent = message;
                body.appendChild(msgEl);
            }

            if (hint) {
                const hintEl = document.createElement('div');
                hintEl.style.cssText = 'font-size:11.5px; color:#94a3b8; margin-top:5px; line-height:1.4;';
                hintEl.textContent = hint;
                body.appendChild(hintEl);
            }

            if (action || technical) {
                const footer = document.createElement('div');
                footer.style.cssText = 'display:flex; align-items:center; flex-wrap:wrap; gap:10px; margin-top:8px;';

                if (action) {
                    const actLink = document.createElement('a');
                    actLink.href = String(action.url);
                    actLink.textContent = String(action.label) + ' →';
                    actLink.style.cssText = 'font-size:11.5px; font-weight:700; color:' + cfg.titleColor + '; text-decoration:none; background:' + cfg.bgTint + '; border:1px solid ' + cfg.border + '; padding:3px 9px; border-radius:6px;';
                    footer.appendChild(actLink);
                }

                if (technical) {
                    const techToggle = document.createElement('button');
                    techToggle.type = 'button';
                    techToggle.textContent = 'Detalhes técnicos ▾';
                    techToggle.style.cssText = 'background:none; border:none; padding:0; color:#64748b; font-size:11px; font-weight:600; cursor:pointer; text-decoration:underline;';

                    const techBox = document.createElement('div');
                    techBox.style.cssText = 'display:none; width:100%; margin-top:6px; padding:7px 9px; border-radius:6px; background:rgba(2,6,23,0.75); border:1px solid rgba(255,255,255,0.08); font-family:monospace; font-size:11px; color:#94a3b8; word-break:break-all; line-height:1.45;';

                    const techText = document.createElement('div');
                    techText.textContent = technical;
                    techBox.appendChild(techText);

                    const copyBtn = document.createElement('button');
                    copyBtn.type = 'button';
                    copyBtn.textContent = 'Copiar diagnóstico';
                    copyBtn.style.cssText = 'margin-top:5px; background:rgba(255,255,255,0.07); border:1px solid rgba(255,255,255,0.14); color:#cbd5e1; font-size:10.5px; font-weight:700; padding:2px 8px; border-radius:4px; cursor:pointer;';
                    copyBtn.onclick = function() {
                        if (navigator.clipboard && navigator.clipboard.writeText) {
                            navigator.clipboard.writeText(technical).catch(function(){});
                        }
                        copyBtn.textContent = 'Copiado ✓';
                        setTimeout(function(){ copyBtn.textContent = 'Copiar diagnóstico'; }, 1800);
                    };
                    techBox.appendChild(copyBtn);

                    techToggle.onclick = function() {
                        const open = techBox.style.display === 'block';
                        techBox.style.display = open ? 'none' : 'block';
                        techToggle.textContent = open ? 'Detalhes técnicos ▾' : 'Ocultar detalhes ▴';
                    };

                    footer.appendChild(techToggle);
                    body.appendChild(footer);
                    body.appendChild(techBox);
                } else {
                    body.appendChild(footer);
                }
            }

            row.appendChild(body);

            const closeBtn = document.createElement('button');
            closeBtn.type = 'button';
            closeBtn.setAttribute('aria-label', 'Fechar notificação');
            closeBtn.textContent = '×';
            closeBtn.style.cssText = 'flex-shrink:0; background:none; border:none; color:#64748b; font-size:19px; line-height:1; cursor:pointer; padding:0 2px; margin-top:-2px; transition:color .15s;';
            closeBtn.onmouseenter = function() { closeBtn.style.color = '#f8fafc'; };
            closeBtn.onmouseleave = function() { closeBtn.style.color = '#64748b'; };
            row.appendChild(closeBtn);

            toast.appendChild(row);

            let dismissTimer = null;
            let remaining = cfg.duration;
            let startedAt = Date.now();
            let progressBar = null;

            const dismiss = function() {
                clearTimeout(dismissTimer);
                toast.style.opacity = '0';
                toast.style.transform = 'translateY(-8px) scale(0.98)';
                setTimeout(function() { if (toast.parentElement) toast.remove(); }, 260);
            };
            closeBtn.onclick = dismiss;

            if (cfg.duration > 0) {
                progressBar = document.createElement('div');
                progressBar.style.cssText = 'position:absolute; left:0; bottom:0; height:3px; width:100%; background:' + cfg.accent + '; opacity:0.65; transform-origin:left center; transition:transform ' + cfg.duration + 'ms linear;';
                toast.appendChild(progressBar);

                const startTimer = function() {
                    startedAt = Date.now();
                    dismissTimer = setTimeout(dismiss, remaining);
                    if (progressBar) {
                        progressBar.style.transition = 'transform ' + remaining + 'ms linear';
                        requestAnimationFrame(function() { progressBar.style.transform = 'scaleX(0)'; });
                    }
                };
                const pauseTimer = function() {
                    clearTimeout(dismissTimer);
                    const elapsed = Date.now() - startedAt;
                    remaining = Math.max(800, remaining - elapsed);
                    if (progressBar) {
                        const pct = Math.max(0, Math.min(1, remaining / cfg.duration));
                        progressBar.style.transition = 'none';
                        progressBar.style.transform = 'scaleX(' + pct + ')';
                    }
                };

                toast.addEventListener('mouseenter', pauseTimer);
                toast.addEventListener('mouseleave', startTimer);
                requestAnimationFrame(startTimer);
            }

            container.appendChild(toast);
            requestAnimationFrame(function() {
                toast.style.opacity = '1';
                toast.style.transform = 'translateY(0) scale(1)';
            });
        };

        // Alias padronizado DS.Notify / DS.Confirm (Ring 1 Global)
        window.DS = window.DS || {};
        window.DS.Notify = window.OS.notify;
        window.DS.Confirm = function(options) {
            return new Promise(function(resolve) {
                const opts = (typeof options === 'string') ? { message: options } : (options || {});
                let settled = false;
                window.OS.confirm(
                    opts.message || 'Confirmar esta ação?',
                    function() { if (!settled) { settled = true; resolve(true); } },
                    {
                        title: opts.title || 'Confirmar Ação',
                        confirmText: opts.confirmLabel || opts.confirmText || 'Confirmar',
                        cancelText: opts.cancelLabel || opts.cancelText || 'Cancelar',
                        confirmBg: opts.tone === 'danger' ? '#ef4444' : (opts.confirmBg || '#10b981'),
                        confirmColor: '#fff',
                        onCancel: function() { if (!settled) { settled = true; resolve(false); } }
                    }
                );
            });
        };
    </script>
    

    <script>
        document.addEventListener('DOMContentLoaded', function() {
            <?php if (empty($allNotifs)): ?>
                document.getElementById('os-notif-list').innerHTML = '<div style="text-align:center; padding: 20px; color: #64748b;">Nenhuma notificação na fila.</div>';
            <?php else: ?>
                <?php foreach (array_reverse($allNotifs) as $n): ?>
                    // Apenas popula no hub em background
                    window.OS.addToHub(<?= json_encode($n['message']) ?>, <?= json_encode($n['type']) ?>, true);
                <?php endforeach; ?>
            <?php endif; ?>

            // Renderiza Flash Messages legadas como Toasts
            <?php if (isset($_SESSION['flash_message'])): ?>
                setTimeout(() => {
                    OS.notify(<?= json_encode($_SESSION['flash_message']['msg']) ?>, <?= json_encode($_SESSION['flash_message']['type']) ?>);
                }, 100);
            <?php unset($_SESSION['flash_message']); endif; ?>

            // Dispara toast de destaque APENAS para Sucesso ou Erro Crítico (Instalação/Quebra)
            <?php foreach (array_reverse($unreadNotifs) as $n): ?>
            <?php if ($n['type'] === 'error' || $n['type'] === 'warning' || $n['type'] === 'success'): ?>
            setTimeout(() => {
                OS.notify(<?= json_encode($n['message']) ?>, <?= json_encode($n['type']) ?>, true);
            }, 500);
            <?php endif; ?>
            <?php endforeach; ?>
        });
    </script>
</body>
</html>