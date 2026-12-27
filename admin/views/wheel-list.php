<?php
if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

$message = isset( $_GET['message'] ) ? sanitize_text_field( $_GET['message'] ) : '';
$notices = array(
    'added'   => array( 'success', 'Wheel added successfully.' ),
    'updated' => array( 'success', 'Wheel updated successfully.' ),
    'deleted' => array( 'success', 'Wheel deleted successfully.' ),
    'error'   => array( 'error', 'An error occurred.' ),
);

$groups = RTG_Database::group_wheels_by_vehicle( RTG_Database::get_all_wheels() );
$add_url = admin_url( 'admin.php?page=rtg-wheel-edit' );
$kinds   = array( 'factory' => 'Factory wheels', 'aftermarket' => 'Aftermarket setups' );
?>

<div class="rtg-wrap">

    <?php if ( $message && isset( $notices[ $message ] ) ) : ?>
        <div class="rtg-notice rtg-notice-<?php echo esc_attr( $notices[ $message ][0] ); ?>">
            <span><?php echo esc_html( $notices[ $message ][1] ); ?></span>
            <button type="button" class="rtg-notice-dismiss" aria-label="Dismiss">&times;</button>
        </div>
    <?php endif; ?>

    <div class="rtg-page-header">
        <div class="rtg-page-heading">
            <h1 class="rtg-page-title">Wheels</h1>
            <p class="rtg-page-subtitle">The tire sizes each Rivian takes. The size menu, wheel guide, fitment checks and Tire Discovery all read this list.</p>
        </div>
        <div class="rtg-page-actions">
            <a href="<?php echo esc_url( $add_url ); ?>" class="rtg-btn rtg-btn-primary">
                <span class="dashicons dashicons-plus-alt2"></span> Add wheel
            </a>
        </div>
    </div>

    <?php if ( ! $groups ) : ?>
        <div class="rtg-card">
            <div class="rtg-empty-state is-compact">
                <h2>No wheels yet</h2>
                <p>Without a wheel the guide has no sizes to offer.</p>
                <a href="<?php echo esc_url( $add_url ); ?>" class="rtg-btn rtg-btn-secondary">Add the first wheel</a>
            </div>
        </div>
    <?php endif; ?>

    <?php foreach ( $groups as $group ) : ?>
        <div class="rtg-card">
            <div class="rtg-card-header">
                <h2><?php echo esc_html( $group['label'] ); ?></h2>
            </div>
            <div class="rtg-table-wrapper">
                <table class="rtg-table rtg-wheel-table">
                    <thead>
                        <tr>
                            <th scope="col" class="column-size">Tire size</th>
                            <th scope="col">Wheel</th>
                            <th scope="col" class="column-actions"><span class="screen-reader-text">Actions</span></th>
                        </tr>
                    </thead>
                    <?php
                    foreach ( $kinds as $kind => $kind_label ) :
                        if ( ! $group[ $kind ] ) {
                            continue;
                        }
                        ?>
                        <tbody>
                            <tr class="rtg-row-group">
                                <th scope="rowgroup" colspan="3"><?php echo esc_html( $kind_label ); ?></th>
                            </tr>
                            <?php
                            foreach ( $group[ $kind ] as $wheel ) :
                                $edit_url   = admin_url( 'admin.php?page=rtg-wheel-edit&id=' . $wheel['id'] );
                                $delete_url = wp_nonce_url( admin_url( 'admin.php?page=rtg-wheels&action=delete_wheel&wheel_id=' . $wheel['id'] ), 'rtg_delete_wheel_' . $wheel['id'] );
                                $alts       = array_filter( array_map( 'trim', explode( ',', $wheel['alt_sizes'] ) ) );
                                $note       = 'aftermarket' === $kind ? trim( (string) $wheel['fitment_note'] ) : '';
                                ?>
                                <tr>
                                    <td class="column-size">
                                        <span class="rtg-mono"><?php echo esc_html( $wheel['stock_size'] ); ?></span>
                                        <?php if ( $alts ) : ?>
                                            <span class="rtg-row-meta">Also <span class="rtg-mono"><?php echo esc_html( implode( ', ', $alts ) ); ?></span></span>
                                        <?php endif; ?>
                                    </td>
                                    <td>
                                        <a href="<?php echo esc_url( $edit_url ); ?>" class="rtg-row-title"><?php echo esc_html( $wheel['name'] ); ?></a>
                                        <?php if ( '' !== $wheel['only'] ) : ?>
                                            <span class="rtg-row-meta"><?php echo esc_html( $wheel['only'] ); ?></span>
                                        <?php endif; ?>
                                        <?php if ( '' !== $note ) : ?>
                                            <span class="rtg-row-note"><?php echo esc_html( $note ); ?></span>
                                        <?php endif; ?>
                                    </td>
                                    <td class="column-actions is-right">
                                        <span class="rtg-row-links">
                                            <a href="<?php echo esc_url( $edit_url ); ?>" aria-label="<?php echo esc_attr( 'Edit ' . $wheel['name'] . ', ' . $wheel['stock_size'] ); ?>">Edit</a>
                                            <a href="<?php echo esc_url( $delete_url ); ?>" class="is-delete" aria-label="<?php echo esc_attr( 'Delete ' . $wheel['name'] . ', ' . $wheel['stock_size'] ); ?>" onclick="return confirm('Delete this wheel? Its sizes stop being offered for the vehicles it fits.');">Delete</a>
                                        </span>
                                    </td>
                                </tr>
                            <?php endforeach; ?>
                        </tbody>
                    <?php endforeach; ?>
                </table>
            </div>
        </div>
    <?php endforeach; ?>
</div>
