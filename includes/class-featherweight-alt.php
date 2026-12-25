<?php
/**
 * Image alt text: find images without it, suggest it from the file name (free), let Smart AI
 * write it from the picture itself (Prasat Premium), fill it into pages, and undo bulk changes.
 *
 * Alt text is stored where WordPress keeps it (_wp_attachment_image_alt). Featherweight also
 * remembers who wrote it (_featherweight_alt_source: ai, file or manual) so bulk changes can be
 * undone without touching text a person typed.
 *
 * @package Featherweight
 */

defined( 'ABSPATH' ) || exit;

class Featherweight_Alt {

	const ALT     = '_wp_attachment_image_alt';
	const SOURCE  = '_featherweight_alt_source';
	const FAILED  = '_featherweight_alt_failed';
	const OPT     = 'featherweight_alt_settings';
	const NONCE   = 'featherweight_alt';
	const CRON    = 'featherweight_alt_ai';
	const BATCH   = 'featherweight_alt_batch_';
	const MAX_LEN = 250;
	const QUEUED  = '_featherweight_alt_queued';

	/** Smart AI answers that say nothing about the image itself: try again later. */
	const TEMPORARY = array( 'busy', 'unreachable', 'ai_unavailable', 'no_key', 'invalid_premium_key', 'relay_not_configured', 'relay_key_invalid' );

	/** @var bool Featherweight itself is saving alt text. */
	private static $writing = false;

	public static function init() {
		add_action( 'add_attachment', array( __CLASS__, 'on_add' ) );
		add_action( self::CRON, array( __CLASS__, 'cron_ai' ) );
		add_action( 'added_post_meta', array( __CLASS__, 'on_meta' ), 10, 4 );
		add_action( 'updated_post_meta', array( __CLASS__, 'on_meta' ), 10, 4 );
		add_action( 'admin_init', array( __CLASS__, 'register_settings' ) );
		foreach ( array( 'list', 'next', 'save', 'ai', 'files', 'undo', 'batch' ) as $a ) {
			add_action( 'wp_ajax_featherweight_alt_' . $a, array( __CLASS__, 'ajax_' . $a ) );
		}
		if ( self::opt( 'fill' ) ) {
			add_filter( 'wp_content_img_tag', array( __CLASS__, 'fill_img_tag' ), 10, 3 );
		}
	}

	/* ================= settings ================= */

	public static function defaults() {
		return array(
			'fill'      => 1, // Put the Media Library alt text into pages that left it out.
			'on_upload' => 1, // Suggest from a meaningful file name when an image is uploaded.
			'ai_upload' => 1, // Premium: let Smart AI write it for each new upload.
		);
	}

	public static function opt( $key ) {
		$o = wp_parse_args( (array) get_option( self::OPT, array() ), self::defaults() );
		return $o[ $key ];
	}

	public static function register_settings() {
		register_setting(
			'featherweight_alt',
			self::OPT,
			array(
				'sanitize_callback' => function ( $in ) {
					$out = array();
					foreach ( array_keys( self::defaults() ) as $k ) {
						$out[ $k ] = empty( $in[ $k ] ) ? 0 : 1;
					}
					return $out;
				},
			)
		);
	}

	public static function premium() {
		return class_exists( 'Prasat_Hub' ) && method_exists( 'Prasat_Hub', 'has_premium' ) && Prasat_Hub::has_premium();
	}

	/* ================= finding images ================= */

	private static function query_args( array $extra = array() ) {
		return array_merge(
			array(
				'post_type'      => 'attachment',
				'post_status'    => 'inherit',
				'post_mime_type' => 'image',
				'fields'         => 'ids',
				'orderby'        => 'ID',
				'order'          => 'DESC',
				'no_found_rows'  => false,
				'meta_query'     => array( // phpcs:ignore WordPress.DB.SlowDBQuery
					'relation' => 'OR',
					array( 'key' => self::ALT, 'compare' => 'NOT EXISTS' ),
					array( 'key' => self::ALT, 'value' => '', 'compare' => '=' ),
				),
			),
			$extra
		);
	}

	/** Images (in the Media Library) and how many have no alt text. */
	public static function counts() {
		$all  = new WP_Query( array( 'post_type' => 'attachment', 'post_status' => 'inherit', 'post_mime_type' => 'image', 'fields' => 'ids', 'posts_per_page' => 1 ) );
		$miss = new WP_Query( self::query_args( array( 'posts_per_page' => 1 ) ) );
		return array(
			'total'   => (int) $all->found_posts,
			'missing' => (int) $miss->found_posts,
		);
	}

	/** Ids of images without alt text, newest first. */
	public static function missing_ids( $limit = 20, $offset = 0, $skip_failed = false ) {
		$extra = array( 'posts_per_page' => $limit, 'offset' => $offset );
		if ( $skip_failed ) {
			// Leave out images Smart AI could not describe in the last day, so a bulk run moves on.
			$extra['meta_query'] = array( // phpcs:ignore WordPress.DB.SlowDBQuery
				'relation' => 'AND',
				self::query_args()['meta_query'],
				array(
					'relation' => 'OR',
					array( 'key' => self::FAILED, 'compare' => 'NOT EXISTS' ),
					array( 'key' => self::FAILED, 'value' => time() - DAY_IN_SECONDS, 'compare' => '<', 'type' => 'NUMERIC' ),
				),
			);
		}
		return array_map( 'intval', ( new WP_Query( self::query_args( $extra ) ) )->posts );
	}

	/* ================= suggestions from names (free) ================= */

	/** Turns "koh-kong_smart-city-1024x768.jpg" into "Koh kong smart city". */
	public static function clean_name( $s ) {
		$s = rawurldecode( wp_strip_all_tags( (string) $s ) );
		$s = preg_replace( '/\.(jpe?g|png|gif|webp|avif|bmp|tiff?|heic|heif|svg)$/i', '', $s );
		$s = preg_replace( '/(-scaled|-rotated|-e\d{10,}|-\d+x\d+|-\d{1,2})+$/i', '', $s );
		$s = preg_replace( '/[\s._\-+]+/u', ' ', $s );
		$s = trim( preg_replace( '/\s+/u', ' ', $s ) );
		if ( '' === $s ) {
			return '';
		}
		return function_exists( 'mb_strtoupper' ) ? mb_strtoupper( mb_substr( $s, 0, 1 ) ) . mb_substr( $s, 1 ) : ucfirst( $s );
	}

	/** False for camera and app names like "IMG 2041", "image 2025 04 05 11 42 19" or "Screenshot … at 10.11". */
	public static function is_meaningful( $s ) {
		$letters = preg_match_all( '/\p{L}/u', $s );
		$digits  = preg_match_all( '/\d/', $s );
		if ( $letters < 3 || $digits > $letters ) {
			return false;
		}
		// What is left once camera/app words, times and numbers are taken out must still say something.
		$generic = 'img|image|images|dsc|dscn|dscf|pxl|photo|photos|pic|picture|screenshot|screen|shot|capture|scan|scanned|untitled|whatsapp|telegram|signal|output|file|download|copy|of|new|edited|edit|final|version|v|at|am|pm|jpeg|jpg|png';
		$rest    = preg_replace( '/\b(' . $generic . ')\b|\d+/iu', ' ', $s );
		return preg_match_all( '/\p{L}/u', $rest ) >= 3;
	}

	/** A suggestion from the image title or file name, or '' when neither says anything. */
	public static function suggest( $id ) {
		$file = get_attached_file( $id );
		foreach ( array( get_post_field( 'post_title', $id ), $file ? wp_basename( $file ) : '' ) as $raw ) {
			$s = self::clean_name( $raw );
			if ( $s && self::is_meaningful( $s ) ) {
				return mb_substr( $s, 0, self::MAX_LEN );
			}
		}
		return '';
	}

	/* ================= saving ================= */

	public static function get_alt( $id ) {
		return (string) get_post_meta( $id, self::ALT, true );
	}

	public static function set_alt( $id, $alt, $source ) {
		$alt = trim( preg_replace( '/\s+/u', ' ', wp_strip_all_tags( (string) $alt ) ) );
		$alt = mb_substr( $alt, 0, self::MAX_LEN );
		self::$writing = true;
		update_post_meta( $id, self::ALT, wp_slash( $alt ) );
		self::$writing = false;
		if ( '' === $alt ) {
			delete_post_meta( $id, self::SOURCE );
		} else {
			update_post_meta( $id, self::SOURCE, $source );
		}
		delete_post_meta( $id, self::FAILED );
		return $alt;
	}

	/**
	 * Alt text written by anything else (the Media Library, an import, another plugin) belongs to a
	 * person: AI and Undo must leave it alone from then on.
	 */
	public static function on_meta( $meta_id, $id, $key, $value ) {
		if ( self::ALT !== $key || self::$writing ) {
			return;
		}
		if ( 'file' === get_post_meta( $id, self::SOURCE, true ) && count( get_post_meta( $id, self::ALT ) ) > 1 ) {
			// An importer added the real text after our file-name suggestion: only one may stay.
			global $wpdb;
			foreach ( (array) $wpdb->get_col( $wpdb->prepare( "SELECT meta_id FROM {$wpdb->postmeta} WHERE post_id = %d AND meta_key = %s AND meta_id <> %d", $id, self::ALT, $meta_id ) ) as $old ) {
				delete_metadata_by_mid( 'post', (int) $old );
			}
		}
		if ( '' === trim( (string) $value ) ) {
			delete_post_meta( $id, self::SOURCE );
		} else {
			update_post_meta( $id, self::SOURCE, 'manual' );
			delete_post_meta( $id, self::QUEUED );
		}
	}

	/** Remembers what a bulk run wrote (image id => text), so it can be undone. Keeps the last 20 runs. */
	private static function remember( array $written ) {
		global $wpdb;
		$token = strtolower( wp_generate_password( 12, false ) );
		update_option( self::BATCH . $token, $written, false );
		$old = (array) $wpdb->get_col( $wpdb->prepare( "SELECT option_name FROM {$wpdb->options} WHERE option_name LIKE %s ORDER BY option_id DESC LIMIT 500 OFFSET 20", $wpdb->esc_like( self::BATCH ) . '%' ) );
		array_map( 'delete_option', $old );
		return $token;
	}

	/** Clears the alt text a bulk run wrote, unless someone has edited it since. */
	public static function undo_batch( $token ) {
		$token = sanitize_key( (string) $token );
		$list  = (array) get_option( self::BATCH . $token, array() );
		if ( ! $list ) {
			return new WP_Error( 'featherweight_undo_gone', __( 'The list of changed images is no longer available.', 'featherweight' ) );
		}
		foreach ( $list as $k => $v ) {
			$id   = is_int( $v ) ? $v : (int) $k; // Runs from before 2.2.1 only kept the ids.
			$same = is_int( $v ) || self::get_alt( $id ) === $v;
			if ( $same && in_array( get_post_meta( $id, self::SOURCE, true ), array( 'ai', 'file' ), true ) ) {
				self::set_alt( $id, '', '' );
			}
		}
		delete_option( self::BATCH . $token );
		Featherweight::clear_page_cache();
		return true;
	}

	/* ================= Smart AI (Premium) ================= */

	/** A small copy of the image for the AI: at most 768 px, as JPEG (PNG/GIF keep transparency). */
	private static function image_payload( $id ) {
		$file = get_attached_file( $id );
		$mime = (string) get_post_mime_type( $id );
		if ( ! $file || ! is_readable( $file ) || 'image/svg+xml' === $mime ) {
			return new WP_Error( 'unsupported', __( 'This image type cannot be read.', 'featherweight' ) );
		}
		$editor = wp_get_image_editor( $file );
		if ( is_wp_error( $editor ) ) {
			return new WP_Error( 'unsupported', __( 'The server cannot open this image.', 'featherweight' ) );
		}
		$size = $editor->get_size();
		if ( $size['width'] > 768 || $size['height'] > 768 ) {
			$editor->resize( 768, 768, false );
		}
		if ( ! function_exists( 'wp_tempnam' ) ) {
			require_once ABSPATH . 'wp-admin/includes/file.php'; // Not loaded for background (cron) jobs.
		}
		$out_mime = in_array( $mime, array( 'image/png', 'image/gif' ), true ) ? 'image/png' : 'image/jpeg';
		$editor->set_quality( 72 );
		$tmp   = wp_tempnam( 'fw-alt' );
		$saved = $editor->save( $tmp, $out_mime );
		if ( is_wp_error( $saved ) || empty( $saved['path'] ) || ! is_readable( $saved['path'] ) ) {
			@unlink( $tmp ); // phpcs:ignore
			return new WP_Error( 'unsupported', __( 'The server cannot open this image.', 'featherweight' ) );
		}
		$data = base64_encode( (string) file_get_contents( $saved['path'] ) ); // phpcs:ignore
		@unlink( $saved['path'] ); // phpcs:ignore
		if ( $saved['path'] !== $tmp ) {
			@unlink( $tmp ); // phpcs:ignore
		}
		return array( 'image' => $data, 'media_type' => $out_mime );
	}

	/** Asks Smart AI to look at the image and write its alt text. Saves nothing. */
	public static function ai_alt( $id ) {
		if ( ! self::premium() ) {
			return new WP_Error( 'no_key', __( 'Writing alt text with AI is part of Prasat Premium.', 'featherweight' ) );
		}
		// Marked as failed until it works: a picture that crashes PHP is skipped next time.
		update_post_meta( $id, self::FAILED, time() );
		wp_raise_memory_limit( 'image' );
		$img = self::image_payload( $id );
		if ( is_wp_error( $img ) ) {
			return $img;
		}
		$parent = (int) wp_get_post_parent_id( $id );
		$file   = get_attached_file( $id );
		$res    = Prasat_Hub::ai_request(
			'/v1/alt',
			array_merge(
				$img,
				array(
					'filename' => $file ? wp_basename( $file ) : '',
					'title'    => get_post_field( 'post_title', $id ),
					'context'  => $parent ? wp_strip_all_tags( get_the_title( $parent ) ) : '',
					'locale'   => get_locale(),
				)
			),
			60
		);
		if ( is_wp_error( $res ) ) {
			if ( in_array( $res->get_error_code(), self::TEMPORARY, true ) ) {
				delete_post_meta( $id, self::FAILED ); // Nothing wrong with this image.
			}
			return $res;
		}
		return isset( $res['alt'] ) ? trim( wp_strip_all_tags( (string) $res['alt'] ) ) : '';
	}

	/* ================= uploads ================= */

	public static function on_add( $id ) {
		// An import brings its own alt text a moment later: don't get in its way.
		if ( ( defined( 'WP_IMPORTING' ) && WP_IMPORTING ) || ! wp_attachment_is_image( $id ) || '' !== self::get_alt( $id ) ) {
			return;
		}
		if ( self::opt( 'on_upload' ) ) {
			$s = self::suggest( $id );
			if ( $s ) {
				self::set_alt( $id, $s, 'file' );
			}
		}
		if ( self::opt( 'ai_upload' ) && self::premium() ) {
			// In the background, so uploading stays fast. A mark on the image, not one job per image:
			// importing thousands of products must not fill the site's task list.
			update_post_meta( $id, self::QUEUED, 1 );
			self::schedule( 5 );
		}
	}

	private static function schedule( $delay ) {
		if ( ! wp_next_scheduled( self::CRON ) ) {
			wp_schedule_single_event( time() + $delay, self::CRON );
		}
	}

	/** Background: describe waiting uploads for about 25 seconds, then book the next round. */
	public static function cron_ai( $id = 0 ) {
		if ( $id ) {
			update_post_meta( (int) $id, self::QUEUED, 1 ); // A job booked by an earlier version.
		}
		if ( ! self::opt( 'ai_upload' ) || ! self::premium() ) {
			delete_post_meta_by_key( self::QUEUED );
			return;
		}
		$end   = time() + 25;
		$today = gmdate( 'Y-m-d' );
		$used  = (array) get_option( 'featherweight_alt_ai_day', array() );
		$used  = isset( $used['day'] ) && $today === $used['day'] ? (int) $used['n'] : 0;
		$limit = (int) apply_filters( 'featherweight_ai_uploads_per_day', 300 );
		while ( time() < $end ) {
			$ids = get_posts( array( 'post_type' => 'attachment', 'post_status' => 'any', 'fields' => 'ids', 'posts_per_page' => 1, 'orderby' => 'ID', 'order' => 'ASC', 'meta_key' => self::QUEUED ) ); // phpcs:ignore WordPress.DB.SlowDBQuery
			if ( ! $ids ) {
				return;
			}
			if ( $used >= $limit ) {
				self::schedule( HOUR_IN_SECONDS ); // The rest waits for tomorrow.
				return;
			}
			$id    = (int) $ids[0];
			$tries = (int) get_post_meta( $id, self::QUEUED, true );
			update_post_meta( $id, self::QUEUED, $tries + 1 ); // Counted first, so an image that crashes PHP can't block the rest.
			if ( $tries > 3 || ! wp_attachment_is_image( $id ) || ( '' !== self::get_alt( $id ) && 'file' !== get_post_meta( $id, self::SOURCE, true ) ) ) {
				delete_post_meta( $id, self::QUEUED ); // Someone wrote it already, or it keeps failing.
				continue;
			}
			update_option( 'featherweight_alt_ai_day', array( 'day' => $today, 'n' => ++$used ), false );
			$before = self::get_alt( $id );
			$alt    = self::ai_alt( $id );
			if ( is_wp_error( $alt ) && in_array( $alt->get_error_code(), self::TEMPORARY, true ) ) {
				self::schedule( 15 * MINUTE_IN_SECONDS );
				return;
			}
			delete_post_meta( $id, self::QUEUED );
			wp_cache_delete( $id, 'post_meta' ); // The answer took seconds: someone may have typed meanwhile.
			if ( ! is_wp_error( $alt ) && '' !== $alt && self::get_alt( $id ) === $before ) {
				self::set_alt( $id, $alt, 'ai' );
			}
		}
		self::schedule( 30 );
	}

	/* ================= pages ================= */

	/**
	 * Images in post content that have no alt text get the one from the Media Library
	 * (pages often keep alt="" from before the image was described).
	 */
	public static function fill_img_tag( $tag, $context, $id ) {
		if ( ! $id || preg_match( '/\srole\s*=\s*["\']?(?:presentation|none)\b|\saria-hidden\s*=\s*["\']?true\b/i', $tag )
			|| preg_match( '/\salt\s*=\s*(?:"\s*[^"\s][^"]*"|\'\s*[^\'\s][^\']*\'|[^\s"\'>]+)/i', $tag ) ) {
			return $tag;
		}
		$alt = self::get_alt( $id );
		if ( '' === $alt ) {
			return $tag;
		}
		// A callback, not a replacement string: "$1" in the text must stay text.
		$attr = ' alt="' . esc_attr( $alt ) . '"';
		$put  = function () use ( $attr ) {
			return $attr;
		};
		$new = preg_replace_callback( '/\salt(?:\s*=\s*(?:"\s*"|\'\s*\'))?(?=[\s\/>])/i', $put, $tag, 1, $n );
		return $n ? $new : '<img' . $attr . substr( $tag, 4 );
	}

	/* ================= Smart AI Optimize (Prasat hub) ================= */

	/** For Prasat_Hub: the one-click fix for the image_alt check. */
	public static function fixes() {
		return array(
			'image_alt' => array(
				'apply' => array( __CLASS__, 'autofix' ),
				'undo'  => array( __CLASS__, 'undo_batch' ),
			),
		);
	}

	/**
	 * Premium: Smart AI writes alt text for as many images as fit in about 25 seconds.
	 * Without Premium: fills the ones whose file names say something.
	 */
	public static function autofix() {
		$end   = time() + 25;
		$ai    = self::premium();
		$done  = $ai ? array() : self::fill_from_names( 20 );
		$stop  = '';
		while ( $ai && time() < $end && ! $stop ) {
			$ids = self::missing_ids( 5, 0, true );
			if ( ! $ids ) {
				break;
			}
			$progress = false;
			foreach ( $ids as $id ) {
				if ( time() >= $end ) {
					break;
				}
				$alt = self::ai_alt( $id );
				if ( is_wp_error( $alt ) ) {
					if ( in_array( $alt->get_error_code(), self::TEMPORARY, true ) ) {
						$stop = $alt->get_error_message();
						break;
					}
					continue;
				}
				if ( '' !== $alt ) {
					$done[ $id ] = self::set_alt( $id, $alt, 'ai' );
					$progress = true;
				} else {
					update_post_meta( $id, self::FAILED, time() ); // Decorative or blank: let a person decide.
				}
			}
			if ( ! $progress ) {
				break;
			}
		}
		if ( ! $done ) {
			return $stop ? new WP_Error( 'featherweight_alt', $stop ) : array( 'skip' => true );
		}
		$left = self::counts()['missing'];
		Featherweight::clear_page_cache();
		$did  = $ai
			/* translators: %s: number of images */
			? sprintf( _n( 'Smart AI wrote alt text for %s image', 'Smart AI wrote alt text for %s images', count( $done ), 'featherweight' ), number_format_i18n( count( $done ) ) )
			/* translators: %s: number of images */
			: sprintf( _n( 'Added alt text from the file name to %s image', 'Added alt text from the file names to %s images', count( $done ), 'featherweight' ), number_format_i18n( count( $done ) ) );
		if ( $left ) {
			/* translators: %s: number of images */
			$did .= sprintf( __( ' (%s still need it: click again, or open Featherweight › Alt text)', 'featherweight' ), number_format_i18n( $left ) );
		}
		return array( 'ok' => true, 'did' => $did, 'undo' => self::remember( $done ) );
	}

	/* ================= the Alt text screen (AJAX) ================= */

	private static function guard() {
		check_ajax_referer( self::NONCE, 'nonce' );
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_send_json_error( array( 'message' => __( 'Not allowed.', 'featherweight' ) ), 403 );
		}
	}

	private static function item( $id ) {
		$file   = get_attached_file( $id );
		$parent = (int) wp_get_post_parent_id( $id );
		return array(
			'id'      => $id,
			'thumb'   => (string) wp_get_attachment_image_url( $id, 'thumbnail' ),
			'file'    => $file ? wp_basename( $file ) : '',
			'alt'     => self::get_alt( $id ),
			'suggest' => self::suggest( $id ),
			'used_on' => $parent ? wp_strip_all_tags( get_the_title( $parent ) ) : '',
			'edit'    => (string) get_edit_post_link( $id, 'raw' ),
			'failed'  => (bool) get_post_meta( $id, self::FAILED, true ),
		);
	}

	public static function ajax_list() {
		self::guard();
		$page = max( 1, (int) ( $_POST['page'] ?? 1 ) ); // phpcs:ignore WordPress.Security.NonceVerification
		$ids  = self::missing_ids( 20, ( $page - 1 ) * 20 );
		wp_send_json_success( array( 'items' => array_map( array( __CLASS__, 'item' ), $ids ), 'counts' => self::counts(), 'page' => $page ) );
	}

	/** For "Write all with AI": the next image Smart AI hasn't failed on in the last day. */
	public static function ajax_next() {
		self::guard();
		$ids = self::missing_ids( 1, 0, true );
		wp_send_json_success( array( 'id' => $ids ? $ids[0] : 0, 'counts' => self::counts() ) );
	}

	public static function ajax_save() {
		self::guard();
		$id = (int) ( $_POST['id'] ?? 0 ); // phpcs:ignore WordPress.Security.NonceVerification
		if ( ! $id || ! wp_attachment_is_image( $id ) ) {
			wp_send_json_error( array( 'message' => __( 'Image not found.', 'featherweight' ) ), 404 );
		}
		$alt = self::set_alt( $id, wp_unslash( $_POST['alt'] ?? '' ), 'manual' ); // phpcs:ignore WordPress.Security.NonceVerification, WordPress.Security.ValidatedSanitizedInput
		if ( class_exists( 'Slipstream_Cache' ) && wp_get_post_parent_id( $id ) ) {
			Slipstream_Cache::purge_post( wp_get_post_parent_id( $id ) );
		}
		wp_send_json_success( array( 'alt' => $alt, 'counts' => self::counts() ) );
	}

	/** Premium: Smart AI writes the alt text for one image and saves it. */
	public static function ajax_ai() {
		self::guard();
		@set_time_limit( 90 ); // phpcs:ignore
		$id = (int) ( $_POST['id'] ?? 0 ); // phpcs:ignore WordPress.Security.NonceVerification
		if ( ! $id || ! wp_attachment_is_image( $id ) ) {
			wp_send_json_error( array( 'message' => __( 'Image not found.', 'featherweight' ) ), 404 );
		}
		$alt = self::ai_alt( $id );
		if ( is_wp_error( $alt ) ) {
			wp_send_json_error( array( 'code' => $alt->get_error_code(), 'message' => $alt->get_error_message() ) );
		}
		if ( '' === $alt ) {
			update_post_meta( $id, self::FAILED, time() );
			wp_send_json_error( array( 'code' => 'empty', 'message' => __( 'Smart AI thinks this image is decorative. Write the alt text yourself if it shows something.', 'featherweight' ) ) );
		}
		wp_send_json_success( array( 'alt' => self::set_alt( $id, $alt, 'ai' ), 'counts' => self::counts() ) );
	}

	/** Fills every image whose file name or title says something. Free. */
	public static function ajax_files() {
		self::guard();
		$done = self::fill_from_names( 25 );
		if ( $done ) {
			Featherweight::clear_page_cache();
		}
		wp_send_json_success( array( 'filled' => count( $done ), 'undo' => $done ? self::remember( $done ) : '', 'counts' => self::counts() ) );
	}

	/** Goes through every image without alt text, newest first. Returns image id => text written. */
	private static function fill_from_names( $seconds ) {
		$end  = time() + $seconds;
		$done = array();
		$skip = 0; // Images left as they are stay in the list: step over them.
		while ( time() < $end ) {
			$ids = self::missing_ids( 200, $skip );
			if ( ! $ids ) {
				break;
			}
			foreach ( $ids as $id ) {
				$s = self::suggest( $id );
				if ( '' !== $s ) {
					$done[ $id ] = self::set_alt( $id, $s, 'file' );
				} else {
					$skip++;
				}
			}
		}
		return $done;
	}

	/** "Write all with AI" is over: remember what it wrote, so the whole run can be undone. */
	public static function ajax_batch() {
		self::guard();
		$written = array();
		foreach ( array_slice( array_map( 'intval', explode( ',', (string) wp_unslash( $_POST['ids'] ?? '' ) ) ), 0, 5000 ) as $id ) { // phpcs:ignore WordPress.Security.NonceVerification, WordPress.Security.ValidatedSanitizedInput
			if ( $id && 'ai' === get_post_meta( $id, self::SOURCE, true ) ) {
				$written[ $id ] = self::get_alt( $id );
			}
		}
		if ( $written ) {
			Featherweight::clear_page_cache();
		}
		wp_send_json_success( array( 'undo' => $written ? self::remember( $written ) : '' ) );
	}

	public static function ajax_undo() {
		self::guard();
		$r = self::undo_batch( sanitize_key( wp_unslash( $_POST['token'] ?? '' ) ) ); // phpcs:ignore WordPress.Security.NonceVerification
		if ( is_wp_error( $r ) ) {
			wp_send_json_error( array( 'message' => $r->get_error_message() ) );
		}
		wp_send_json_success( array( 'counts' => self::counts() ) );
	}
}
