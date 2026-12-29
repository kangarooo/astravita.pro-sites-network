<?php
defined( 'WP_UNINSTALL_PLUGIN' ) || exit;
// Only the settings (with the API keys) go. The names table stays: it is the only
// list of the DNS records that still point to members' GitHub pages.
delete_site_option( 'avsn_settings' );
