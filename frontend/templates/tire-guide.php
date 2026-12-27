<?php
if ( ! defined( 'ABSPATH' ) ) {
    exit;
}
// The review page, for the header's Write a Review button.
$rtg_guide_settings   = get_option( 'rtg_settings', array() );
$rtg_write_review_url = home_url( '/' . sanitize_title( $rtg_guide_settings['tire_review_slug'] ?? 'tire-review' ) . '/' );
?>
<div id="filterTop"></div>
<div class="filter-wrapper" id="rtgFilterBar">
  <div class="filter-body">

    <div class="rtg-search-row">
      <div class="search-container">
        <label for="searchInput" class="screen-reader-text">Search tires</label>
        <i class="fa-solid fa-magnifying-glass rtg-search-icon" aria-hidden="true"></i>
        <input id="searchInput" type="search" class="search-input" placeholder="Search by brand, model, or size" maxlength="500" aria-label="Search tires" autocomplete="off" />
      </div>
      <?php if ( RTG_Advisor::is_enabled() ) : ?>
      <button id="rtgAdvisorOpen" class="rtg-advisor-btn" type="button">
        Help me choose
      </button>
      <?php endif; ?>
    </div>

    <div class="rtg-filter-row">
      <div id="vehicleToggle" class="rtg-vehicle-toggle" role="radiogroup" aria-label="Filter by vehicle">
        <button type="button" class="rtg-vehicle-btn active" data-vehicle="" aria-pressed="true">All</button>
      </div>
      <span class="rtg-filter-divider" aria-hidden="true"></span>

      <div class="rtg-filter-chips" id="rtgFilterChips">
        <div class="rtg-sheet-head rtg-dialog-header">
          <span class="rtg-sheet-title rtg-dialog-title">Filters</span>
          <button type="button" class="rtg-sheet-close rtg-dialog-close" data-sheet-close aria-label="Close filters"></button>
        </div>

        <button type="button" id="rtgAllFilters" class="rtg-fchip rtg-fchip-all" aria-haspopup="dialog" aria-expanded="false" aria-controls="rtgFilterChips">
          <i class="fa-solid fa-sliders" aria-hidden="true"></i> Filters <span class="rtg-fchip-badge" hidden></span>
        </button>

        <div class="rtg-sheet-body rtg-dialog-body">
        <div class="rtg-fitem" data-key="size">
          <button type="button" class="rtg-fchip" data-pop aria-expanded="false" aria-controls="rtgPopSize">
            <span class="rtg-fchip-label">Size</span><span class="rtg-fchip-value"></span>
            <i class="fa-solid fa-chevron-down rtg-fchip-caret" aria-hidden="true"></i>
          </button>
          <div class="rtg-fpop" id="rtgPopSize">
            <div class="rtg-fpop-head"><span>Tire size</span></div>
            <div class="rtg-fopts" data-for="filterSize" role="listbox" aria-label="Tire size"></div>
            <label for="filterSize" class="screen-reader-text">Filter by tire size</label>
            <select id="filterSize" class="rtg-fselect" aria-label="Filter by tire size">
              <option value="">All sizes</option>
            </select>
          </div>
        </div>

        <div class="rtg-fitem" data-key="brand">
          <button type="button" class="rtg-fchip" data-pop aria-expanded="false" aria-controls="rtgPopBrand">
            <span class="rtg-fchip-label">Brand</span><span class="rtg-fchip-value"></span>
            <i class="fa-solid fa-chevron-down rtg-fchip-caret" aria-hidden="true"></i>
          </button>
          <div class="rtg-fpop" id="rtgPopBrand">
            <div class="rtg-fpop-head"><span>Brand</span></div>
            <div class="rtg-fopts" data-for="filterBrand" role="listbox" aria-label="Brand"></div>
            <label for="filterBrand" class="screen-reader-text">Filter by brand</label>
            <select id="filterBrand" class="rtg-fselect" aria-label="Filter by brand">
              <option value="">All brands</option>
            </select>
          </div>
        </div>

        <div class="rtg-fitem" data-key="category">
          <button type="button" class="rtg-fchip" data-pop aria-expanded="false" aria-controls="rtgPopCategory">
            <span class="rtg-fchip-label">Category</span><span class="rtg-fchip-value"></span>
            <i class="fa-solid fa-chevron-down rtg-fchip-caret" aria-hidden="true"></i>
          </button>
          <div class="rtg-fpop" id="rtgPopCategory">
            <div class="rtg-fpop-head"><span>Category</span></div>
            <div class="rtg-fopts" data-for="filterCategory" role="listbox" aria-label="Category"></div>
            <label for="filterCategory" class="screen-reader-text">Filter by category</label>
            <select id="filterCategory" class="rtg-fselect" aria-label="Filter by category">
              <option value="">All categories</option>
            </select>
          </div>
        </div>

        <div class="rtg-fitem" data-key="price">
          <button type="button" class="rtg-fchip" data-pop aria-expanded="false" aria-controls="rtgPopPrice">
            <span class="rtg-fchip-label">Price</span><span class="rtg-fchip-value"></span>
            <i class="fa-solid fa-chevron-down rtg-fchip-caret" aria-hidden="true"></i>
          </button>
          <div class="rtg-fpop" id="rtgPopPrice">
            <div class="rtg-fpop-head"><label for="priceMax">Max price</label><span id="priceVal" class="rtg-fpop-val">&le; $600</span></div>
            <input id="priceMax" class="range-slider" type="range" min="0" max="600" value="600" step="10" aria-label="Maximum price"/>
            <div class="rtg-fpresets" data-for="priceMax" data-kind="price">
              <button type="button" class="rtg-fpreset" data-value="250">Under $250</button>
              <button type="button" class="rtg-fpreset" data-value="350">Under $350</button>
              <button type="button" class="rtg-fpreset" data-value="450">Under $450</button>
              <button type="button" class="rtg-fpreset" data-value="max">Any</button>
            </div>
            <div class="rtg-fpop-foot">
              <button type="button" class="rtg-fpop-reset" data-reset="priceMax">Reset</button>
              <button type="button" class="rtg-fpop-done" data-pop-close>Done</button>
            </div>
          </div>
        </div>

        <?php // Warranty, 3PMS, OEM and Show discontinued sit behind "More filters" on wider screens; the phone sheet lists them all. ?>
        <div class="rtg-fitem rtg-fitem-more">
          <button type="button" id="rtgMoreFilters" class="rtg-fchip rtg-fchip-more" aria-expanded="false">
            <span class="rtg-fchip-label">More filters</span>
            <i class="fa-solid fa-chevron-down rtg-fchip-caret" aria-hidden="true"></i>
          </button>
        </div>

        <div class="rtg-fitem rtg-fitem-extra" data-key="warranty">
          <button type="button" class="rtg-fchip" data-pop aria-expanded="false" aria-controls="rtgPopWarranty">
            <span class="rtg-fchip-label">Warranty</span><span class="rtg-fchip-value"></span>
            <i class="fa-solid fa-chevron-down rtg-fchip-caret" aria-hidden="true"></i>
          </button>
          <div class="rtg-fpop" id="rtgPopWarranty">
            <div class="rtg-fpop-head"><label for="warrantyMin">Minimum mileage warranty</label><span id="warrantyVal" class="rtg-fpop-val">&ge; 0 miles</span></div>
            <input id="warrantyMin" class="range-slider" type="range" min="0" max="80000" value="0" step="1000" aria-label="Minimum Warranty in miles"/>
            <div class="rtg-fpresets" data-for="warrantyMin" data-kind="warranty">
              <button type="button" class="rtg-fpreset" data-value="min">Any</button>
              <button type="button" class="rtg-fpreset" data-value="40000">40k+</button>
              <button type="button" class="rtg-fpreset" data-value="50000">50k+</button>
              <button type="button" class="rtg-fpreset" data-value="60000">60k+</button>
              <button type="button" class="rtg-fpreset" data-value="70000">70k+</button>
            </div>
            <div class="rtg-fpop-foot">
              <button type="button" class="rtg-fpop-reset" data-reset="warrantyMin">Reset</button>
              <button type="button" class="rtg-fpop-done" data-pop-close>Done</button>
            </div>
          </div>
        </div>

        <div class="rtg-fitem rtg-fitem-toggle rtg-fitem-extra" data-key="3pms">
          <button type="button" class="rtg-fchip rtg-fchip-toggle" data-toggle="filter3pms" aria-pressed="false" aria-describedby="rtgTip3pms">
            <span class="rtg-fchip-glyph" aria-hidden="true">
              <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M2 19l4.5-7 2.5 4 2.5-4.5 2.5 4.5 2.5-4 4.5 7Z"></path><path d="M18 3v5M15.8 4.3l4.4 2.4M15.8 6.7l4.4-2.4"></path></svg>
            </span>
            <span class="rtg-fchip-text">
              <span class="rtg-fchip-label">3PMS</span>
              <span class="rtg-fchip-sub">Certified for severe snow</span>
            </span>
            <span class="rtg-fchip-check"><i class="fa-solid fa-check" aria-hidden="true"></i></span>
            <span class="rtg-fswitch" aria-hidden="true"></span>
          </button>
          <div class="rtg-fchip-tip" id="rtgTip3pms" role="tooltip">
            <strong>3PMS</strong> Three-peak mountain snowflake: the tire meets winter traction requirements and is rated for severe snow. Look for the mountain-and-snowflake mark on the sidewall.
          </div>
          <input type="checkbox" id="filter3pms" class="rtg-fcheckbox" aria-label="3PMS Rated" />
        </div>

        <div class="rtg-fitem rtg-fitem-toggle rtg-fitem-extra" data-key="oem">
          <button type="button" class="rtg-fchip rtg-fchip-toggle" data-toggle="filterOEM" aria-pressed="false" aria-describedby="rtgTipOem">
            <span class="rtg-fchip-glyph" aria-hidden="true">
              <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M12 2.5l2.2 1.9 2.9-.4 1 2.8 2.6 1.4-.6 2.9 1.6 2.4-1.6 2.4.6 2.9-2.6 1.4-1 2.8-2.9-.4L12 21.5l-2.2-1.9-2.9.4-1-2.8-2.6-1.4.6-2.9L2.3 12l1.6-2.4-.6-2.9 2.6-1.4 1-2.8 2.9.4Z"></path><path d="m8.5 12 2.3 2.3L15.5 9.5"></path></svg>
            </span>
            <span class="rtg-fchip-text">
              <span class="rtg-fchip-label">OEM</span>
              <span class="rtg-fchip-sub">Fitted by Rivian at the factory</span>
            </span>
            <span class="rtg-fchip-check"><i class="fa-solid fa-check" aria-hidden="true"></i></span>
            <span class="rtg-fswitch" aria-hidden="true"></span>
          </button>
          <div class="rtg-fchip-tip" id="rtgTipOem" role="tooltip">
            <strong>OEM</strong> Original equipment: a tire Rivian fits at the factory. A safe default if you want exactly what the truck came with.
          </div>
          <input type="checkbox" id="filterOEM" class="rtg-fcheckbox" aria-label="OEM" />
        </div>

        <div class="rtg-fitem rtg-fitem-toggle rtg-fitem-extra" data-key="discontinued">
          <button type="button" class="rtg-fchip rtg-fchip-toggle" data-toggle="filterDiscontinued" aria-pressed="false" aria-describedby="rtgTipDiscontinued">
            <span class="rtg-fchip-glyph" aria-hidden="true">
              <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M3 12a9 9 0 1 0 3-6.7L3 8"></path><path d="M3 3v5h5"></path><path d="M12 7v5l3 2"></path></svg>
            </span>
            <span class="rtg-fchip-text">
              <span class="rtg-fchip-label">Show discontinued</span>
              <span class="rtg-fchip-sub">No longer made, with real-world data</span>
            </span>
            <span class="rtg-fchip-check"><i class="fa-solid fa-check" aria-hidden="true"></i></span>
            <span class="rtg-fswitch" aria-hidden="true"></span>
          </button>
          <div class="rtg-fchip-tip" id="rtgTipDiscontinued" role="tooltip">
            <strong>Discontinued</strong> Tires the maker no longer sells. They stay in the guide for owners still running them, with their Roamer efficiency data. Searching by name finds them too.
          </div>
          <input type="checkbox" id="filterDiscontinued" class="rtg-fcheckbox" aria-label="Show discontinued tires" />
        </div>

        <div class="rtg-fitem rtg-fitem-toggle rtg-fitem-saved" data-key="saved">
          <button type="button" class="rtg-fchip rtg-fchip-toggle" data-toggle="filterSaved" aria-pressed="false" aria-describedby="rtgTipSaved">
            <span class="rtg-fchip-glyph" aria-hidden="true">
              <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M20.8 4.6a5.5 5.5 0 0 0-7.8 0L12 5.6l-1-1a5.5 5.5 0 0 0-7.8 7.8l1 1L12 21l7.8-7.6 1-1a5.5 5.5 0 0 0 0-7.8z"></path></svg>
            </span>
            <span class="rtg-fchip-text">
              <span class="rtg-fchip-label">Saved</span>
              <span class="rtg-fchip-sub">Tires you tapped the heart on</span>
            </span>
            <span class="rtg-fchip-count" hidden>0</span>
            <span class="rtg-fchip-check"><i class="fa-solid fa-check" aria-hidden="true"></i></span>
            <span class="rtg-fswitch" aria-hidden="true"></span>
          </button>
          <div class="rtg-fchip-tip" id="rtgTipSaved" role="tooltip">
            <strong>Saved</strong> Only the tires you saved with the heart. Saved tires live with your account, so sign in to see yours.
          </div>
          <input type="checkbox" id="filterSaved" class="rtg-fcheckbox" aria-label="Saved tires only" />
        </div>
        </div>

        <div class="rtg-sheet-foot rtg-dialog-footer">
          <button type="button" class="rtg-sheet-clear rtg-dialog-btn" data-clear-all>Clear all</button>
          <button type="button" class="rtg-sheet-done rtg-dialog-btn rtg-dialog-btn-primary" data-sheet-close>Show <span id="rtgSheetCount">0</span> tires</button>
        </div>
      </div>
      <div class="rtg-sheet-backdrop" id="rtgSheetBackdrop" hidden></div>
    </div>

    <div class="sort-wrapper">
      <div class="rtg-results-summary">
        <span id="tireCount" class="tire-count" aria-live="polite">0 tires</span>
        <span id="rtgFilterTally" class="rtg-filter-tally" hidden></span>
        <button type="button" id="rtgClearAll" class="rtg-clear-filters-btn" data-clear-all hidden>
          <i class="fa-solid fa-rotate-left" aria-hidden="true"></i> Clear all
        </button>
      </div>
      <div class="rtg-sort-actions">
        <a class="rtg-write-review-btn" href="<?php echo esc_url( $rtg_write_review_url ); ?>" aria-label="Write a review">
          <i class="fa-solid fa-pen-to-square" aria-hidden="true"></i><span class="rtg-write-review-label">Write a review</span>
        </a>
        <div class="rtg-sort">
          <i class="fa-solid fa-arrow-down-wide-short" aria-hidden="true"></i>
          <label for="sortBy" class="rtg-sort-label">Sort</label>
          <select id="sortBy" aria-label="Sort tires by">
            <option value="roamer-efficiency" selected>Real-world efficiency</option>
            <option value="most-reviewed">Most reviewed</option>
            <option value="newest">Newest added</option>
            <option value="price-asc">Price, low to high</option>
            <option value="price-desc">Price, high to low</option>
            <option value="rating-desc">Highest rated</option>
            <option value="warranty-desc">Longest warranty</option>
            <option value="weight-asc">Lightest first</option>
          </select>
          <i class="fa-solid fa-chevron-down rtg-sort-caret" aria-hidden="true"></i>
        </div>
      </div>
    </div>
    <div id="rtgFilterNotice" class="rtg-filter-notice" role="status" aria-live="polite"></div>
  </div>
</div>
<?php
$rtg_wheels = RTG_Database::get_all_wheels();
if ( ! empty( $rtg_wheels ) ) :
?>
<?php
// The wheel guide answers "which size do I need": one row per tire size,
// with the wheels that take it, and a tap sets the size filter.
$rtg_wheel_guide = RTG_Database::build_wheel_size_guide( $rtg_wheels );
?>
<div id="wheelDrawerContainer" class="rtg-wheel-callout">
  <button id="wheelDrawerTrigger" class="rtg-wheel-callout-trigger" aria-expanded="false" aria-controls="wheelDrawer">
    <span class="rtg-wheel-callout-label">
      <span class="rtg-wheel-callout-title">Not sure which tire fits your Rivian?</span>
      <span class="rtg-wheel-callout-lede">Find your wheel to see the size it takes.</span>
    </span>
    <i class="fa-solid fa-chevron-down rtg-wheel-callout-chevron" aria-hidden="true"></i>
  </button>
  <div id="wheelDrawer" class="wheel-drawer">
    <?php if ( count( $rtg_wheel_guide ) > 1 ) : ?>
    <div class="wheel-tabs" role="tablist" aria-label="Pick your Rivian">
      <?php $rtg_idx = 0; foreach ( $rtg_wheel_guide as $rtg_group => $rtg_guide ) : ?>
        <button
          type="button"
          class="wheel-tab<?php echo 0 === $rtg_idx ? ' active' : ''; ?>"
          role="tab"
          aria-selected="<?php echo 0 === $rtg_idx ? 'true' : 'false'; ?>"
          aria-controls="wheelPanel-<?php echo esc_attr( sanitize_title( $rtg_group ) ); ?>"
          id="wheelTab-<?php echo esc_attr( sanitize_title( $rtg_group ) ); ?>"
          data-vehicle="<?php echo esc_attr( $rtg_group ); ?>"
        ><?php echo esc_html( $rtg_guide['label'] ); ?></button>
      <?php $rtg_idx++; endforeach; ?>
    </div>
    <?php endif; ?>
    <p class="wheel-drawer-lede">Your size is printed on the tire sidewall, like 275/65R20. Or find your wheel below.</p>
    <?php $rtg_idx = 0; foreach ( $rtg_wheel_guide as $rtg_group => $rtg_guide ) :
      $rtg_slug = sanitize_title( $rtg_group );
    ?>
    <div
      class="wheel-tab-panel<?php echo 0 === $rtg_idx ? ' active' : ''; ?>"
      role="tabpanel"
      id="wheelPanel-<?php echo esc_attr( $rtg_slug ); ?>"
      aria-labelledby="wheelTab-<?php echo esc_attr( $rtg_slug ); ?>"
      data-vehicle="<?php echo esc_attr( $rtg_group ); ?>"
      <?php echo 0 !== $rtg_idx ? 'hidden' : ''; ?>
    >
      <?php foreach ( array( 'factory', 'aftermarket' ) as $rtg_kind ) :
        if ( empty( $rtg_guide[ $rtg_kind ] ) ) {
          continue;
        }
      ?>
      <?php if ( 'aftermarket' === $rtg_kind ) : ?>
      <p class="wheel-section-heading">Aftermarket setups</p>
      <p class="wheel-section-note">Not offered by Rivian. Owners run these, and fitment may vary.</p>
      <?php endif; ?>
      <ul class="wheel-size-list">
        <?php foreach ( $rtg_guide[ $rtg_kind ] as $rtg_row ) : ?>
        <li>
          <button type="button" class="wheel-size-row" data-size="<?php echo esc_attr( $rtg_row['size'] ); ?>" data-vehicle="<?php echo esc_attr( $rtg_group ); ?>">
            <span class="wheel-size-text">
              <code class="wheel-size-code"><?php echo esc_html( $rtg_row['size'] ); ?></code>
              <span class="wheel-size-wheels"><?php echo esc_html( implode( ', ', $rtg_row['wheels'] ) ); ?><?php if ( '' !== $rtg_row['note'] ) : ?><span class="wheel-size-note"><?php echo esc_html( $rtg_row['note'] ); ?></span><?php endif; ?></span>
            </span>
            <span class="wheel-size-action">Show tires</span>
          </button>
        </li>
        <?php endforeach; ?>
      </ul>
      <?php endforeach; ?>
    </div>
    <?php $rtg_idx++; endforeach; ?>
  </div>
</div>
<?php endif; ?>
<div id="tireSection">
  <div id="tireCards"></div>
</div>
<div id="noResults" role="status" aria-live="polite" style="display: none;">
  No tires match your current filters.<br />Try adjusting the filters to see more options.
</div>
<div id="paginationControls"></div>
<div class="rtg-guide-footer">
  <span class="rtg-guide-footer-version">Tire Guide <?php echo esc_html( RTG_VERSION ); ?> &middot;
    <button id="rtgWhatsNew" class="rtg-whats-new-link" type="button" aria-label="Changelog"><span class="rtg-whats-new-label">Changelog</span></button>
  </span>
  <span class="rtg-guide-footer-credit">Real-world efficiency from <a href="https://rivianroamer.com/join?with=riviantrackr" target="_blank" rel="noopener noreferrer">Roamer</a> owners</span>
</div>
<div id="compareBar" class="compare-bar" role="region" aria-label="Tire comparison selection">
  <span id="compareCount" class="compare-count"></span>
  <button class="compare-bar-btn compare-bar-btn-go" onclick="openComparison()">Compare</button>
  <button class="compare-bar-btn compare-bar-btn-clear" onclick="clearCompare()">Clear</button>
</div>
