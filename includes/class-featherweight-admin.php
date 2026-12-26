<?php
/**
 * Featherweight admin screen (Prasat Digital UI kit): Media → Featherweight.
 *
 * @package Featherweight
 */

defined( 'ABSPATH' ) || exit;

class Featherweight_Admin {

	const SLUG = 'featherweight';

	public static function init() {
		add_action( 'admin_menu', array( __CLASS__, 'menu' ) );
		add_action( 'admin_enqueue_scripts', array( __CLASS__, 'assets' ) );
		add_filter( 'admin_body_class', array( __CLASS__, 'body_class' ) );
		add_filter( 'plugin_action_links_' . plugin_basename( FEATHERWEIGHT_FILE ), array( __CLASS__, 'links' ) );
	}

	public static function menu() {
		add_submenu_page( Prasat_Hub::SLUG, 'Featherweight', 'Featherweight', 'manage_options', self::SLUG, array( __CLASS__, 'page' ) );
	}

	public static function links( $links ) {
		array_unshift( $links, '<a href="' . esc_url( admin_url( 'admin.php?page=' . self::SLUG ) ) . '">' . esc_html__( 'Optimize', 'featherweight' ) . '</a>' );
		return $links;
	}

	private static function on_page() {
		return isset( $_GET['page'] ) && self::SLUG === $_GET['page']; // phpcs:ignore
	}

	public static function tab() {
		return isset( $_GET['tab'] ) && 'alt' === $_GET['tab'] ? 'alt' : 'optimize'; // phpcs:ignore WordPress.Security.NonceVerification
	}

	public static function body_class( $c ) {
		return self::on_page() ? $c . ' pd-body' : $c;
	}

	public static function total( $mimes ) {
		$q = new WP_Query( array( 'post_type' => 'attachment', 'post_status' => 'inherit', 'post_mime_type' => $mimes, 'posts_per_page' => 1, 'fields' => 'ids' ) );
		return (int) $q->found_posts;
	}

	/** Numbers for the screen: what is left, the totals and the overall percentage. */
	public static function state() {
		$img     = Featherweight::image_engine();
		$ff      = Featherweight::ffmpeg();
		$c       = Featherweight::counts();
		$img_tot = self::total( Featherweight::image_mimes() );
		$vid_tot = self::total( Featherweight::video_mimes() );
		$img_left = $img ? $c['images'] : 0;
		$vid_left = $ff ? $c['videos'] + $c['videosRunning'] : 0;
		$blocked  = ( $img ? 0 : $c['images'] ) + ( $ff ? 0 : $c['videos'] + $c['videosRunning'] ); // The server can't convert these.
		$all      = max( 1, $img_tot + $vid_tot );
		return array(
			'img'      => $img,
			'ff'       => $ff,
			'img_tot'  => $img_tot,
			'vid_tot'  => $vid_tot,
			'img_left' => $img_left,
			'vid_left' => $vid_left,
			'todo'     => $img_left + $vid_left,
			'blocked'  => $blocked,
			'failed'   => $c['imagesFailed'],
			'all'      => $all,
			'pct'      => (int) round( ( 1 - ( $img_left + $vid_left + $blocked ) / $all ) * 100 ),
		);
	}

	public static function assets( $hook ) {
		if ( ! self::on_page() ) {
			return;
		}
		$v = FEATHERWEIGHT_VERSION . '.' . (int) @filemtime( FEATHERWEIGHT_DIR . 'assets/admin.js' ) . (int) @filemtime( FEATHERWEIGHT_DIR . 'assets/admin.css' ); // phpcs:ignore
		wp_enqueue_style( 'featherweight-ui', FEATHERWEIGHT_URL . 'assets/prasat-ui.css', array(), $v );
		wp_enqueue_style( 'featherweight-admin', FEATHERWEIGHT_URL . 'assets/admin.css', array( 'featherweight-ui' ), $v );
		wp_enqueue_script( 'featherweight-ui', FEATHERWEIGHT_URL . 'assets/prasat-ui.js', array(), $v, true );
		wp_enqueue_script( 'featherweight-admin', FEATHERWEIGHT_URL . 'assets/admin.js', array( 'featherweight-ui' ), $v, true );
		if ( 'alt' === self::tab() ) {
			wp_enqueue_script( 'featherweight-alt', FEATHERWEIGHT_URL . 'assets/alt.js', array( 'featherweight-ui' ), $v . (int) @filemtime( FEATHERWEIGHT_DIR . 'assets/alt.js' ), true ); // phpcs:ignore
			wp_localize_script(
				'featherweight-alt',
				'FeatherweightAlt',
				array(
					'ajax'    => admin_url( 'admin-ajax.php' ),
					'nonce'   => wp_create_nonce( Featherweight_Alt::NONCE ),
					'premium' => Featherweight_Alt::premium(),
					'i18n'    => array(
						'save' => __( 'Save', 'featherweight' ),
						'saved' => __( 'Saved', 'featherweight' ),
						'useIt' => __( 'Use suggestion', 'featherweight' ),
						'writeAi' => __( 'Write with AI', 'featherweight' ),
						'writing' => __( 'Writing…', 'featherweight' ),
						'noSuggest' => __( 'The file name says nothing useful: write it yourself.', 'featherweight' ),
						'noSuggestAi' => __( 'The file name says nothing useful: write it yourself or use AI.', 'featherweight' ),
						'usedOn' => __( 'Used on: %s', 'featherweight' ),
						'none' => __( 'Every image has alt text. Well done.', 'featherweight' ),
						'loading' => __( 'Loading images…', 'featherweight' ),
						'filled1' => __( 'Added alt text to 1 image from its file name.', 'featherweight' ),
						'filled' => __( 'Added alt text to %d images from their file names.', 'featherweight' ),
						'filledNone' => __( 'No file names were descriptive enough. Use Write with AI, or type the alt text.', 'featherweight' ),
						'undo' => __( 'Undo', 'featherweight' ),
						'undone' => __( 'Undone.', 'featherweight' ),
						'bulkRun' => __( 'Smart AI is writing alt text: %1$d done, %2$d left. Keep this page open.', 'featherweight' ),
						'bulkDone1' => __( 'Smart AI wrote alt text for 1 image.', 'featherweight' ),
						'bulkDone' => __( 'Smart AI wrote alt text for %d images.', 'featherweight' ),
						'bulkStop' => __( 'Stopped. %d images done.', 'featherweight' ),
						'stop' => __( 'Stop', 'featherweight' ),
						'error' => __( 'Something went wrong. Please try again.', 'featherweight' ),
						'prev' => __( 'Newer', 'featherweight' ),
						'next' => __( 'Older', 'featherweight' ),
						'page' => __( 'Page %1$d of %2$d', 'featherweight' ),
						'altFor' => __( 'Alt text for %s', 'featherweight' ),
					),
				)
			);
		}
		$st = self::state();
		wp_localize_script(
			'featherweight-admin',
			'Featherweight',
			array(
				'ajax'  => admin_url( 'admin-ajax.php' ),
				'nonce' => wp_create_nonce( Featherweight::NONCE ),
				'total' => $st['all'],
				'blocked' => $st['blocked'],
				'i18n'  => array(
					'running'      => __( 'Optimizing… keep this page open', 'featherweight' ),
					'videoRunning' => __( 'Converting a video in the background…', 'featherweight' ),
					'paused'       => __( 'Paused', 'featherweight' ),
					'done'         => __( 'All done', 'featherweight' ),
					'allDone'      => __( 'Everything is optimized', 'featherweight' ),
					'doneLead'     => __( 'New uploads are converted automatically. Use Re-optimize all after changing the quality settings.', 'featherweight' ),
					'savedTotal'   => __( 'All media optimized. Saved %s.', 'featherweight' ),
					'lost'         => __( 'Lost connection to the server. Press Optimize everything to resume.', 'featherweight' ),
					'error'        => __( 'Error:', 'featherweight' ),
					'image'        => __( 'Image', 'featherweight' ),
					'video'        => __( 'Video', 'featherweight' ),
					'optimized'    => __( '%s%% of media optimized', 'featherweight' ),
					'confirmReset' => __( 'Re-optimize every image and video with the current settings? Originals are kept.', 'featherweight' ),
					'leave'        => __( 'Optimization is still running.', 'featherweight' ),
					'expired'      => __( 'Your session has expired. Reload the page and press Optimize everything to continue.', 'featherweight' ),
					'statusOk'     => __( 'Done', 'featherweight' ),
					'statusRun'    => __( 'Working', 'featherweight' ),
					'statusWarn'   => __( 'Problem', 'featherweight' ),
				),
			)
		);
	}

	public static function page() {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'Sorry, you are not allowed to access this page.', 'featherweight' ) );
		}
		$st          = self::state();
		$o           = wp_parse_args( (array) get_option( Featherweight::OPT, array() ), Featherweight::defaults() );
		$tab         = self::tab();
		$alt_missing = Featherweight_Alt::counts()['missing'];
		include FEATHERWEIGHT_DIR . ( 'alt' === $tab ? 'views/alt.php' : 'views/page.php' );
	}

	/** A setting row with a switch (Prasat kit). */
	public static function switch_row( $key, $title, $desc, $on ) {
		printf(
			'<div class="pd-row"><div class="pd-row__text"><label class="pd-row__title" for="fw-%1$s">%2$s</label><p class="pd-row__desc" id="fw-%1$s-h">%3$s</p></div><div class="pd-row__control"><span class="pd-switch"><input type="checkbox" role="switch" id="fw-%1$s" name="%4$s[%1$s]" value="1" aria-describedby="fw-%1$s-h"%5$s><span></span></span></div></div>',
			esc_attr( $key ),
			esc_html( $title ),
			esc_html( $desc ),
			esc_attr( Featherweight::OPT ),
			checked( (bool) $on, true, false )
		);
	}

	/**
	 * Findings for the Prasat Digital one-click site check (Prasat_Hub::run_check).
	 */
	public static function health() {
		$st   = self::state();
		$page = admin_url( 'admin.php?page=featherweight' );
		$out  = array();
		$out[] = array( 'id' => 'webp_engine', 'status' => $st['img'] ? 'pass' : 'warn', 'severity' => 'medium', 'title' => __( 'The server can make WebP images', 'featherweight' ), 'bad_title' => __( 'The server can\'t make WebP images', 'featherweight' ), 'detail' => $st['img'] ? '' : __( 'PHP has no WebP support (GD or Imagick). Ask your host to enable it.', 'featherweight' ) );
		if ( $st['img'] ) {
			$out[] = array( 'id' => 'images_optimized', 'status' => $st['img_left'] ? 'warn' : 'pass', 'severity' => 'low', 'title' => __( 'Images are optimized', 'featherweight' ), 'bad_title' => __( 'Images are not optimized yet', 'featherweight' ), 'detail' => $st['img_left'] ? sprintf( __( '%d images are still in their original, heavier format.', 'featherweight' ), $st['img_left'] ) : ( $st['failed'] ? sprintf( /* translators: 1: number of images, 2: number of images */ __( 'All %1$d images were processed; %2$d could not be converted and stay as they are.', 'featherweight' ), $st['img_tot'], $st['failed'] ) : sprintf( __( 'All %d images were processed.', 'featherweight' ), $st['img_tot'] ) ), 'fix_url' => $page, 'fix_label' => __( 'Optimize', 'featherweight' ) );
		}
		$alt = Featherweight_Alt::counts();
		if ( $alt['total'] ) {
			$out[] = array(
				'id'        => 'image_alt',
				'status'    => $alt['missing'] ? 'warn' : 'pass',
				'severity'  => $alt['missing'] * 2 > $alt['total'] ? 'medium' : 'low',
				'title'     => __( 'Images have alt text', 'featherweight' ),
				'bad_title' => __( 'Images are missing alt text', 'featherweight' ),
				/* translators: 1: images without alt text, 2: all images */
				'detail'    => $alt['missing'] ? sprintf( __( '%1$d of %2$d images have no alt text. Screen readers and Google use it to understand your images.', 'featherweight' ), $alt['missing'], $alt['total'] ) : sprintf( __( 'All %d images have alt text.', 'featherweight' ), $alt['total'] ),
				'fix_url'   => admin_url( 'admin.php?page=featherweight&tab=alt' ),
				'fix_label' => __( 'Add alt text', 'featherweight' ),
			);
		}
		if ( $st['vid_tot'] && ! $st['ff'] ) {
			$out[] = array( 'id' => 'video_engine', 'status' => 'info', 'severity' => 'low', 'title' => __( 'Videos stay in their original format', 'featherweight' ), 'detail' => sprintf( __( 'Your server has no ffmpeg, so %d videos can\'t be converted to WebM. Ask your host if you want lighter videos.', 'featherweight' ), $st['vid_tot'] ) );
		}
		return $out;
	}

	/** Numbers for the Prasat Digital dashboard (Prasat_Hub::render). */
	public static function dashboard() {
		$st = self::state();
		if ( ! $st['img'] ) {
			$line = __( 'This server can\'t convert images yet.', 'featherweight' );
		} elseif ( ! $st['img_tot'] ) {
			$line = __( 'No images to convert yet.', 'featherweight' );
		} elseif ( $st['img_left'] ) {
			/* translators: 1: images left, 2: all images */
			$line = sprintf( __( '%1$s of %2$s images still need converting.', 'featherweight' ), number_format_i18n( $st['img_left'] ), number_format_i18n( $st['img_tot'] ) );
		} else {
			/* translators: %s: number of images */
			$line = $st['failed'] ? sprintf( _n( '%s image could not be converted.', '%s images could not be converted.', $st['failed'], 'featherweight' ), number_format_i18n( $st['failed'] ) ) : __( 'All images are converted.', 'featherweight' );
		}
		return array(
			'tiles' => array(
				array(
					'line'  => $line,
					'area'  => __( 'Images', 'featherweight' ),
					'value' => (int) $st['pct'] . '%',
					'label' => __( 'media optimized', 'featherweight' ),
					'sub'   => sprintf( __( '%d images', 'featherweight' ), $st['img_tot'] ) . ( $st['vid_tot'] ? ' · ' . ( $st['ff'] ? sprintf( __( '%d videos', 'featherweight' ), $st['vid_tot'] ) : __( 'videos stay MP4', 'featherweight' ) ) : '' ),
					'tone'  => ! $st['img'] ? 'bad' : ( $st['img_left'] ? 'warn' : 'ok' ),
					'url'   => admin_url( 'admin.php?page=featherweight' ),
				),
			),
		);
	}
}
