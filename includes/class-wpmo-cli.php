<?php
/**
 * WP-CLI commands — the recommended way to migrate 20,000+ attachments.
 *
 *   wp wpmo status
 *   wp wpmo test
 *   wp wpmo offload [--batch=<n>] [--keep-local] [--limit=<n>]
 *   wp wpmo mark [--verify] [--delete-local] [--batch=<n>]
 *   wp wpmo delete-local [--yes]
 *   wp wpmo retry
 */

defined( 'ABSPATH' ) || exit;

class WPMO_CLI {

	/**
	 * Shows how many attachments are on the media server.
	 */
	public function status() {
		$s = WPMO_Bulk::stats();
		WP_CLI\Utils\format_items( 'table', array( $s ), array_keys( $s ) );
	}

	/**
	 * Tests the connection: uploads, reads back over HTTP and deletes a file.
	 */
	public function test() {
		$t = WPMO_Transport::create();
		if ( is_wp_error( $t ) ) {
			WP_CLI::error( $t->get_error_message() );
		}
		$c = $t->connect();
		if ( is_wp_error( $c ) ) {
			WP_CLI::error( $c->get_error_message() );
		}
		WP_CLI::log( 'Connected. Login folder: ' . $t->home() );
		WP_CLI::log( 'Remote folder: ' . $t->abs( WPMO_Settings::remote_root() ) );
		$name = 'wpmo-test-' . strtolower( wp_generate_password( 8, false ) ) . '.txt';
		$body = 'pmo ' . wp_generate_password( 12, false );
		$tmp  = wp_tempnam( $name );
		file_put_contents( $tmp, $body );
		$res = $t->put( $tmp, WPMO_Settings::remote_path( $name ) );
		@unlink( $tmp );
		if ( is_wp_error( $res ) ) {
			WP_CLI::error( $res->get_error_message() );
		}
		$r = wp_remote_get( WPMO_Settings::public_url( $name ), array( 'timeout' => 20 ) );
		$t->delete( WPMO_Settings::remote_path( $name ) );
		if ( is_wp_error( $r ) || trim( wp_remote_retrieve_body( $r ) ) !== $body ) {
			WP_CLI::error( 'Uploaded, but could not read it back at ' . WPMO_Settings::public_url( $name ) . '. Check the remote folder and the media URL.' );
		}
		WP_CLI::success( 'Upload and public URL both work.' );
	}

	/**
	 * Uploads every attachment that is not on the media server yet.
	 *
	 * ## OPTIONS
	 *
	 * [--batch=<n>]
	 * : Attachments per batch. Default 50.
	 *
	 * [--keep-local]
	 * : Do not delete local copies (ignores the setting).
	 *
	 * [--limit=<n>]
	 * : Stop after this many attachments (for a trial run).
	 */
	public function offload( $args, $assoc ) {
		$opts = array();
		if ( isset( $assoc['keep-local'] ) ) {
			$opts['delete_local'] = 'none';
		}
		$this->loop( 'offload', $assoc, $opts );
	}

	/**
	 * Marks attachments as offloaded WITHOUT uploading (you copied the files yourself).
	 *
	 * ## OPTIONS
	 *
	 * [--verify]
	 * : Check that each file opens on the media URL before marking.
	 *
	 * [--delete-local]
	 * : Delete local copies after marking.
	 *
	 * [--batch=<n>]
	 * : Attachments per batch. Default 50.
	 *
	 * [--limit=<n>]
	 * : Stop after this many attachments.
	 */
	public function mark( $args, $assoc ) {
		$opts = array(
			'verify'       => isset( $assoc['verify'] ),
			'delete_local' => isset( $assoc['delete-local'] ) ? 'all' : 'none',
		);
		$this->loop( 'mark', $assoc, $opts );
	}

	/**
	 * Deletes local copies of every offloaded attachment.
	 *
	 * ## OPTIONS
	 *
	 * [--yes]
	 * : Skip the confirmation.
	 *
	 * @subcommand delete-local
	 */
	public function delete_local( $args, $assoc ) {
		WP_CLI::confirm( 'Delete LOCAL copies of all offloaded files? (Files on the media server stay.)', $assoc );
		$this->loop( 'delete_local', $assoc, array() );
	}

	/**
	 * Retries every waiting or failed attachment.
	 */
	public function retry( $args, $assoc ) {
		$this->loop( 'retry', $assoc, array() );
	}

	private function loop( $job, $assoc, $opts ) {
		if ( 'delete_local' !== $job && 'mark' !== $job && ! WPMO_Settings::is_configured() ) {
			WP_CLI::error( 'Configure the connection in Settings → Media Offloader first.' );
		}
		$batch  = max( 1, (int) ( $assoc['batch'] ?? 50 ) );
		$limit  = isset( $assoc['limit'] ) ? (int) $assoc['limit'] : 0;
		$stats  = WPMO_Bulk::stats();
		$total  = 'delete_local' === $job ? $stats['offloaded'] : ( 'retry' === $job ? $stats['pending'] + $stats['failed'] : $stats['remaining'] );
		$total  = $limit ? min( $limit, $total ) : $total;
		$bar    = WP_CLI\Utils\make_progress_bar( 'Working', max( 1, $total ) );
		$cursor = 0;
		$done   = 0;
		$ok     = 0;
		$errors = 0;

		while ( true ) {
			$take = $limit ? min( $batch, $limit - $done ) : $batch;
			if ( $take <= 0 ) {
				break;
			}
			$r = WPMO_Bulk::run_batch( $job, $cursor, $take, $opts, 600 );
			foreach ( $r['errors'] as $e ) {
				WP_CLI::warning( $e );
			}
			$done   += $r['processed'];
			$ok     += $r['ok'];
			$errors += count( $r['errors'] );
			$cursor  = $r['cursor'];
			for ( $i = 0; $i < $r['processed']; $i++ ) {
				$bar->tick();
			}
			if ( $r['finished'] || 0 === $r['processed'] ) {
				break;
			}
			// Keep memory low on big libraries.
			wp_cache_flush();
		}
		$bar->finish();
		WP_CLI::success( sprintf( 'Processed %d, OK %d, errors %d.', $done, $ok, $errors ) );
	}
}
