<?php
if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

$editing_id = isset( $_GET['id'] ) ? intval( $_GET['id'] ) : 0;
$wheel = $editing_id ? RTG_Database::get_wheel( $editing_id ) : null;
$is_edit = (bool) $wheel;
$page_title = $is_edit ? 'Edit wheel' : 'Add wheel';

$defaults = array(
    'name'         => '',
    'stock_size'   => '',
    'alt_sizes'    => '',
    'vehicles'     => '',
    'source'       => RTG_Database::WHEEL_SOURCE_OEM,
    'fitment_note' => '',
    'sort_order'   => 0,
);
$v = $wheel ? wp_parse_args( $wheel, $defaults ) : $defaults;
$is_third_party = RTG_Database::is_third_party_wheel( $v );

$message = isset( $_GET['message'] ) ? sanitize_text_field( $_GET['message'] ) : '';

// Available vehicle options.
$vehicle_options = array( 'R1T', 'R1S', 'R2' );
$selected_vehicles = array_filter( array_map( 'trim', explode( ',', $v['vehicles'] ) ) );

// Size dropdown options.
$dd_sizes = RTG_Admin::get_dropdown_options( 'sizes' );
?>

<div class="rtg-wrap">

    <?php if ( $message === 'error' ) : ?>
        <div class="rtg-notice rtg-notice-error">
            <span>An error occurred while saving.</span>
            <button type="button" class="rtg-notice-dismiss" aria-label="Dismiss">&times;</button>
        </div>
    <?php endif; ?>

    <div class="rtg-page-header">
        <div class="rtg-page-heading">
            <a href="<?php echo esc_url( admin_url( 'admin.php?page=rtg-wheels' ) ); ?>" class="rtg-breadcrumb"><span class="dashicons dashicons-arrow-left-alt2"></span> All wheels</a>
            <h1 class="rtg-page-title"><?php echo esc_html( $page_title ); ?></h1>
            <?php if ( $is_edit ) : ?>
                <p class="rtg-page-subtitle"><?php echo esc_html( $v['name'] ); ?><?php echo $is_third_party ? ' · third-party' : ''; ?></p>
            <?php else : ?>
                <p class="rtg-page-subtitle">A wheel's sizes decide which tires the guide offers for the vehicles it fits.</p>
            <?php endif; ?>
        </div>
    </div>

    <form method="post" action="<?php echo esc_url( admin_url( 'admin.php' ) ); ?>">
        <?php wp_nonce_field( 'rtg_wheel_save', 'rtg_wheel_nonce' ); ?>
        <input type="hidden" name="rtg_wheel_save" value="1">
        <input type="hidden" name="editing_id" value="<?php echo esc_attr( $editing_id ); ?>">

        <div class="rtg-edit-grid">

            <div class="rtg-card">
                <div class="rtg-card-header">
                    <h2>Wheel and sizes</h2>
                </div>
                <div class="rtg-card-body">
                    <div class="rtg-field-row">
                        <div class="rtg-field-label-row">
                            <label class="rtg-field-label" for="wheel_name">Name <span class="rtg-badge-required">Required</span></label>
                        </div>
                        <p class="rtg-field-description">Shown next to its tire size in the wheel guide.</p>
                        <input type="text" id="wheel_name" name="wheel_name" value="<?php echo esc_attr( $v['name'] ); ?>" required placeholder='e.g. 20" All-Terrain / Dark'>
                    </div>
                    <div class="rtg-field-row">
                        <div class="rtg-field-label-row">
                            <label class="rtg-field-label" for="stock_size">Stock size <span class="rtg-badge-required">Required</span></label>
                        </div>
                        <p class="rtg-field-description">The factory-default tire size for this wheel. For a third-party wheel, the size it is usually run with.</p>
                        <?php
                        $stock_size_options = $dd_sizes;
                        if ( ! empty( $v['stock_size'] ) && ! in_array( $v['stock_size'], $stock_size_options, true ) ) {
                            $stock_size_options[] = $v['stock_size'];
                        }
                        ?>
                        <select id="stock_size" name="stock_size" required>
                            <option value="">Select...</option>
                            <?php foreach ( $stock_size_options as $opt ) : ?>
                                <option value="<?php echo esc_attr( $opt ); ?>" <?php selected( $v['stock_size'], $opt ); ?>><?php echo esc_html( $opt ); ?></option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                    <div class="rtg-field-row">
                        <div class="rtg-field-label-row">
                            <label class="rtg-field-label" for="rear_size">Rear size</label>
                        </div>
                        <p class="rtg-field-description">Only for a staggered wheel, where the rear tires are a different size. Stock size is then the front.</p>
                        <?php
                        $rear_size_options = $dd_sizes;
                        if ( '' !== $v['alt_sizes'] && ! in_array( $v['alt_sizes'], $rear_size_options, true ) ) {
                            $rear_size_options[] = $v['alt_sizes'];
                        }
                        ?>
                        <select id="rear_size" name="rear_size">
                            <option value="">Same as front</option>
                            <?php foreach ( $rear_size_options as $opt ) : ?>
                                <option value="<?php echo esc_attr( $opt ); ?>" <?php selected( $v['alt_sizes'], $opt ); ?>><?php echo esc_html( $opt ); ?></option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                    <div class="rtg-field-row">
                        <div class="rtg-field-label-row">
                            <label class="rtg-field-label" for="sort_order">Order</label>
                        </div>
                        <p class="rtg-field-description">When wheels share a tire size, the lowest number is listed first.</p>
                        <input type="number" id="sort_order" name="sort_order" value="<?php echo esc_attr( $v['sort_order'] ); ?>" min="0" class="rtg-input-small">
                    </div>
                </div>
            </div>

            <div class="rtg-card">
                <div class="rtg-card-header">
                    <h2>Fit</h2>
                </div>
                <div class="rtg-card-body">
                    <div class="rtg-field-row">
                        <div class="rtg-field-label-row">
                            <label class="rtg-field-label">Vehicles</label>
                        </div>
                        <p class="rtg-field-description">The Rivians this wheel fits.</p>
                        <div class="rtg-choice-list is-inline">
                            <?php foreach ( $vehicle_options as $vehicle ) : ?>
                                <label class="rtg-checkbox-label">
                                    <input type="checkbox" name="vehicles[]" value="<?php echo esc_attr( $vehicle ); ?>" <?php checked( in_array( $vehicle, $selected_vehicles, true ) ); ?>>
                                    <?php echo esc_html( $vehicle ); ?>
                                </label>
                            <?php endforeach; ?>
                        </div>
                    </div>
                    <div class="rtg-field-row">
                        <div class="rtg-field-label-row">
                            <label class="rtg-field-label">Source</label>
                        </div>
                        <p class="rtg-field-description">Third-party wheels are shown to shoppers with a "3rd-party wheels" label and never counted as a factory size. A size a factory wheel also lists stays a factory size.</p>
                        <div class="rtg-segmented" role="radiogroup" aria-label="Wheel source">
                            <label class="rtg-segmented-option">
                                <input type="radio" name="wheel_source" value="<?php echo esc_attr( RTG_Database::WHEEL_SOURCE_OEM ); ?>" <?php checked( ! $is_third_party ); ?>>
                                <span>Rivian factory</span>
                            </label>
                            <label class="rtg-segmented-option">
                                <input type="radio" name="wheel_source" value="<?php echo esc_attr( RTG_Database::WHEEL_SOURCE_THIRD_PARTY ); ?>" <?php checked( $is_third_party ); ?>>
                                <span>Third-party</span>
                            </label>
                        </div>
                    </div>
                    <div class="rtg-field-row">
                        <div class="rtg-field-label-row">
                            <label class="rtg-field-label" for="fitment_note">Fitment note</label>
                        </div>
                        <p class="rtg-field-description">One or two sentences, third-party wheels only. Shown under the tire page's third-party notice, in the card's info tooltip, and next to the size in the wheel guide. For example: "Needs an 8.5-inch or wider wheel around ET35. Some owners report light rubbing at full lock."</p>
                        <textarea id="fitment_note" name="fitment_note" rows="2" maxlength="255" class="rtg-input-wide"><?php echo esc_textarea( $v['fitment_note'] ); ?></textarea>
                    </div>
                </div>
            </div>

        </div>

        <div class="rtg-footer-actions is-sticky">
            <button type="submit" class="rtg-btn rtg-btn-primary"><?php echo $is_edit ? 'Save changes' : 'Add wheel'; ?></button>
            <a href="<?php echo esc_url( admin_url( 'admin.php?page=rtg-wheels' ) ); ?>" class="rtg-btn rtg-btn-secondary">Cancel</a>
            <span class="rtg-footer-end">
                <span class="rtg-unsaved">Unsaved changes</span>
                <?php if ( $is_edit ) : ?>
                    <a href="<?php echo esc_url( wp_nonce_url( admin_url( 'admin.php?page=rtg-wheels&action=delete_wheel&wheel_id=' . $editing_id ), 'rtg_delete_wheel_' . $editing_id ) ); ?>" class="rtg-btn rtg-btn-danger-quiet" onclick="return confirm('Delete this wheel? Its sizes stop being offered for the vehicles it fits.');">Delete wheel</a>
                <?php endif; ?>
            </span>
        </div>
    </form>
</div>
