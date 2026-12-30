<?php
/**
 * Core security hardening (login enumeration + REST restrictions).
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class EZM_Security {

	public static function init() {
		add_filter( 'wp_login_errors', array( __CLASS__, 'obscure_login_errors' ) );
		// Run last. Some plugins (WooCommerce Gift Cards, for one) hook this filter
		// without returning a value, which would erase an earlier block.
		add_filter( 'rest_pre_dispatch', array( __CLASS__, 'restrict_rest' ), PHP_INT_MAX, 3 );
	}

	/**
	 * Obscure only credential errors that enable username enumeration.
	 *
	 * @param mixed $errors Login errors.
	 * @return mixed
	 */
	public static function obscure_login_errors( $errors ) {
		if ( ! is_wp_error( $errors ) ) {
			return $errors;
		}

		$enumeration_codes = array(
			'incorrect_password',
			'invalid_username',
			'invalid_email',
		);

		$matched = array_intersect( $enumeration_codes, $errors->get_error_codes() );
		if ( empty( $matched ) ) {
			return $errors;
		}

		foreach ( $matched as $code ) {
			$errors->remove( $code );
		}

		$errors->add(
			'invalid_login',
			__( 'Invalid login credentials.', 'ezm-security-settings' )
		);

		return $errors;
	}

	/**
	 * Restrict sensitive REST endpoints.
	 *
	 * Checks the route WordPress resolved, not the raw URL, so different
	 * capitalization or URL encoding can't get around it. Also covers data
	 * embedded in other responses with _embed.
	 *
	 * @param mixed           $result  Existing response, or null.
	 * @param WP_REST_Server  $server  REST server.
	 * @param WP_REST_Request $request Request.
	 * @return mixed
	 */
	public static function restrict_rest( $result, $server, $request ) {
		if ( is_wp_error( $result ) ) {
			return $result;
		}

		// WordPress still matches a route with a line break on the end, so trim that too.
		$route = rtrim( strtolower( $request->get_route() ), "/ \t\n\r\0\x0B" );

		if ( self::route_matches( $route, '/wp/v2/users' ) ) {
			$allowed = current_user_can( 'manage_options' ) || self::is_own_user_route( $route );
		} elseif ( self::route_matches( $route, '/wp/v2/settings' ) ) {
			$allowed = current_user_can( 'manage_options' );
		} elseif ( self::route_matches( $route, '/wp/v2/media' ) && EZM_Settings::get( 'restrict_rest_media', 1 ) ) {
			// Anyone who can use the editor needs this. Don't check upload_files here:
			// LearnDash gives it to group leaders, who are usually customers.
			$allowed = current_user_can( 'edit_posts' );
		} else {
			return $result;
		}

		if ( $allowed ) {
			return $result;
		}

		return new WP_Error(
			'rest_forbidden',
			__( 'Access to this endpoint is restricted.', 'ezm-security-settings' ),
			array( 'status' => 403 )
		);
	}

	/**
	 * Whether a route is the given endpoint or something under it.
	 *
	 * @param string $route Normalized route.
	 * @param string $base  Endpoint base.
	 * @return bool
	 */
	private static function route_matches( $route, $base ) {
		return $route === $base || 0 === strpos( $route, $base . '/' );
	}

	/**
	 * Logged-in users can reach their own record. WordPress and WooCommerce
	 * admin screens use it to save personal preferences.
	 *
	 * @param string $route Normalized route.
	 * @return bool
	 */
	private static function is_own_user_route( $route ) {
		$user_id = get_current_user_id();
		if ( ! $user_id ) {
			return false;
		}
		return in_array( $route, array( '/wp/v2/users/me', '/wp/v2/users/' . $user_id ), true );
	}
}
