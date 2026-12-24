<?php
/**
 * Demo Server.
 */

namespace KraftPlugins\DemoImporterPlus;

use WP_Error;

class DemoServer {

	/**
	 * @var string $url
	 */
	protected static string $url;

	/**
	 * @var string $namespace
	 */
	const namespace = 'demoimporterplusapi/v1/';

	/**
	 * @var string $rest_base
	 */
	const rest_base = 'dipa-demos/';

	/**
	 * Constructor.
	 */
	public function __construct() {
		static::$url = trailingslashit( DEMO_IMPORTER_PLUS_MAIN_DEMO_URI ) . 'wp-json/';
	}

	/**
	 * @param string $input
	 *
	 * @return string
	 */
	protected function get_cache_key( string $input ): string {
		return demo_importer_plus_get_unique_key( $input, 'dipa_cache' );
	}

	public static function remote_get( $url ) {
		$ch = curl_init(); // phpcs:ignore WordPress.WP.AlternativeFunctions.curl_curl_init -- deliberate cURL transport for the demo server fetch/connection test; wp_remote_get() would change transport, proxy/SSL handling and the error shape.

		// Set cURL options
		curl_setopt( $ch, CURLOPT_URL, $url ); // phpcs:ignore WordPress.WP.AlternativeFunctions.curl_curl_setopt -- deliberate cURL transport for the demo server fetch/connection test; wp_remote_get() would change transport, proxy/SSL handling and the error shape.
		curl_setopt( $ch, CURLOPT_RETURNTRANSFER, true ); // phpcs:ignore WordPress.WP.AlternativeFunctions.curl_curl_setopt -- deliberate cURL transport for the demo server fetch/connection test; wp_remote_get() would change transport, proxy/SSL handling and the error shape.
		curl_setopt( $ch, CURLOPT_TIMEOUT, 60 ); // phpcs:ignore WordPress.WP.AlternativeFunctions.curl_curl_setopt -- deliberate cURL transport for the demo server fetch/connection test; wp_remote_get() would change transport, proxy/SSL handling and the error shape.
		curl_setopt( $ch, CURLOPT_FOLLOWLOCATION, true ); // phpcs:ignore WordPress.WP.AlternativeFunctions.curl_curl_setopt -- deliberate cURL transport for the demo server fetch/connection test; wp_remote_get() would change transport, proxy/SSL handling and the error shape.

		$response  = curl_exec( $ch ); // phpcs:ignore WordPress.WP.AlternativeFunctions.curl_curl_exec -- deliberate cURL transport for the demo server fetch/connection test; wp_remote_get() would change transport, proxy/SSL handling and the error shape.
		$http_code = curl_getinfo( $ch, CURLINFO_HTTP_CODE ); // phpcs:ignore WordPress.WP.AlternativeFunctions.curl_curl_getinfo -- deliberate cURL transport for the demo server fetch/connection test; wp_remote_get() would change transport, proxy/SSL handling and the error shape.

		if ( curl_errno( $ch ) ) { // phpcs:ignore WordPress.WP.AlternativeFunctions.curl_curl_errno -- deliberate cURL transport for the demo server fetch/connection test; wp_remote_get() would change transport, proxy/SSL handling and the error shape.
			// Handle cURL error
			$error_msg = curl_error( $ch ); // phpcs:ignore WordPress.WP.AlternativeFunctions.curl_curl_error -- deliberate cURL transport for the demo server fetch/connection test; wp_remote_get() would change transport, proxy/SSL handling and the error shape.
			curl_close( $ch ); // phpcs:ignore WordPress.WP.AlternativeFunctions.curl_curl_close -- deliberate cURL transport for the demo server fetch/connection test; wp_remote_get() would change transport, proxy/SSL handling and the error shape.
			return new WP_Error( 'curl_error', $error_msg );
		}

		curl_close( $ch ); // phpcs:ignore WordPress.WP.AlternativeFunctions.curl_curl_close -- deliberate cURL transport for the demo server fetch/connection test; wp_remote_get() would change transport, proxy/SSL handling and the error shape.

		// Return response
		return array(
			'body'     => $response,
			'response' => array( 'code' => $http_code ),
		);
	}

	/**
	 * Fetch from URL.
	 *
	 * @param string $url URL.
	 *
	 * @return WP_Error|array
	 */
	protected function fetch( string $url, $cache = true ) {
		$cache_key = $this->get_cache_key( $url );

		$data = $cache ? get_transient( $cache_key ) : false;

		if ( ! $data ) {
			$response = static::remote_get( $url );

			if ( is_wp_error( $response ) ) {
				return $response;
			}

			$data = wp_remote_retrieve_body( $response );

			if ( '' === $data ) {
				return new WP_Error( 'empty_response', 'Empty response from server', $response );
			}

			$cache && set_transient( $cache_key, $data, HOUR_IN_SECONDS );
		}

		try {
			$data = preg_replace( '/^\xEF\xBB\xBF/', '', $data ); // strip UTF-8 BOM if present
			$data = json_decode( $data, true );
		} catch ( \Exception $e ) {
			$data = array();
		}

		return $data['data'] ?? $data;
	}

	/**
	 * Get Demos
	 *
	 * @return array|WP_Error
	 * @since 2.0.0
	 */
	public function fetch_demos( array $query_args = array() ) {
		$args = wp_parse_args(
			$query_args,
			array(
				'per_page' => 10,
				'page'     => 1,
				'include'  => array(),
				'search'   => '',
				'category' => '',
				'type'     => '',
			)
		);

		$mapping = array(
			'include'  => 'ids',
			'per_page' => 'per_page',
			'page'     => 'page',
			'search'   => 'search_term',
			'category' => 'demo_category',
			'type'     => 'demo_type',
		);

		if ( ! empty( $args['include'] ) ) {
			$args['ids'] = implode( ',', $args['include'] );
		}
		unset( $args['include'] );

		foreach ( $mapping as $key => $value ) {
			if ( isset( $args[ $key ] ) ) {
				$args[ $value ] = $args[ $key ];
				if ( $key !== $value ) {
					unset( $args[ $key ] );
				}
			}
		}

		$url = add_query_arg( $args, static::$url . static::namespace . static::rest_base );

		return $this->fetch( $url, ! empty( $args['search_term'] ) );
	}

	/**
	 * Get Demo
	 *
	 * @param int $id Demo ID.
	 *
	 * @return array|WP_Error
	 * @since 2.0.0
	 */
	public function fetch_demo( int $id ) {
		$url = static::$url . static::namespace . static::rest_base . $id;

		$demo = $this->fetch( $url );

		if ( ! is_wp_error( $demo ) && empty( $demo['id'] ) ) {
			return new WP_Error( 'demo_not_found', 'Demo not found.' );
		}

		return $demo;
	}

	/**
	 * Fetch Page
	 *
	 * @param int $id Page ID.
	 * @param int $demo_id Demo ID.
	 *
	 * @return array|WP_Error
	 * @since 2.0.0
	 */
	public function fetch_page( int $id, int $demo_id ) {
		$demo = $this->fetch_demo( $demo_id );

		if ( is_wp_error( $demo ) ) {
			return $demo;
		}

		$site_url = $demo['site_url'] ?? '';

		$url = "$site_url/wp-json/wp/v2/pages/$id";

		$page = $this->fetch( $url );

		if ( ! is_wp_error( $page ) && empty( $page['id'] ) ) {
			return new WP_Error( 'page_not_found', 'Page not found.' );
		}

		return $page;
	}

	/**
	 * Convert Size to Bytes
	 *
	 * @param $value
	 *
	 * @return int
	 */
	public function convert_size_to_bytes( $value ): int {
		$value = trim( $value );
		$last  = strtolower( $value[ strlen( $value ) - 1 ] );

		$value = (int) $value;
		switch ( $last ) {
			case 'k':
				$value *= 1e3;
				break;
			case 'm':
				$value *= 1e6;
				break;
			case 'g':
				$value *= 1e9;
				break;
		}

		return $value;
	}

	/**
	 * Compare Server Requirements
	 *
	 * @param array $config Config.
	 *
	 * @return array
	 */
	public function compare_server_requirements( array $config ): array {
		$requirements = array(
			'max_execution_time'  => 60,
			'memory_limit'        => '256M',
			'post_max_size'       => '32M',
			'upload_max_filesize' => '32M',
		);

		return array(
			'max_execution_time'  => array(
				'value'    => (int) $config['max_execution_time'],
				'required' => $requirements['max_execution_time'],
				'status'   => $config['max_execution_time'] > 0 && ( $config['max_execution_time'] < $requirements['max_execution_time'] ) ? 'fail' : 'pass',
			),
			'memory_limit'        => array(
				'value'    => $config['memory_limit'],
				'required' => $requirements['memory_limit'],
				'status'   => $this->convert_size_to_bytes( $config['memory_limit'] ) >= $this->convert_size_to_bytes( $requirements['memory_limit'] ) ? 'pass' : 'fail',
			),
			'post_max_size'       => array(
				'value'    => $config['post_max_size'],
				'required' => $requirements['post_max_size'],
				'status'   => $this->convert_size_to_bytes( $config['post_max_size'] ) >= $this->convert_size_to_bytes( $requirements['post_max_size'] ) ? 'pass' : 'fail',
			),
			'upload_max_filesize' => array(
				'value'    => $config['upload_max_filesize'],
				'required' => $requirements['upload_max_filesize'],
				'status'   => $this->convert_size_to_bytes( $config['upload_max_filesize'] ) >= $this->convert_size_to_bytes( $requirements['upload_max_filesize'] ) ? 'pass' : 'fail',
			),
		);
	}

	/**
	 * Test Connection if a server is reachable.
	 *
	 * @return WP_Error|array
	 */
	public function test_connection() {
		$url = static::$url . static::namespace;

		$response = static::remote_get( $url );

		if ( is_wp_error( $response ) ) {
			return $response;
		}

		$response_code = $response['response']['code'] ?? 404;

		if ( 200 !== $response_code ) {
			return new WP_Error( 'invalid_response_code', __( 'Invalid response code from server', 'demo-importer-plus' ), $response );
		}

		return array(
			'success' => true,
			'data'    => array(
				'code'    => 'server_reachable',
				'message' => __( 'Server connection successful.', 'demo-importer-plus' ),
			),
		);
	}

	/**
	 * Fetch Demos Categories
	 *
	 * @return array|WP_Error
	 */
	public function fetch_demos_categories( $args = array() ) {

		$url = add_query_arg( $args, static::$url . 'wp/v2/categories' );

		return $this->fetch( $url );
	}
}
