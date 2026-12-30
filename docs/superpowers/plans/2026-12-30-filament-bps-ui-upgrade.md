# Filament v5 BPS Institutional UI Upgrade Plan (Portable Blueprint)

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:subagent-driven-development (recommended) or superpowers:executing-plans to implement this plan task-by-task. Steps use checkbox (`- [ ]`) syntax for tracking.
>
> **Portability:** This plan is intentionally **zero-plugin** (no third-party Filament theme packages) and self-contained in 3 files so it can be reused verbatim across all BPS Kabupaten Demak Filament v5 apps (`DINAMIT`, `SIPUTRI`, `Magang`, `ManajemenSurat`, `Aplikasi Penilaian`, `Survei`, `SIPETRA`, dll.).

**Goal:** Upgrade default Filament v5 admin panels into a cohesive, dignified, high-legibility **BPS Institutional Design System** with semantic CSS tokens, collapsible desktop sidebar, crisp official brand lockup, tabular numerals, clean table/card elevation, and full Light + Dark mode parity — without fragile third-party theme plugins.

**Architecture:** Leverage Filament v5's native Vite theme (`resources/css/filament/admin/theme.css`) with Tailwind CSS v4 and verified `.fi-*` hooks (`fi-sidebar`, `fi-topbar`, `fi-ta-ctn`, `fi-section`, `fi-wi-stats-overview-stat`), paired with a reusable Blade brand component (`resources/views/filament/brand-logo.blade.php`) and standardized `AdminPanelProvider` ergonomics (`sidebarCollapsibleOnDesktop`, `maxContentWidth`, BPS color tokens, explicit navigation group priority). Enforces Anti AI-Slop standards (no neon gradients, no emoji headings, no `transition: all`, no absolute viewport hacks).

**Tech Stack:** Laravel 12/13, Filament v5 (`filament/filament: ^5.0`), Tailwind CSS v4 (`@tailwindcss/vite`), Vite 5+.

---

## File Structure (Only 3 Core Files per App)

- `resources/css/filament/admin/theme.css` — Self-contained BPS Institutional Design System (semantic tokens + Light/Dark parity + switchable Navy vs Light-Slate sidebar tokens).
- `resources/views/filament/brand-logo.blade.php` — Reusable BPS Logo + App Name lockup that cleanly hides text when sidebar is collapsed to icons.
- `app/Providers/Filament/AdminPanelProvider.php` — Standardized panel configuration (`viteTheme`, `brandLogo`, `sidebarCollapsibleOnDesktop`, `maxContentWidth`, BPS official palette, `Plus Jakarta Sans` font, explicit `navigationGroups`).
- `vite.config.js` — Ensure `resources/css/filament/admin/theme.css` is listed in `laravel({ input: [...] })`.
- `tests/Feature/PanelUiConfigurationTest.php` (create) — Smoke test verifying panel theme, collapsible sidebar, content width, and brand view render cleanly.

---

### Task 1: Create Reusable BPS Brand Lockup Component

**Files:**
- Create: `resources/views/filament/brand-logo.blade.php`
- Verify asset exists: `public/images/logo_bps.png`

- [ ] **Step 1: Create `resources/views/filament/brand-logo.blade.php`**

```blade
@php
    $appName = $appName ?? config('app.name', 'DINAMIT');
    $subtitle = $subtitle ?? 'BPS Kabupaten Demak';
    $logoPath = asset('images/logo_bps.png');
@endphp

<div class="bps-brand-lockup flex items-center gap-3 min-w-0 select-none">
    <img
        src="{{ $logoPath }}"
        alt="Logo BPS"
        class="h-8 w-8 shrink-0 object-contain"
    >
    <div class="bps-brand-text flex flex-col leading-tight min-w-0">
        <span class="text-sm font-bold tracking-tight truncate">
            {{ $appName }}
        </span>
        <span class="bps-brand-subtitle text-[11px] font-medium truncate">
            {{ $subtitle }}
        </span>
    </div>
</div>
```

- [ ] **Step 2: Verify Blade view compiles without syntax errors**

Run: `php artisan view:clear && php -r "require 'vendor/autoload.php';" && php artisan test tests/Feature/NavigationStructureTest.php`
Expected: PASS.

---

### Task 2: Configure Standardized `AdminPanelProvider` Ergonomics

**Files:**
- Modify: `app/Providers/Filament/AdminPanelProvider.php`
- Create: `tests/Feature/PanelUiConfigurationTest.php`

- [ ] **Step 1: Write failing test asserting panel ergonomics & brand rendering**

Create `tests/Feature/PanelUiConfigurationTest.php`:

```php
<?php

namespace Tests\Feature;

use Filament\Facades\Filament;
use Filament\Support\Enums\Width;
use Tests\TestCase;

class PanelUiConfigurationTest extends TestCase
{
    public function test_admin_panel_uses_bps_institutional_layout_settings(): void
    {
        $panel = Filament::getPanel('admin');

        $this->assertTrue($panel->isSidebarCollapsibleOnDesktop());
        $this->assertSame(Width::ScreenTwoExtraLarge, $panel->getMaxContentWidth());
        $this->assertNotNull($panel->getBrandLogo());
    }

    public function test_brand_logo_view_renders_app_name_and_bps_subtitle(): void
    {
        $html = view('filament.brand-logo', [
            'appName' => 'DINAMIT',
            'subtitle' => 'BPS Kabupaten Demak',
        ])->render();

        $this->assertStringContainsString('DINAMIT', $html);
        $this->assertStringContainsString('BPS Kabupaten Demak', $html);
        $this->assertStringContainsString('images/logo_bps.png', $html);
    }
}
```

- [ ] **Step 2: Run test to verify it fails**

Run: `php artisan test tests/Feature/PanelUiConfigurationTest.php`
Expected: FAIL (`isSidebarCollapsibleOnDesktop()` is false, `getBrandLogo()` is null).

- [ ] **Step 3: Update `app/Providers/Filament/AdminPanelProvider.php`**

Import `use Filament\Support\Enums\Width;` and configure the panel chain:

```php
            ->viteTheme('resources/css/filament/admin/theme.css')
            ->brandName('DINAMIT')
            ->brandLogo(fn () => view('filament.brand-logo', [
                'appName' => 'DINAMIT',
                'subtitle' => 'BPS Kabupaten Demak',
            ]))
            ->brandLogoHeight('2.25rem')
            ->favicon(fn () => asset('images/logo_bps.png'))
            ->font('Plus Jakarta Sans')
            ->sidebarCollapsibleOnDesktop()
            ->sidebarWidth('16.5rem')
            ->maxContentWidth(Width::ScreenTwoExtraLarge)
            ->colors([
                'primary' => Color::generateV3Palette('#005596'), // BPS Blue
                'gray' => Color::Slate,
                'info' => Color::generateV3Palette('#0284C7'),    // Institutional Sky
                'success' => Color::generateV3Palette('#2E8B57'), // Accessible Forest Green
                'warning' => Color::generateV3Palette('#D97706'), // Accessible Amber
                'danger' => Color::Rose,
            ])
```

> **Note for other BPS apps:** Only change `appName` (`DINAMIT` → `SIPUTRI`, `MAGANG`, `SIPETRA`, dll.) and `subtitle` if needed. Keep `sidebarCollapsibleOnDesktop()` and `Width::ScreenTwoExtraLarge` (or `Width::Full` for extra-wide tables). Avoid enabling `->spa()` blindly on apps using Leaflet maps or FullCalendar without testing Livewire asset re-initialization.

- [ ] **Step 4: Run test to verify it passes**

Run: `php artisan test tests/Feature/PanelUiConfigurationTest.php`
Expected: PASS (2 tests).

---

### Task 3: Apply Portable BPS Institutional Design System in `theme.css`

**Files:**
- Modify: `resources/css/filament/admin/theme.css`
- Verify: `vite.config.js` includes `'resources/css/filament/admin/theme.css'` in `input`

- [ ] **Step 1: Replace `resources/css/filament/admin/theme.css` with semantic token theme**

> **Two built-in sidebar variants (zero extra code):**
> - **Default (Variant A — BPS Deep Navy Sidebar):** Authoritative institutional look with `#0B2948` sidebar + crisp `#F6F8FB` workspace.
> - **Optional (Variant B — Minimalist Light Slate Sidebar):** Swap the 6 `--bps-sidebar-*` variables in `:root` with the commented light-slate values if an app prefers an all-light Notion/Linear look.

```css
@import '../../../../vendor/filament/filament/resources/css/theme.css';

@source '../../../../app/Filament/**/*';
@source '../../../../app/Livewire/**/*';
@source '../../../../resources/views/filament/**/*';
@source '../../../../resources/views/livewire/**/*';

/* ==========================================================================
   BPS Kabupaten Demak — Institutional Filament v5 Design System
   Portable, zero-plugin, Anti AI-Slop, Light + Dark parity
   ========================================================================== */

:root {
    /* Workspace Surfaces */
    --bps-bg: #f6f8fb;
    --bps-surface: #ffffff;
    --bps-surface-subtle: #f8fafc;
    --bps-border: #e2e8f0;
    --bps-border-strong: #cbd5e1;

    /* Brand Accents (BPS Tri-Color: Blue, Green, Orange) */
    --bps-blue: #005596;
    --bps-blue-soft: #e8f2fa;
    --bps-green: #6cbe45;
    --bps-orange: #f2911b;

    /* Sidebar Palette — Variant A: BPS Deep Navy (Default)
       For Variant B (Minimalist Light), swap to:
       --bps-sidebar-bg: #f8fafc;
       --bps-sidebar-border: #e2e8f0;
       --bps-sidebar-text: #334155;
       --bps-sidebar-muted: #64748b;
       --bps-sidebar-hover: #edf2f7;
       --bps-sidebar-active-bg: #e8f2fa;
       --bps-sidebar-active-text: #005596;
    */
    --bps-sidebar-bg: #0b2948;
    --bps-sidebar-border: rgba(255, 255, 255, 0.08);
    --bps-sidebar-text: #e2e8f0;
    --bps-sidebar-muted: #94a3b8;
    --bps-sidebar-hover: rgba(255, 255, 255, 0.08);
    --bps-sidebar-active-bg: rgba(255, 255, 255, 0.14);
    --bps-sidebar-active-text: #ffffff;

    /* Concentric Radii & Subtle Layered Elevation */
    --bps-radius-card: 0.875rem;   /* 14px outer card */
    --bps-radius-item: 0.5625rem;  /* 9px inner item/button */
    --bps-shadow-card: 0 1px 2px rgba(15, 23, 42, 0.04), 0 4px 12px -4px rgba(15, 23, 42, 0.06);
}

.dark {
    --bps-bg: #0b1120;
    --bps-surface: #111827;
    --bps-surface-subtle: #162033;
    --bps-border: #1f2937;
    --bps-border-strong: #334155;

    --bps-sidebar-bg: #091526;
    --bps-sidebar-border: rgba(148, 163, 184, 0.12);
    --bps-sidebar-text: #e2e8f0;
    --bps-sidebar-muted: #94a3b8;
    --bps-sidebar-hover: rgba(255, 255, 255, 0.06);
    --bps-sidebar-active-bg: rgba(56, 189, 248, 0.16);
    --bps-sidebar-active-text: #f8fafc;

    --bps-shadow-card: 0 1px 2px rgba(0, 0, 0, 0.35);
}

/* 1. Typography & Font Smoothing */
html {
    -webkit-font-smoothing: antialiased;
    -moz-osx-font-smoothing: grayscale;
}

.fi-body {
    background-color: var(--bps-bg);
}

.fi-header-heading,
.fi-section-header-heading {
    text-wrap: balance;
    letter-spacing: -0.02em;
}

/* Tabular numerals for aligned stats, dates, and letter numbers */
.fi-wi-stats-overview-stat-value,
.fi-ta-cell {
    font-variant-numeric: tabular-nums;
}

/* 2. Sidebar Shell & Tri-Color BPS Accent Strip */
.fi-sidebar {
    background-color: var(--bps-sidebar-bg) !important;
    border-inline-end: 1px solid var(--bps-sidebar-border);
    box-shadow: none;
}

.fi-sidebar-header {
    background-color: var(--bps-sidebar-bg) !important;
    border-bottom: 1px solid var(--bps-sidebar-border);
    box-shadow: none !important;
    position: relative;
}

/* Subtle 2px official BPS tri-color identity bar along top of sidebar */
.fi-sidebar-header::before {
    content: '';
    position: absolute;
    inset-block-start: 0;
    inset-inline: 0;
    height: 3px;
    background: linear-gradient(
        90deg,
        var(--bps-blue) 0% 33.3%,
        var(--bps-green) 33.3% 66.6%,
        var(--bps-orange) 66.6% 100%
    );
}

.fi-sidebar .bps-brand-text {
    color: var(--bps-sidebar-active-text);
}

.fi-sidebar .bps-brand-subtitle {
    color: var(--bps-sidebar-muted);
}

.fi-sidebar-group-label {
    color: var(--bps-sidebar-muted) !important;
    font-size: 0.7rem;
    font-weight: 600;
    letter-spacing: 0.06em;
    text-transform: uppercase;
}

.fi-sidebar-group-collapse-btn,
.fi-sidebar-close-collapse-sidebar-btn,
.fi-sidebar-open-collapse-sidebar-btn {
    color: var(--bps-sidebar-muted) !important;
}

.fi-sidebar-item-btn {
    border-radius: var(--bps-radius-item);
    transition-property: background-color, color;
    transition-duration: 150ms;
    transition-timing-function: ease-out;
}

.fi-sidebar-item-label {
    color: var(--bps-sidebar-text);
    font-weight: 500;
}

.fi-sidebar-item-btn .fi-icon {
    color: var(--bps-sidebar-muted);
}

.fi-sidebar-item-btn:hover {
    background-color: var(--bps-sidebar-hover) !important;
}

.fi-sidebar-item.fi-active > .fi-sidebar-item-btn {
    background-color: var(--bps-sidebar-active-bg) !important;
    box-shadow: inset 3px 0 0 var(--bps-orange);
}

.fi-sidebar-item.fi-active > .fi-sidebar-item-btn .fi-sidebar-item-label,
.fi-sidebar-item.fi-active > .fi-sidebar-item-btn .fi-icon {
    color: var(--bps-sidebar-active-text) !important;
    font-weight: 600;
}

/* Hide brand subtitle/text cleanly when desktop sidebar is collapsed */
.fi-sidebar:not(.fi-sidebar-open) .bps-brand-text {
    display: none;
}

/* 3. Topbar Clean Elevation */
.fi-topbar {
    background-color: color-mix(in srgb, var(--bps-surface) 92%, transparent) !important;
    backdrop-filter: blur(8px);
    border-bottom: 1px solid var(--bps-border);
    box-shadow: none !important;
}

/* 4. Cards, Sections, Stats Widgets & Tables */
.fi-section,
.fi-ta-ctn,
.fi-wi-stats-overview-stat {
    background-color: var(--bps-surface);
    border-radius: var(--bps-radius-card);
    border: 1px solid var(--bps-border);
    box-shadow: var(--bps-shadow-card);
}

.fi-wi-stats-overview-stat {
    transition-property: border-color, box-shadow;
    transition-duration: 150ms;
    transition-timing-function: ease-out;
}

.fi-wi-stats-overview-stat:hover {
    border-color: var(--bps-border-strong);
}

/* Table Header & Row Polish */
.fi-ta-table thead th {
    background-color: var(--bps-surface-subtle);
    font-size: 0.75rem;
    font-weight: 600;
    letter-spacing: 0.03em;
    text-transform: uppercase;
}

.fi-ta-row {
    transition-property: background-color;
    transition-duration: 120ms;
    transition-timing-function: ease-out;
}

/* Tactile Buttons (Scoped transitions, no transition: all) */
.fi-btn {
    border-radius: var(--bps-radius-item);
    transition-property: background-color, border-color, color, box-shadow, transform;
    transition-duration: 150ms;
    transition-timing-function: ease-out;
}

.fi-btn:active:not(:disabled) {
    transform: scale(0.98);
}
```

- [ ] **Step 2: Build Vite assets and verify zero CSS warnings/errors**

Run: `npm run build`
Expected: `public/build/manifest.json` and compiled `theme-*.css` generated cleanly with exit code 0.

---

### Task 4: Cross-App Consistency Standards (Apply per Resource/Page)

Use this checklist when adopting this UI standard on DINAMIT or any other BPS Filament app:

- [ ] **Navigation Hierarchy:** Register explicit `->navigationGroups([...])` in `AdminPanelProvider` ordered by daily operational frequency (core workflow at top, `Pengaturan & Akses` collapsed at bottom).
- [ ] **Icon Consistency:** Use 100% outline icons (`heroicon-o-*`) with zero duplicate icons across sibling menu items.
- [ ] **Form Width in Filament v5:** Set `->columns(1)` on `Schema` and `->columnSpanFull()` on top-level `Section` components so forms utilize the full workspace cleanly.
- [ ] **Heading Hygiene (Anti AI-Slop):** Never put decorative emojis in page titles, section headers, or navigation labels (reserve status icons/badges for data signals like `⚠️ Beririsan`).
- [ ] **Responsive Tables:** Use `->wrap()` + `->limit()` + `->tooltip()` on long text columns (e.g. survey names, keperluan) and `->toggleable(isToggledHiddenByDefault: true)` for audit timestamps (`created_at`, `updated_at`).

---

### Task 5: Verification, Commit & Deploy

- [ ] **Step 1: Run automated verification**

Run:
```bash
npm run build
php artisan optimize:clear
php artisan test --compact
```
Expected: Vite build succeeds, all feature & unit tests pass.

- [ ] **Step 2: Manual browser checklist (user verifies directly in browser)**
  - Desktop Light Mode: Sidebar Navy + 3px BPS tri-color top strip, crisp contrast on active item, clean white cards on `#f6f8fb`.
  - Desktop Collapsed Sidebar: Click collapse button → brand text hides cleanly, only BPS logo & menu icons show, table widens cleanly.
  - Desktop Dark Mode: Toggle Dark Mode → no unreadable dark-on-dark text in sidebar, topbar, tables, or stats cards.
  - Mobile Viewport: Drawer opens/closes smoothly, topbar brand stays aligned.

- [ ] **Step 3: Commit, Update `README.md` Changelog, Push & Deploy**

```bash
git add resources/css/filament/admin/theme.css resources/views/filament/brand-logo.blade.php app/Providers/Filament/AdminPanelProvider.php public/build/ tests/Feature/PanelUiConfigurationTest.php README.md
git commit -m "feat(ui): apply portable BPS Institutional Filament v5 design system"
git push origin main
```

---

## Cara Pakai Cepat di Aplikasi Filament BPS Lain (5 Menit)

Saat ingin menyamakan tampilan di aplikasi lain (`SIPUTRI`, `Magang`, `ManajemenSurat`, `SIPETRA`, `Aplikasi Penilaian`, dll.):

1. Salin 2 file dari DINAMIT:
   - `resources/css/filament/admin/theme.css`
   - `resources/views/filament/brand-logo.blade.php`
   *(Pastikan `public/images/logo_bps.png` sudah ada.)*
2. Pastikan `vite.config.js` menyertakan `'resources/css/filament/admin/theme.css'` di array `input`.
3. Salin blok konfigurasi panel dari **Task 2 Step 3** ke `AdminPanelProvider.php` aplikasi tersebut (cukup ganti `appName` & warna primer bila aplikasi punya aksen khusus).
4. Jalankan `npm run build` → `php artisan optimize:clear` → selesai!
   *(Ingin versi terang minimalis? Cukup ganti 7 variabel `--bps-sidebar-*` di atas `theme.css` dengan blok Variant B yang sudah dikomentari di dalam file.)*
