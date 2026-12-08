<?php
/**
 * WHAT IS THIS FILE?
 *
 * Takes one site's public PDFs through Equalify Iris and puts the tagged version
 * of each one at the original's own address. Which PDFs are public is Equalify_Iris_Discovery's
 * job; a PDF that is not is never uploaded.
 *
 * WHERE THE STATE LIVES
 *
 * On the attachment, as post meta. A PDF with no status has never been asked
 * about. Otherwise it is one of:
 *
 *   queued   waiting to be uploaded
 *   working  uploaded; Iris is converting it, or we are waiting for the tags
 *   tagged   the tagged version is at the PDF's address
 *   failed   Iris could not tag it; the reason is saved with it
 *   removed  a site admin deleted the tagged version, so automatic tagging leaves
 *            this PDF alone until somebody asks again
 *
 * HOW THE WORK GETS DONE
 *
 * Iris takes minutes per PDF, so nothing happens during the request that asked
 * for it. Asking makes the site due, and Equalify_Iris_Runner gives each due site
 * a slice of its next run:
 *
 *   1. Reads content written before the plugin was active, for PDF links.
 *   2. If automatic tagging is on, queues public PDFs nobody has asked about.
 *   3. Checks on PDFs Iris is working on.
 *   4. Uploads queued PDFs, if they are still public, while the network has room
 *      at Iris.
 *   5. Fetches the tags for one PDF that is ready, with whatever time the run has
 *      left. Iris can take minutes to answer, so this goes last.
 *
 * THE TAGGED FILE
 *
 * Written over the original, at the same address. A link to a file in the
 * uploads folder is answered by the web server without WordPress running, and
 * some hosts, Pantheon among them, give a plugin no way to redirect it. So the
 * only way old links, bookmarks and search results get the tagged version is
 * for the file at that address to be the tagged version.
 *
 * The original is kept beside it, as `name-iris-original.pdf`, a plain file and
 * not an attachment, so it never appears in the media library. Deleting the
 * tagged version puts it back; so does deleting the plugin. Deactivating leaves
 * the tagged versions where they are.
 *
 * What was written is remembered by its checksum. If anything else replaces the
 * file afterwards, such as a media-replace plugin, the new file is never
 * overwritten with the old one, nor tagged from the old one.
 *
 * 0.2.x and earlier saved the tagged version as a second file,
 * `name-accessible.pdf`, and pointed links at it. The job moves those into
 * place, a few at a time (see move_old_copies()).
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class Equalify_Iris_Tagger {

	const QUEUED  = 'queued';
	const WORKING = 'working';
	const TAGGED  = 'tagged';
	const FAILED  = 'failed';
	const REMOVED = 'removed';

	const META_STATUS   = '_equalify_iris_status';
	const META_SESSION  = '_equalify_iris_session';
	const META_ERROR    = '_equalify_iris_error';
	const META_ATTEMPTS = '_equalify_iris_attempts';
	const META_ORIGINAL = '_equalify_iris_original';
	const META_HASH     = '_equalify_iris_hash';
	const META_SENT     = '_equalify_iris_sent';
	const META_WARNINGS = '_equalify_iris_warnings';
	const META_SINCE    = '_equalify_iris_since';
	const META_STAGE    = '_equalify_iris_stage';

	/** 0.2.x's separate tagged copy, until move_old_copies() moves it into place. */
	const META_FILE = '_equalify_iris_file';

	/** Option: no moving 0.2.x copies until then, because the last one could not be written. */
	const MOVE_PAUSED = 'equalify_iris_move_paused';

	/** 0.2.x copies moved into place per run. */
	const MOVE_BATCH = 10;

	/** Option: this site has no 0.2.x copies left, so next_due() stops asking. */
	const MOVED = 'equalify_iris_moved';

	/** Site option: the page limit this site last retried its too-long PDFs for. */
	const PAGES_SEEN = 'equalify_iris_pages_seen';

	/** Site option: the last PDF retried for the new limit, so a run cut short carries on after it. */
	const PAGES_AFTER = 'equalify_iris_pages_after';

	/** Failed PDFs looked at per query when retrying for a new page limit. */
	const RETRY_BATCH = 50;

	/**
	 * Iris's sentence when a PDF has too many pages, such as "This PDF has 30
	 * pages; the maximum supported is 25. Please split it." The first number is
	 * the PDF's page count.
	 */
	const TOO_LONG = '/\b(\d+) pages?\b.*\bmaximum\b/i';

	/** What remove() did. */
	const RESTORED = 'restored';
	const REPLACED = 'replaced';

	/** PDFs at Iris at once, per site, so one site cannot take every slot. */
	const MAX_WORKING = 2;

	/** Problems in a row (Iris down, busy, timing out) before giving up on a PDF. */
	const MAX_ATTEMPTS = 10;

	/** PDFs queued per run when catching up on a media library. */
	const SCAN_BATCH = 50;

	/** Seconds a fetch needs to be worth starting. */
	const MIN_FETCH = 30;

	public static function init(): void {
		add_action( 'delete_attachment', array( __CLASS__, 'on_delete' ) );
	}

	/**
	 * When the current site next needs a slice of a run, or 0 for never.
	 */
	public static function next_due(): int {
		$at = self::tagging_due();

		if ( self::limit_changed() ) {
			return time();
		}

		// Once a site has none, the option says so, and nothing is queried.
		if ( ! get_option( self::MOVED ) && self::old_copies( 1 ) ) {
			$move = max( time(), (int) get_option( self::MOVE_PAUSED, 0 ) );
			$at   = $at ? min( $at, $move ) : $move;
		}

		return $at;
	}

	private static function tagging_due(): int {
		if ( ! Equalify_Iris_Discovery::indexed() || get_option( Equalify_Iris_Discovery::STALE ) || Equalify_Iris_Settings::needs_scan() ) {
			return time();
		}

		if ( self::ids( self::QUEUED, 1 ) ) {
			// While the network has no room at Iris, there is no point asking often.
			return time() + ( Equalify_Iris_Runner::slots() > 0 ? MINUTE_IN_SECONDS : 5 * MINUTE_IN_SECONDS );
		}

		if ( self::ids( self::WORKING, 1 ) ) {
			return time() + 2 * MINUTE_IN_SECONDS;
		}

		return 0;
	}

	// -----------------------------------------------------------------------
	// One PDF
	// -----------------------------------------------------------------------

	public static function is_pdf( int $attachment_id ): bool {
		return 'attachment' === get_post_type( $attachment_id )
			&& 'application/pdf' === get_post_mime_type( $attachment_id );
	}

	public static function status( int $attachment_id ): string {
		return (string) get_post_meta( $attachment_id, self::META_STATUS, true );
	}

	/** When the PDF reached its current status, as a timestamp, or 0. */
	public static function since( int $attachment_id ): int {
		return (int) get_post_meta( $attachment_id, self::META_SINCE, true );
	}

	/** What Iris last said about a PDF it has: queued, running or ready_for_review. */
	public static function stage( int $attachment_id ): string {
		return (string) get_post_meta( $attachment_id, self::META_STAGE, true );
	}

	/** Problems in a row while retrying. */
	public static function attempts( int $attachment_id ): int {
		return (int) get_post_meta( $attachment_id, self::META_ATTEMPTS, true );
	}

	/** '' for never asked about. */
	private static function set_status( int $attachment_id, string $status ): void {
		if ( '' === $status ) {
			delete_post_meta( $attachment_id, self::META_STATUS );
			delete_post_meta( $attachment_id, self::META_SINCE );
		} elseif ( self::status( $attachment_id ) !== $status ) {
			update_post_meta( $attachment_id, self::META_STATUS, $status );
			update_post_meta( $attachment_id, self::META_SINCE, time() );
		}

		delete_post_meta( $attachment_id, self::META_STAGE );
		wp_cache_delete( 'counts', 'equalify_iris' );
		Equalify_Iris_Progress::changed();
	}

	public static function error( int $attachment_id ): string {
		return (string) get_post_meta( $attachment_id, self::META_ERROR, true );
	}

	/** @return string[] The tagger's warning codes for the saved copy. */
	public static function warnings( int $attachment_id ): array {
		return (array) get_post_meta( $attachment_id, self::META_WARNINGS, true );
	}

	/** Is a tagged version at the PDF's address (or, from 0.2.x, beside it)? */
	public static function has_version( int $attachment_id ): bool {
		return '' !== (string) get_post_meta( $attachment_id, self::META_HASH, true )
			|| '' !== (string) get_post_meta( $attachment_id, self::META_FILE, true );
	}

	/** The tagged version's URL, as visitors' links have it, or '' when there is none. */
	public static function tagged_url( int $attachment_id ): string {
		if ( ! self::has_version( $attachment_id ) ) {
			return '';
		}

		$file = (string) get_post_meta( $attachment_id, '_wp_attached_file', true );
		$map  = Equalify_Iris_Settings::link_map();

		return Equalify_Iris_Links::url( wp_get_upload_dir()['baseurl'], (string) ( $map[ $file ] ?? $file ) );
	}

	/** Is the file at the PDF's address still the tagged version we wrote there? */
	private static function is_ours( int $attachment_id ): bool {
		$hash = (string) get_post_meta( $attachment_id, self::META_HASH, true );
		$path = (string) get_attached_file( $attachment_id );

		return '' !== $hash && '' !== $path && is_file( $path ) && md5_file( $path ) === $hash;
	}

	/** The kept original's full path, or '' when there is none on disk. */
	private static function original_path( int $attachment_id ): string {
		$path = self::stored_path( (string) get_post_meta( $attachment_id, self::META_ORIGINAL, true ) );

		return '' !== $path && is_file( $path ) ? $path : '';
	}

	/**
	 * The file Iris should be sent: the kept original, while the tagged version is
	 * at its address, or else whatever is at the address now.
	 */
	private static function source( int $attachment_id ): string {
		$kept = self::is_ours( $attachment_id ) ? self::original_path( $attachment_id ) : '';

		return '' !== $kept ? $kept : (string) get_attached_file( $attachment_id );
	}

	/**
	 * Ask for a PDF to be tagged, replacing any tagged version it already has.
	 *
	 * @return bool False when it is not a PDF linked from a published page.
	 */
	public static function queue( int $attachment_id ): bool {
		if ( ! self::is_pdf( $attachment_id ) || ! Equalify_Iris_Discovery::is_public( $attachment_id ) ) {
			return false;
		}

		$session = (string) get_post_meta( $attachment_id, self::META_SESSION, true );

		if ( self::WORKING === self::status( $attachment_id ) && '' !== $session ) {
			// Already at Iris. Starting again would only cost a second upload.
			return true;
		}

		self::set_status( $attachment_id, self::QUEUED );
		delete_post_meta( $attachment_id, self::META_ERROR );
		delete_post_meta( $attachment_id, self::META_ATTEMPTS );

		Equalify_Iris_Runner::wake();

		return true;
	}

	/** Forget the PDF's session at Iris, and send it again from the start. */
	public static function start_over( int $attachment_id ): void {
		if ( self::WORKING !== self::status( $attachment_id ) ) {
			return;
		}

		delete_post_meta( $attachment_id, self::META_SESSION );
		delete_post_meta( $attachment_id, self::META_ATTEMPTS );
		self::set_status( $attachment_id, self::QUEUED );
	}

	/**
	 * Delete a PDF's tagged version, and put the original back at its address.
	 *
	 * @param bool $remember Mark it `removed`, so automatic tagging leaves it alone.
	 *                       False when the attachment itself is being deleted.
	 * @return string RESTORED; REPLACED when the file had been replaced since it was
	 *                tagged, so that file stays and the kept original is deleted; or
	 *                '' when the original could not be put back, so nothing changed.
	 */
	public static function remove( int $attachment_id, bool $remember = true ): string {
		$had  = self::has_version( $attachment_id );
		$kept = self::original_path( $attachment_id );
		$path = (string) get_attached_file( $attachment_id );
		$ours = self::is_ours( $attachment_id );

		// Without the original, the tagged version is the only copy there is, so
		// it stays, and so does everything about it.
		if ( $remember && $ours && '' === $kept ) {
			return '';
		}

		// Something replaced the file since it was tagged. That file stays.
		$done = $remember && ! $ours && is_file( $path ) && '' !== (string) get_post_meta( $attachment_id, self::META_HASH, true ) ? self::REPLACED : self::RESTORED;

		if ( $remember && '' !== $kept && '' !== $path && ( $ours || ! is_file( $path ) ) ) {
			if ( ! self::replace( $kept, $path ) ) {
				// A copy that stopped partway leaves a damaged file there. Remember
				// it as ours, so trying again still puts the original back.
				if ( $ours && is_file( $path ) ) {
					update_post_meta( $attachment_id, self::META_HASH, (string) md5_file( $path ) );
				}

				return '';
			}

			self::set_filesize( $attachment_id );
		} elseif ( '' !== $kept ) {
			if ( $remember ) {
				$done = self::REPLACED;
			}

			// The attachment is being deleted, and WordPress deletes its file; or
			// something replaced the file since it was tagged, and that file stays.
			wp_delete_file( $kept );
		}

		$old = self::stored_path( (string) get_post_meta( $attachment_id, self::META_FILE, true ) );

		if ( '' !== $old ) {
			wp_delete_file( $old );
		}

		$file = (string) get_post_meta( $attachment_id, '_wp_attached_file', true );
		$map  = Equalify_Iris_Settings::link_map();

		if ( isset( $map[ $file ] ) ) {
			unset( $map[ $file ] );
			Equalify_Iris_Settings::set_link_map( $map );
		}

		if ( $had ) {
			self::links_changed( $attachment_id );
		}

		$session = (string) get_post_meta( $attachment_id, self::META_SESSION, true );

		if ( '' !== $session ) {
			Equalify_Iris_API_Client::close_session( $session );
		}

		foreach ( array( self::META_SESSION, self::META_ERROR, self::META_ATTEMPTS, self::META_ORIGINAL, self::META_HASH, self::META_SENT, self::META_FILE, self::META_WARNINGS, self::META_STAGE ) as $key ) {
			delete_post_meta( $attachment_id, $key );
		}

		if ( $remember ) {
			self::set_status( $attachment_id, self::REMOVED );
		} else {
			self::set_status( $attachment_id, '' );
		}

		if ( '' !== $session ) {
			Equalify_Iris_Runner::sync_at_iris( self::ids( self::WORKING ) );
		}

		return $done;
	}

	/** @return int How many were queued. */
	public static function queue_all(): int {
		$queued = 0;

		foreach ( Equalify_Iris_Discovery::find( 'untagged' ) as $id ) {
			$queued += (int) self::queue( $id );
		}

		return $queued;
	}

	public static function on_delete( int $attachment_id ): void {
		if ( self::is_pdf( $attachment_id ) && '' !== self::status( $attachment_id ) ) {
			self::remove( $attachment_id, false );
		}
	}

	// -----------------------------------------------------------------------
	// The background job
	// -----------------------------------------------------------------------

	/**
	 * The current site's slice of a run.
	 *
	 * @param int $deadline When the run must be over.
	 * @param int $reading  When this site must stop reading content.
	 * @return array{queued: int, uploaded: int, tagged: int, failed: int} What it did.
	 */
	public static function work( int $deadline, int $reading ): array {
		$done = array( 'queued' => 0, 'uploaded' => 0, 'tagged' => 0, 'failed' => 0 );

		try {
			Equalify_Iris_Discovery::catch_up( $reading );
			$done['queued'] = self::scan();

			$done['queued'] += self::retry_too_long( $deadline );
			self::move_old_copies( $deadline );

			// Iris would not let us in a moment ago, and would say the same again:
			// nothing changes for any PDF until the settings do, or a while passes.
			if ( Equalify_Iris_Settings::refused_recently() ) {
				return $done;
			}

			$ready = self::check_working( $done, $deadline );

			self::upload_queued( $done, $deadline );

			if ( $ready ) {
				self::fetch_tagged( $ready, $done, $deadline );
			}
		} finally {
			Equalify_Iris_Runner::sync_at_iris( self::ids( self::WORKING ) );
		}

		return $done;
	}

	private static function limit_changed(): bool {
		$max = Equalify_Iris_Settings::max_pages();

		return $max > (int) get_option( self::PAGES_SEEN, 0 );
	}

	/**
	 * Once Iris's page limit has changed: try again the PDFs it refused for having
	 * too many pages, when they now fit. Their page count is in Iris's own
	 * sentence, saved as the error, so PDFs refused before this version count too.
	 *
	 * @return int How many were queued.
	 */
	private static function retry_too_long( int $deadline ): int {
		global $wpdb;

		if ( ! self::limit_changed() ) {
			return 0;
		}

		$max    = Equalify_Iris_Settings::max_pages();
		$after  = (int) get_option( self::PAGES_AFTER, 0 );
		$queued = 0;

		do {
			if ( time() >= $deadline - 5 ) {
				// Carried on next run: the site stays due while PAGES_SEEN is behind.
				update_option( self::PAGES_AFTER, $after, false );
				return $queued;
			}

			// phpcs:ignore WordPress.DB.DirectDatabaseQuery
			$rows = $wpdb->get_results(
				$wpdb->prepare(
					"SELECT s.post_id, e.meta_value AS error FROM {$wpdb->postmeta} s
					JOIN {$wpdb->postmeta} e ON e.post_id = s.post_id AND e.meta_key = %s
					WHERE s.meta_key = %s AND s.meta_value = %s AND e.meta_value LIKE %s AND s.post_id > %d
					ORDER BY s.post_id LIMIT %d",
					self::META_ERROR,
					self::META_STATUS,
					self::FAILED,
					'%' . $wpdb->esc_like( 'maximum' ) . '%',
					$after,
					self::RETRY_BATCH
				)
			);

			foreach ( (array) $rows as $row ) {
				$after = (int) $row->post_id;

				if ( preg_match( self::TOO_LONG, (string) $row->error, $m ) && (int) $m[1] <= $max ) {
					$queued += (int) self::queue( $after );
				}
			}
		} while ( count( (array) $rows ) === self::RETRY_BATCH );

		update_option( self::PAGES_SEEN, $max, false );
		delete_option( self::PAGES_AFTER );

		return $queued;
	}

	/** Queue public PDFs that were there before automatic tagging was on. */
	private static function scan(): int {
		if ( ! Equalify_Iris_Settings::needs_scan() ) {
			return 0;
		}

		$ids = Equalify_Iris_Discovery::find( 'untracked', self::SCAN_BATCH );

		foreach ( $ids as $id ) {
			self::set_status( $id, self::QUEUED );
		}

		// Done once the content has all been read and nothing is left over.
		if ( Equalify_Iris_Discovery::indexed() && count( $ids ) < self::SCAN_BATCH ) {
			Equalify_Iris_Settings::mark_scanned();
		}

		return count( $ids );
	}

	/** @return int A PDF whose tags are ready to fetch, or 0. */
	private static function check_working( array &$done, int $deadline ): int {
		$ready = 0;

		foreach ( self::ids( self::WORKING, 10 ) as $id ) {
			// Each check may wait its full timeout. The rest wait for the next run.
			if ( $deadline - time() < Equalify_Iris_API_Client::TIMEOUT_STATUS + 5 ) {
				break;
			}

			$session = (string) get_post_meta( $id, self::META_SESSION, true );
			$state   = Equalify_Iris_API_Client::get_session( $session );

			if ( is_wp_error( $state ) ) {
				if ( Equalify_Iris_API_Client::is_refused( $state ) ) {
					self::retry_or_fail( $id, $state, $done );
					return 0;
				}

				if ( 404 === Equalify_Iris_API_Client::status( $state ) ) {
					// Iris no longer has the session. Upload it again.
					delete_post_meta( $id, self::META_SESSION );
					self::set_status( $id, self::QUEUED );
				}

				self::retry_or_fail( $id, $state, $done );
				continue;
			}

			Equalify_Iris_Settings::clear_refused();

			$status = (string) ( $state['status'] ?? '' );

			if ( '' !== $status && 'failed' !== $status && self::stage( $id ) !== $status ) {
				update_post_meta( $id, self::META_STAGE, $status );
			}

			if ( 'failed' === $status ) {
				self::fail(
					$id,
					! empty( $state['error'] ) ? (string) $state['error'] : __( 'Equalify Iris could not convert this PDF.', 'equalify-iris' ),
					$done
				);
				continue;
			}

			// Still converting, or ready but one is already picked for this run.
			if ( ! $ready && in_array( $status, array( 'ready_for_review', 'closed' ), true ) ) {
				$ready = $id;
			}
		}

		return $ready;
	}

	private static function fetch_tagged( int $id, array &$done, int $deadline ): void {
		$session = (string) get_post_meta( $id, self::META_SESSION, true );
		$timeout = min( Equalify_Iris_API_Client::TIMEOUT_TAG, $deadline - time() - 5 );

		// Not enough of the run left. The site is due again soon; try then.
		if ( $timeout < self::MIN_FETCH ) {
			return;
		}

		$original = self::source( $id );
		$result   = Equalify_Iris_API_Client::tagged_pdf( $session, $timeout, is_file( $original ) ? (int) filesize( $original ) : 0 );

		if ( is_wp_error( $result ) ) {
			self::retry_or_fail( $id, $result, $done );
			return;
		}

		$saved = self::save( $id, $result['pdf'] );

		if ( is_wp_error( $saved ) && 'equalify_iris_changed' === $saved->get_error_code() ) {
			// These tags are for a file that is no longer there. Send the new one.
			Equalify_Iris_API_Client::close_session( $session );
			delete_post_meta( $id, self::META_SESSION );
			self::set_status( $id, self::QUEUED );
			return;
		}

		if ( is_wp_error( $saved ) ) {
			self::fail( $id, $saved->get_error_message(), $done );
			return;
		}

		self::set_status( $id, self::TAGGED );
		update_post_meta( $id, self::META_WARNINGS, array_values( array_unique( $result['warnings'] ) ) );
		delete_post_meta( $id, self::META_SESSION );
		delete_post_meta( $id, self::META_ERROR );
		delete_post_meta( $id, self::META_ATTEMPTS );

		Equalify_Iris_API_Client::close_session( $session );

		++$done['tagged'];
	}

	/**
	 * Put a newly tagged PDF at its address. It is written beside it first, then
	 * put in place, so a full disk or a killed process never leaves half a file
	 * at the PDF's address.
	 *
	 * @return true|WP_Error
	 */
	private static function save( int $id, string $pdf ) {
		$path = (string) get_attached_file( $id );

		if ( '' === $path || ! is_file( $path ) ) {
			return new WP_Error( 'equalify_iris_file_missing', __( 'The original PDF is no longer on the server.', 'equalify-iris' ) );
		}

		$temp    = dirname( $path ) . '/.' . basename( $path ) . '.' . wp_generate_password( 8, false ) . '.tmp';
		$written = file_put_contents( $temp, $pdf ); // phpcs:ignore WordPress.WP.AlternativeFunctions
		$saved   = strlen( $pdf ) === $written ? self::put_in_place( $id, $temp ) : self::write_failed();

		if ( true !== $saved ) {
			wp_delete_file( $temp );
		}

		return $saved;
	}

	/**
	 * Put a tagged file at the PDF's address, keeping the original beside it.
	 * When it fails, $from is still where it was.
	 *
	 * @return true|WP_Error
	 */
	private static function put_in_place( int $id, string $from ) {
		$file = (string) get_post_meta( $id, '_wp_attached_file', true );
		$path = (string) get_attached_file( $id );

		if ( '' === $file || '' === $path || ! is_file( $path ) ) {
			return new WP_Error( 'equalify_iris_file_missing', __( 'The original PDF is no longer on the server.', 'equalify-iris' ) );
		}

		$stale = self::original_path( $id );
		$kept  = self::is_ours( $id ) ? $stale : '';
		$sent  = (string) get_post_meta( $id, self::META_SENT, true );

		if ( '' !== $sent && md5_file( '' !== $kept ? $kept : $path ) !== $sent ) {
			return new WP_Error( 'equalify_iris_changed', __( 'The PDF was replaced while Iris was tagging it.', 'equalify-iris' ) );
		}

		$dir    = dirname( $path );
		$folder = dirname( $file );
		$copied = '';

		// Copied, never moved away, so the address is never empty for a moment.
		if ( '' === $kept ) {
			$copied = $dir . '/' . wp_unique_filename( $dir, pathinfo( $path, PATHINFO_FILENAME ) . '-iris-original.pdf' );

			if ( ! copy( $path, $copied ) || filesize( $copied ) !== filesize( $path ) ) {
				wp_delete_file( $copied );
				return self::write_failed();
			}
		}

		if ( ! self::replace( $from, $path ) ) {
			// A copy that stopped partway (see replace()) leaves a damaged file at
			// the address. Put the original back over it. Failing that, keep the
			// original on record, so deleting the tagged version, or the plugin,
			// can put it back later.
			$intact = '' !== $copied ? md5_file( $path ) === md5_file( $copied ) : self::is_ours( $id );

			if ( ! $intact ) {
				copy( '' !== $copied ? $copied : $kept, $path );
			}

			if ( '' !== $copied && md5_file( $path ) === md5_file( $copied ) ) {
				wp_delete_file( $copied );
			} elseif ( ! $intact ) {
				if ( '' !== $copied ) {
					update_post_meta( $id, self::META_ORIGINAL, ( '.' === $folder ? '' : $folder . '/' ) . basename( $copied ) );
				}

				update_post_meta( $id, self::META_HASH, (string) md5_file( $path ) );
			}

			return self::write_failed();
		}

		if ( '' !== $copied ) {
			update_post_meta( $id, self::META_ORIGINAL, ( '.' === $folder ? '' : $folder . '/' ) . basename( $copied ) );

			// A kept original from before the file was replaced is of no use now.
			if ( '' !== $stale ) {
				wp_delete_file( $stale );
			}
		}

		self::placed( $id, $file, $path );

		return true;
	}

	/** What follows a tagged version arriving at the PDF's address. */
	private static function placed( int $id, string $file, string $path ): void {
		update_post_meta( $id, self::META_HASH, (string) md5_file( $path ) );
		delete_post_meta( $id, self::META_SENT );

		$old = self::stored_path( (string) get_post_meta( $id, self::META_FILE, true ) );

		if ( '' !== $old ) {
			wp_delete_file( $old );
		}

		delete_post_meta( $id, self::META_FILE );

		// The address is the same, so links get a new `?v=` to keep CDNs and
		// browsers from sending what they kept from before.
		$map          = Equalify_Iris_Settings::link_map();
		$map[ $file ] = $file . '?v=' . time();
		Equalify_Iris_Settings::set_link_map( $map );

		self::set_filesize( $id );
		self::links_changed( $id );
	}

	private static function write_failed(): WP_Error {
		return new WP_Error( 'equalify_iris_write_failed', __( 'The tagged PDF could not be saved in the uploads folder. Check that it is writable and has space.', 'equalify-iris' ) );
	}

	/**
	 * Put $from at $to, in place of whatever is there. A rename does that in one
	 * step. Pantheon's file system does not rename files, so there it is copied
	 * over, checked, and $from deleted. Either way, $from is only gone when this
	 * returns true.
	 */
	private static function replace( string $from, string $to ): bool {
		// Silenced: where renames are refused, the copy below is the usual way,
		// not something to log on every save.
		if ( @rename( $from, $to ) ) { // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged, WordPress.WP.AlternativeFunctions
			return true;
		}

		$size = filesize( $from );

		if ( false === $size || ! copy( $from, $to ) ) {
			return false;
		}

		clearstatcache( true, $to );

		if ( filesize( $to ) !== $size ) {
			return false;
		}

		wp_delete_file( $from );

		return true;
	}

	/** Keep the size the media library shows in step with the file. */
	private static function set_filesize( int $id ): void {
		$meta = wp_get_attachment_metadata( $id );
		$path = (string) get_attached_file( $id );

		if ( is_array( $meta ) && isset( $meta['filesize'] ) && is_file( $path ) ) {
			clearstatcache( true, $path );
			$meta['filesize'] = (int) filesize( $path );
			wp_update_attachment_metadata( $id, $meta );
		}
	}

	/**
	 * The full path of a stored file of ours, or '' when the stored value is not
	 * one this plugin could have written: anything outside the uploads folder, or
	 * not named `…-iris-original.pdf` (or 0.2.x's `…-accessible.pdf`). Nothing is
	 * ever deleted or moved from a path that fails.
	 */
	public static function stored_path( string $file ): string {
		if ( '' === $file || false !== strpos( $file, "\0" ) || ! preg_match( '#^(?:[^/\\\\]+/)*[^/\\\\]+-(?:iris-original|accessible)(?:-\d+)?\.pdf$#', $file ) ) {
			return '';
		}

		$base = wp_get_upload_dir()['basedir'];
		$path = trailingslashit( $base ) . $file;
		$real = realpath( dirname( $path ) );

		if ( false === $real || 0 !== strpos( trailingslashit( $real ), trailingslashit( (string) realpath( $base ) ) ) ) {
			return '';
		}

		return $real . '/' . basename( $path );
	}

	// -----------------------------------------------------------------------
	// Tagged copies from 0.2.x
	// -----------------------------------------------------------------------

	/** @return int[] PDFs with a 0.2.x copy still beside them. */
	private static function old_copies( int $limit ): array {
		return array_map(
			'intval',
			get_posts(
				array(
					'post_type'      => 'attachment',
					'post_status'    => 'inherit',
					'post_mime_type' => 'application/pdf',
					'fields'         => 'ids',
					'posts_per_page' => $limit,
					'orderby'        => 'ID',
					'order'          => 'ASC',
					'no_found_rows'  => true,
					'meta_key'       => self::META_FILE, // phpcs:ignore WordPress.DB.SlowDBQuery
				)
			)
		);
	}

	/**
	 * Put 0.2.x's `name-accessible.pdf` copies at their originals' addresses,
	 * exactly as a newly tagged PDF would be, so old links get them too.
	 */
	private static function move_old_copies( int $deadline ): void {
		if ( get_option( self::MOVED ) || (int) get_option( self::MOVE_PAUSED, 0 ) > time() ) {
			return;
		}

		$ids = self::old_copies( self::MOVE_BATCH );

		foreach ( $ids as $id ) {
			$old  = self::stored_path( (string) get_post_meta( $id, self::META_FILE, true ) );
			$size = '' !== $old && is_file( $old ) ? (int) filesize( $old ) : 0;

			// Where it has to be copied (see replace()), allow a slow volume a
			// second a megabyte.
			if ( $deadline - time() < 15 + intdiv( $size, MB_IN_BYTES ) ) {
				return;
			}

			$file  = (string) get_post_meta( $id, '_wp_attached_file', true );
			$path  = (string) get_attached_file( $id );
			$moved = true;

			if ( 0 === $size || '' === $file ) {
				// The copy is gone, so the PDF has no tagged version. Ask for one.
				self::forget_old_copy( $id );
			} elseif ( '' === $path || ! is_file( $path ) ) {
				// The original is gone, and the copy is the only version there is.
				// It takes the original's place, with nothing to put back.
				$moved = self::replace( $old, $path );

				if ( $moved ) {
					delete_post_meta( $id, self::META_FILE );
					self::placed( $id, $file, $path );
				}
			} else {
				$saved = self::put_in_place( $id, $old );
				$moved = true === $saved || 'equalify_iris_write_failed' !== $saved->get_error_code();

				// The PDF was replaced since this copy was tagged, so the copy is of
				// the old file. Only this PDF is affected; the rest keep moving.
				if ( true !== $saved && $moved ) {
					self::forget_old_copy( $id );
				}
			}

			// A full or read-only disk fails every PDF alike. The copy stays, and
			// its links still point at it, until an hour has passed.
			if ( ! $moved ) {
				update_option( self::MOVE_PAUSED, time() + HOUR_IN_SECONDS, false );
				return;
			}
		}

		delete_option( self::MOVE_PAUSED );

		if ( count( $ids ) < self::MOVE_BATCH ) {
			update_option( self::MOVED, 1, false );
		}
	}

	/**
	 * A 0.2.x copy that is gone, or is of a file since replaced: drop it and its
	 * link, and send the PDF to Iris again.
	 */
	private static function forget_old_copy( int $id ): void {
		$file = (string) get_post_meta( $id, '_wp_attached_file', true );
		$map  = Equalify_Iris_Settings::link_map();

		// The link first, so it never points at a file that is gone.
		if ( isset( $map[ $file ] ) ) {
			unset( $map[ $file ] );
			Equalify_Iris_Settings::set_link_map( $map );
		}

		$old = self::stored_path( (string) get_post_meta( $id, self::META_FILE, true ) );

		if ( '' !== $old ) {
			wp_delete_file( $old );
		}

		delete_post_meta( $id, self::META_FILE );
		self::links_changed( $id );

		if ( ! self::queue( $id ) ) {
			self::set_status( $id, '' );
		}
	}

	/**
	 * A PDF's links now point somewhere else. Ask page caches to drop the posts
	 * that link to it, so visitors get the new link without waiting for the cache
	 * to expire. A handful at a time, never in bulk: each one is a CDN purge on
	 * hosts like Pantheon. Menus and widgets show on every page and cannot be
	 * purged this way; those wait for the cache.
	 */
	private static function links_changed( int $attachment_id ): void {
		// Pantheon's CDN keeps files from the uploads folder too, and this one's
		// contents just changed. The platform has pantheon_clear_edge_paths()
		// whether or not Pantheon Advanced Page Cache is installed, which wraps it.
		// Elsewhere, the action below is for the same job.
		if ( function_exists( 'pantheon_wp_clear_edge_paths' ) ) {
			pantheon_wp_clear_edge_paths( self::edge_paths( $attachment_id ) );
		} elseif ( function_exists( 'pantheon_clear_edge_paths' ) ) {
			try {
				pantheon_clear_edge_paths( self::edge_paths( $attachment_id ) );
			} catch ( Throwable $e ) {
				// The CDN keeps the old file until it expires; the PDF is saved either way.
				unset( $e );
			}
		}

		$posts = get_post_meta( $attachment_id, Equalify_Iris_Discovery::META );

		foreach ( array_slice( array_unique( array_map( 'intval', (array) $posts ) ), 0, 20 ) as $post_id ) {
			clean_post_cache( $post_id );
		}

		/**
		 * After a PDF's tagged version is saved or deleted, so the file at its
		 * address and the links to it changed. For purging a page cache or CDN
		 * that clean_post_cache() does not reach.
		 *
		 * @param int $attachment_id The PDF.
		 */
		do_action( 'equalify_iris_links_changed', $attachment_id );
	}

	/**
	 * The paths a visitor can reach the PDF at. The job runs from the main site,
	 * where a subdirectory site's uploads are /wp-content/uploads/sites/3; its own
	 * pages use /library/wp-content/uploads/sites/3. Both serve the file.
	 */
	private static function edge_paths( int $attachment_id ): array {
		$path = (string) wp_parse_url( (string) wp_get_attachment_url( $attachment_id ), PHP_URL_PATH );
		$site = is_multisite() ? untrailingslashit( (string) get_site()->path ) : '';

		if ( '' !== $site && str_starts_with( $path, $site . '/' ) ) {
			$path = substr( $path, strlen( $site ) );
		}

		return array_values( array_unique( array( $path, $site . $path ) ) );
	}

	private static function upload_queued( array &$done, int $deadline ): void {
		$slots = min(
			Equalify_Iris_Runner::slots(),
			self::MAX_WORKING - count( self::ids( self::WORKING, self::MAX_WORKING ) )
		);

		if ( $slots <= 0 ) {
			return;
		}

		foreach ( self::ids( self::QUEUED, $slots ) as $id ) {
			if ( $deadline - time() < Equalify_Iris_API_Client::TIMEOUT_UPLOAD + 5 ) {
				return;
			}

			// Its page was unpublished while it waited. Put it back as it was, so
			// it is queued again if the page comes back.
			if ( ! Equalify_Iris_Discovery::is_public( $id ) ) {
				if ( self::has_version( $id ) ) {
					self::set_status( $id, self::TAGGED );
				} else {
					self::set_status( $id, '' );
				}

				delete_post_meta( $id, self::META_ERROR );
				delete_post_meta( $id, self::META_ATTEMPTS );
				continue;
			}

			$path  = self::source( $id );
			$check = Equalify_Iris_PDF_Inspector::check( $path );

			if ( is_wp_error( $check ) ) {
				self::fail( $id, $check->get_error_message(), $done );
				continue;
			}

			$session = Equalify_Iris_API_Client::create_session( $path );

			if ( is_wp_error( $session ) ) {
				self::retry_or_fail( $id, $session, $done );

				// Iris is unreachable or refusing uploads; the next PDF would fare
				// no better.
				if ( ! Equalify_Iris_API_Client::is_permanent( $session ) ) {
					return;
				}

				continue;
			}

			Equalify_Iris_Settings::clear_refused();

			// So save() can tell whether the file it would keep is the one tagged.
			update_post_meta( $id, self::META_SENT, (string) md5_file( $path ) );
			update_post_meta( $id, self::META_SESSION, (string) $session['session_id'] );
			self::set_status( $id, self::WORKING );

			// Counted now, so the next site in this run sees one fewer slot.
			Equalify_Iris_Runner::sync_at_iris( self::ids( self::WORKING ) );

			++$done['uploaded'];
		}
	}

	/** Stop on a permanent refusal; otherwise try again next run, up to a limit. */
	private static function retry_or_fail( int $id, WP_Error $error, array &$done ): void {
		// Not this PDF's fault, so it costs the PDF nothing: the whole network
		// pauses, and the screens say why (see work()).
		if ( Equalify_Iris_API_Client::is_refused( $error ) ) {
			Equalify_Iris_Settings::set_refused( $error->get_error_message() );
			return;
		}

		if ( Equalify_Iris_API_Client::is_permanent( $error ) ) {
			self::fail( $id, $error->get_error_message(), $done );
			return;
		}

		// `busy` and `invalid_state` are Iris saying "not yet", not a problem.
		if ( in_array( Equalify_Iris_API_Client::error_code( $error ), array( 'busy', 'invalid_state' ), true ) ) {
			return;
		}

		$attempts = (int) get_post_meta( $id, self::META_ATTEMPTS, true ) + 1;

		// Iris carries on tagging after we stop waiting, so each try costs it a
		// whole run. Three is enough to know this server cannot wait long enough.
		$limit = 'equalify_iris_timeout' === $error->get_error_code() ? 3 : self::MAX_ATTEMPTS;

		if ( $attempts >= $limit ) {
			self::fail(
				$id,
				sprintf(
					/* translators: %s: the last error. */
					__( 'Gave up after several attempts. The last problem was: %s', 'equalify-iris' ),
					$error->get_error_message()
				),
				$done
			);
			return;
		}

		update_post_meta( $id, self::META_ATTEMPTS, $attempts );
		update_post_meta( $id, self::META_ERROR, $error->get_error_message() );
	}

	private static function fail( int $id, string $message, array &$done ): void {
		$session = (string) get_post_meta( $id, self::META_SESSION, true );

		if ( '' !== $session ) {
			Equalify_Iris_API_Client::close_session( $session );
			delete_post_meta( $id, self::META_SESSION );
		}

		self::set_status( $id, self::FAILED );
		update_post_meta( $id, self::META_ERROR, $message );
		delete_post_meta( $id, self::META_ATTEMPTS );

		++$done['failed'];
	}

	/**
	 * PDF attachments on the current site with this status, oldest first.
	 *
	 * @return int[]
	 */
	public static function ids( string $status, int $limit = -1 ): array {
		return array_map(
			'intval',
			get_posts(
				array(
					'post_type'      => 'attachment',
					'post_status'    => 'inherit',
					'post_mime_type' => 'application/pdf',
					'fields'         => 'ids',
					'posts_per_page' => $limit,
					'orderby'        => 'ID',
					'order'          => 'ASC',
					'no_found_rows'  => true,
					'meta_key'       => self::META_STATUS, // phpcs:ignore WordPress.DB.SlowDBQuery
					'meta_value'     => $status, // phpcs:ignore WordPress.DB.SlowDBQuery
				)
			)
		);
	}
}
