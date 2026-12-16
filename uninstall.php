<?php
defined( 'WP_UNINSTALL_PLUGIN' ) || exit;

// Settings (including the API key) are removed. Saved translations stay in post meta so reinstalling loses nothing.
foreach ( array( 'hlt_locales', 'hlt_api_url', 'hlt_api_key', 'hlt_model' ) as $option ) {
	delete_option( $option );
}