<?php
defined( 'WP_UNINSTALL_PLUGIN' ) || exit;

// Only the setting is removed. Saved translations stay in post meta so reinstalling loses nothing.
delete_option( 'hlt_locales' );
