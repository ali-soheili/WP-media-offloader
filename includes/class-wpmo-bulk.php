<?php
/**
 * Background retry queue (WP-Cron) and batch jobs for migrating the
 * existing library. Batch jobs are shared by the admin page (AJAX) and WP-CLI.
 */

defined( 'ABSPATH' ) || exit;

class WPMO_Bulk {

	const CRON_HOOK = 'wwpmo_process_queue';

	/** @var WPMO_Bulk */
	private static $instance;

	public static function instance() {
		if ( ! self::$instance ) {
			self::$instance = new self();
		}
		return self::$instance;
	}

	public function init() {
		add_filter( 'cron_schedules', array( $this, 'schedules' ) );
		add_action( self::CRON_HOOK, array( $this, 'process_queue' ) );
		add_action( 'wp_ajax_wpmo_bulk', array( $this, 'ajax_bulk' ) );
		add_action( 'init', array( __CLASS__, 'schedule' ) );
	}

	public function schedules( $s ) {
		$s['wwpmo_five_minutes'] = array( 'interval' => 300, 'display' => 'Every 5 minutes (WP Media Offloader)' );
		return $s;
	}

	public static function schedule() {
		if ( ! wp_next_scheduled( self::CRON_HOOK ) ) {
			wp_schedule_event( time() + 300, 'wwpmo_five_minutes', self::CRON_HOOK );
		}
	}

	/** Asks WP-Cron to run the queue soon (used after a failed or background upload). */
	public static function kick() {
		// WordPress ignores this if the same event is already due within 10 minutes.
		wp_schedule_single_event( time() + 10, self::CRON_HOOK );
	}

	/** Uploads items marked "pending" (failed sync uploads and background-mode uploads). */
	public function process_queue() {
		if ( ! WPMO_Settings::is_configured() ) {
			return;
		}
		$ids   = get_posts( array(
			'post_type'      => 'attachment',
			'post_status'    => 'any',
			'fields'         => 'ids',
			'posts_per_page' => 25,
			'orderby'        => 'ID',
			'order'          => 'ASC',
			'meta_key'       => '_wpmo_status',
			'meta_value'     => 'pending',
		) );
		$start = time();
		foreach ( $ids as $id ) {
			if ( time() - $start > 40 ) {
				break;
			}
			$res = WPMO_Offloader::instance()->offload( $id );
			if ( is_wp_error( $res ) ) {
				WPMO_Offloader::mark_pending( $id, $res->get_error_message() );
			}
		}
	}

	/* ------------------------------------------------------------------ */
	/* Stats and batch jobs                                                */
	/* ------------------------------------------------------------------ */

	private static function mime_sql() {
		return WPMO_Settings::get( 'only_images' ) ? " AND p.post_mime_type LIKE 'image/%'" : '';
	}

	public static function stats() {
		global $wpdb;
		$mime  = self::mime_sql();
		$total = (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$wpdb->posts} p WHERE p.post_type = 'attachment'{$mime}" );
		$by    = $wpdb->get_results(
			"SELECT m.meta_value AS status, COUNT(*) AS n FROM {$wpdb->postmeta} m
			 INNER JOIN {$wpdb->posts} p ON p.ID = m.post_id
			 WHERE m.meta_key = '_wpmo_status' AND p.post_type = 'attachment'{$mime}
			 GROUP BY m.meta_value",
			OBJECT_K
		);
		$done    = isset( $by['done'] ) ? (int) $by['done']->n : 0;
		$pending = isset( $by['pending'] ) ? (int) $by['pending']->n : 0;
		$failed  = isset( $by['failed'] ) ? (int) $by['failed']->n : 0;
		return array(
			'total'     => $total,
			'offloaded' => $done,
			'pending'   => $pending,
			'failed'    => $failed,
			'remaining' => max( 0, $total - $done ),
		);
	}

	/**
	 * Next batch of attachment IDs (ID > $cursor) for a job.
	 *
	 * Jobs: offload | mark | delete_local | retry
	 */
	public static function next_ids( $job, $cursor, $limit ) {
		global $wpdb;
		$mime = self::mime_sql();
		switch ( $job ) {
			case 'delete_local':
				$where = "EXISTS (SELECT 1 FROM {$wpdb->postmeta} m WHERE m.post_id = p.ID AND m.meta_key = '_wpmo_offloaded')";
				break;
			case 'retry':
				$where = "EXISTS (SELECT 1 FROM {$wpdb->postmeta} m WHERE m.post_id = p.ID AND m.meta_key = '_wpmo_status' AND m.meta_value IN ('pending','failed'))";
				break;
			default: // offload, mark
				$where = "NOT EXISTS (SELECT 1 FROM {$wpdb->postmeta} m WHERE m.post_id = p.ID AND m.meta_key = '_wpmo_offloaded')";
		}
		return array_map( 'intval', $wpdb->get_col( $wpdb->prepare(
			"SELECT p.ID FROM {$wpdb->posts} p WHERE p.post_type = 'attachment' AND p.ID > %d AND {$where}{$mime} ORDER BY p.ID ASC LIMIT %d",
			$cursor,
			$limit
		) ) );
	}

	/**
	 * Runs one batch. Returns array( processed, ok, errors[], cursor, finished ).
	 */
	public static function run_batch( $job, $cursor, $limit, $opts = array(), $time_limit = 20 ) {
		$opts   = wp_parse_args( $opts, array( 'verify' => false, 'delete_local' => null ) );
		$ids    = self::next_ids( $job, $cursor, $limit );
		$start  = microtime( true );
		$result = array( 'processed' => 0, 'ok' => 0, 'errors' => array(), 'cursor' => $cursor, 'finished' => empty( $ids ) );
		$off    = WPMO_Offloader::instance();

		foreach ( $ids as $id ) {
			if ( microtime( true ) - $start > $time_limit ) {
				break;
			}
			$result['cursor'] = $id;
			$result['processed']++;

			if ( 'delete_local' === $job ) {
				WPMO_Offloader::delete_local( $id, 'all' );
				$result['ok']++;
				continue;
			}

			$args = array();
			if ( 'retry' === $job ) {
				delete_post_meta( $id, '_wpmo_attempts' );
			}
			if ( 'mark' === $job ) {
				$args = array( 'mark_only' => true, 'verify' => (bool) $opts['verify'] );
			}
			if ( null !== $opts['delete_local'] ) {
				$args['delete_local'] = $opts['delete_local'];
			}
			$res = $off->offload( $id, null, $args );
			if ( is_wp_error( $res ) ) {
				WPMO_Offloader::mark_pending( $id, $res->get_error_message() );
				$result['errors'][] = '#' . $id . ': ' . $res->get_error_message();
			} else {
				$result['ok']++;
			}
		}
		return $result;
	}

	public function ajax_bulk() {
		check_ajax_referer( 'wpmo_bulk', 'nonce' );
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_send_json_error( 'forbidden', 403 );
		}
		$job = sanitize_key( $_POST['job'] ?? '' );
		if ( ! in_array( $job, array( 'offload', 'mark', 'delete_local', 'retry' ), true ) ) {
			wp_send_json_error( 'bad job' );
		}
		@set_time_limit( 120 );
		$cursor = absint( $_POST['cursor'] ?? 0 );
		$limit  = max( 1, min( 200, absint( $_POST['batch'] ?? 20 ) ) );
		$opts   = array(
			'verify'       => ! empty( $_POST['verify'] ),
			'delete_local' => ( 'mark' === $job && empty( $_POST['delete_after_mark'] ) ) ? 'none' : null,
		);
		$res          = self::run_batch( $job, $cursor, $limit, $opts );
		$res['stats'] = self::stats();
		wp_send_json_success( $res );
	}
}
