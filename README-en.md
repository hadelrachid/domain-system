# Domain System (v2.9.24)

> **A lean, fast, and complete web operating platform written in clean modern PHP 8.2 — no bulky frameworks, no endless plugin bloat.**

Hi! My name is Hadel, and I am a self-taught software creator. I started building **Domain System** around a straightforward conviction: you can build an online school, an e-commerce store, and a full content management system that runs smoothly on just **~5 MB of RAM** and takes up barely **~30 MB on disk**. It spins up quickly on any standard shared hosting account or a simple $5 virtual machine.

No bloated vendor folders. No fragile house of cards made of 50 conflicting libraries.

---

[🇧🇷 Versão em Português](README.md) | [🌱 My Story](ABOUT-en.md) | [🔍 Inside the System](docs/documentacao-sistema/en/README.md) | [📚 Official Wiki](https://github.com/hadelrachid/domain-system/wiki) | [📖 Online Docs](https://hadelrachid.github.io/domain-system/) | [🗺️ Roadmap](ROADMAP.md) | [👨‍💻 Developer Guide](DEVELOPER_GUIDE.md) | [🤝 Community](#-i-need-your-help-join-the-project)

---

## 🏛️ The Three Pillars Architecture

To keep this main repository lightweight and fast to clone, we separated the platform into three clean, decoupled pillars:

1. **The Operating Core (Domain-System Cockpit OS — This Repository):**  
   The solid foundation (`v2.9.24` with hardened Ring 0 Kernel against XSS, DoS, circular DI, infinite event recursion, and production stack leaks, **4-group collapsible Cockpit Sidebar**, **Operational Notification Center (`DS.Notify`)**, **Dashboard Quick-Access Widgets**, **Theme Manager with local banners & safe inactive deletion**, **SystemUpdater with collapsible Markdown changelog** + permanent Architectural Governance in `.agents/rules/architectural-governance.md` and `AGENTS.md`). It houses the system kernel, the administration cockpit, the user authentication engine, failure isolation (Circuit Breaker), the **Official Built-in Marketplace ([DomainMarketplace `v1.0.3`](https://github.com/hadelrachid/marketplace)) pre-installed and active out of the box**, and starter extensions (`clock_widget`, `radio_online`, `seo v2.9.28`, and the `flextheme v2.8.15` layout engine with `rachidd_store`).
2. **The Extensions Hub ([domain-system-plugins](https://github.com/hadelrachid/domain-system-plugins)):**  
   The central directory and catalog router powering **DomainMarketplace** and pointing to individual repositories for each business module (**all stable & production-certified**):
   * **[DomainMarketplace (`v1.0.4`)](https://github.com/hadelrachid/marketplace):** Official Plugins & Themes Store built into the CockPit with **17/17 official banners**, verified `✓ Oficial` badges, search, 1-click installation, strict SHA-256 verification (with immutable tag URLs & CDN cache-busting), and automatic dependency resolution.
   * **[DomainDrop (`v2.25.12`)](https://github.com/hadelrachid/domain_drop):** Hybrid **AliExpress Dropshipping (OAuth2 + Auto Pay + 6h Tracking Cron + `queryFreight` delivery sync) + Own Physical Inventory (`OWN_*`)** engine with **Draft Supervision Queue**, real human gesture tracking (`isTrusted`), passive IP city/country/ISP lookup (30d cache), Supplier Health Sentinel + Blog auto-pause bridge, 3-unit order cap, 4 transactional emails, mobile-responsive `/minha-conta`, **unified +18 Age Gate**, Dashboard Widget, and MCP tools.
   * **[DomainCommerce (`v2.11.8`)](https://github.com/hadelrachid/commerce):** Decoupled multi-gateway checkout with instant Pix, up to 12x cards via Mercado Pago (webhooks + 1-click Refunds API + `commerce_refunds` ledger), InfinitePay, PayPal Orders v2 & Stripe, server-side 3-unit dropship limit, fail-closed stock guard, Sales Dashboard Widget, and atomic Outbox/Reconciler.
   * **[DomainBlog (`v2.10.2`)](https://github.com/hadelrachid/domain_blog):** Editorial Magazine Portal, Public-Utility Reviews & Block-Based Landing Pages (OCP) with **native Human Views + Offer Clicks + CTR (%)**, auto-pause bridge with `DomainDrop`, **shared +18 Age Gate**, AI Assistant + MCP tools, Dashboard Widget, Schema.org (`Article`/`WebPage` + `FAQPage`), and automatic sitemap.
   * **[DomainMail (`v1.0.3`)](https://github.com/hadelrachid/domain_mail):** Central authenticated SMTP email engine (Hostinger, Gmail, Brevo, Zoho) with AES-256-GCM password encryption, 1-click presets, live test dispatch, and global delivery monitor injected via `core.mailer`.
   * **[DomainManual (`v1.0.2`)](https://github.com/hadelrachid/domain_manual):** 2-column Documentation & Tutorial Hub with a **Visual Block Editor** (Markdown, YouTube embeds, direct screenshot upload, Callouts, Checklists, and Code), non-destructive official guide sync, and **JSON Export / Import**.
   * **[Store Customizer (`v1.3.2`)](https://github.com/hadelrachid/store_customizer):** SOLID White-Label Store Customizer — secure Logo/Favicon upload (`DOMDocument` SVG + ICO validation), 6 one-click Light/Dark palettes, card hover animations, dynamic SVG social links, and multi-mode (`Text`, `Markdown`, `Safe HTML`) editor for `/sobre`, `/privacidade` (LGPD), `/termos`, and `/contato`.
   * **[DomainMedia (`v2.1.0`)](https://github.com/hadelrachid/domain_media):** Proactive WebP ingestion (`thumb`/`gallery`/`original`), direct LiteSpeed static delivery (~2 ms, zero PHP), IPv4/IPv6 anti-SSRF + DNS pinning, automatic stale `.lock` hygiene, and **Orphan Media Garbage Collector**.
   * **[DomainMCP (`v1.1.4`)](https://github.com/hadelrachid/domain_mcp):** Native MCP Server (JSON-RPC 2.0 over Streamable HTTP `POST /api/mcp`) connecting Antigravity, Claude Desktop, and Cursor with scoped SHA-256 tokens (`catalog:*`, `blog:*`, `themes:*`) and financial Hard-Deny.
   * **[DomainThemeStudio (`v1.0.0`)](https://github.com/hadelrachid/domain_theme_studio):** AI-assisted responsive Theme Builder (Mobile + Desktop) via `DomainMCP` featuring a LEGO Blueprint compiler (`domain_theme.blueprint.v1`), Zero-Trust anti-RCE guard (`token_get_all` + `realpath` jail), isolated smoke render, and 1-click human approval.
   * **[Dropship Sandbox (`v1.1.2`)](https://github.com/hadelrachid/dropship_sandbox):** Isolated staging & Circuit Breaker plugin for `DomainDrop` + `DomainCommerce` with explicit `SANDBOX_FULL` (zero real charges) and `LIVE_PAYMENT_TEST` (R$ 5.00 cap) modes, atomic `flock` persistence, and strict `SANDBOX_*` public catalog exclusion.
   * **[Academy LMS (`v2.8.6`)](https://github.com/hadelrachid/academy):** Online school management with a distraction-free student portal and automatic completion certificates.
   * **Other standalone modules:** [SEO & Engine (`v2.9.28`)](https://github.com/hadelrachid/seo), [DomainMultiLang (`v1.1.1`)](https://github.com/hadelrachid/multilang), [Native Analytics (`v2.8.8`)](https://github.com/hadelrachid/analytics), [FlexTheme (`v2.8.15`)](https://github.com/hadelrachid/flextheme), etc.
3. **The Themes Hub ([domain-system-themes](https://github.com/hadelrachid/domain-system-themes)):**  
   The open themes marketplace and directory, allowing community creators to host themes in their own GitHub repositories, such as the official storefronts **[RachidD Store (`v1.0.39`)](https://github.com/hadelrachid/rachidd_store)** and **[DropStore Theme (`v1.3.3`)](https://github.com/hadelrachid/dropstore_theme)** (100% White-Label configurable via `Store Customizer`, with 6 Light/Dark palettes, mobile drawer, card animations, and MultiLang).

You pick what your project needs and install or update it with a single click inside the admin panel.

---

## 🧬 The Anatomy of Domain System (A Modular Organism)

To picture how **Domain System** scales without turning into a fragile monolith, think of it as a **living organism**, where every organ has an isolated responsibility and communicates through signals (hooks) instead of tight coupling:

| Organ / System | Module in Domain System | Role in the Organism |
|---|---|---|
| **❤️ Heart** | **Core OS (Ring 0)** (`HttpKernel`, `Router`, `Container`) | Pumps every HTTP request and keeps the platform alive without depending on any plugin. |
| **🛡️ Immune System** | **Circuit Breaker** + `Csrf`, `Auth`, `MediaHostPolicy` (SSRF) | Isolates any failing or overloaded organ (plugin) before it can bring down the whole system. |
| **🧠 Brain** | **[DomainMCP](https://github.com/hadelrachid/domain_mcp)** + **[DomainBlog](https://github.com/hadelrachid/domain_blog) / AI** | Reasons, drafts content, inspects catalog and orders via the MCP protocol, and assists editorial and operational workflows. |
| **🫘 Kidneys** | **[DomainMedia](https://github.com/hadelrachid/domain_media)** | Filters external image links, enforces security (host allowlist, SSRF guard, magic bytes), purifies heavy assets into lightweight WebP variants, and serves them statically from your own domain. |
| **🫀 Liver** | **[DomainDrop](https://github.com/hadelrachid/domain_drop)** (Mining & Fulfillment) | Processes raw supplier feeds, sanitizes product data, computes margins, syncs inventory, and dispatches orders. |
| **🩸 Circulation & Metabolism** | **[DomainCommerce](https://github.com/hadelrachid/commerce)** (Gateways, Webhooks & Reconciler) | Keeps payments flowing (Pix, Cards, Stripe, PayPal), reconciles webhooks, and triggers fulfillment with idempotency. |
| **⚡ Hormones & Nervous System** | **EventDispatcher & Hooks** (`media.resolve_url`, `commerce.order.paid`, etc.) | Sends decoupled signals across organs — if one organ is paused or removed, the rest keeps running with safe fallbacks. |
| **🗣️ Voice & Senses** | **[DomainMultiLang](https://github.com/hadelrachid/multilang)** + **[SEO](https://github.com/hadelrachid/seo)** + **Themes** (`rachidd_store`) | Speaks multiple languages and currencies, talks to search engines (`sitemap`, `robots.txt`, merchant feeds), and presents the brand's storefront. |

---

## 🗺️ Architecture Blueprint & Diagram

Click the diagram below to interactively explore the request startup, routing, platform features, persistence, and update pipelines of **Domain System**:

[![Architecture diagram of hadelrachid/domain-system](https://gitdiagram.com/hadelrachid/domain-system/diagram.png)](https://gitdiagram.com/hadelrachid/domain-system?utm_source=readme&utm_medium=picture)

---

## 🤝 I need your help: Join the project!

Because I work on this by myself most days, I use AI tools as assistant auditors to comb through lines of code looking for things human eyes might miss after midnight. Today, the project has a suite of **1,260 automated tests in PHPUnit (8,296+ assertions)** running on 3-way parallel GitHub Actions CI and live production performance scored at **100/100/100/100 + 2/2 Mobile and 100 Desktop** on Google PageSpeed Insights.

Still, let's face facts: **nothing beats the intuition, street smarts, and hands-on experience of real human developers.**

I would love to collaborate with you:
* **Security Auditors:** Try to break things! Find edge cases, spot vulnerabilities, and help us fortify the boundaries.
* **PHP Developers:** Help keep the codebase clean, legible, and maintainable.
* **Testers & Store Owners:** Run the code locally or on a server, try out checkout flows, and tell me what worked and what felt clunky.
* **Theme & Plugin Authors:** Build creative extensions using our explicit interfaces.

If you appreciate lean software that respects server resources, your Pull Request, Issue, or straightforward feedback is always welcome.

👉 [Learn how to contribute in the Developer Guide](DEVELOPER_GUIDE.md)  
🔍 [Inside Domain System — Architecture and Server Startup Walkthrough](docs/documentacao-sistema/en/README.md)

---

## 💡 What the Cockpit gives you out of the box

* **Built-in Marketplace (`DomainMarketplace v1.0.3`):**  
  Pre-installed and active out of the box! Browse and 1-click install official plugins (`DomainCommerce`, `DomainDrop`, `DomainBlog`, `Store Customizer`, `SEO`, `Academy`) and themes (`RachidD Store`, `DropStore Theme`) right from the CockPit with strict SHA-256 verification and automatic dependency resolution.
* **Notification Bell:**  
  The top-right bell lights up automatically whenever an official update or plugin/theme release is published on GitHub.
* **One-Click Plugin & Theme Updates (WordPress-Style):**  
  Click "Update" on any extension or theme. The system downloads the signed ZIP directly from the dedicated repository, checks its cryptographic SHA-256 fingerprint, and extracts it safely with native dialogs and progress feedback.
* **Safety Circuit Breaker:**  
  If a third-party plugin encounters an unhandled fatal error, the system does not crash your entire store. It turns off only that broken module, logs the details, and keeps your pages alive.
* **Visual Flex Builder:**  
  Assemble headers, footers, and page sections by dragging blocks on a 12-column grid, customizing what displays on desktop vs mobile.
* **Native Security:**  
  Built-in CSRF token defenses, typed PDO SQL injection protection, strict SSL peer verification, and XSS sanitization.

---

## 📊 System Requirements & Stats

* **Language:** PHP 8.2 or higher.
* **Database:** Runs out of the box with **SQLite** (zero installation needed) or connect to **MySQL/MariaDB**.
* **Test Coverage:** **1,260 automated tests (8,296+ assertions)** covering Ring 0 Kernel, authentication, routing, SOLID contracts, blog, media GC, +18 Age Gate, block manuals, dashboard widgets, anti-bot filtering, DomainThemeStudio (anti-RCE + LEGO), refunds, and payment lifecycles.
* **Production Performance (PageSpeed Insights — 2026-12-08):** **100% Mobile** (100/100/100/100 + 2/2) / **100% Desktop**.
* **Zero Heavy Framework Dependencies:** Standard PHP extensions only (`pdo`, `mbstring`, `zip`, `curl`, `openssl`).

---

## 🚀 Running locally in 2 minutes

All you need is PHP 8.2+ installed on your computer:

```bash
# 1. Clone the repository
git clone https://github.com/hadelrachid/domain-system.git
cd domain-system

# 2. Start PHP's built-in web server
php -S localhost:8000 -t public
```

Now visit in your browser:  
👉 `http://localhost:8000`

The setup wizard will pop right up so you can configure your database and create your admin account.

To run the complete test suite:
```bash
php phpunit.phar
```

---

## 📁 Directory Structure

If you want to explore the source code:

* `public/`: The web root (`index.php`) and front-end assets (CSS, JavaScript, images).
* `src/Core/`: The central engine (routing, dependency container, event bus, and update checker).
* `src/SystemApps/`: Essential internal administrative applications (login, access control, updater).
* `src/Plugins/`: Directory where installed plugins live.
* `themes/`: Location of active site themes.
* `tests/`: Automated PHPUnit test files.

---

## 📄 License

Domain System is free open-source software under the [MIT](LICENSE) license. You are welcome to use it, inspect it, modify it, and run your business on it without surprise restrictions.
