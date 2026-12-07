<?php
/**
 * @package Wakio
 */

defined( 'WP_UNINSTALL_PLUGIN' ) || exit;

$wakio_forget = static function () {
	delete_option( 'wakio_settings' );
	delete_option( 'wakio_last_failure' );
};

if ( ! is_multisite() ) {
	$wakio_forget();
	return;
}

foreach ( get_sites(
	array(
		'fields' => 'ids',
		'number' => 0,
	)
) as $wakio_site ) {
	switch_to_blog( $wakio_site );
	$wakio_forget();
	restore_current_blog();
}
