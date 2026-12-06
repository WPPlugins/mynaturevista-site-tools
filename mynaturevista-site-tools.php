<?php
/**
 * Plugin Name:       myNaturevista Site Tools – Countdown Timer, Banner & QR Code
 * Plugin URI:        https://mynaturevista.com/integrations/wordpress
 * Description:       A countdown timer, an announcement banner, buttons, a calculator, a QR code, Google Maps and PDF or file embeds.
 * Version:           1.0.1
 * Requires at least: 6.3
 * Requires PHP:      7.4
 * Author:            myNaturevista
 * Author URI:        https://mynaturevista.com
 * License:           GPLv2 or later
 * License URI:       https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain:       mynaturevista-site-tools
 *
 * @package MyNaturevista
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

// myNaturevista is published as several plugins, one per family of widgets,
// that share the same core: the first one loaded defines it (each class is
// guarded), and every one registers its own family below.
require_once __DIR__ . '/includes/class-mynaturevista-api.php';
require_once __DIR__ . '/includes/class-mynaturevista-plugin.php';
require_once __DIR__ . '/includes/class-mynaturevista-admin.php';

MyNaturevista_Plugin::register_listing(
	array(
		'slug'    => 'mynaturevista-site-tools',
		'file'    => __FILE__,
		'version' => '1.0.1',
		'first'   => 'countdown',
		'widgets' => array(
			'countdown' => 'Countdown Timer',
			'banner' => 'Banner',
			'button' => 'Button',
			'calculator' => 'Calculator',
			'qr-code' => 'QR Code',
			'google-maps' => 'Google Maps',
			'pdf-embed' => 'PDF Embed',
			'file-embed' => 'File Embed',
		),
	)
);
