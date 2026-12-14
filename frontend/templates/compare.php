<?php
/**
 * Tire comparison — content partial rendered INSIDE the active theme via
 * RTG_Theme_Render (or the [rivian_tire_compare] shortcode). JS builds the
 * comparison into #comparisonContent. All CSS is scoped under .cmp-root so
 * it never touches the surrounding theme.
 */
if ( ! defined( 'ABSPATH' ) ) {
    exit;
}
$rtg_settings = get_option( 'rtg_settings', array() );
  $rtg_theme    = $rtg_settings['theme_colors'] ?? array();
  // The page hosting the guide shortcode, wherever the site put it — the
  // old hardcoded /rivian-tire-guide/ path broke on any other slug.
  $rtg_guide_url = RTG_Tire_Page::guide_url();
  $rtg_var_map  = array(
      'accent'       => '--rtg-accent',
      'accent_hover' => '--rtg-accent-hover',
      'bg_primary'   => '--rtg-bg-primary',
      'bg_card'      => '--rtg-bg-card',
      'bg_input'     => '--rtg-bg-input',
      'bg_deep'      => '--rtg-bg-deep',
      'text_primary' => '--rtg-text-primary',
      'text_light'   => '--rtg-text-light',
      'text_muted'   => '--rtg-text-muted',
      'text_heading' => '--rtg-text-heading',
      'border'       => '--rtg-border',
  );
  $rtg_css_vars = '';
  foreach ( $rtg_var_map as $key => $prop ) {
      if ( ! empty( $rtg_theme[ $key ] ) ) {
          $safe_color = sanitize_hex_color( $rtg_theme[ $key ] );
          if ( $safe_color ) {
              $rtg_css_vars .= $prop . ':' . $safe_color . ';';
          }
      }
  }
  $compare_slug = $rtg_settings['compare_slug'] ?? 'tire-compare';
  ?>
  <style>
    .cmp-root {
      --rtg-accent: #fba919;
      --rtg-accent-hover: #ffbe4a;
      --rtg-bg-primary: #16191e;
      --rtg-bg-card: #16191e;
      --rtg-bg-input: #3a3e45;
      --rtg-bg-deep: #121418;
      --rtg-text-primary: #ece9e4;
      --rtg-text-light: #f6f4f0;
      --rtg-text-muted: #a6a39c;
      --rtg-text-heading: #f6f4f0;
      --rtg-border: #3a3e45;
      <?php if ( $rtg_css_vars ) echo $rtg_css_vars; ?>
    }

    .cmp-root *, .cmp-root *::before, .cmp-root *::after { box-sizing: border-box; margin: 0; padding: 0; }
    .cmp-placeholder-icon { color: var(--rtg-border); }

    .cmp-root {
      /* Inherit the theme font — matches the main guide, which does the same. */
      font-family: inherit;
      /* No panel background: sit on the theme page bg like the tire pages. */
      color: var(--rtg-text-primary);
      line-height: 1.6;
      -webkit-font-smoothing: antialiased;
      -moz-osx-font-smoothing: grayscale;
    }

    /* --- Breadcrumb row (matches the tire page pattern) + actions --- */
    .cmp-crumb-row {
      display: flex;
      align-items: center;
      justify-content: space-between;
      gap: 12px;
      flex-wrap: wrap;
      margin: 0 0 20px;
    }
    .cmp-breadcrumb {
      font-size: 13px;
      color: var(--rtg-text-muted);
      display: flex;
      flex-wrap: wrap;
      gap: 6px;
      align-items: center;
    }
    .cmp-breadcrumb a { color: var(--rtg-text-muted); text-decoration: none; }
    .cmp-breadcrumb a:hover { color: var(--rtg-accent); }
    .cmp-breadcrumb span[aria-current] { color: var(--rtg-text-primary); }
    /* Title on the left, Share and Print on the right, like the requests board. */
    .cmp-head { display: flex; align-items: flex-start; justify-content: space-between; gap: 16px; }
    .cmp-topbar-actions { display: flex; gap: 8px; flex-shrink: 0; }
    /* The tire page's CTA: 44px, 8px radius, accent on hover. */
    .cmp-btn {
      display: inline-flex;
      align-items: center;
      justify-content: center;
      gap: 7px;
      min-height: 44px;
      padding: 10px 20px;
      border-radius: 8px;
      border: 1px solid var(--rtg-border);
      background: transparent;
      color: var(--rtg-text-primary);
      font-size: 15px;
      font-weight: 600;
      font-family: inherit;
      line-height: 1.2;
      cursor: pointer;
      transition: background 0.2s ease, border-color 0.2s ease, color 0.2s ease;
      text-decoration: none;
      white-space: nowrap;
    }
    .cmp-btn i { font-size: 13px; }
    .cmp-btn:hover { color: var(--rtg-accent); border-color: color-mix(in srgb, var(--rtg-accent) 45%, var(--rtg-border)); }
    .cmp-btn:active { transform: scale(0.97); }
    .cmp-btn:focus-visible { outline: 2px solid var(--rtg-accent); outline-offset: 2px; }
    .cmp-btn-primary {
      background: var(--rtg-accent);
      border-color: var(--rtg-accent);
      color: #15130e;
    }
    .cmp-btn-primary:hover { background: var(--rtg-accent-hover); border-color: var(--rtg-accent-hover); color: #15130e; text-decoration: none; }

    /* --- Page --- */
    /* No width/padding overrides: the .cmp-root wrapper is sized natively by
       the theme's constrained entry-content (gutters included). */
    .cmp-page { padding: 32px 0 80px; }
    /* The tire page's title and lede. */
    .cmp-title {
      margin: 0;
      font-size: 32px;
      font-weight: 700;
      line-height: 1.2;
      letter-spacing: -0.5px;
      color: var(--rtg-text-heading);
    }
    .cmp-subtitle {
      margin-top: 4px;
      font-size: 16px;
      color: var(--rtg-text-muted);
      margin-bottom: 28px;
    }
    .cmp-head + #comparisonContent > :first-child:not(.cmp-subtitle) { margin-top: 22px; }

    /* --- Tire header cards --- */
    .cmp-tire-headers {
      display: grid;
      gap: 16px;
      margin-bottom: 24px;
    }
    /* Image above the details: side by side, four columns squeezed the
       name into a strip beside a thumbnail. */
    .cmp-tire-header {
      background: var(--rtg-bg-card);
      border: 1px solid var(--rtg-border);
      border-radius: 12px;
      padding: 16px;
      display: flex;
      flex-direction: column;
      align-items: stretch;
      gap: 14px;
    }
    .cmp-tire-img-wrap {
      width: 100%;
      height: 150px;
      flex-shrink: 0;
      background: #e4e1db;
      border-radius: 10px;
      display: flex;
      align-items: center;
      justify-content: center;
      overflow: hidden;
      padding: 10px;
    }
    /* White-backed product shots melt into the plate, so dark mode shows a
       deliberate tile instead of a white box. Light mode keeps white. */
    .cmp-tire-img-wrap img {
      max-width: 100%;
      max-height: 100%;
      object-fit: contain;
      mix-blend-mode: multiply;
    }
    html[data-rt-theme="light"] .cmp-root .cmp-tire-img-wrap { background: #fff; }
    .cmp-tire-info { flex: 1; min-width: 0; }
    .cmp-tire-brand {
      font-size: 13px;
      font-weight: 600;
      color: var(--rtg-text-muted);
margin-bottom: 2px;
    }
    .cmp-tire-model {
      font-size: 20px;
      font-weight: 700;
      color: var(--rtg-text-heading);
      margin-bottom: 4px;
    }
    .cmp-tire-size {
      font-size: 14px;
      color: var(--rtg-text-muted);
      margin-bottom: 10px;
    }
    .cmp-tire-meta {
      display: flex;
      gap: 16px;
      flex-wrap: wrap;
    }
    .cmp-tire-meta-item {
      display: flex;
      flex-direction: column;
    }
    .cmp-tire-meta-label {
      font-size: 12px;
      font-weight: 600;
      color: var(--rtg-text-muted);
}
    .cmp-tire-meta-value {
      font-size: 16px;
      font-weight: 700;
      color: var(--rtg-text-heading);
    }

    .cmp-tire-header { position: relative; }
    .cmp-tire-model-link { color: var(--rtg-text-heading); text-decoration: none; }
    .cmp-tire-model-link:hover { color: var(--rtg-accent); text-decoration: none; }
    .cmp-tire-img-wrap a { display: flex; align-items: center; justify-content: center; width: 100%; height: 100%; }
    .cmp-tire-meta-sub {
      font-size: 11px;
      color: var(--rtg-text-muted);
      font-variant-numeric: tabular-nums;
    }
    .cmp-tire-page-link {
      display: inline-flex;
      align-items: center;
      gap: 4px;
      margin-top: 10px;
      font-size: 12px;
      font-weight: 600;
      color: var(--rtg-accent);
      text-decoration: none;
    }
    .cmp-tire-page-link:hover { color: var(--rtg-accent-hover); text-decoration: none; }
    .cmp-tire-remove {
      position: absolute;
      top: 10px;
      right: 10px;
      width: 28px;
      height: 28px;
      border-radius: 50%;
      border: 1px solid var(--rtg-border);
      background: var(--rtg-bg-deep);
      color: var(--rtg-text-muted);
      cursor: pointer;
      display: inline-flex;
      align-items: center;
      justify-content: center;
      transition: all .15s;
    }
    .cmp-tire-remove:hover { color: #fff; background: #ee383a; border-color: #ee383a; }
    /* 28px circle, 40px tap area. */
    .cmp-tire-remove::after { content: ""; position: absolute; inset: -6px; }
    .cmp-tire-remove:focus-visible { outline: 2px solid var(--rtg-accent); outline-offset: 2px; }

    /* --- Value notes: set price, freshness, fitment --- */
    .cmp-price-unit { font-size: 11px; color: var(--rtg-text-muted); font-weight: 600; }
    .cmp-meta { font-size: 11px; color: var(--rtg-text-muted); font-family: inherit; font-weight: 500; }
    .cmp-price-asof.is-stale { color: #f0b429; }
    .cmp-fitment-warn {
      display: inline-flex;
      align-items: flex-start;
      gap: 5px;
      margin-top: 4px;
      font-size: 11px;
      font-weight: 600;
      line-height: 1.35;
      color: #f87171;
      font-family: inherit;
    }
    .cmp-fitment-warn i { margin-top: 2px; }
    /* A size that fits only on 3rd-party wheels: same shape, lavender. */
    .cmp-fitment-note {
      display: inline-flex; align-items: flex-start; gap: 6px;
      margin-top: 4px;
      font-size: 12px; font-weight: 500; line-height: 1.35; text-align: left;
      font-family: var(--cmp-sans);
      color: #a6a39c;
    }
    .cmp-fitment-note i { margin-top: 2px; color: #8f8c85; }

    /* --- Add another tire --- */
    .cmp-add {
      background: var(--rtg-bg-card);
      border: 1px dashed var(--rtg-border);
      border-radius: 12px;
      padding: 16px 20px;
      margin: 0 0 16px;
      position: relative;
    }
    .cmp-add-head { display: flex; justify-content: space-between; align-items: center; gap: 12px; flex-wrap: wrap; margin-bottom: 10px; }
    .cmp-add-title { font-size: 15px; font-weight: 600; color: var(--rtg-text-heading); display: inline-flex; align-items: center; gap: 8px; }
    .cmp-add-title i { color: var(--rtg-accent); }
    .cmp-add-hint { font-size: 12px; color: var(--rtg-text-muted); }
    .cmp-add-row { display: flex; gap: 8px; flex-wrap: wrap; }
    .cmp-add-input {
      flex: 1 1 260px;
      min-height: 40px;
      padding: 8px 12px;
      border-radius: 8px;
      border: 1px solid var(--rtg-border);
      background: var(--rtg-bg-input);
      color: var(--rtg-text-primary);
      font-size: 14px;
      font-family: inherit;
    }
    .cmp-add-input::placeholder { color: #a6a39c; }
    .cmp-add-input:focus { outline: none; border-color: var(--rtg-accent); box-shadow: 0 0 0 2px var(--rtg-accent); }
    .cmp-add-results {
      list-style: none;
      margin: 8px 0 0;
      padding: 4px;
      border: 1px solid var(--rtg-border);
      border-radius: 10px;
      background: var(--rtg-bg-deep);
      box-shadow: 0 8px 24px rgba(0,0,0,0.3);
      max-height: 320px;
      overflow-y: auto;
    }
    .cmp-add-results[hidden] { display: none; }
    .cmp-add-result {
      display: flex;
      flex-direction: column;
      align-items: flex-start;
      gap: 2px;
      width: 100%;
      padding: 8px 12px;
      border: none;
      border-radius: 8px;
      background: transparent;
      color: var(--rtg-text-primary);
      text-align: left;
      cursor: pointer;
      font-family: inherit;
    }
    .cmp-add-result:hover, .cmp-add-result:focus-visible { background: color-mix(in srgb, var(--rtg-accent) 12%, var(--rtg-bg-deep)); outline: none; }
    .cmp-add-result-name { font-size: 14px; font-weight: 600; }
    .cmp-add-result-meta { font-size: 12px; color: var(--rtg-text-muted); }
    .cmp-add-empty { padding: 10px 12px; font-size: 13px; color: var(--rtg-text-muted); }
    .cmp-sr-only { position: absolute; width: 1px; height: 1px; padding: 0; margin: -1px; overflow: hidden; clip: rect(0,0,0,0); white-space: nowrap; border: 0; }

    /* --- Spec sections --- */
    .cmp-section {
      background: var(--rtg-bg-card);
      border: 1px solid var(--rtg-border);
      border-radius: 12px;
      margin-bottom: 16px;
      overflow: hidden;
    }
    .cmp-section-header {
      display: flex;
      align-items: center;
      gap: 10px;
      padding: 14px 20px;
      background: var(--rtg-bg-primary);
      border-bottom: 1px solid var(--rtg-border);
      cursor: pointer;
      user-select: none;
    }
    .cmp-section-header:hover { background: #1f2228; }
    .cmp-section-header:focus-visible { outline: 2px solid var(--rtg-accent); outline-offset: -2px; }
    .cmp-section-title {
      font-size: 15px;
      font-weight: 600;
      color: var(--rtg-text-heading);
      flex: 1;
    }
    .cmp-section-chevron {
      color: var(--rtg-text-muted);
      transition: transform .2s;
      font-size: 14px;
    }
    .cmp-section.collapsed .cmp-section-chevron { transform: rotate(-90deg); }
    .cmp-section.collapsed .cmp-section-body { display: none; }

    /* --- Spec rows --- */
    /* Rows like the article table (FSD vs Autonomy+): a line between rows,
       the label in heading ink, values centered, no shaded label column. */
    .cmp-section-body { padding: 0 20px; }
    .cmp-row {
      display: grid;
      align-items: center;
      gap: 12px;
      padding: 0;
      border-top: 1px solid var(--rtg-border);
    }
    .cmp-row:first-child { border-top: none; }
    .cmp-row-label {
      padding: 12px 0;
      font-size: 14px;
      font-weight: 600;
      line-height: 1.4;
      color: var(--rtg-text-heading);
      display: flex;
      align-items: center;
    }
    .cmp-row-values {
      display: grid;
      align-items: center;
      gap: 0;
    }
    .cmp-row-value {
      padding: 12px 6px;
      font-size: 14px;
      font-weight: 600;
      line-height: 1.4;
      text-align: center;
      color: var(--rtg-text-primary);
      font-family: ui-monospace, 'SF Mono', Menlo, Monaco, 'Cascadia Code', 'Roboto Mono', Consolas, 'Courier New', monospace;
    }
    .cmp-row-value.is-best {
      color: var(--rtg-accent);
      font-weight: 700;
    }
    /* Words in a cell read in the page font; mono is for numbers. */
    .cmp-root { --cmp-sans: -apple-system, BlinkMacSystemFont, "Segoe UI", Roboto, Oxygen-Sans, Ubuntu, Cantarell, "Helvetica Neue", sans-serif; }
    .cmp-word { font-family: var(--cmp-sans); }
    .cmp-eff { font-weight: 600; color: var(--rtg-text-heading); }
    .cmp-yes { color: #4ade80; font-weight: 600; font-family: var(--cmp-sans); }
    .cmp-hl { color: var(--rtg-accent); font-weight: 600; }

    /* --- Tags --- */
    .cmp-tags { display: flex; flex-wrap: wrap; gap: 5px; }
    .cmp-tag {
      display: inline-block;
      font-family: var(--cmp-sans);
      font-size: 12px;
      font-weight: 600;
      padding: 4px 10px;
      border-radius: 6px;
      background: #1f2228;
      color: #a6a39c;
      white-space: nowrap;
    }

    /* --- CTA buttons --- */
    .cmp-cta-wrap {
      display: flex;
      gap: 8px;
      flex-wrap: wrap;
    }
    .cmp-cta {
      display: inline-flex;
      align-items: center;
      gap: 6px;
      padding: 10px 18px;
      border-radius: 8px;
      font-family: var(--cmp-sans);
      font-size: 14px;
      font-weight: 600;
      text-decoration: none;
      transition: background-color .15s, border-color .15s, color .15s;
      white-space: nowrap;
    }
    .cmp-cta-primary {
      background: var(--rtg-accent);
      color: #15130e;
    }
    .cmp-cta-primary:hover { background: var(--rtg-accent-hover); color: #15130e; text-decoration: none; }
    .cmp-cta-review {
      background: #7c3aed;
      color: #fff;
    }
    .cmp-cta-review:hover { background: #6d28d9; color: #fff; text-decoration: none; }
    .cmp-cta-secondary {
      background: transparent;
      color: var(--rtg-text-primary);
      border: 1px solid var(--rtg-border);
    }
    .cmp-cta-secondary:hover { color: var(--rtg-accent); border-color: var(--rtg-accent); text-decoration: none; }

    /* --- Empty state --- */
    .cmp-empty {
      text-align: center;
      padding: 60px 16px;
    }
    .cmp-empty-icon {
      font-size: 48px;
      color: var(--rtg-text-muted);
      opacity: 0.5;
      margin-bottom: 16px;
    }
    .cmp-empty-title {
      font-size: 20px;
      font-weight: 700;
      color: var(--rtg-text-heading);
      margin-bottom: 8px;
    }
    .cmp-empty-text {
      font-size: 14px;
      color: var(--rtg-text-muted);
      margin-bottom: 20px;
    }

    /* --- Responsive: desktop grid sizing --- */
    @media (min-width: 769px) {
      .cmp-tire-headers { grid-template-columns: repeat(auto-fit, minmax(210px, 1fr)); }
      .cmp-row {
        grid-template-columns: 200px 1fr;
      }
      .cmp-row-values {
        grid-template-columns: repeat(var(--cmp-cols, 2), 1fr);
      }
    }

    /* --- Responsive: mobile --- */
    @media (max-width: 768px) {
      .cmp-page { padding: 20px 0 60px; }
      .cmp-title { font-size: 28px; }
      .cmp-subtitle { margin-bottom: 20px; }

      .cmp-tire-header {
        text-align: center;
        padding: 16px;
      }
      .cmp-tire-img-wrap { height: 130px; }
      .cmp-tire-meta { justify-content: center; }

      .cmp-row {
        grid-template-columns: 1fr;
      }
      .cmp-section-body { padding: 0 16px; }
      .cmp-row { gap: 0; }
      .cmp-row-label {
        padding: 12px 0 0;
        font-size: 13px;
      }
      .cmp-row-values {
        grid-template-columns: repeat(var(--cmp-cols, 2), 1fr);
      }
      .cmp-row-value {
        padding: 6px 4px 12px;
        font-size: 13px;
      }

      .cmp-section-header { padding: 12px 16px; }

      .cmp-cta { padding: 8px 12px; font-size: 13px; flex: 1; justify-content: center; white-space: normal; text-align: center; }
    }

    @media (max-width: 480px) {
      .cmp-topbar-actions .cmp-btn span { display: none; }
      .cmp-tire-meta { gap: 12px; }
      .cmp-tire-meta-value { font-size: 15px; }
      /* Three tires on a phone leave about 100px a column: stack the
         buttons full width so a retailer name wraps instead of clipping. */
      .cmp-row-value { padding: 6px 2px 12px; min-width: 0; }
      .cmp-cta-wrap { flex-direction: column; }
      .cmp-cta { width: 100%; padding: 8px 6px; font-size: 12px; }
      .cmp-cta i, .cmp-cta svg { display: none; }
    }

    /* --- In plain words (advisor) --- */
    .cmp-ai { background: color-mix(in srgb, var(--rtg-accent, #fba919) 7%, var(--rtg-bg-card, #16191e)); border: 1px solid color-mix(in srgb, var(--rtg-accent, #fba919) 40%, transparent); border-radius: 12px; padding: 16px; margin: 0 0 20px; }
    .cmp-ai-label { display: flex; align-items: center; gap: 8px; font-size: 15px; font-weight: 600; color: var(--rtg-accent, #fba919); margin: 0 0 6px; }
    .cmp-ai-text { margin: 0; font-size: 15px; line-height: 1.55; color: var(--rtg-text-heading, #f6f4f0); }
    .cmp-ai-text.is-loading { color: var(--rtg-text-muted, #a6a39c); font-style: italic; }

    /* --- Print --- */
    @media print {
      .cmp-ai { border-color: #ddd; background: #fff; }
      .cmp-root { background: #fff; color: #1a1a1a; }
      .cmp-crumb-row { display: none; }
      .cmp-section, .cmp-tire-header { border-color: #ddd; }
      .cmp-section-header { background: #f5f5f5; }
      .cmp-row-label { background: #fafafa; }
      .cmp-row-value { color: #1a1a1a; border-color: #ddd; }
      .cmp-tire-brand { color: #333; }
      .cmp-tire-model, .cmp-tire-meta-value, .cmp-section-title { color: #1a1a1a; }
      .cmp-tire-size, .cmp-tire-meta-label, .cmp-row-label { color: #666; }
      .cmp-cta-wrap { display: none; }
      .cmp-btn { display: none !important; }
      .cmp-tire-remove, .cmp-add { display: none !important; }
    }
  </style>

<div class="rtg-embed cmp-root">

  <!-- Content -->
  <div class="cmp-page">
    <div class="cmp-crumb-row">
      <nav class="cmp-breadcrumb" aria-label="Breadcrumb">
        <a href="<?php echo esc_url( home_url( '/' ) ); ?>">Home</a>
        <span aria-hidden="true">&rsaquo;</span>
        <a href="<?php echo esc_url( $rtg_guide_url ); ?>">Tire Guide</a>
        <span aria-hidden="true">&rsaquo;</span>
        <span aria-current="page">Compare</span>
      </nav>
    </div>
    <div class="cmp-head">
    <h1 class="cmp-title">Tire comparison</h1>
      <div class="cmp-topbar-actions">
        <button type="button" class="cmp-btn" id="shareBtn">
          <i class="fa-solid fa-share-nodes" aria-hidden="true"></i>
          <span>Share</span>
        </button>
        <button type="button" class="cmp-btn" onclick="window.print()">
          <i class="fa-solid fa-print" aria-hidden="true"></i>
          <span>Print</span>
        </button>
      </div>
    </div>
    <div id="comparisonContent">
      <div class="cmp-empty">
        <div class="cmp-empty-icon"><i class="fa-solid fa-scale-balanced" style="font-size:48px" aria-hidden="true"></i></div>
        <div class="cmp-empty-title">No tires selected</div>
        <div class="cmp-empty-text">Head back to the tire guide and select tires to compare.</div>
        <a href="<?php echo esc_url( $rtg_guide_url ); ?>" class="cmp-btn cmp-btn-primary">
          <i class="fa-solid fa-arrow-left" aria-hidden="true"></i> Browse tires
        </a>
      </div>
    </div>
  </div>

</div>
<?php
// End tire comparison content partial.
