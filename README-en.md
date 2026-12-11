# Domain System (v2.9.5)

> **A lean, fast, and complete web operating platform written in clean modern PHP 8.2 — no bulky frameworks, no endless plugin bloat.**

Hi! My name is Hadel, and I am a self-taught software creator. I started building **Domain System** around a straightforward conviction: you can build an online school, an e-commerce store, and a full content management system that runs smoothly on just **~5 MB of RAM** and takes up barely **~30 MB on disk**. It spins up quickly on any standard shared hosting account or a simple $5 virtual machine.

No bloated vendor folders. No fragile house of cards made of 50 conflicting libraries.

---

[🇧🇷 Versão em Português](README.md) | [🌱 My Story](ABOUT-en.md) | [🔍 Inside the System](docs/documentacao-sistema/en/README.md) | [📚 Official Wiki](https://github.com/hadelrachid/domain-system/wiki) | [📖 Online Docs](https://hadelrachid.github.io/domain-system/) | [🗺️ Roadmap](ROADMAP.md) | [👨‍💻 Developer Guide](DEVELOPER_GUIDE.md) | [🤝 Community](#-i-need-your-help-join-the-project)

---

## 🏛️ The Three Pillars Architecture

To keep this main repository lightweight and fast to clone, we separated the platform into three clean, decoupled pillars:

1. **The Operating Core (Domain-System Cockpit OS — This Repository):**  
   The solid foundation (`v2.9.5` with hardened Ring 0 Kernel against XSS, DoS, circular DI, infinite event recursion, and production stack leaks). It houses the system kernel, the administration cockpit, the user authentication engine, failure isolation (Circuit Breaker), the **Official Built-in Marketplace ([DomainMarketplace `v1.0.2`](https://github.com/hadelrachid/marketplace)) pre-installed and active out of the box**, and starter extensions (`clock_widget`, `radio_online`, `seo v2.9.16`, and the `flextheme v2.8.14` layout engine with `rachidd_store v1.0.24`).
2. **The Extensions Hub ([domain-system-plugins](https://github.com/hadelrachid/domain-system-plugins)):**  
   The central directory and catalog router powering **DomainMarketplace** and pointing to individual repositories for each business module (**all stable & production-certified**):
   * **[DomainMarketplace (`v1.0.2`)](https://github.com/hadelrachid/marketplace):** Official Plugins & Themes Store built into the CockPit with search, 1-click installation, strict SHA-256 verification, and automatic dependency resolution.
   * **[DomainDrop (`v2.12.3`)](https://github.com/hadelrachid/domain_drop):** Hybrid **AliExpress Dropshipping + Own Physical Inventory (`OWN_*`)** engine with OAuth2 + official-API 24h price sync, configurable visible storefront categories, auto-decrement stock on `payment.approved`, Google Merchant Listings Schema.org (BR CDC 7-day return policy + shipping + real local reviews), "Was / Now" discounts, 2-leg disputes/RMA, and SOLID architecture.
   * **[DomainCommerce (`v2.10.7`)](https://github.com/hadelrachid/commerce):** Decoupled multi-gateway checkout with instant Pix, up to 12x cards via Mercado Pago (automatic absolute webhooks + 1-click Refunds API + transactional `commerce_refunds` ledger with `FOR UPDATE` and idempotency), InfinitePay, PayPal Orders v2 & Stripe (`rk_live_` + strict SSL), real-time merchant email alerts with live SMTP test, and atomic Outbox/Reconciler.
   * **[DomainBlog (`v1.1.1`)](https://github.com/hadelrachid/domain_blog):** Editorial Magazine Portal, Product Reviews & Block-Based Landing Pages (OCP) with dedicated Categories (`/blog/categoria/{slug}`), Product Offer Cards with automatic UTM tracking (preserving `#fragment`), Schema.org (`Article`/`WebPage` + `FAQPage`), reading time, related posts, automatic sitemap, and the `domain_blog.blocks.register` hook.
   * **[Store Customizer (`v1.0.2`)](https://github.com/hadelrachid/store_customizer):** SOLID White-Label Store Customizer (logo, Light/Dark palette, header, menus, footer, social links) integrated with `FlexTheme` and `DropStore Theme`.
   * **[Dropship Sandbox (`v1.1.1`)](https://github.com/hadelrachid/dropship_sandbox):** Isolated staging & Circuit Breaker plugin for `DomainDrop` + `DomainCommerce` with explicit `SANDBOX_FULL` (zero real charges) and `LIVE_PAYMENT_TEST` (R$ 5.00 cap) modes, atomic `flock` persistence, and strict `SANDBOX_*` public catalog exclusion.
   * **[Academy LMS (`v2.8.6`)](https://github.com/hadelrachid/academy):** Online school management with a distraction-free student portal and automatic completion certificates.
   * **Other standalone modules:** [SEO & Engine (`v2.9.16`)](https://github.com/hadelrachid/seo), [Native Analytics (`v2.8.6`)](https://github.com/hadelrachid/analytics), [FlexTheme (`v2.8.14`)](https://github.com/hadelrachid/flextheme), etc.
3. **The Themes Hub ([domain-system-themes](https://github.com/hadelrachid/domain-system-themes)):**  
   The open themes marketplace and directory, allowing community creators to host themes in their own GitHub repositories, such as the official storefronts **[RachidD Store (`v1.0.24`)](https://github.com/hadelrachid/rachidd_store)** and **[DropStore Theme (`v1.0.2`)](https://github.com/hadelrachid/dropstore_theme)** (100% White-Label configurable via `Store Customizer`).

You pick what your project needs and install or update it with a single click inside the admin panel.

---

## 🤝 I need your help: Join the project!

Because I work on this by myself most days, I use AI tools as assistant auditors to comb through lines of code looking for things human eyes might miss after midnight. Today, the project has a suite of **1,021 automated tests in PHPUnit (6,493+ assertions)** running on 3-way parallel GitHub Actions CI and live production performance scored at **100/100/100/100 + 2/2 Mobile and 100 Desktop** on Google PageSpeed Insights.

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

* **Built-in Marketplace (`DomainMarketplace v1.0.2`):**  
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
* **Test Coverage:** **1,021 automated tests (6,493+ assertions)** covering Ring 0 Kernel, authentication, routing, SOLID contracts, blog, refunds, and payment lifecycles.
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
