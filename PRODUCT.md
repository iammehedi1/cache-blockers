# Product
<!-- impeccable:product-schema 1 -->

Inferred from the owner's written brief (no interview was possible in this run). Every line below comes from that brief or the code in this repository.

## Platform
web

## Stack
delegated: WordPress plugin (PHP 7.4+, no build step). Admin UI and the GitHub Pages demo share one vanilla JS renderer (`assets/panel.js`) and stylesheet (`assets/panel.css`); no framework, so the wp-admin screen loads nothing heavy.

## Users
- WordPress hosting support and platform engineers who are handed "my site is slow / the cache never hits" and need the cause and the responsible plugin in one pass.
- Agency and freelance WordPress developers auditing a client site before or after enabling a page cache or CDN.
- Site administrators (manage_options) who see a toolbar button on their own pages.

## Product Purpose
Answer "why is this page not cached, and which plugin, theme or mu-plugin caused it" for one URL, from inside WordPress, without changing anything for visitors. Success: the admin reads the verdict, sees each blocker with its source and an honest confidence label, and knows the fix and the CDN/proxy rule to apply.

## Positioning
Attribution with stated confidence. Exact findings come from a backtrace (nocache_headers, LiteSpeed no-cache API); inferred findings come from header snapshots bracketing every hook callback, plugin load, theme setup, shortcode and block render. Each finding says which one it is. Fixture plugins prove the attribution on real WordPress in CI.

## Operating Context
- wp-admin Tools > Cache Blockers, the front-end toolbar dialog, Site Health, and `wp cache-blockers check <url>` in a terminal over SSH.
- Users are mid-incident or mid-audit; they read headers, cookies and hook names fluently.
- The public demo on GitHub Pages renders reports captured by CI from fixture plugins on real WordPress.

## Capabilities and Constraints
- Zero front-end work for visitors unless a signed one-time token is present.
- Capability-gated (manage_options by default), nonce-protected REST, cookie values redacted.
- Checks only URLs on the site's own host.
- Knowledge base text is English-only data.

## Evidence on Hand
- CI-captured JSON reports from fixture plugins (`tests/fixtures/`), one per scenario.
- No users, installs, testimonials or benchmarks exist yet; none may be invented.

## Product Principles
- Never overstate attribution: exact means a backtrace proved it.
- Production-safe first: visitors pay nothing, admins see nothing they could not already access.
- Show the evidence line next to the claim.
- Give the remedy at every layer: plugin, WordPress, CDN, proxy.

## Accessibility & Inclusion
WCAG 2.2 AA: 4.5:1 text contrast, visible focus, keyboard-complete dialog, 44px targets, reduced motion respected.
