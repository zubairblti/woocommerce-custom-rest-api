<?php
/**
 * Native REST API equivalent of the standalone WordPress/WooCommerce API.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class MGOIS_Custom_Rest_API {
	public static function register_routes() {
		$routes = array(
			'/users' => array(
				'methods'             => WP_REST_Server::READABLE,
				'callback'            => array( __CLASS__, 'users' ),
				'permission_callback' => array( __CLASS__, 'permission' ),
			),
			'/users/(?P<id>\d+)' => array(
				'methods'             => WP_REST_Server::READABLE,
				'callback'            => array( __CLASS__, 'user' ),
				'permission_callback' => array( __CLASS__, 'permission' ),
			),
			'/users/(?P<id>\d+)/meta' => array(
				'methods'             => WP_REST_Server::READABLE,
				'callback'            => array( __CLASS__, 'user_meta' ),
				'permission_callback' => array( __CLASS__, 'permission' ),
			),
			'/users/(?P<id>\d+)/payment-methods' => array(
				'methods'             => WP_REST_Server::READABLE,
				'callback'            => array( __CLASS__, 'payment_methods' ),
				'permission_callback' => array( __CLASS__, 'permission' ),
			),
			'/payment-methods' => array(
				'methods'             => WP_REST_Server::READABLE,
				'callback'            => array( __CLASS__, 'all_payment_methods' ),
				'permission_callback' => array( __CLASS__, 'permission' ),
			),
			'/users/(?P<id>\d+)/orders' => array(
				'methods'             => WP_REST_Server::READABLE,
				'callback'            => array( __CLASS__, 'user_orders' ),
				'permission_callback' => array( __CLASS__, 'permission' ),
			),
			'/users/(?P<id>\d+)/orders/(?P<order_id>\d+)' => array(
				'methods'             => WP_REST_Server::READABLE,
				'callback'            => array( __CLASS__, 'user_order' ),
				'permission_callback' => array( __CLASS__, 'permission' ),
			),
			'/orders' => array(
				'methods'             => WP_REST_Server::READABLE,
				'callback'            => array( __CLASS__, 'all_orders' ),
				'permission_callback' => array( __CLASS__, 'permission' ),
			),
			'/orders/(?P<order_id>\d+)' => array(
				'methods'             => WP_REST_Server::READABLE,
				'callback'            => array( __CLASS__, 'guest_order' ),
				'permission_callback' => array( __CLASS__, 'permission' ),
			),
		);

		foreach ( $routes as $route => $args ) {
			register_rest_route( 'custom/v1', $route, $args );
		}
	}

	public static function permission( WP_REST_Request $request ) {
		$config = self::config();
		if ( is_wp_error( $config ) ) {
			return $config;
		}

		$https = is_ssl()
			|| ( ! empty( $_SERVER['HTTPS'] ) && 'off' !== strtolower( (string) $_SERVER['HTTPS'] ) )
			|| 443 === (int) ( $_SERVER['SERVER_PORT'] ?? 0 );

		if ( 'production' === $config['environment'] && true !== $config['require_https'] ) {
			return self::error( 'server_error', 'Production API configuration must explicitly require HTTPS.', 500 );
		}

		if ( ! empty( $config['require_https'] ) && ! $https ) {
			return self::error( 'https_required', 'HTTPS is required.', 400 );
		}

		$key = trim( (string) $request->get_header( 'X-API-Key' ) );
		if ( '' === $key || 512 < strlen( $key ) ) {
			self::audit( 'auth_failure', array( 'code' => 'missing_api_key' ) );
			return self::error( 'missing_api_key', 'Authentication failed.', 401, array( 'hint' => 'Send a valid X-API-Key header.' ) );
		}

		if ( ! defined( 'CUSTOM_REST_API_KEY_HASH' ) || ! is_string( CUSTOM_REST_API_KEY_HASH ) || 64 !== strlen( CUSTOM_REST_API_KEY_HASH ) ) {
			return self::error( 'server_error', 'CUSTOM_REST_API_KEY_HASH is not configured correctly.', 500 );
		}

		$hash = hash( 'sha256', $key );
		if ( ! hash_equals( CUSTOM_REST_API_KEY_HASH, $hash ) ) {
			self::audit( 'auth_failure', array( 'code' => 'invalid_api_key' ) );
			return self::error( 'invalid_api_key', 'Authentication failed.', 401 );
		}

		$rate_limit = self::rate_limit( $config );
		if ( is_wp_error( $rate_limit ) ) {
			return $rate_limit;
		}
		self::audit(
			'request',
			array(
				'method' => $_SERVER['REQUEST_METHOD'] ?? '',
				'path'   => $_SERVER['REQUEST_URI'] ?? '',
				'ip'     => $_SERVER['REMOTE_ADDR'] ?? '',
			)
		);
		return true;
	}

	public static function users( WP_REST_Request $request ) {
		$sort     = (string) ( $request->get_param( 'sort' ) ?: 'ID' );
		$sorts    = array( 'ID', 'user_login', 'display_name', 'user_registered' );

		$args = array(
			'number'     => -1,
			'count_total' => false,
			'orderby'    => in_array( $sort, $sorts, true ) ? $sort : 'ID',
			'order'      => 'ASC' === strtoupper( (string) ( $request->get_param( 'order' ) ?: 'DESC' ) ) ? 'ASC' : 'DESC',
		);

		$search = sanitize_text_field( (string) $request->get_param( 'search' ) );
		$role   = sanitize_key( (string) $request->get_param( 'role' ) );
		if ( '' !== $search ) {
			$args['search'] = '*' . $search . '*';
		}
		if ( '' !== $role ) {
			$args['role'] = $role;
		}

		$query = new WP_User_Query( $args );
		$data  = array_map(
			function ( WP_User $user ) {
				return self::user_data( $user );
			},
			$query->get_results()
		);

		return new WP_REST_Response(
			array(
				'success' => true,
				'total'   => count( $data ),
				'data'    => $data,
			),
			200
		);
	}

	public static function user( WP_REST_Request $request ) {
		$user_id = self::id( $request->get_param( 'id' ), 'user' );
		if ( is_wp_error( $user_id ) ) {
			return $user_id;
		}

		$user = get_user_by( 'id', $user_id );
		if ( ! $user ) {
			return self::error( 'user_not_found', 'User not found.', 404 );
		}

		return new WP_REST_Response( self::user_data( get_userdata( $user->ID ) ), 200 );
	}

	public static function user_meta( WP_REST_Request $request ) {
		$user_id = self::id( $request->get_param( 'id' ), 'user' );
		if ( is_wp_error( $user_id ) ) {
			return $user_id;
		}
		if ( ! get_userdata( $user_id ) ) {
			return self::error( 'user_not_found', 'User not found.', 404 );
		}

		$data = array();
		foreach ( self::user_meta_keys() as $key ) {
			$key = sanitize_key( (string) $key );
			if ( '' !== $key && ! self::sensitive_meta( $key ) ) {
				$data[ $key ] = get_user_meta( $user_id, $key, true );
			}
		}

		return new WP_REST_Response( array( 'user_id' => $user_id, 'meta' => $data ), 200 );
	}

	public static function payment_methods( WP_REST_Request $request ) {
		$user_id = self::id( $request->get_param( 'id' ), 'user' );
		if ( is_wp_error( $user_id ) ) {
			return $user_id;
		}
		if ( ! class_exists( 'WC_Payment_Tokens' ) ) {
			return self::error( 'woocommerce_unavailable', 'WooCommerce is not available.', 503 );
		}
		if ( ! get_userdata( $user_id ) ) {
			return self::error( 'user_not_found', 'User not found.', 404 );
		}

		$stripe_customer_id = self::stripe_customer_id( $user_id );
		$methods            = array();
		foreach ( WC_Payment_Tokens::get_customer_tokens( $user_id ) as $token ) {
			$gateway_id = method_exists( $token, 'get_gateway_id' ) ? $token->get_gateway_id() : null;
			$provider_token = ( 'stripe' === $gateway_id && method_exists( $token, 'get_token' ) ) ? (string) $token->get_token() : '';
			$values = array(
				'token_id'      => method_exists( $token, 'get_id' ) ? (int) $token->get_id() : null,
				'gateway'       => $gateway_id,
				'type'          => method_exists( $token, 'get_type' ) ? $token->get_type() : null,
				'brand'         => method_exists( $token, 'get_card_type' ) ? $token->get_card_type() : null,
				'last4'         => method_exists( $token, 'get_last4' ) ? $token->get_last4() : null,
				'expiry_month'  => method_exists( $token, 'get_expiry_month' ) ? $token->get_expiry_month() : null,
				'expiry_year'   => method_exists( $token, 'get_expiry_year' ) ? $token->get_expiry_year() : null,
				'is_default'    => method_exists( $token, 'is_default' ) ? (bool) $token->is_default() : null,
				'stripe_payment_method_id' => ( 0 === strpos( $provider_token, 'pm_' ) ) ? $provider_token : null,
				'stripe_source_id'         => ( preg_match( '/^(src_|card_)/', $provider_token ) ) ? $provider_token : null,
			);
			$method = array();
			foreach ( $values as $key => $value ) {
				if ( null !== $value ) {
					$method[ $key ] = $value;
				}
			}
			$methods[] = $method;
		}

		return new WP_REST_Response(
			array(
				'success'         => true,
				'customer_id'        => $user_id,
				'stripe_customer_id' => $stripe_customer_id,
				'payment_methods'    => $methods,
			),
			200
		);
	}

	public static function all_payment_methods( WP_REST_Request $request ) {
		if ( ! class_exists( 'WC_Payment_Tokens' ) ) {
			return self::error( 'woocommerce_unavailable', 'WooCommerce is not available.', 503 );
		}

		$user_ids = get_users( array( 'fields' => 'ID', 'number' => -1 ) );
		$methods  = array();
		foreach ( $user_ids as $user_id ) {
			$tokens = WC_Payment_Tokens::get_customer_tokens( (int) $user_id );
			$stripe_customer_id = self::stripe_customer_id( (int) $user_id );
			foreach ( $tokens as $token ) {
				$gateway_id    = method_exists( $token, 'get_gateway_id' ) ? $token->get_gateway_id() : null;
				$provider_token = ( 'stripe' === $gateway_id && method_exists( $token, 'get_token' ) ) ? (string) $token->get_token() : '';
				$method = array(
					'token_id'     => method_exists( $token, 'get_id' ) ? (int) $token->get_id() : null,
					'user_id'      => (int) $user_id,
					'stripe_customer_id' => $stripe_customer_id,
					'gateway'      => $gateway_id,
					'type'         => method_exists( $token, 'get_type' ) ? $token->get_type() : null,
					'brand'        => method_exists( $token, 'get_card_type' ) ? $token->get_card_type() : null,
					'last4'        => method_exists( $token, 'get_last4' ) ? $token->get_last4() : null,
					'expiry_month' => method_exists( $token, 'get_expiry_month' ) ? $token->get_expiry_month() : null,
					'expiry_year'  => method_exists( $token, 'get_expiry_year' ) ? $token->get_expiry_year() : null,
					'is_default'   => method_exists( $token, 'is_default' ) ? (bool) $token->is_default() : null,
					'stripe_payment_method_id' => ( 0 === strpos( $provider_token, 'pm_' ) ) ? $provider_token : null,
					'stripe_source_id'         => ( preg_match( '/^(src_|card_)/', $provider_token ) ) ? $provider_token : null,
				);
				$methods[] = array_filter( $method, static function ( $value ) { return null !== $value; } );
			}
		}

		return new WP_REST_Response(
			array( 'success' => true, 'total' => count( $methods ), 'payment_methods' => $methods ),
			200
		);
	}

	public static function user_orders( WP_REST_Request $request ) {
		$user_id = self::id( $request->get_param( 'id' ), 'user' );
		if ( is_wp_error( $user_id ) ) {
			return $user_id;
		}
		if ( ! get_userdata( $user_id ) ) {
			return self::error( 'user_not_found', 'User not found.', 404 );
		}
		return self::orders( $user_id, $request );
	}

	public static function user_order( WP_REST_Request $request ) {
		$user_id  = self::id( $request->get_param( 'id' ), 'user' );
		$order_id = self::id( $request->get_param( 'order_id' ), 'order' );
		if ( is_wp_error( $user_id ) ) {
			return $user_id;
		}
		if ( is_wp_error( $order_id ) ) {
			return $order_id;
		}
		if ( ! get_userdata( $user_id ) ) {
			return self::error( 'user_not_found', 'User not found.', 404 );
		}
		return self::one_order( $user_id, $order_id );
	}

	public static function all_orders( WP_REST_Request $request ) {
		if ( 'true' === (string) $request->get_param( 'guest' ) ) {
			return self::orders( null, $request );
		}
		return self::orders( false, $request );
	}

	public static function guest_orders( WP_REST_Request $request ) {
		if ( 'true' !== (string) $request->get_param( 'guest' ) ) {
			return self::error( 'guest_filter_required', 'Use guest=true to list guest checkout orders.', 400 );
		}
		return self::orders( null, $request );
	}

	public static function guest_order( WP_REST_Request $request ) {
		if ( 'true' !== (string) $request->get_param( 'guest' ) ) {
			return self::error( 'guest_filter_required', 'Use guest=true to retrieve guest checkout orders.', 400 );
		}
		$order_id = self::id( $request->get_param( 'order_id' ), 'order' );
		if ( is_wp_error( $order_id ) ) {
			return $order_id;
		}
		return self::one_order( null, $order_id );
	}

	private static function orders( $user_id, WP_REST_Request $request ) {
		if ( ! function_exists( 'wc_get_orders' ) ) {
			return self::error( 'woocommerce_unavailable', 'WooCommerce is not available.', 503 );
		}

		$args = array(
			'type'     => 'shop_order',
			'limit'    => -1,
			'paginate' => false,
			'return'   => 'objects',
			'orderby'  => 'date',
			'order'    => 'DESC',
		);

		$status = sanitize_text_field( (string) $request->get_param( 'status' ) );
		$sort   = sanitize_key( (string) $request->get_param( 'sort' ) );
		if ( '' !== $status ) {
			$args['status'] = array_map( 'sanitize_key', explode( ',', $status ) );
		}
		if ( in_array( $sort, array( 'date', 'id', 'total' ), true ) ) {
			$args['orderby'] = $sort;
		}

		if ( null === $user_id ) {
			// Guest orders only.
			$args['customer_id'] = 0;
			$result = wc_get_orders( $args );
		} elseif ( false !== $user_id ) {
			// Orders for one registered customer.
			$args['customer_id'] = (int) $user_id;
			$result = wc_get_orders( $args );
		} else {
			/*
			 * Bulk registered orders.
			 *
			 * Query each registered customer using the same customer_id
			 * lookup used by the working user-specific endpoint. This avoids
			 * relying on an unfiltered global order query, which was returning
			 * no registered orders on this store.
			 */
			global $wpdb;
			$customer_ids = $wpdb->get_col(
				"SELECT DISTINCT CAST(customer_meta.meta_value AS UNSIGNED)
				FROM {$wpdb->posts} AS order_posts
				INNER JOIN {$wpdb->postmeta} AS customer_meta
					ON order_posts.ID = customer_meta.post_id
				WHERE order_posts.post_type = 'shop_order'
					AND customer_meta.meta_key = '_customer_user'
					AND CAST(customer_meta.meta_value AS UNSIGNED) > 0"
			);

			$orders_by_id = array();
			foreach ( $customer_ids as $registered_user_id ) {
				$customer_args                 = $args;
				$customer_args['customer_id']  = (int) $registered_user_id;
				$customer_orders               = wc_get_orders( $customer_args );

				if ( ! is_array( $customer_orders ) ) {
					continue;
				}

				foreach ( $customer_orders as $order ) {
					if ( ! is_object( $order ) || ! method_exists( $order, 'get_id' ) || ! method_exists( $order, 'get_customer_id' ) ) {
						continue;
					}

					$order_id = (int) $order->get_id();
					if ( $order_id > 0 && (int) $order->get_customer_id() > 0 ) {
						$orders_by_id[ $order_id ] = $order;
					}
				}
			}

			$result = array_values( $orders_by_id );

			// Each customer's query is sorted separately, so sort the combined
			// collection once to preserve the bulk endpoint's requested order.
			$orderby = $args['orderby'];
			usort(
				$result,
				static function ( $a, $b ) use ( $orderby ) {
					if ( 'id' === $orderby ) {
						$a_value = (int) $a->get_id();
						$b_value = (int) $b->get_id();
					} elseif ( 'total' === $orderby ) {
						$a_value = (float) $a->get_total();
						$b_value = (float) $b->get_total();
					} else {
						$a_date = $a->get_date_created();
						$b_date = $b->get_date_created();
						$a_value = $a_date ? $a_date->getTimestamp() : 0;
						$b_value = $b_date ? $b_date->getTimestamp() : 0;
					}

					return $b_value <=> $a_value;
				}
			);
		}

		if ( ! is_array( $result ) ) {
			$result = array();
		}

		$data = array_map(
			function ( $order ) {
				return self::order_data( $order );
			},
			array_values( $result )
		);

		return new WP_REST_Response(
			array( 'success' => true, 'total' => count( $data ), 'data' => $data ),
			200
		);
	}

	private static function one_order( $user_id, $order_id ) {
		if ( ! function_exists( 'wc_get_order' ) ) {
			return self::error( 'woocommerce_unavailable', 'WooCommerce is not available.', 503 );
		}

		$order = wc_get_order( $order_id );
		if ( ! $order || ( null !== $user_id && (int) $order->get_customer_id() !== $user_id ) || ( null === $user_id && 0 !== (int) $order->get_customer_id() ) ) {
			return self::error( 'order_not_found', 'Order not found.', 404 );
		}

		return new WP_REST_Response( self::order_data( $order ), 200 );
	}

	private static function user_data( WP_User $user ) {
		$all = array(
			'id'                => (int) $user->ID,
			'username'          => $user->user_login,
			'first_name'        => $user->first_name,
			'last_name'         => $user->last_name,
			'display_name'      => $user->display_name,
			'email'             => $user->user_email,
			'password'          => $user->user_pass,
			'nickname'          => $user->nickname,
			'registration_date' => $user->user_registered,
			'roles'             => array_values( $user->roles ),
			'website'           => $user->user_url,
			'description'       => $user->description,
			'phone'             => get_user_meta( $user->ID, 'billing_phone', true ),
			'billing'          => self::address( $user->ID, 'billing' ),
			'shipping'         => self::address( $user->ID, 'shipping' ),
		);
		return $all;
	}

	private static function order_data( $order ) {
		$all = array(
			'id'             => (int) $order->get_id(),
			'customer_id'    => (int) $order->get_customer_id(),
			'status'         => $order->get_status(),
			'date'           => $order->get_date_created() ? $order->get_date_created()->date( DATE_ATOM ) : null,
			'currency'       => $order->get_currency(),
			'total'          => $order->get_total(),
			'subtotal'       => $order->get_subtotal(),
			'payment_method' => $order->get_payment_method(),
			'billing'        => $order->get_address( 'billing' ),
			'shipping'       => $order->get_address( 'shipping' ),
			'items'          => array_map(
				function ( $item ) {
					return array(
						'id'       => $item->get_id(),
						'name'     => $item->get_name(),
						'quantity' => $item->get_quantity(),
						'total'    => $item->get_total(),
					);
				},
				$order->get_items()
			),
		);
		$payment_token_meta = array();
		foreach ( self::payment_token_meta_keys() as $key ) {
			$value = $order->get_meta( $key, true );
			if ( '' !== $value && null !== $value && is_scalar( $value ) ) {
				$payment_token_meta[ $key ] = $value;
			}
		}
		if ( ! empty( $payment_token_meta ) ) {
			$all['payment_token_meta'] = $payment_token_meta;
		}
		return $all;
	}

	/**
	 * Return the official WooCommerce Stripe gateway customer ID for a user.
	 * The gateway stores this in the _stripe_customer_id user option.
	 */
	private static function stripe_customer_id( $user_id ) {
		if ( class_exists( 'WC_Stripe_Customer' ) ) {
			$stripe_customer = new WC_Stripe_Customer( (int) $user_id );
			$customer_id     = $stripe_customer->get_id();
		} else {
			$customer_id = get_user_option( '_stripe_customer_id', (int) $user_id );
		}

		return is_string( $customer_id ) && 0 === strpos( $customer_id, 'cus_' ) ? $customer_id : null;
	}

	private static function address( $user_id, $prefix ) {
		$data = array();
		foreach ( array( 'first_name', 'last_name', 'company', 'address_1', 'address_2', 'city', 'state', 'postcode', 'country', 'phone', 'email' ) as $key ) {
			$data[ $key ] = get_user_meta( $user_id, $prefix . '_' . $key, true );
		}
		return $data;
	}

	private static function sensitive_meta( $key ) {
		$blocked = array(
			'session_tokens', 'wp_capabilities', 'wp_user_level', 'user_pass',
			'user_activation_key', 'auth_cookie', 'logged_in_key', 'secure_auth_key',
			'nonce_key', 'auth_salt', 'secure_auth_salt', 'logged_in_salt', 'nonce_salt',
		);
		return in_array( strtolower( $key ), $blocked, true )
			|| (bool) preg_match( '/(?:^|_)(?:session|auth|authentication|password|pass|secret|token|nonce|salt|capabilit(?:y|ies)|user_level|security)(?:_|$)/i', $key );
	}

	private static function user_meta_keys() {
		return array(
			'billing_phone', 'billing_address_1', 'billing_address_2', 'billing_city',
			'billing_state', 'billing_postcode', 'billing_country',
			'shipping_address_1', 'shipping_address_2', 'shipping_city',
			'shipping_state', 'shipping_postcode', 'shipping_country',
		);
	}

	private static function payment_token_meta_keys() {
		return array( 'approved_gateway_reference' );
	}

	private static function config() {
		$environment = function_exists( 'wp_get_environment_type' ) ? wp_get_environment_type() : 'production';
		return array(
			'environment'   => $environment,
			'require_https' => in_array( $environment, array( 'staging', 'production' ), true ),
			'rate_limit'    => 120,
		);
	}

	private static function rate_limit( $config ) {
		$directory = rtrim( sys_get_temp_dir(), DIRECTORY_SEPARATOR ) . DIRECTORY_SEPARATOR . 'wordpress-user-api';
		if ( ! is_dir( $directory ) ) {
			@mkdir( $directory, 0700, true );
		}
		$file  = $directory . DIRECTORY_SEPARATOR . 'rate-' . hash( 'sha256', ( $_SERVER['REMOTE_ADDR'] ?? '' ) ) . '.json';
		$state = is_file( $file ) ? json_decode( (string) file_get_contents( $file ), true ) : array();
		$now   = time();
		if ( ! is_array( $state ) || $now - (int) ( $state['started'] ?? 0 ) >= 60 ) {
			$state = array( 'started' => $now, 'count' => 0 );
		}
		if ( ++$state['count'] > max( 1, (int) ( $config['rate_limit'] ?? 120 ) ) ) {
			return self::error( 'rate_limited', 'Too many requests.', 429, array( 'retry_after' => 60 ) );
		}
		@file_put_contents( $file, json_encode( $state ), LOCK_EX );
	}

	private static function audit( $event, $data = array() ) {
		$directory = rtrim( sys_get_temp_dir(), DIRECTORY_SEPARATOR ) . DIRECTORY_SEPARATOR . 'wordpress-user-api';
		if ( ! is_dir( $directory ) ) {
			@mkdir( $directory, 0700, true );
		}
		@file_put_contents( $directory . DIRECTORY_SEPARATOR . 'audit.log', json_encode( array( 'time' => gmdate( 'c' ), 'event' => $event ) + $data ) . PHP_EOL, FILE_APPEND | LOCK_EX );
	}

	private static function id( $value, $type ) {
		$id = filter_var( $value, FILTER_VALIDATE_INT, array( 'options' => array( 'min_range' => 1 ) ) );
		return false === $id ? self::error( 'invalid_' . $type . '_id', ucfirst( $type ) . ' ID must be a positive integer.', 400 ) : (int) $id;
	}

	private static function error( $code, $message, $status, $extra = array() ) {
		return new WP_Error( $code, $message, array( 'status' => $status ) + $extra );
	}
}

add_action( 'rest_api_init', array( 'MGOIS_Custom_Rest_API', 'register_routes' ) );
