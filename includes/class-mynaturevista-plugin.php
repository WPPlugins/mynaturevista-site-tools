<?php
/**
 * The plugin's core: what the site shows (shortcode and block) and what the
 * site knows about the connected account (its widgets and the site's key).
 *
 * myNaturevista is published as several plugins, one per family of widgets.
 * They share this core: whichever loads first defines these classes, and
 * every one of them registers its own family here. A site with two of them
 * has one connection, one settings page, one shortcode and one block.
 *
 * @package MyNaturevista
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

if ( ! class_exists( 'MyNaturevista_Plugin' ) ) {

	/**
	 * Listings registry, shortcode, block and the editor's REST routes.
	 */
	class MyNaturevista_Plugin {

		const OPTION_WIDGETS   = 'mynaturevista_widgets';
		const OPTION_SITE      = 'mynaturevista_site';
		const TRANSIENT_STATUS = 'mynaturevista_status';

		/**
		 * The installed listings: slug => { slug, name, first, widgets: id => name, file, version }.
		 *
		 * @var array
		 */
		private static $listings = array();

		/**
		 * Whether the hooks are in place.
		 *
		 * @var bool
		 */
		private static $booted = false;

		/**
		 * Whether a widget that needs the loader was printed on this page.
		 *
		 * @var bool
		 */
		private static $needs_loader = false;

		/**
		 * Called by each installed plugin with its family of widgets.
		 *
		 * @param array $listing The listing.
		 */
		public static function register_listing( $listing ) {
			self::$listings[ $listing['slug'] ] = $listing;
			if ( ! self::$booted ) {
				self::$booted = true;
				add_action( 'init', array( __CLASS__, 'init' ) );
				add_action( 'rest_api_init', array( __CLASS__, 'register_rest_routes' ) );
				add_action( 'wp_footer', array( __CLASS__, 'print_loader' ), 5 );
				if ( is_admin() ) {
					MyNaturevista_Admin::boot();
				}
			}
		}

		/**
		 * The installed listings.
		 *
		 * @return array
		 */
		public static function listings() {
			return self::$listings;
		}

		/**
		 * The listing whose files serve the shared parts (block, styles).
		 *
		 * @return array
		 */
		public static function primary() {
			return reset( self::$listings );
		}

		/**
		 * Every widget the installed listings offer: id => name.
		 *
		 * @return array
		 */
		public static function offered_widgets() {
			$offered = array();
			foreach ( self::$listings as $listing ) {
				$offered += $listing['widgets'];
			}
			return $offered;
		}

		/**
		 * Shortcode and block.
		 */
		public static function init() {
			add_shortcode( 'mynaturevista', array( __CLASS__, 'render_shortcode' ) );

			$primary = self::primary();
			register_block_type(
				dirname( $primary['file'] ) . '/blocks/widget',
				array( 'render_callback' => array( __CLASS__, 'render_block' ) )
			);
		}

		// ─── The account's widgets, as this site remembers them ────────────

		/**
		 * The account's widgets on this site: id => { widget_id, name, widget_name, api_key }.
		 *
		 * @return array
		 */
		public static function widgets() {
			$widgets = get_option( self::OPTION_WIDGETS, array() );
			return is_array( $widgets ) ? $widgets : array();
		}

		/**
		 * What connecting told us about this site: api_key, api_key_id, domain, test_mode.
		 *
		 * @return array
		 */
		public static function site() {
			$site = get_option( self::OPTION_SITE, array() );
			return is_array( $site ) ? $site : array();
		}

		/**
		 * Links this site to the account and remembers its key. With
		 * $first_widget true, each installed listing adds its first widget
		 * when the site has none of that kind.
		 *
		 * @param bool $first_widget Add the listings' first widgets.
		 * @return array|WP_Error What the service answered for the last listing.
		 */
		public static function connect_site( $first_widget = false ) {
			$answer = null;
			foreach ( self::$listings as $listing ) {
				$body = array(
					'platform' => 'wordpress',
					'site_url' => home_url(),
					'listing'  => $listing['slug'],
				);
				if ( $first_widget ) {
					// The listing's own first widget, when the site has none of that kind.
					$body['first_widget'] = true;
				}
				$answer = MyNaturevista_API::request( 'POST', '/api/integrations/connect', $body );
				if ( is_wp_error( $answer ) ) {
					return $answer;
				}
			}

			update_option(
				self::OPTION_SITE,
				array(
					'api_key'    => sanitize_text_field( $answer['api_key'] ),
					'api_key_id' => (int) $answer['api_key_id'],
					'domain'     => isset( $answer['domain'] ) ? sanitize_text_field( $answer['domain'] ) : '',
					'test_mode'  => ! empty( $answer['test_mode'] ),
				),
				false
			);
			self::refresh_widgets();
			delete_transient( self::TRANSIENT_STATUS );
			return $answer;
		}

		/**
		 * Reads the account's widgets again and keeps those of this site.
		 *
		 * @return array|WP_Error The widgets.
		 */
		public static function refresh_widgets() {
			$answer = MyNaturevista_API::request( 'GET', '/api/widgets/instances' );
			if ( is_wp_error( $answer ) ) {
				return $answer;
			}

			$site    = self::site();
			$widgets = array();
			foreach ( isset( $answer['instances'] ) ? $answer['instances'] : array() as $instance ) {
				// Widgets of the account's other domains do not render here.
				if ( empty( $site['api_key_id'] ) || (int) $instance['api_key_id'] !== (int) $site['api_key_id'] ) {
					continue;
				}
				$widgets[ (int) $instance['id'] ] = array(
					'widget_id'   => sanitize_key( $instance['widget_id'] ),
					'name'        => sanitize_text_field( isset( $instance['instance_name'] ) ? $instance['instance_name'] : '' ),
					'widget_name' => sanitize_text_field( isset( $instance['widget_name'] ) ? $instance['widget_name'] : '' ),
					'api_key'     => sanitize_text_field( $instance['api_key'] ),
					'hidden'      => empty( $instance['is_enabled'] ),
				);
			}
			update_option( self::OPTION_WIDGETS, $widgets, false );
			return $widgets;
		}

		/**
		 * The account's plan, usage and notices, kept for a few minutes.
		 *
		 * @param bool $fresh Ask the service now.
		 * @return array|WP_Error
		 */
		public static function status( $fresh = false ) {
			$status = $fresh ? false : get_transient( self::TRANSIENT_STATUS );
			if ( false === $status ) {
				$status = MyNaturevista_API::request(
					'GET',
					'/api/integrations/status?platform=wordpress&site_url=' . rawurlencode( home_url() )
				);
				if ( ! is_wp_error( $status ) ) {
					set_transient( self::TRANSIENT_STATUS, $status, 5 * MINUTE_IN_SECONDS );
				}
			}
			return $status;
		}

		// ─── What the site shows ───────────────────────────────────────────

		/**
		 * The HTML of one widget. The same for the shortcode and the block.
		 *
		 * @param int    $instance_id The widget.
		 * @param string $height      Minimum height in pixels, or ''.
		 * @return string
		 */
		public static function render_widget( $instance_id, $height = '' ) {
			$widgets     = self::widgets();
			$instance_id = absint( $instance_id );

			if ( empty( $widgets[ $instance_id ] ) ) {
				// Visitors see nothing; whoever can fix it sees why.
				if ( ! current_user_can( 'manage_options' ) ) {
					return '';
				}
				$message = MyNaturevista_API::is_connected()
					? __( 'This myNaturevista widget is not in your account any more. Choose another one in the block settings, or refresh the list in myNaturevista → Widgets.', 'mynaturevista-site-tools' )
					: __( 'Connect your myNaturevista account to show this widget.', 'mynaturevista-site-tools' );
				return '<p class="mynaturevista-notice"><a href="' . esc_url( admin_url( 'admin.php?page=mynaturevista' ) ) . '">' . esc_html( $message ) . '</a></p>';
			}

			$widget             = $widgets[ $instance_id ];
			self::$needs_loader = true;

			// Nature Explorer opens over the page from a button of its own.
			if ( 'nature' === $widget['widget_id'] ) {
				return sprintf(
					'<menv-widget widget="nature" key="%s"></menv-widget>',
					esc_attr( $widget['api_key'] )
				);
			}

			return sprintf(
				'<div data-menv-widget="%s" data-menv-key="%s" data-menv-instance="%d"%s></div>',
				esc_attr( $widget['widget_id'] ),
				esc_attr( $widget['api_key'] ),
				$instance_id,
				absint( $height ) ? ' data-menv-height="' . absint( $height ) . '"' : ''
			);
		}

		/**
		 * [mynaturevista id="123" height="400"]
		 *
		 * @param array|string $atts Shortcode attributes.
		 * @return string
		 */
		public static function render_shortcode( $atts ) {
			$atts = shortcode_atts(
				array(
					'id'     => '',
					'height' => '',
				),
				$atts,
				'mynaturevista'
			);
			return self::render_widget( $atts['id'], $atts['height'] );
		}

		/**
		 * The block on the public page.
		 *
		 * @param array $attributes Block attributes.
		 * @return string
		 */
		public static function render_block( $attributes ) {
			$id = isset( $attributes['instanceId'] ) ? $attributes['instanceId'] : 0;
			if ( ! $id ) {
				return '';
			}
			$html = self::render_widget( $id, isset( $attributes['height'] ) ? $attributes['height'] : '' );
			return '' === $html ? '' : '<div ' . get_block_wrapper_attributes() . '>' . $html . '</div>';
		}

		/**
		 * The service's loader, once, and only on pages that show a widget.
		 * It comes from the service because it changes with the service, not
		 * with this plugin's version.
		 */
		public static function print_loader() {
			if ( ! self::$needs_loader ) {
				return;
			}
			// No version: the file belongs to the service and changes when the service does.
			wp_enqueue_script( 'mynaturevista-loader', MyNaturevista_API::base() . '/w.js', array(), null, true ); // phpcs:ignore WordPress.WP.EnqueuedResourceParameters.MissingVersion
		}

		// ─── For the block editor ──────────────────────────────────────────

		/**
		 * Routes the editor calls, so the account's token never reaches the browser.
		 */
		public static function register_rest_routes() {
			register_rest_route(
				'mynaturevista/v1',
				'/widgets',
				array(
					'methods'             => 'GET',
					'permission_callback' => array( __CLASS__, 'can_edit' ),
					'callback'            => array( __CLASS__, 'rest_widgets' ),
				)
			);
			register_rest_route(
				'mynaturevista/v1',
				'/preview/(?P<id>\d+)',
				array(
					'methods'             => 'GET',
					'permission_callback' => array( __CLASS__, 'can_edit' ),
					'callback'            => array( __CLASS__, 'rest_preview' ),
				)
			);
		}

		/**
		 * Whoever can write posts can place widgets in them.
		 *
		 * @return bool
		 */
		public static function can_edit() {
			return current_user_can( 'edit_posts' );
		}

		/**
		 * The widgets to choose from in the block.
		 *
		 * @param WP_REST_Request $request The request.
		 * @return WP_REST_Response
		 */
		public static function rest_widgets( $request ) {
			if ( $request->get_param( 'refresh' ) && MyNaturevista_API::is_connected() ) {
				self::refresh_widgets();
			}
			$list = array();
			foreach ( self::widgets() as $id => $widget ) {
				$list[] = array(
					'id'     => $id,
					'label'  => ( $widget['name'] ? $widget['name'] : $widget['widget_name'] ) . ( $widget['hidden'] ? ' — ' . __( 'hidden', 'mynaturevista-site-tools' ) : '' ),
					'widget' => $widget['widget_id'],
				);
			}
			return rest_ensure_response(
				array(
					'connected'   => MyNaturevista_API::is_connected(),
					'widgets'     => $list,
					'settingsUrl' => admin_url( 'admin.php?page=mynaturevista' ),
				)
			);
		}

		/**
		 * Where the editor shows a widget as it really is, without that
		 * counting as a view of the site.
		 *
		 * @param WP_REST_Request $request The request.
		 * @return WP_REST_Response|WP_Error
		 */
		public static function rest_preview( $request ) {
			$id      = absint( $request['id'] );
			$widgets = self::widgets();
			if ( empty( $widgets[ $id ] ) ) {
				return new WP_Error( 'mynaturevista_unknown_widget', __( 'That widget is not in your account.', 'mynaturevista-site-tools' ), array( 'status' => 404 ) );
			}
			$widget = $widgets[ $id ];
			if ( 'nature' === $widget['widget_id'] ) {
				return rest_ensure_response( array( 'url' => '' ) );
			}

			$answer = MyNaturevista_API::request( 'GET', '/api/widgets/instances/' . $id . '/preview' );
			if ( is_wp_error( $answer ) ) {
				return new WP_Error( $answer->get_error_code(), $answer->get_error_message(), array( 'status' => 502 ) );
			}

			return rest_ensure_response(
				array(
					'url' => add_query_arg(
						array(
							'apikey'   => rawurlencode( $widget['api_key'] ),
							'instance' => $id,
							'preview'  => rawurlencode( $answer['preview_token'] ),
						),
						MyNaturevista_API::base() . '/w/' . rawurlencode( $widget['widget_id'] )
					),
				)
			);
		}
	}
}
