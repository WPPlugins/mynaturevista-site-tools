<?php
/**
 * Talks to the myNaturevista service: the account connection (OAuth with
 * PKCE, or a pasted access token) and the calls made with it.
 *
 * Nothing here runs until the site's administrator connects an account: a
 * plugin that was only activated contacts no server.
 *
 * @package MyNaturevista
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

if ( ! class_exists( 'MyNaturevista_API' ) ) {

	/**
	 * The service's API and the credentials kept for it.
	 */
	class MyNaturevista_API {

		const OPTION_AUTH   = 'mynaturevista_auth';
		const OPTION_CLIENT = 'mynaturevista_oauth_client';
		const TRANSIENT_FLOW = 'mynaturevista_oauth_flow_';

		/**
		 * The service's address. MYNATUREVISTA_API_BASE in wp-config.php
		 * points a development site at a local server.
		 *
		 * @return string
		 */
		public static function base() {
			$base = defined( 'MYNATUREVISTA_API_BASE' ) ? MYNATUREVISTA_API_BASE : 'https://mynaturevista.com';
			return untrailingslashit( $base );
		}

		/**
		 * Where the browser comes back to after signing in.
		 *
		 * @return string
		 */
		public static function redirect_uri() {
			return admin_url( 'admin.php?page=mynaturevista' );
		}

		/**
		 * The stored credentials: access_token, refresh_token, expires (time),
		 * and method ('oauth' or 'token').
		 *
		 * @return array
		 */
		public static function auth() {
			$auth = get_option( self::OPTION_AUTH, array() );
			return is_array( $auth ) ? $auth : array();
		}

		/**
		 * Whether an account is connected.
		 *
		 * @return bool
		 */
		public static function is_connected() {
			$auth = self::auth();
			return ! empty( $auth['access_token'] );
		}

		/**
		 * Forgets the account on this site.
		 */
		public static function forget() {
			delete_option( self::OPTION_AUTH );
			delete_option( MyNaturevista_Plugin::OPTION_WIDGETS );
			delete_option( MyNaturevista_Plugin::OPTION_SITE );
			delete_transient( MyNaturevista_Plugin::TRANSIENT_STATUS );
		}

		/**
		 * One HTTP request to the service.
		 *
		 * @param string     $method  HTTP method.
		 * @param string     $path    Path, starting with a slash.
		 * @param array|null $body    JSON body, or form fields when $form is true.
		 * @param array      $headers Extra headers.
		 * @param bool       $form    Send the body as a form.
		 * @return array|WP_Error { status, data }
		 */
		private static function http( $method, $path, $body = null, $headers = array(), $form = false ) {
			$args = array(
				'method'  => $method,
				'timeout' => 15,
				'headers' => array_merge( array( 'Accept' => 'application/json' ), $headers ),
			);
			if ( null !== $body ) {
				if ( $form ) {
					$args['body'] = $body;
				} else {
					$args['headers']['Content-Type'] = 'application/json';
					$args['body']                    = wp_json_encode( $body );
				}
			}

			$response = wp_remote_request( self::base() . $path, $args );
			if ( is_wp_error( $response ) ) {
				return new WP_Error(
					'mynaturevista_unreachable',
					__( 'Could not reach myNaturevista. Check that your server can make outgoing connections and try again.', 'mynaturevista-site-tools' )
				);
			}

			$data = json_decode( wp_remote_retrieve_body( $response ), true );
			return array(
				'status' => (int) wp_remote_retrieve_response_code( $response ),
				'data'   => is_array( $data ) ? $data : array(),
			);
		}

		/**
		 * The message of a failed call, in the service's own words when it gave any.
		 *
		 * @param array $result Result of http().
		 * @return WP_Error
		 */
		private static function error_from( $result ) {
			$data    = $result['data'];
			$message = '';
			foreach ( array( 'message', 'error_description', 'error' ) as $key ) {
				if ( ! empty( $data[ $key ] ) && is_string( $data[ $key ] ) ) {
					$message = $data[ $key ];
					break;
				}
			}
			if ( '' === $message ) {
				/* translators: %d: HTTP status code. */
				$message = sprintf( __( 'myNaturevista answered with an error (%d).', 'mynaturevista-site-tools' ), $result['status'] );
			}
			$code = ! empty( $data['code'] ) && is_string( $data['code'] ) ? $data['code'] : 'mynaturevista_error';
			return new WP_Error( sanitize_key( $code ), $message, array( 'status' => $result['status'], 'body' => $data ) );
		}

		// ─── Connecting ────────────────────────────────────────────────────

		/**
		 * This site as an OAuth client of the service, registered on first use.
		 *
		 * @return string|WP_Error The client id.
		 */
		private static function client_id() {
			$client = get_option( self::OPTION_CLIENT, array() );
			if ( ! empty( $client['client_id'] ) && isset( $client['redirect_uri'], $client['base'] )
				&& self::redirect_uri() === $client['redirect_uri'] && self::base() === $client['base'] ) {
				return $client['client_id'];
			}

			$result = self::http(
				'POST',
				'/register',
				array(
					/* translators: %s: site name. */
					'client_name'                => sprintf( 'WordPress — %s', wp_specialchars_decode( get_bloginfo( 'name' ), ENT_QUOTES ) ),
					'redirect_uris'              => array( self::redirect_uri() ),
					'token_endpoint_auth_method' => 'none',
					'grant_types'                => array( 'authorization_code', 'refresh_token' ),
					'response_types'             => array( 'code' ),
				)
			);
			if ( is_wp_error( $result ) ) {
				return $result;
			}
			if ( 201 !== $result['status'] || empty( $result['data']['client_id'] ) ) {
				return self::error_from( $result );
			}

			update_option(
				self::OPTION_CLIENT,
				array(
					'client_id'    => sanitize_text_field( $result['data']['client_id'] ),
					'redirect_uri' => self::redirect_uri(),
					'base'         => self::base(),
				),
				false
			);
			return $result['data']['client_id'];
		}

		/**
		 * URL-safe base64 without padding.
		 *
		 * @param string $bytes Raw bytes.
		 * @return string
		 */
		private static function base64url( $bytes ) {
			// phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode -- PKCE encoding, not obfuscation.
			return rtrim( strtr( base64_encode( $bytes ), '+/', '-_' ), '=' );
		}

		/**
		 * Where to send the administrator to sign in and allow the connection.
		 *
		 * @return string|WP_Error
		 */
		public static function authorize_url() {
			$client_id = self::client_id();
			if ( is_wp_error( $client_id ) ) {
				return $client_id;
			}

			$state    = wp_generate_password( 40, false );
			$verifier = self::base64url( random_bytes( 32 ) );
			set_transient(
				self::TRANSIENT_FLOW . $state,
				array(
					'verifier' => $verifier,
					'user'     => get_current_user_id(),
				),
				15 * MINUTE_IN_SECONDS
			);

			return add_query_arg(
				array(
					'response_type'         => 'code',
					'client_id'             => rawurlencode( $client_id ),
					'redirect_uri'          => rawurlencode( self::redirect_uri() ),
					'scope'                 => rawurlencode( 'widgets:read widgets:write' ),
					'state'                 => $state,
					'code_challenge'        => self::base64url( hash( 'sha256', $verifier, true ) ),
					'code_challenge_method' => 'S256',
					'resource'              => rawurlencode( self::base() . '/api' ),
					// The consent page names this site, and allowing links it.
					'site_url'              => rawurlencode( home_url() ),
					'platform'              => 'wordpress',
				),
				self::base() . '/authorize'
			);
		}

		/**
		 * Finishes the sign-in: trades the code the browser came back with.
		 *
		 * @param string $code  Authorization code.
		 * @param string $state State of the request it answers.
		 * @return true|WP_Error
		 */
		public static function finish_authorization( $code, $state ) {
			$flow = get_transient( self::TRANSIENT_FLOW . $state );
			delete_transient( self::TRANSIENT_FLOW . $state );
			if ( ! is_array( $flow ) || empty( $flow['verifier'] ) || get_current_user_id() !== (int) $flow['user'] ) {
				return new WP_Error( 'mynaturevista_state', __( 'That sign-in has expired. Please connect again.', 'mynaturevista-site-tools' ) );
			}

			$client = get_option( self::OPTION_CLIENT, array() );
			$result = self::http(
				'POST',
				'/token',
				array(
					'grant_type'    => 'authorization_code',
					'code'          => $code,
					'code_verifier' => $flow['verifier'],
					'client_id'     => isset( $client['client_id'] ) ? $client['client_id'] : '',
					'redirect_uri'  => self::redirect_uri(),
				),
				array(),
				true
			);
			if ( is_wp_error( $result ) ) {
				return $result;
			}
			if ( 200 !== $result['status'] || empty( $result['data']['access_token'] ) ) {
				return self::error_from( $result );
			}

			self::store_tokens( $result['data'] );
			return true;
		}

		/**
		 * Keeps the tokens of a token response.
		 *
		 * @param array $tokens Token response.
		 */
		private static function store_tokens( $tokens ) {
			update_option(
				self::OPTION_AUTH,
				array(
					'method'        => 'oauth',
					'access_token'  => sanitize_text_field( $tokens['access_token'] ),
					'refresh_token' => isset( $tokens['refresh_token'] ) ? sanitize_text_field( $tokens['refresh_token'] ) : '',
					'expires'       => time() + ( isset( $tokens['expires_in'] ) ? (int) $tokens['expires_in'] : 3600 ),
				),
				false
			);
		}

		/**
		 * Connects with an access token created in the myNaturevista dashboard,
		 * for sites where the sign-in redirect cannot be used.
		 *
		 * @param string $token Personal access token.
		 * @return true|WP_Error
		 */
		public static function connect_with_token( $token ) {
			$token = trim( $token );
			if ( ! preg_match( '/^mnv_pat_[\w-]{20,}$/', $token ) ) {
				return new WP_Error( 'mynaturevista_token', __( 'That does not look like a myNaturevista access token. It starts with "mnv_pat_".', 'mynaturevista-site-tools' ) );
			}
			$result = self::http( 'GET', '/api/integrations/status', null, array( 'Authorization' => 'Bearer ' . $token ) );
			if ( is_wp_error( $result ) ) {
				return $result;
			}
			if ( 200 !== $result['status'] ) {
				return 401 === $result['status']
					? new WP_Error( 'mynaturevista_token', __( 'myNaturevista did not accept that access token. It may have expired or been revoked.', 'mynaturevista-site-tools' ) )
					: self::error_from( $result );
			}
			update_option(
				self::OPTION_AUTH,
				array(
					'method'       => 'token',
					'access_token' => $token,
				),
				false
			);
			return true;
		}

		/**
		 * A token that works now: the stored one, renewed first when it is about to expire.
		 *
		 * @param bool $force_refresh Renew even if the stored token looks valid.
		 * @return string|WP_Error
		 */
		private static function access_token( $force_refresh = false ) {
			$auth = self::auth();
			if ( empty( $auth['access_token'] ) ) {
				return new WP_Error( 'mynaturevista_not_connected', __( 'Connect your myNaturevista account first.', 'mynaturevista-site-tools' ) );
			}
			if ( 'oauth' !== $auth['method'] ) {
				return $auth['access_token'];
			}
			if ( ! $force_refresh && $auth['expires'] > time() + 60 ) {
				return $auth['access_token'];
			}
			if ( empty( $auth['refresh_token'] ) ) {
				return new WP_Error( 'mynaturevista_reconnect', __( 'The connection to myNaturevista has expired. Please connect again.', 'mynaturevista-site-tools' ) );
			}

			$client = get_option( self::OPTION_CLIENT, array() );
			$result = self::http(
				'POST',
				'/token',
				array(
					'grant_type'    => 'refresh_token',
					'refresh_token' => $auth['refresh_token'],
					'client_id'     => isset( $client['client_id'] ) ? $client['client_id'] : '',
				),
				array(),
				true
			);
			if ( is_wp_error( $result ) ) {
				return $result;
			}
			if ( 200 !== $result['status'] || empty( $result['data']['access_token'] ) ) {
				// Another request may have renewed it a moment ago: use what is stored now.
				wp_cache_delete( self::OPTION_AUTH, 'options' );
				$latest = self::auth();
				if ( ! empty( $latest['access_token'] ) && $latest['access_token'] !== $auth['access_token'] ) {
					return $latest['access_token'];
				}
				return new WP_Error( 'mynaturevista_reconnect', __( 'The connection to myNaturevista has expired or was removed. Please connect again.', 'mynaturevista-site-tools' ) );
			}

			self::store_tokens( $result['data'] );
			return $result['data']['access_token'];
		}

		// ─── Calls ─────────────────────────────────────────────────────────

		/**
		 * A call to the service with the connected account.
		 *
		 * @param string     $method HTTP method.
		 * @param string     $path   Path under the service's address.
		 * @param array|null $body   JSON body.
		 * @return array|WP_Error The decoded answer.
		 */
		public static function request( $method, $path, $body = null ) {
			$token = self::access_token();
			if ( is_wp_error( $token ) ) {
				return $token;
			}

			$headers = array(
				'Authorization'   => 'Bearer ' . $token,
				'X-Menv-Platform' => 'wordpress',
			);
			$result  = self::http( $method, $path, $body, $headers );
			if ( is_wp_error( $result ) ) {
				return $result;
			}

			// The token may have been renewed elsewhere, or expired early: once more with a fresh one.
			if ( 401 === $result['status'] ) {
				$token = self::access_token( true );
				if ( is_wp_error( $token ) ) {
					return $token;
				}
				$headers['Authorization'] = 'Bearer ' . $token;
				$result                   = self::http( $method, $path, $body, $headers );
				if ( is_wp_error( $result ) ) {
					return $result;
				}
				if ( 401 === $result['status'] ) {
					return new WP_Error( 'mynaturevista_reconnect', __( 'The connection to myNaturevista has expired or was removed. Please connect again.', 'mynaturevista-site-tools' ) );
				}
			}

			if ( $result['status'] >= 400 ) {
				return self::error_from( $result );
			}
			return $result['data'];
		}
	}
}
