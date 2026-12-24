<?php
/**
 * Class Demo Importer Plus WXR Importer
 *
 * @since  1.0.0
 * @package Demo Importer Plus Addon
 */

use enshrined\svgSanitize\Sanitizer;

if ( ! defined( 'ABSPATH' ) ) {
	exit; // Exit if accessed directly.
}

/**
 * Class Demo Importer Plus WXR Importer
 *
 * @since  1.0.0
 */
class Demo_Importer_Plus_WXR_Importer {

	private static $post_mapping = array();

	private static $taxonomy_term_mapping = array();

	/**
	 * Instance of Demo_Importer_Plus_WXR_Importer
	 *
	 * @since  1.0.0
	 * @var Demo_Importer_Plus_WXR_Importer
	 */
	private static $instance = null;

	/**
	 * Instantiate Demo_Importer_Plus_WXR_Importer
	 *
	 * @return (Object) Demo_Importer_Plus_WXR_Importer.
	 * @since  1.0.0
	 */
	public static function instance() {
		if ( ! isset( self::$instance ) ) {
			self::$instance = new self();
		}

		return self::$instance;
	}

	/**
	 * Constructor.
	 *
	 * @since  1.0.0
	 */
	private function __construct() {

		require_once ABSPATH . '/wp-admin/includes/class-wp-importer.php';
		require_once DEMO_IMPORTER_PLUS_DIR . 'inc/importers/wxr-importer/class-wp-importer-logger.php';
		require_once DEMO_IMPORTER_PLUS_DIR . 'inc/importers/wxr-importer/class-wp-importer-logger-serversentevents.php';
		require_once DEMO_IMPORTER_PLUS_DIR . 'inc/importers/wxr-importer/class-wxr-importer.php';
		require_once DEMO_IMPORTER_PLUS_DIR . 'inc/importers/wxr-importer/class-wxr-import-info.php';

		add_filter( 'upload_mimes', array( $this, 'custom_upload_mimes' ) );
		add_filter( 'wp_handle_upload_prefilter', array( $this, 'sanitize_svg_files' ) );
		add_filter( 'wp_handle_sideload_prefilter', array( $this, 'sanitize_svg_files' ) );
		add_action( 'add_attachment', array( $this, 'sanitize_svg_attachment' ) );
		add_action( 'wp_ajax_demo-importer-plus-wxr-import', array( $this, 'sse_import' ) );
		add_filter( 'wxr_importer.pre_process.user', '__return_null' );
		add_filter( 'wp_import_post_data_processed', array( $this, 'pre_post_data' ), 10, 2 );
		add_filter( 'wxr_importer.pre_process.post', array( $this, 'pre_process_post' ), 10, 4 );
		if ( version_compare( get_bloginfo( 'version' ), '5.1.0', '>=' ) ) {
			add_filter( 'wp_check_filetype_and_ext', array( $this, 'real_mime_types_5_1_0' ), 10, 5 );
		} else {
			add_filter( 'wp_check_filetype_and_ext', array( $this, 'real_mime_types' ), 10, 4 );
		}
	}

	/**
	 * Sanitize SVG files.
	 *
	 * @param array $file File data.
	 *
	 * @return array
	 * @since 2.0.2
	 * @since 2.0.14 Detects SVGs by file extension too, since the client-sent MIME type can be anything.
	 */
	public function sanitize_svg_files( array $file ): array {
		$ext = strtolower( pathinfo( $file['name'] ?? '', PATHINFO_EXTENSION ) );
		if ( in_array( $ext, array( 'svg', 'svgz' ), true ) || 'image/svg+xml' === ( $file['type'] ?? '' ) ) {
			$sanitizer    = new Sanitizer();
			$sanitizedSvg = $sanitizer->sanitize( file_get_contents( $file['tmp_name'] ) ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- reads/writes the uploaded temp file in place to sanitize the SVG; local path owned by the upload, not a URL.

			if ( $sanitizedSvg ) {
				file_put_contents( $file['tmp_name'], $sanitizedSvg ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- reads/writes the uploaded temp file in place to sanitize the SVG; local path owned by the upload, not a URL.
			} else {
				return array( 'error' => 'Invalid SVG file.' );
			}
		}

		return $file;
	}

	/**
	 * Sanitize an SVG attachment after it is saved, for upload routes that run no prefilter (XML-RPC, wp_upload_bits()).
	 *
	 * @param int $attachment_id Attachment ID.
	 *
	 * @return void
	 * @since 2.0.14
	 */
	public function sanitize_svg_attachment( $attachment_id ): void {
		if ( ! self::sanitize_svg_path( (string) get_attached_file( $attachment_id ) ) ) {
			wp_delete_attachment( $attachment_id, true );
		}
	}

	/**
	 * Sanitize an SVG file in place. Other files and empty placeholders are left alone.
	 *
	 * @param string $path Absolute file path.
	 *
	 * @return bool False when the file is an SVG that could not be sanitized.
	 * @since 2.0.14
	 */
	public static function sanitize_svg_path( string $path ): bool {
		if ( ! in_array( strtolower( pathinfo( $path, PATHINFO_EXTENSION ) ), array( 'svg', 'svgz' ), true ) || ! is_file( $path ) || ! filesize( $path ) ) {
			return true;
		}

		$sanitized = ( new Sanitizer() )->sanitize( (string) file_get_contents( $path ) ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- reads/writes the uploaded temp file in place to sanitize the SVG; local path owned by the upload, not a URL.

		return $sanitized && false !== file_put_contents( $path, $sanitized ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- reads/writes the uploaded temp file in place to sanitize the SVG; local path owned by the upload, not a URL.
	}

	/**
	 * Track Imported Post
	 *
	 * @param int   $post_id Post ID.
	 * @param array $data Raw data imported for the post.
	 */
	public function track_post( $post_id = 0, $data = array() ) {

		update_post_meta( $post_id, '_demo_importer_plus_sites_imported_post', true );
		update_post_meta( $post_id, '_demo_importer_enable_for_batch', true );

		if ( isset( $data['post_type'] ) && (int) $data['post_id'] !== (int) $post_id ) {
			self::$post_mapping[ $data['post_type'] ][ $data['post_id'] ] = $post_id;
		}

		// Set the full width template for the pages.
		if ( isset( $data['post_type'] ) && 'page' === $data['post_type'] ) {
			$is_elementor_page = get_post_meta( $post_id, '_elementor_version', true );
			$theme_status      = Demo_Importer_Plus::get_instance()->get_theme_status();
			if ( 'installed-and-active' !== $theme_status && $is_elementor_page ) {
				update_post_meta( $post_id, '_wp_page_template', 'elementor_header_footer' );
			}
		} elseif ( isset( $data['post_type'] ) && 'attachment' === $data['post_type'] ) {
			$remote_url          = isset( $data['guid'] ) ? $data['guid'] : '';
			$attachment_hash_url = Demo_Importer_Plus_Sites_Image_Importer::get_instance()->get_hash_image( $remote_url );
			if ( ! empty( $attachment_hash_url ) ) {
				update_post_meta( $post_id, '_demo_importer_plus_sites_image_hash', $attachment_hash_url );
				update_post_meta( $post_id, '_elementor_source_image_hash', $attachment_hash_url );
			}
		}
	}

	/**
	 * Track Imported Term
	 *
	 * @param int $term_id Term ID.
	 */
	public function track_term( $term_id, $data ) {

		self::$taxonomy_term_mapping[ $data['taxonomy'] ][ $data['id'] ] = $term_id;

		update_term_meta( $term_id, '_demo_importer_plus_imported_term', true );
	}

	/**
	 * Pre Post Data
	 *
	 * @param array $postdata Post data.
	 * @param array $data Post data.
	 *
	 * @return array           Post data.
	 */
	public function pre_post_data( $postdata, $data ) { // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.FoundAfterLastUsed -- wp_import_post_data_processed passes 2 arguments.

		$postdata['guid'] = '';

		if ( 'page' === ( $postdata['post_type'] ?? '' ) && ! empty( $postdata['post_name'] ) ) {
			$existing_page = get_page_by_path( $postdata['post_name'], OBJECT, 'page' );

			if ( $existing_page ) {
				$postdata['ID'] = $existing_page->ID;
			}
		}

		return $postdata;
	}

	/**
	 * Pre Process Post
	 *
	 * @param array $data Post data.
	 * @param array $meta Meta data.
	 * @param array $comments Comments on the post.
	 * @param array $terms Terms on the post.
	 */
	public function pre_process_post( $data, $meta, $comments, $terms ) { // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.FoundAfterLastUsed -- wxr_importer.pre_process.post passes 4 arguments.

		if ( isset( $data['post_content'] ) ) {

			$meta_data = wp_list_pluck( $meta, 'key' );

			$is_attachment          = ( 'attachment' === $data['post_type'] ) ? true : false;
			$is_elementor_page      = in_array( '_elementor_version', $meta_data, true );
			$is_beaver_builder_page = in_array( '_fl_builder_enabled', $meta_data, true );
			$is_brizy_page          = in_array( 'brizy_post_uid', $meta_data, true );

			$disable_post_content = apply_filters( 'demo_importer_plus_pre_process_post_disable_content', ( $is_attachment || $is_elementor_page || $is_beaver_builder_page || $is_brizy_page ) );

			if ( $disable_post_content ) {
				$data['post_content'] = '';
			} else {
				$data['post_content'] = wp_slash( $data['post_content'] );
			}
		}

		return $data;
	}

	/**
	 * Different MIME type of different PHP version
	 *
	 * @param array  $defaults File data array containing 'ext', 'type', and 'proper_filename' keys.
	 * @param string $file Full path to the file.
	 * @param string $filename The name of the file.
	 * @param array  $mimes Key is the file extension with value as the mime type.
	 * @param string $real_mime Real MIME type of the uploaded file.
	 */
	public function real_mime_types_5_1_0( $defaults, $file, $filename, $mimes, $real_mime ) { // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.FoundAfterLastUsed -- wp_check_filetype_and_ext passes 5 arguments.
		return $this->real_mimes( $defaults, $filename );
	}

	/**
	 * Different MIME type of different PHP version
	 *
	 * @param array  $defaults File data array containing 'ext', 'type', and 'proper_filename' keys.
	 * @param string $file Full path to the file.
	 * @param string $filename The name of the file.
	 * @param array  $mimes Key is the file extension with value as the mime type.
	 */
	public function real_mime_types( $defaults, $file, $filename, $mimes ) { // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.FoundAfterLastUsed -- wp_check_filetype_and_ext passes 4 arguments on WP < 5.1.
		return $this->real_mimes( $defaults, $filename );
	}

	/**
	 * Real Mime Type
	 *
	 * @param array  $defaults File data array containing 'ext', 'type', and 'proper_filename' keys.
	 * @param string $filenameThe name of the file (may differ from $file due to $file being in a tmp directory).
	 */
	public function real_mimes( $defaults, $filename ) {

		// Get the file extension using pathinfo to prevent bypass via malicious filenames
		$filetype = wp_check_filetype( $filename );
		$ext      = $filetype['ext'];

		// Only allow specific safe extensions for WXR imports
		$allowed_extensions = array( 'xml', 'json' );

		if ( ! in_array( $ext, $allowed_extensions, true ) ) {
			return $defaults;
		}

		// Check for .wxr.xml extension (legitimate WXR files)
		if ( $ext === 'xml' && preg_match( '/\.wxr\.xml$/i', $filename ) ) {
			$defaults['ext']  = 'xml';
			$defaults['type'] = 'text/xml';
		}

		// Check for .wpforms.json or .cartflows.json extensions
		if ( $ext === 'json' && ( preg_match( '/\.wpforms\.json$/i', $filename ) || preg_match( '/\.cartflows\.json$/i', $filename ) ) ) {
			$defaults['ext']  = 'json';
			$defaults['type'] = 'text/plain';
		}

		return $defaults;
	}

	/**
	 * Set GUID as per the attachment URL which avoid duplicate images issue due to the different GUID.
	 *
	 * @param array $data Post data.
	 * @param array $meta Meta data.
	 * @param array $comments Comments on the post.
	 * @param array $terms Terms on the post.
	 */
	public function fix_image_duplicate_issue( $data, $meta, $comments, $terms ) { // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.FoundAfterLastUsed -- wxr_importer.pre_process.post passes 4 arguments.

		$remote_url   = ! empty( $data['attachment_url'] ) ? $data['attachment_url'] : $data['guid'];
		$data['guid'] = $remote_url;

		return $data;
	}

	/**
	 * Enable the WP_Image_Editor_GD library.
	 *
	 * @param array $editors Image editors library list.
	 *
	 * @return array
	 */
	public function enable_wp_image_editor_gd( $editors ) {
		$gd_editor = 'WP_Image_Editor_GD';
		$editors   = array_diff( $editors, array( $gd_editor ) );
		array_unshift( $editors, $gd_editor );

		return $editors;
	}

	/**
	 * Constructor.
	 *
	 * @param string $xml_url XML file URL.
	 * @since 2.0.13 Requires customize capability.
	 */
	public function sse_import( $xml_url = '' ) {

		if ( ! defined( 'WP_CLI' ) ) {

			// Verify Nonce.
			check_ajax_referer( 'demo-importer-plus', '_ajax_nonce' );

			if ( ! current_user_can( 'customize' ) ) {
				wp_send_json_error( __( 'You are not allowed to perform this action', 'demo-importer-plus' ) );
			}

			header( 'Content-Type: text/event-stream, charset=UTF-8' );
			$previous = error_reporting( error_reporting() ^ E_WARNING ); // phpcs:ignore WordPress.PHP.DevelopmentFunctions.prevent_path_disclosure_error_reporting,WordPress.PHP.DiscouragedPHPFunctions.runtime_configuration_error_reporting -- warnings muted only while disabling output buffering so the SSE stream starts clean; restored on the next line.
			ini_set( 'output_buffering', 'off' ); // phpcs:ignore WordPress.PHP.IniSet.Risky -- an SSE stream must be unbuffered and uncompressed to reach the browser event by event.
			ini_set( 'zlib.output_compression', false ); // phpcs:ignore WordPress.PHP.IniSet.Risky -- an SSE stream must be unbuffered and uncompressed to reach the browser event by event.
			error_reporting( $previous ); // phpcs:ignore WordPress.PHP.DevelopmentFunctions.prevent_path_disclosure_error_reporting,WordPress.PHP.DiscouragedPHPFunctions.runtime_configuration_error_reporting -- restores the error level saved before the SSE ini_set() calls.

			if ( $GLOBALS['is_nginx'] ) {
				header( 'X-Accel-Buffering: no' );
				header( 'Content-Encoding: none' );
			}

			echo esc_html( ':' . str_repeat( ' ', 2048 ) . "\n\n" );
		}

		$xml_id = isset( $_REQUEST['xml_id'] ) ? absint( $_REQUEST['xml_id'] ) : '';
		if ( ! empty( $xml_id ) ) {
			$xml_url = get_attached_file( $xml_id );
		}

		if ( empty( $xml_url ) ) {
			exit;
		}

		if ( ! defined( 'WP_CLI' ) ) {
			set_time_limit( 0 );

			wp_ob_end_flush_all();
			flush();
		}

		add_filter( 'wp_image_editors', array( $this, 'enable_wp_image_editor_gd' ) );

		add_filter( 'wxr_importer.pre_process.post', array( $this, 'fix_image_duplicate_issue' ), 10, 4 );

		add_filter( 'wxr_importer.pre_process.user', '__return_null' );

		add_action( 'wxr_importer.processed.post', array( $this, 'imported_post' ), 10, 2 );
		add_action( 'wxr_importer.process_failed.post', array( $this, 'imported_post' ), 10, 2 );
		add_action( 'wxr_importer.process_already_imported.post', array( $this, 'already_imported_post' ), 10, 2 );
		add_action( 'wxr_importer.process_skipped.post', array( $this, 'already_imported_post' ), 10, 2 );
		add_action( 'wxr_importer.processed.comment', array( $this, 'imported_comment' ) );
		add_action( 'wxr_importer.process_already_imported.comment', array( $this, 'imported_comment' ) );
		add_action( 'wxr_importer.processed.term', array( $this, 'imported_term' ) );
		add_action( 'wxr_importer.process_failed.term', array( $this, 'imported_term' ) );
		add_action( 'wxr_importer.process_already_imported.term', array( $this, 'imported_term' ) );
		add_action( 'wxr_importer.processed.user', array( $this, 'imported_user' ) );
		add_action( 'wxr_importer.process_failed.user', array( $this, 'imported_user' ) );

		add_action( 'wxr_importer.processed.post', array( $this, 'track_post' ), 10, 2 );
		add_action( 'wxr_importer.processed.term', array( $this, 'track_term' ), 10, 2 );

		add_action(
			'import_end',
			function () {
				update_option( '_demo_importer_posts_mapping', self::$post_mapping );
				update_option( '_demo_importer_terms_mapping', self::$taxonomy_term_mapping );
			}
		);

		flush();

		$importer = $this->get_importer();
		$response = $importer->import( $xml_url );

		$complete = array(
			'action' => 'complete',
			'error'  => false,
		);
		if ( is_wp_error( $response ) ) {
			$complete['error'] = $response->get_error_message();
		}

		$this->emit_sse_message( $complete );
		if ( ! defined( 'WP_CLI' ) ) {
			exit;
		}
	}

	/**
	 * Add .xml files as supported format in the uploader.
	 *
	 * @param array $mimes Already supported mime types.
	 * @since 2.0.14 Allows .xml and .json for administrators only; the import passes its own mime list.
	 */
	public function custom_upload_mimes( $mimes ) {

		$mimes['svg']  = 'image/svg+xml';
		$mimes['svgz'] = 'image/svg+xml';

		if ( current_user_can( 'manage_options' ) ) {
			$mimes['xml']  = 'text/xml';
			$mimes['json'] = 'application/json';
		}

		return $mimes;
	}

	/**
	 * Start the xml import.
	 *
	 * @param string $path Absolute path to the XML file.
	 * @param int    $post_id Uploaded XML file ID.
	 */
	public function get_xml_data( $path, $post_id ) {

		$args = array(
			'action'      => 'demo-importer-plus-wxr-import',
			'id'          => '1',
			'_ajax_nonce' => wp_create_nonce( 'demo-importer-plus' ),
			'xml_id'      => $post_id,
		);
		$url  = add_query_arg( urlencode_deep( $args ), admin_url( 'admin-ajax.php' ) );

		$data = $this->get_data( $path );

		return array(
			'count'   => array(
				'posts'    => $data->post_count,
				'media'    => $data->media_count,
				'users'    => count( $data->users ),
				'comments' => $data->comment_count,
				'terms'    => $data->term_count,
			),
			'url'     => $url,
			'strings' => array(
				'complete' => __( 'Import complete!', 'demo-importer-plus' ),
			),
		);
	}

	/**
	 * Get XML data.
	 *
	 * @param string $url Downloaded XML file absolute URL.
	 *
	 * @return array  XML file data.
	 */
	public function get_data( $url ) {
		$importer = $this->get_importer();
		$data     = $importer->get_preliminary_information( $url );
		if ( is_wp_error( $data ) ) {
			return $data;
		}

		return $data;
	}

	/**
	 * Get Importer
	 *
	 * @return object   Importer object.
	 */
	public function get_importer() {
		$options = apply_filters(
			'demo_importer_plus_xml_import_options',
			array(
				'update_attachment_guids' => true,
				'fetch_attachments'       => true,
				'default_author'          => get_current_user_id(),
			)
		);

		$importer = new WXR_Importer( $options );
		$logger   = new WP_Importer_Logger_ServerSentEvents();

		$importer->set_logger( $logger );

		return $importer;
	}

	/**
	 * Send message when a post has been imported.
	 *
	 * @param int   $id Post ID.
	 * @param array $data Post data saved to the DB.
	 */
	public function imported_post( $id, $data ) {
		$this->emit_sse_message(
			array(
				'action' => 'updateDelta',
				'type'   => ( 'attachment' === $data['post_type'] ) ? 'media' : 'posts',
				'delta'  => 1,
			)
		);
	}

	/**
	 * Send message when a post is marked as already imported.
	 *
	 * @param array $data Post data saved to the DB.
	 */
	public function already_imported_post( $data ) {
		$this->emit_sse_message(
			array(
				'action' => 'updateDelta',
				'type'   => ( 'attachment' === $data['post_type'] ) ? 'media' : 'posts',
				'delta'  => 1,
			)
		);
	}

	/**
	 * Send message when a comment has been imported.
	 */
	public function imported_comment() {
		$this->emit_sse_message(
			array(
				'action' => 'updateDelta',
				'type'   => 'comments',
				'delta'  => 1,
			)
		);
	}

	/**
	 * Send message when a term has been imported.
	 */
	public function imported_term() {
		$this->emit_sse_message(
			array(
				'action' => 'updateDelta',
				'type'   => 'terms',
				'delta'  => 1,
			)
		);
	}

	/**
	 * Send message when a user has been imported.
	 */
	public function imported_user() {
		$this->emit_sse_message(
			array(
				'action' => 'updateDelta',
				'type'   => 'users',
				'delta'  => 1,
			)
		);
	}

	/**
	 * Emit a Server-Sent Events message.
	 *
	 * @param mixed $data Data to be JSON-encoded and sent in the message.
	 */
	public function emit_sse_message( $data ) {

		if ( ! defined( 'WP_CLI' ) ) {
			echo "event: message\n";
			// TODO:Check
			echo 'data: ' . wp_json_encode( $data ) . "\n\n";

			// Extra padding.
			echo esc_html( ':' . str_repeat( ' ', 2048 ) . "\n\n" );
		}

		flush();
	}
}

Demo_Importer_Plus_WXR_Importer::instance();
