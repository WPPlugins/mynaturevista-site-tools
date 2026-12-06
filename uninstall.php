<?php
/**
 * Removes what the plugin kept on the site. The widgets themselves are in
 * the myNaturevista account and stay there.
 *
 * myNaturevista is published as several plugins that share one connection:
 * it is removed with the last of them.
 *
 * @package MyNaturevista
 */

if ( ! defined( 'WP_UNINSTALL_PLUGIN' ) ) {
	exit;
}

$mynaturevista_others = false;
foreach ( (array) get_option( 'active_plugins', array() ) as $mynaturevista_plugin ) {
	if ( WP_UNINSTALL_PLUGIN !== $mynaturevista_plugin && in_array( dirname( $mynaturevista_plugin ), array( 'mynaturevista', 'mynaturevista-chat-buttons', 'mynaturevista-social-proof', 'mynaturevista-galleries', 'mynaturevista-audio', 'mynaturevista-site-tools', 'mynaturevista-business-pages' ), true ) ) {
		$mynaturevista_others = true;
	}
}

if ( ! $mynaturevista_others ) {
	delete_option( 'mynaturevista_auth' );
	delete_option( 'mynaturevista_oauth_client' );
	delete_option( 'mynaturevista_widgets' );
	delete_option( 'mynaturevista_site' );
	delete_transient( 'mynaturevista_status' );
}
