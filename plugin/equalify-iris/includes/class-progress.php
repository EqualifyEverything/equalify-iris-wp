<?php
/**
 * WHAT IS THIS FILE?
 *
 * How many of each site's public PDFs Iris has tagged, kept so a dashboard can
 * read it from a public API without anyone logging in.
 *
 *   GET /wp-json/equalify-iris/v1/progress               the whole network
 *   GET /wp-json/equalify-iris/v1/progress/sites         every site, a page at a time
 *   GET /wp-json/equalify-iris/v1/progress/sites/<id>    one site
 *
 * Off until a super admin turns on "Publish tagging progress". While it is off,
 * all three answer 404.
 *
 * WHY THE NUMBERS ARE KEPT, NOT COUNTED
 *
 * Counting one site's PDFs is one query; counting 100,000 sites on every request
 * is 100,000. So each site's counts are saved in the network's blogmeta table
 * whenever they can have changed: when the job has worked on the site, and when
 * one of its PDFs changes status. The network's total is then one query over
 * that table, kept for five minutes. A site that has never used the plugin has
 * no counts yet, and is left out of the totals; `sites_counted` says how many
 * are in.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class Equalify_Iris_Progress {

	const NAMESPACE = 'equalify-iris/v1';

	/** Blogmeta (site options on a single site), one number each. */
	const PUBLIC  = 'equalify_iris_public';
	const TAGGED  = 'equalify_iris_tagged';
	const FAILED  = 'equalify_iris_failed';
	const COUNTED = 'equalify_iris_counted';

	/** How long an answer is kept, here and by any CDN in front. */
	const KEEP = 5 * MINUTE_IN_SECONDS;

	const PER_PAGE = 100;

	/** @var array<int, true> Sites whose PDFs changed status in this request. */
	private static $changed = array();

	public static function init(): void {
		add_action( 'rest_api_init', array( __CLASS__, 'routes' ) );
	}

	// -----------------------------------------------------------------------
	// Keeping the counts
	// -----------------------------------------------------------------------

	/** A PDF on the current site changed status: save its counts once this request is over. */
	public static function changed(): void {
		if ( ! self::$changed ) {
			add_action( 'shutdown', array( __CLASS__, 'save_changed' ) );
		}

		self::$changed[ get_current_blog_id() ] = true;
	}

	public static function save_changed(): void {
		foreach ( array_keys( self::$changed ) as $site_id ) {
			$switch = is_multisite() && get_current_blog_id() !== $site_id;

			if ( $switch ) {
				switch_to_blog( $site_id );
			}

			self::save();

			if ( $switch ) {
				restore_current_blog();
			}
		}
	}

	/** Save the current site's counts. */
	public static function save(): void {
		unset( self::$changed[ get_current_blog_id() ] );

		wp_cache_delete( 'counts', 'equalify_iris' );
		$counts = Equalify_Iris_Discovery::counts();
		$values = array(
			self::PUBLIC  => $counts['public'],
			self::TAGGED  => $counts['tagged'],
			self::FAILED  => $counts['failed'],
			self::COUNTED => time(),
		);

		foreach ( $values as $key => $value ) {
			if ( is_multisite() ) {
				update_site_meta( get_current_blog_id(), $key, $value );
			} else {
				update_option( $key, $value, false );
			}
		}
	}

	// -----------------------------------------------------------------------
	// The public API
	// -----------------------------------------------------------------------

	public static function routes(): void {
		$args = array(
			'methods'             => 'GET',
			'permission_callback' => '__return_true',
		);

		register_rest_route( self::NAMESPACE, '/progress', $args + array( 'callback' => array( __CLASS__, 'network' ) ) );
		register_rest_route(
			self::NAMESPACE,
			'/progress/sites',
			$args + array(
				'callback' => array( __CLASS__, 'sites' ),
				'args'     => array(
					'page'     => array( 'type' => 'integer', 'minimum' => 1, 'default' => 1 ),
					'per_page' => array( 'type' => 'integer', 'minimum' => 1, 'maximum' => self::PER_PAGE, 'default' => self::PER_PAGE ),
				),
			)
		);
		register_rest_route( self::NAMESPACE, '/progress/sites/(?P<id>\d+)', $args + array( 'callback' => array( __CLASS__, 'site' ) ) );
	}

	/** @return WP_REST_Response|WP_Error */
	public static function network() {
		if ( ! self::published() ) {
			return self::off();
		}

		return self::reply( self::kept_totals() );
	}

	private static function kept_totals(): array {
		$totals = get_site_transient( 'equalify_iris_progress' );

		if ( ! is_array( $totals ) ) {
			$totals = self::totals();
			set_site_transient( 'equalify_iris_progress', $totals, self::KEEP );
		}

		return $totals;
	}

	/** @return WP_REST_Response|WP_Error */
	public static function sites( WP_REST_Request $request ) {
		if ( ! self::published() ) {
			return self::off();
		}

		$page     = (int) $request['page'];
		$per_page = (int) $request['per_page'];
		$counted  = self::kept_totals()['sites_counted'];

		if ( $page > 1 && ( $page - 1 ) * $per_page >= $counted ) {
			return new WP_Error( 'rest_invalid_param', __( 'There are not that many pages of sites.', 'equalify-iris' ), array( 'status' => 400 ) );
		}

		// A site transient, not the object cache: without Redis or Memcached that is
		// forgotten after every request, and this must not be counted on each one.
		$key    = "equalify_iris_progress_{$page}_{$per_page}";
		$answer = get_site_transient( $key );

		if ( ! is_array( $answer ) ) {
			$answer = array(
				'page'     => $page,
				'per_page' => $per_page,
				'total'    => $counted,
				'sites'    => array_map( array( __CLASS__, 'shape' ), self::rows( 0, $per_page, ( $page - 1 ) * $per_page ) ),
			);
			set_site_transient( $key, $answer, self::KEEP );
		}

		return self::reply( $answer );
	}

	/** @return WP_REST_Response|WP_Error */
	public static function site( WP_REST_Request $request ) {
		if ( ! self::published() ) {
			return self::off();
		}

		$rows = self::rows( (int) $request['id'], 1, 0 );

		if ( ! $rows ) {
			return new WP_Error( 'equalify_iris_no_site', __( 'No counts for that site. It may not exist, or may not have used Equalify Iris yet.', 'equalify-iris' ), array( 'status' => 404 ) );
		}

		return self::reply( self::shape( $rows[0] ) );
	}

	/** A copy of the network (see Equalify_Iris_Settings::is_copy()) publishes nothing. */
	private static function published(): bool {
		return Equalify_Iris_Settings::public_progress() && ! Equalify_Iris_Settings::is_copy();
	}

	private static function off(): WP_Error {
		return new WP_Error( 'rest_no_route', __( 'No route was found matching the URL and request method.', 'equalify-iris' ), array( 'status' => 404 ) );
	}

	private static function reply( array $data ): WP_REST_Response {
		$response = new WP_REST_Response( $data );
		$response->header( 'Cache-Control', 'public, max-age=' . self::KEEP );

		return $response;
	}

	/** @return array{sites: int, sites_counted: int, public_pdfs: int, tagged: int, failed: int, percent_tagged: float|null} */
	private static function totals(): array {
		global $wpdb;

		if ( ! is_multisite() ) {
			$row = self::rows( 0, 1, 0 )[0] ?? null;

			return self::sum( 1, $row ? 1 : 0, (int) ( $row->public ?? 0 ), (int) ( $row->tagged ?? 0 ), (int) ( $row->failed ?? 0 ) );
		}

		// phpcs:disable WordPress.DB.DirectDatabaseQuery
		$sites = (int) $wpdb->get_var(
			$wpdb->prepare(
				"SELECT COUNT(*) FROM {$wpdb->blogs} b WHERE b.site_id = %d AND b.deleted = 0 AND b.archived = 0 AND b.spam = 0",
				get_current_network_id()
			)
		);

		$rows = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT m.meta_key, COUNT(*) AS n, SUM( CAST( m.meta_value AS UNSIGNED ) ) AS total
				FROM {$wpdb->blogmeta} m JOIN {$wpdb->blogs} b ON b.blog_id = m.blog_id
				WHERE m.meta_key IN ( %s, %s, %s )
				AND b.site_id = %d AND b.deleted = 0 AND b.archived = 0 AND b.spam = 0
				GROUP BY m.meta_key",
				self::PUBLIC,
				self::TAGGED,
				self::FAILED,
				get_current_network_id()
			),
			OBJECT_K
		);
		// phpcs:enable

		return self::sum(
			$sites,
			(int) ( $rows[ self::PUBLIC ]->n ?? 0 ),
			(int) ( $rows[ self::PUBLIC ]->total ?? 0 ),
			(int) ( $rows[ self::TAGGED ]->total ?? 0 ),
			(int) ( $rows[ self::FAILED ]->total ?? 0 )
		);
	}

	private static function sum( int $sites, int $counted, int $public, int $tagged, int $failed ): array {
		return array(
			'sites'          => $sites,
			'sites_counted'  => $counted,
			'public_pdfs'    => $public,
			'tagged'         => $tagged,
			'failed'         => $failed,
			'percent_tagged' => self::percent( $tagged, $public ),
		);
	}

	private static function percent( int $tagged, int $public ): ?float {
		return $public > 0 ? round( 100 * $tagged / $public, 1 ) : null;
	}

	/**
	 * Sites with counts, by ID, in one query.
	 *
	 * @param int $only One site, or 0 for a page of them.
	 * @return object[] With blog_id, domain, path, public, tagged, failed, counted.
	 */
	private static function rows( int $only, int $limit, int $offset ): array {
		global $wpdb;

		if ( ! is_multisite() ) {
			if ( ( $only && get_current_blog_id() !== $only ) || $offset || false === get_option( self::PUBLIC ) ) {
				return array();
			}

			return array(
				(object) array(
					'blog_id' => get_current_blog_id(),
					'url'     => home_url( '/' ),
					'public'  => get_option( self::PUBLIC ),
					'tagged'  => get_option( self::TAGGED ),
					'failed'  => get_option( self::FAILED ),
					'counted' => get_option( self::COUNTED ),
				),
			);
		}

		// From the sites with counts, not from every site: on a large network most
		// have none, and walking `blogs` to find a page of them would read them all.
		$sql  = "SELECT b.blog_id, b.domain, b.path, p.meta_value AS public, t.meta_value AS tagged, f.meta_value AS failed, c.meta_value AS counted
			FROM {$wpdb->blogmeta} p
			JOIN {$wpdb->blogs} b ON b.blog_id = p.blog_id
			LEFT JOIN {$wpdb->blogmeta} t ON t.blog_id = b.blog_id AND t.meta_key = %s
			LEFT JOIN {$wpdb->blogmeta} f ON f.blog_id = b.blog_id AND f.meta_key = %s
			LEFT JOIN {$wpdb->blogmeta} c ON c.blog_id = b.blog_id AND c.meta_key = %s
			WHERE p.meta_key = %s AND b.site_id = %d AND b.deleted = 0 AND b.archived = 0 AND b.spam = 0";
		$args = array( self::TAGGED, self::FAILED, self::COUNTED, self::PUBLIC, get_current_network_id() );

		if ( $only ) {
			$sql   .= ' AND b.blog_id = %d';
			$args[] = $only;
		}

		$sql   .= ' ORDER BY p.blog_id LIMIT %d OFFSET %d';
		$args[] = $limit;
		$args[] = $offset;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.NotPrepared
		return (array) $wpdb->get_results( $wpdb->prepare( $sql, $args ) );
	}

	private static function shape( object $row ): array {
		$public = (int) $row->public;
		$tagged = (int) $row->tagged;

		return array(
			'id'             => (int) $row->blog_id,
			'url'            => $row->url ?? set_url_scheme( 'http://' . $row->domain . $row->path ),
			'public_pdfs'    => $public,
			'tagged'         => $tagged,
			'failed'         => (int) $row->failed,
			'percent_tagged' => self::percent( $tagged, $public ),
			'counted_at'     => $row->counted ? gmdate( 'c', (int) $row->counted ) : null,
		);
	}
}
