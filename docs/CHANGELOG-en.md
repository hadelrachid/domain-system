# Changelog

All notable changes to this project will be documented in this file.

The format is based on [Keep a Changelog](https://keepachangelog.com/en/1.0.0/),
and this project adheres to [Semantic Versioning](https://semver.org/spec/v2.0.0.html).

---
[ 🇧🇷 Ler em Português ](CHANGELOG.md)

## [2.9.5] - 2026-12-10
### Security & Core Ring 0
- **Ring 0 Kernel Audit (2 Full Cycles):**
  - `ErrorRenderer` / `ErrorHandler`: production stack trace/file/line hiding (`APP_DEBUG=false`), XSS escaping on disarmed plugin names, and JSON error payloads for AJAX requests.
  - `CsrfMiddleware` / `Request`: rejected query-string `$_GET['csrf_token']`, `is_string()` guard against array `csrf_token[]`, 10 MB body cap (`MAX_RAW_BODY_BYTES`), and strict JSON `Content-Type` gating.
  - `Router`, `Container`, `EventDispatcher`, `OsRuntime`, `CircuitBreaker`, and `HttpKernel`: scalar route parameter coercion, `router.before_dispatch` isolation, circular-dependency detection in Container, event recursion guard (`MAX_RECURSION_DEPTH = 16`), case-insensitive Ring 3 namespace isolation, and removal of `$e->getMessage()` regex (anti-DoS).
- **Atomic Version Bumper & Parallel CI:**
  - Added `tools/bump-version.php` (`--check` / `X.Y.Z`) to keep `bootstrap.php`, `composer.json`, and all 12 Core `plugin.json` manifests synchronized.
  - Upgraded GitHub Actions to 3-way parallel matrices (`Unit`, `Plugins`, `Integration,Architecture,Regression`) with Composer caching.

### Added (3-Pillar Ecosystem)
- **DomainDrop (`v2.12.3`):** Hybrid Own Physical Inventory (`OWN_*`), automatic stock decrement on `payment.approved`, configurable visible storefront categories, and full Google Merchant Listings Schema.org compliance (`seo v2.9.16`).
- **DomainBlog (`v1.1.1`):** Editorial Magazine Portal with Categories (`/blog/categoria/{slug}`), OCP Block Editor + `domain_blog.blocks.register` hook, `#fragment`-safe UTM tracking, Schema.org (`Article`/`FAQPage`), and full XSS/HY093 hardening.
- **Store Customizer (`v1.0.2`) & DropStore Theme (`v1.0.2`):** Decoupled White-Label Store architecture with Light/Dark palette and native `FlexTheme` + `DomainDrop` integration.
- **Quality & Performance:** **1,021 tests (6,493 assertions)** in PHPUnit and **100% Mobile / 100% Desktop** on Google PageSpeed Insights (`rachidd_store v1.0.24`).

## [2.9.4] - 2026-12-06
### Added
- **Built-in `DomainMarketplace` (`v1.0.1`)** bundled and active out of the box with strict SHA-256 verification.
- Decoupled `rachidd_store` for clean first-boot without `domain_drop` pre-installed.

## [2.9.3] - 2026-11-30
### Added
- **DomainDrop (`v2.10.21`) — Electrical Variants, SEO, Markdown Tabs & Modern UX:**
  - Full support for **Electrical Voltage (`127V`, `220V`, `Bivolt`)** alongside size and color attributes on product configuration and checkout.
  - **SEO-Editable Title & Subtitle** designed for Google Ads & organic ranking without altering checkout SKU bindings.
  - **Pre-Checkout Buyer Notices** and **AliExpress-Style Interactive Markdown Tabs** (*Reviews*, *Details*, *Overview*, *Store*, and *You may also like*).
  - Unified **`MessageToast`** notification system with async glassmorphism confirmation dialogs (`MessageToast.confirm()`, zero native `alert()`/`confirm()`) and instant **AJAX pricing persistence (`JsonResponse`)**.
- **Production-Verified Performance:** Measured at **97% Mobile** and **94% Desktop** on Google PageSpeed Insights.

### Changed
- **SOLID Architectural Refactoring (`DomainDrop v2.10.21`):**
  - SRP decomposition of `DropshipAdminController` (-953 lines / -38.6%) into `DropshipOAuthAdminController`, `DropshipMediaAdminController`, and `DropshipOrderAdminController`, maintaining backwards compatibility via Façade.
  - Dehydration of `ProductMiningService` (-264 lines), delegating batch processing to `ProductAssemblyLine` (`CandidateNormalizationStation`, `CatalogPackagingStation`) and web scraping to `LinkProductScraperService`.
- **Ecosystem Certification (`domain-system-plugins`):** All 8 official plugins promoted to **✅ Stable & Certified**, with synchronized SHA-256 catalog hashes and **827 automated PHPUnit tests** passing with zero warnings.

### Fixed
- **Strict SSL & PHP 8.2 Typing (`DomainCommerce v2.8.8`):**
  - Enforced `CURLOPT_SSL_VERIFYPEER => true` and `CURLOPT_SSL_VERIFYHOST => 2` across `PayPalGateway` and `StripeGateway`.
  - Declared typed `?CommerceSettingsInterface $settings` property and backwards-compatible constructor injection in `WebhookController`, eliminating PHP 8.2 dynamic property warnings.

## [2.7.2 - 2.9.0] - 2026-11-22 to 2026-11-28
### Added
- **Three Pillars Architecture & 1-Click Plugin/Theme Updater:** Decoupled standalone plugin (`domain-system-plugins`) and theme (`domain-system-themes`) hubs with SHA-256 atomic updates.
- **Progressive AJAX Mining & Validation Pipeline (`v2.9.0`):** Eliminated 504 timeouts on shared hosting, added canonical localized URLs, and introduced contractual guards (`ProductExistenceGuard`, `RegionalLogisticsGuard`, `PriceIntegrityGuard`, `ContentIntegrityGuard`).
- **Cockpit Security Hardening (`v2.7.3–v2.8.8`):** OAuth2 SameSite=Lax resilience, strict admin login gate, IDOR/SSRF/XSS defenses, `OS.notify`/`OS.confirm` dialogs, and duplicate namespace resilience in `PluginDiscoverer`.

## [2.7.0] - 2026-11-12
### Added
- **DomainDrop — Autonomous Dropshipping Engine with Official AliExpress SDK (`src/Plugins/domain_drop`):**
  - **Official AliExpress Open Platform SDK Integration (`AliExpressApiClientInterface`):** Cryptographically signed `TOP` protocol communication (`HMAC-SHA256`) and OAuth 2.0 for product lookup (`aliexpress.ds.product.get`), recommendation feeds (`aliexpress.ds.recommend.feed.get`), freight calculation (`aliexpress.logistics.buyer.freight.get`), automated order placement (`aliexpress.trade.buy.placeorder`), and real-time logistics tracking (`queryTrackingInfo`).
  - **Autonomous Mining & 24-Hour Flash Cycle (`ProductMiningServiceInterface`):** Smart curation prioritizing Brazil domestic warehouse inventory, dynamic `USD → BRL` currency conversion, AI copywriting enrichment, recent-update sorting (`updated_desc`), storefront 24h countdown timer synchronization, and HTTP anti-cache policies (`CachePolicy`).
  - **Complete Customer Portal (`/minha-conta`, `/entrar`, `/cadastro`):**
    - **🛰️ Built-In Shipment Tracking:** Interactive 5-stage delivery progress bar inside the customer account with direct links to **Correios**, **Cainiao Global**, and live AliExpress SDK tracking events.
    - **💬 Complaints, Notes & Questions with Optional Linking:** Ticket submission with secure photo/PDF uploads (up to 4 files with magic-byte validation) and optional linking of an account order, manual order/tracking code (`manual_order_ref`), or store catalog product (`catalog_product_id`), automatically resolving product and supplier metadata (`BR`/`CN`) even before payment settlement.
  - **Admin Customer CRM, SLA Monitoring & Bilingual Supplier Mediation (`/admin/dropship`):**
    - **👥 Customers & Buyers (`/admin/dropship/customers`):** CRM directory (mirroring Academy's Students & Enrollments view) with search by name/email/CPF, order & ticket metrics, account status controls, and recent customer tickets.
    - **📦 Orders & 1-Click Supplier Mediation (`/admin/dropship/orders`):** Delivery SLA progress bars and a single-click mediation button (`SellerMediationService`) that automatically translates customer disputes into **Simplified Chinese (`zh-CN`)** for international suppliers (`CN`) or **Portuguese (`pt-BR`)** for domestic suppliers (`BR`).
- **Native Theme Isolation in Flex Builder (`"flex_builder": false`):**
  - Added `ThemeDiscoveryService::supportsFlexBuilder()` and `ThemePartInterface::TYPE_PAGE`. Dedicated storefront themes such as `rachidd_store` keep their native header and footer isolated from Flex Builder part overrides, displaying an informational banner inside `/admin/builder`.

### Fixed
- **HTML Documentation Links (`docs/index.html`, `docs/index_en.html`):** Replaced all links pointing to external `.md` files with native HTML documentation pages (`domain-drop_en.html`, `ai-contract-guide_en.html`, `flex-builder_en.html`, and Portuguese counterparts) so every link opens cleanly in any web browser and on GitHub Pages without 404 errors.

## [2.6.0] - 2026-11-06
### Added
- **DomainCommerce & Native Gateways (Mercado Pago, PayPal, Stripe, and Affiliates):**
  - **Official Mercado Pago (Brazil):** On-screen dynamic Pix (instant QR Code and copy-paste code) with 3.5s real-time payment confirmation and automatic course enrollment, up to 12x credit card installments (with dual-card support), and boleto.
  - **Official PayPal (Global Sales):** Full integration with PayPal Checkout REST API v2 for international purchases via PayPal balance or global cards, with clean redirects and return callbacks.
  - **Conditional Dependency Injection:** Gateways are now strictly displayed at checkout only when valid credentials are affirmatively configured in the system.
  - **Affiliate Platform Webhooks:** Automatic enrollment webhooks for Hotmart, Eduzz, Monetizze, and ClickBank, auto-provisioning students upon sale confirmation.
- **Student Dashboard and Course Platform (Academy LMS):**
  - Dedicated student portal with login, password recovery, course progress tracking, and automatic certificate generation upon completion.
  - Built-in PDF reader for ebooks and lesson handouts with lightweight canvas and direct embed modes.
- **Flex Builder and Hierarchical Menus:**
  - Visual menu builder with drag-and-drop horizontal indentation for submenus.
  - Fully customizable mobile drawer with 8 hamburger button styles.
  - Global text colors and typography controls linked to Design Tokens.
- **Hierarchical Menus with Submenus (`Walker` SOLID + WordPress-Style Drag & Drop):**
  - **Recursive Tree Builder (`MenuTreeBuilderInterface` / `MenuTreeBuilder`):** Converts flat menu items (`parent_id`) into a nested tree with cycle protection and max depth (`MAX_DEPTH = 5`), plus automatic `parent_id` schema migration in `PdoMenuRepository`.
  - **Horizontal Drag & Drop UI (`wpNavMenu`) & Main Menu (`header`) Default Priority:** Horizontal drag indentation to nest/unnest submenus in both `/admin/themes/menus` and the Flex Builder modal, defaulting to **Main Menu (`header`)**.
  - **Desktop & Mobile Submenu Styling (`NavMenuBlock`):** Dedicated visual controls for desktop dropdowns (background, border, radius, shadow, min-width, indicator arrow, hover colors) and mobile submenus (collapsible accordion or indented list).
- **Customizable Mobile Drawer (`ds-mobile-drawer`), 8 Hamburger Styles & 7 Mobile Button Formats:**
  - **8 Toggle Button Styles (`MobileToggleStyleInterface`):** `bars`, `bars_staggered`, `dots_vertical`, `dots_grid`, `plus_cross`, `chevron_down`, `pill_label`, and `minimal_two_lines`, with 4 box shapes (`rounded`, `square`, `pill`, `ghost`) and custom colors.
  - **7 Mobile Menu Button Formats:** `flat`, `rounded`, `pill`, `outlined`, `filled_soft`, `left_accent`, and `underlined`, plus customizable drawer width and colors.
- **Global Text Color & Typography Controls (Pro-Elements / Elementor Inspired):**
  - Support for `text_color`, `heading_color`, `link_color`, and `link_hover_color` at Section, Column, and Block levels via `ElementStyleSchema` and `ElementStyleRenderer`, bound to Global Design Tokens (`var(--primary-color)`, `var(--secondary-color)`, `var(--text-color)`, `var(--accent-color)`).
- **Hybrid PDF Reader in Academy LMS (`LessonPdfStorageInterface` & `pdf` Block):**
  - Supports PDF documents hosted in the cloud (`https://...`, CDN, S3, Cloudflare R2, Google Drive `/preview`) or uploaded to a local Hostinger/server folder (`POST /admin/academy/lessons/{id}/upload-pdf` with `%PDF-` magic header verification).
  - **3 Viewer Modes:** On-demand per-page rendering via **PDF.js Lazy Canvas** (`pdfjs_canvas` — ideal for heavy technical PDFs with charts and figures), **Native / Iframe Embed** (`native_embed`), and **Collapsible Card** (`card_modal`).
  - **Surgical Page Slicing (`start_page` & `end_page`) & Download Guard (`allow_download`):** Allows jumping directly to a specific chart/diagram page, restricting the navigable page range, and hiding/blocking downloads and right-click context menus.

## [2.5.0] - 2026-10-27
### Added
- **Flex Builder FSE (Full Site Editing, Single Compiler Path, Structural Validator & Auto-Reflow Grid):**
  - **Unified Compilation Path (`ThemePartCompilerInterface` & `ThemePartRenderer`):** `ThemePartPreviewService` delegates 100% of section, column, block, style, and responsive visibility compilation to `ThemePartCompilerInterface`, guaranteeing total parity between Studio Live Preview and Frontend output.
  - **Pre-Save Structural Validation (`ThemePartValidatorInterface` / `ThemePartValidator`):** Strict validation of part types (`header`, `footer`, `section`), layout presets (`LayoutGridInterface`), block registration and part-type compatibility (`getAllowedPartTypes()`), ID/title bounds, and nesting depth before any write occurs.
  - **Transactional Association Compensation (`ThemePartManagementService`):** Verifies boolean results of `setGlobalDefault()`, `assignPart()`, and `assignTemplateToSection()`, automatically rolling back part and association state on partial failure.
  - **Per-Element Responsive Visibility across 4 Resolutions (`Desktop 100%`, `1024px`, `768px`, `375px`):** Visibility toggles apply exclusively to the individual element wrapper (`.ds-element-wrapper` with `.ds-hide-desktop`, `.ds-hide-laptop`, `.ds-hide-tablet`, `.ds-hide-mobile`), never hiding the entire section container (`.ds-section-wrapper`).
  - **Automatic CSS Grid Dimension Readjustment (Auto-Reflow):** When all elements in a column are hidden at a breakpoint, the empty column receives `.ds-hide-{resolution}` and `LayoutGridRenderer` automatically recalculates `grid-template-columns` for the remaining visible columns (e.g., `1fr 2fr 1fr` -> `2fr 1fr` or `1fr`).
  - **Enhanced Security (`SafeHtmlSanitizer`, `MediaUploadService` & `Request::json()`):** Positive URL scheme whitelist (`http`, `https`, `mailto`, `tel`), `DOMDocument` XML validation for SVG uploads (`LIBXML_NONET`) against XXE/XSS, native `Request::json()` / `Request::withJsonBody()` isolation from `php://input`, and controlled HTTP error responses (`422` for validation, `500` without leaking internal exception details).

### Fixed
- **Release Packaging (`release/exclude.txt`):** Excluded workspace/documentation artifacts (`.env*`, `project.txt`, `content/`, `manual/`, `resources/`) and local runtime state (`config/theme_parts/`, `config/theme_parts_associations.json`, `config/active_theme.json`, `config/active_skin.json`, `config/*.lock`) to ensure 100% compliance with `CoreProtectedPaths` and `Sha256PackageVerifier` when updating via the Hostinger Admin Updater button.
- **Academy LMS Migrations:** Removed redundant global-namespace `use PDO;` statements from Academy migrations to prevent `ErrorHandler` warnings.

## [2.4.0] - 2026-10-19
### Added
- **Contract-Driven GitHub Releases Self-Updater (`SystemUpdater` / `CoreUpdater` — Model A):**
  - **25 Contracts in `src/Core/Contracts/Update/` & `UpdateArchitectureTest` Guardrail:** 14-step resumable state machine (`Checked → Downloaded → Verified → Preflighted → BackedUp → MaintenanceOn → Applied → Migrated → SchemaVerified → HealthChecked → Done`) with zero direct `PDO`, `curl_*`, `ZipArchive`, or superglobal usage in services or controllers.
  - **Cryptographic Verification & Anti-Zip-Slip (`Sha256PackageVerifier`, `ZipPackageExtractor`, `HostAllowlist`):** Dual SHA-256 verification (archive + per-file `manifest.json`), isolated quarantine extraction, zip-bomb/symlink defense, and strict HTTPS GitHub host allowlist.
  - **Full Code/Database Backup, Contract Schema Verification & Auto-Rollback (`ZipDirectoryBackup`, `SqliteDatabaseBackup`, `MysqlDatabaseBackup`, `SchemaPlanner`, `SchemaVerifier`):** Automatic pre-apply backups, strict protection for `.env`, `config/`, and `storage/`, two-phase HTTP health check (`CoreHealthCheck`), and automatic rollback on failure.
  - **Global Settings Integration (`/admin/settings/updates`), Dashboard Widget & CLI (`os-cli.php`):** Integrated Updates tab in Global Settings, `System Version` dashboard widget, once-per-version notification, and CLI commands (`system:check`, `system:status`, `system:update`, `system:rollback`, `system:health`).
  - **Multiplatform Resilience (XAMPP/Windows & Linux):** Intelligent fallback to `\PharData` when native `ext-zip` is not loaded in the active PHP SAPI (`ZipPackageExtractor`, `ZipDirectoryBackup`, `ExtensionsCheck`) and execution time limit extension (`@set_time_limit(300)`) during package download and extraction stages.
  - **Deterministic Release Builder (`ReleaseBuilder` & `tools/build-release.php`):** Automated generation of `dist/domain-system-X.Y.Z.zip` and `.sha256` integrated into `.github/workflows/release.yml`, plus standardization of all 18 official `plugin.json` manifests to `2.4.0` (`os_version: 2.4`).

## [2.3.0] - 2026-10-19
### Added
- **Master AI Contract Guide ("Vibe Coding on Rails" - `AI_CONTRACT_GUIDE.md`):** Official root guide for LLMs + automatic IDE rule files (`.github/copilot-instructions.md`, `.cursorrules`, `.clinerules`), a 1-click **"📋 Copy Master Prompt for AI"** button in the System Manual, and an upgraded CLI generator (`php os-cli.php make:plugin <slug>`) that scaffolds the complete Ring 3 contract directory tree.
- **Contract-Driven Manual Auto-Discovery (`ManualModuleInterface` & `PluginManualScanner`):** Any plugin providing `src/Plugins/<slug>/manual/module.php` (`academy`, `flextheme`, `pages`, `seo`) implementing `ManualModuleInterface` is now automatically discovered and rendered inside both the Cockpit's **Instruction Manual (`/admin/manual`)** and the fullscreen viewer (`/manual/index.php`), including its QA homologation checklist items.
- **Hybrid Academy LMS (v2.3.0), Automatic `.php` Lesson Factory & 3 Mobile Profiles:**
  - **Automatic Folder & `.php` Lesson Factory (`LessonFileScaffolderInterface` / `LessonFileScaffolderService`):** Module folder creation (`createFolder`) and automatic fabrication of physical `.php` files inside the active theme (`themes/<theme>/pages/estrutura-de-dados.php` $\rightarrow$ routed at `/cursos/estrutura-de-dados`), with overwrite and path-traversal protection.
  - **4 Lesson Modes & 8 Block Types:** Hybrid support for **Raw HTML/Markdown** (`raw`), **Structured Block Editor** (`blocks` supporting `heading`, `paragraph`, `code`, `callout`, `video`, `divider`, `image`, `button_cta`), **Auto-Fabricated `.php` Lessons** (code or blocks), and **Existing Theme Pages** (`ThemePageResolverInterface`).
  - **3 Mobile Layout Profiles (`drawer`, `bottom_bar`, `cinema`) & Multi-Device Simulator:** Switch between `🖥️ Desktop` and `📱 Mobile` across 5 standard viewports (`320×568`, `375×667`, `430×932`, `768×1024`, `1024×768`) and 3 per-lesson mobile layout profiles.
  - **Safe Sanitization (`HtmlSanitizerService`) & Folder Import (`CourseFolderImporterService`):** Strips XSS vectors (`<script>`, `on*`, `javascript:`) while preserving trusted video iframes and smart disk synchronization.
- **Advanced Kernel Resilience (100% DB- and OS-Agnostic Ring 0):**
  - **Atomic Persistence (`JsonStoreInterface` / `AtomicJsonStore`):** Concurrency-safe JSON read/write with `flock(LOCK_EX)` + temporary file + atomic `rename()` across `config/*.json` and `temp/*.json`.
  - **Route-Level Circuit Breaker with Threshold (`recordRouteFailure`):** Isolates failing routes individually before tripping the entire plugin (default threshold: 3 consecutive failures).
  - **Schema Doctor (`SchemaDoctorInterface` / `PluginMigrationScanner`):** Automatic discovery and self-healing of plugin migrations using 100% database- and OS-agnostic ANSI SQL.
  - **1-Click Snapshot & Rollback (`StateSnapshotManager`):** Instant creation and restoration of system state restore points inside `/admin/supervision`.

### Changed
- **Ultra-Light Disk Footprint (~30MB on Linux):** The entire unpacked platform folder on Linux servers occupies approximately **30MB**.
- **Default New Course Status:** Changed from `soon` to `published` in the Academy creation modal to prevent accidental 404s when viewing newly created lessons.
- **100% Environment-Agnostic Routing (`public/index.php`):** Removed hardcoded subfolder prefixes so the platform runs seamlessly in any subdirectory or root domain.

## [2.2.0] - 2026-10-12
### Added
- **Decoupled Default "Coming Soon" Landing Page:** Fresh installations now start with `active_theme = ''`, displaying the default Coming Soon screen until the administrator explicitly activates a theme in the Cockpit.
- **Architecture & Security Test Suite (`tests/`):** Automated PHPUnit tests enforcing zero superglobals in Controllers (`NoSuperglobalsInControllersTest`), Ring 0 route protection, and plugin coverage.

## [2.1.0] - 2026-10-05
### Added
- **AES-256-GCM Authenticated Encryption:** Migrated from `AES-256-CBC` to `AES-256-GCM` in `src/Core/helpers.php`.
- **Ring 0 Route Collision Protection:** Prevented Ring 3 plugins from hijacking core Kernel routes (`RouteAlreadyRegisteredException`).
- **HTTP Session Hardening & Circuit Breaker Developer Mode:** `HttpOnly`, `SameSite=Strict` cookies and session-scoped safe bypass for debugging tripped plugins.

## [1.2.0] - 2026-08-30
### Added
- **AI Hub:** New dedicated plugin for API keys management (Gemini, ChatGPT, DeepSeek, Claude).
- **Plugin Builder:** Visual plugin builder integrated with AI Hub to generate AI-based forms.
- **Clinic Pack (`clinic_pack`):** New isolated plugin to organize the "Clinical Management" menu without interfering with the Kernel.
- **SessionManager:** New central class for abstract, object-oriented management of user memory state (Session).

### Changed
- **Centralized ACL (Global Gatekeeper):** All permission verification was moved from business Controllers to the routes (`Router`), using role declarations.
- **Database Repositories:** Complete isolation of database access via the Repository Pattern for Controllers. `QueryBuilder` dependency was fully removed from the base Plugin class (`AbstractPlugin`).

### Fixed
- **PluginManager Circuit Breaker:** Fixed silent failure where plugin `boot()` method was not being called during initialization, plus fixes for `ordered_plugins.json` saving.
- Fixed dirty dependency injection and architectural coupling in the `dev_simulator` plugin after removing `queryBuilder()`.

### Removed
- **Direct Access to Superglobals:** The `$_SESSION` superglobal (and impure functions like `session_start()`) has been completely banned from Controllers.

## [1.1.0] - The Era of Architectural Resilience - 2026-08-24

This update introduces critical protections to the system's core, along with resolving technical debts identified by a deep audit.

### Added
- **ATS (Automatic Transfer Switch):** A Last Breath function hooked to `register_shutdown_function` to intercept Fatal Errors and Absolute Memory Exhaustion, automatically ejecting the responsible plugin before PHP's thermal death.
- **Generic Upsert Method:** Added `upsert()` to the native SQLite `QueryBuilder`, allowing Object-Oriented "Insert On Conflict Do Update" operations.
- **Medical Record Routes:** New `GET` and `POST` routes for `/admin/appointments/record`.

### Changed
- **2FA Architecture (SOLID Principles):** Total extraction of the sending logic (Email, App) from `TwoFactorService` to their respective interfaces and autonomous provider classes (Plugs).
- **Settings Controller (`SettingsController`):** Removed raw SQL code (PDO) in favor of the new `upsert()` method from QueryBuilder.
- **Uploads Path:** Replaced hardcoded paths (`dirname(__DIR__, 4)`) with the `BASE_PATH` constant.

### Removed
- Residual garbage and loose testing scripts in the root (`test_plugins.php` and `test_record.php`).
- **Unreachable dead code:** Cleaned multiple stray `exit;` commands after returns in `ApiController`.
- Hardcoded doctor mock simulation (converted to TODO for future real integration with WordPress).

### Security and Development
- **Dev Simulator Plugin:** A new isolated plugin capable of hijacking the master email wiring in the development environment, intercepting 2FA codes and writing them to `temp/auth-2fa.txt` to prevent real user data leakage.
- **Bomb Plugin:** Malicious plugin (disabled) kept in the project as living proof to test the activation of the Circuit Breaker V2 and ATS systems.

---

## [1.0.0] - The Birth of the Organic Engine - 2026-08-23

Initial release of the Domain System.

### Added
- Master Architecture based on Kernel & Plugins.
- Custom Dependency Injection Container.
- `EventDispatcher` for decoupled communication between modules (Hooks).
- Native Router and SQLite Support.
- Inaugural base plugins: `auth`, `appointments`, `doctors`, `patients`, `settings`, `triage`, `SystemAdmin`.
- Circuit Breaker V1 (Basic) for isolating Plugin Exception failures.
- Access Control List (ACL) system focused on Workspaces (Doctors, Receptionists, Lawyers).
