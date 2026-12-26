<?php
/**
 * Persistence of generated variants.
 *
 * @package TrustOptimize
 */

namespace TrustOptimize\Storage;

use TrustOptimize\Database\DatabaseManager;
use TrustOptimize\Domain\AttachmentState;
use TrustOptimize\Domain\VariantStatus;
use TrustOptimize\Settings\OptimizationSettings;

// phpcs:disable WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL, WordPress.DB.PreparedSQLPlaceholders -- Repository over plugin tables: table names come from DatabaseManager, column lists are internal constants and every value is bound through $wpdb->prepare().

/**
 * Class VariantRepository
 */
class VariantRepository {

	/**
	 * Object cache group shared by the repositories.
	 */
	const CACHE_GROUP = 'trust_optimize';

	/**
	 * Columns that hold integers.
	 *
	 * @var string[]
	 */
	const INT_COLUMNS = array( 'id', 'attachment_id', 'width', 'height', 'quality', 'file_size', 'source_file_size' );

	/**
	 * Nullable text columns.
	 *
	 * @var string[]
	 */
	const NULLABLE_COLUMNS = array( 'relative_path', 'file_hash', 'reason' );

	/**
	 * Columns that describe the file of a finished variant, apart from its path.
	 *
	 * @var string[]
	 */
	const FILE_COLUMNS = array( 'width', 'height', 'quality', 'file_size', 'source_file_size', 'file_hash', 'reason' );

	/**
	 * Columns written by upsert(), with defaults for a new row.
	 *
	 * @var array
	 */
	const DEFAULTS = array(
		'status'               => VariantStatus::PENDING,
		'source_relative_path' => '',
		'relative_path'        => null,
		'width'                => 0,
		'height'               => 0,
		'quality'              => 0,
		'file_size'            => 0,
		'source_file_size'     => 0,
		'file_hash'            => null,
		'reason'               => null,
	);

	/**
	 * Database manager.
	 *
	 * @var DatabaseManager
	 */
	private $database;

	/**
	 * Constructor.
	 *
	 * @param DatabaseManager $database Database manager.
	 */
	public function __construct( DatabaseManager $database ) {
		$this->database = $database;
	}

	/**
	 * Table of the current site.
	 *
	 * Resolved on every call: the repository outlives switch_to_blog(), and the table name carries the site prefix.
	 *
	 * @return string
	 */
	private function table() {
		return $this->database->get_plugin_table_names()['variants'];
	}

	/**
	 * Insert or update the variant identified by (attachment_id, size_name, format).
	 *
	 * Only the columns present in $data are overwritten on an existing row, and its updated_at moves only when $data sets a status.
	 *
	 * @param array $data Must contain attachment_id, size_name and format.
	 * @return int Row id.
	 */
	public function upsert( array $data ) {
		global $wpdb;

		$attachment_id = (int) $data['attachment_id'];
		$now           = current_time( 'mysql', true );
		$insert        = array_merge(
			self::DEFAULTS,
			array_intersect_key( $data, self::DEFAULTS ),
			array(
				'attachment_id' => $attachment_id,
				'size_name'     => (string) $data['size_name'],
				'format'        => (string) $data['format'],
				'created_at'    => $now,
				'updated_at'    => $now,
			)
		);
		$update        = array_intersect_key( $data, self::DEFAULTS );

		// Only a reset to pending is worth a new timestamp here: worker statuses are written by transitions, and a planner
		// insert that races and finds the row must not look like work.
		if ( VariantStatus::PENDING === ( $update['status'] ?? null ) ) {
			$update['updated_at'] = $now;
		}

		$columns = array();
		$values  = array();
		$args    = array();
		foreach ( $insert as $column => $value ) {
			list( $placeholder, $arg ) = $this->placeholder( $column, $value );
			$columns[]                 = $column;
			$values[]                  = $placeholder;
			if ( null !== $arg ) {
				$args[] = $arg;
			}
		}

		$assignments = array();
		foreach ( array_keys( $update ) as $column ) {
			$assignments[] = "{$column} = VALUES({$column})";
		}

		// An existing row may have nothing to change; the no-op keeps the statement valid.
		if ( ! $assignments ) {
			$assignments[] = 'id = id';
		}

		// phpcs:ignore PluginCheck.Security.DirectDB.UnescapedDBParameter -- Column names are whitelisted by self::DEFAULTS, every value is a bound placeholder.
		$wpdb->query(
			$wpdb->prepare(
				"INSERT INTO {$this->table()} (" . implode( ', ', $columns ) . ') VALUES (' . implode( ', ', $values ) . ') ON DUPLICATE KEY UPDATE ' . implode( ', ', $assignments ),
				$args
			)
		);

		$this->invalidate( $attachment_id );

		return (int) $wpdb->get_var(
			$wpdb->prepare(
				"SELECT id FROM {$this->table()} WHERE attachment_id = %d AND size_name = %s AND format = %s",
				$attachment_id,
				(string) $data['size_name'],
				(string) $data['format']
			)
		);
	}

	/**
	 * Atomically move a variant between statuses (compare-and-set).
	 *
	 * With a token the transition also requires that the attempt holds the attachment ("processing" with that
	 * token), so a worker that lost its attempt cannot change a row any more. A variant enters "processing"
	 * only through such a guarded transition.
	 *
	 * @param int         $id     Variant row id.
	 * @param string      $from   Expected current status.
	 * @param string      $to     New status.
	 * @param array       $fields Further columns to set together with the status.
	 * @param string|null $token  Token of the attempt that makes the change; null for a change outside an attempt.
	 * @return bool|null True when this call performed the transition, false when no row matched, null on a database error.
	 */
	public function transition( $id, $from, $to, array $fields = array(), $token = null ) {
		global $wpdb;

		$set  = array_merge( array_intersect_key( $fields, self::DEFAULTS ), array( 'status' => $to ) );
		$sets = array();
		$args = array();
		foreach ( $set as $column => $value ) {
			list( $placeholder, $arg ) = $this->placeholder( $column, $value );
			$sets[]                    = "{$column} = {$placeholder}";
			if ( null !== $arg ) {
				$args[] = $arg;
			}
		}
		$sets[] = 'updated_at = %s';
		$args[] = current_time( 'mysql', true );
		$args[] = (int) $id;
		$args[] = $from;

		$guard = '';
		if ( null !== $token ) {
			$guard  = ' AND EXISTS ( SELECT 1 FROM %i a WHERE a.attachment_id = %i.attachment_id AND a.state = %s AND a.attempt_token = %s )';
			$args[] = $this->database->get_plugin_table_names()['attachments'];
			$args[] = $this->table();
			$args[] = AttachmentState::PROCESSING;
			$args[] = $token;
		}

		// phpcs:ignore PluginCheck.Security.DirectDB.UnescapedDBParameter -- Column names are whitelisted by self::DEFAULTS, every value is a bound placeholder.
		$changed = $wpdb->query(
			$wpdb->prepare( "UPDATE {$this->table()} SET " . implode( ', ', $sets ) . ' WHERE id = %d AND status = %s' . $guard, $args )
		);

		if ( false === $changed ) {
			return null;
		}

		if ( 1 === (int) $changed ) {
			$this->invalidate_by_id( $id );
		}

		return 1 === (int) $changed;
	}

	/**
	 * All variants of an attachment.
	 *
	 * @param int $attachment_id Attachment ID.
	 * @return array[] Rows ordered by id.
	 */
	public function get_for_attachment( $attachment_id ) {
		$rows = $this->load( array( (int) $attachment_id ) );

		return $rows[ (int) $attachment_id ];
	}

	/**
	 * Path of the file that is served for a variant, relative to uploads.
	 *
	 * Only a finished variant is served, from its own file. Delivery must use this
	 * method and never look at statuses or paths itself.
	 *
	 * @param array $row Variant row.
	 * @return string|null Null when nothing is served for the variant.
	 */
	public static function servable_path( array $row ) {
		if ( VariantStatus::DONE === ( $row['status'] ?? '' ) && ! empty( $row['relative_path'] ) ) {
			return $row['relative_path'];
		}

		return null;
	}

	/**
	 * Variants that are served (see servable_path()) for an attachment.
	 *
	 * @param int $attachment_id Attachment ID.
	 * @return array[]
	 */
	public function get_servable_for_attachment( $attachment_id ) {
		$servable = $this->get_servable_for_attachments( array( $attachment_id ) );

		return $servable[ (int) $attachment_id ];
	}

	/**
	 * Variants that are served (see servable_path()) for several attachments in one query at most.
	 *
	 * @param int[] $attachment_ids Attachment IDs.
	 * @return array[] Rows keyed by attachment ID (every requested ID is present).
	 */
	public function get_servable_for_attachments( array $attachment_ids ) {
		$ids    = array_values( array_unique( array_map( 'intval', $attachment_ids ) ) );
		$loaded = $this->load( $ids );
		$result = array();

		foreach ( $ids as $id ) {
			$result[ $id ] = array_values(
				array_filter(
					$loaded[ $id ],
					static function ( $row ) {
						return null !== self::servable_path( $row );
					}
				)
			);
		}

		return $result;
	}

	/**
	 * Load the rows of several attachments with one query at most and keep them in the object cache.
	 *
	 * @param int[] $attachment_ids Attachment IDs.
	 */
	public function prime( array $attachment_ids ) {
		$this->load( array_values( array_unique( array_map( 'intval', $attachment_ids ) ) ) );
	}

	/**
	 * Variants generated from a given source file.
	 *
	 * @param string $source_relative_path Source path relative to uploads.
	 * @return array[] Rows whose source path is exactly this one.
	 */
	public function find_by_source_path( $source_relative_path ) {
		global $wpdb;

		$rows = $wpdb->get_results(
			$wpdb->prepare( "SELECT * FROM {$this->table()} WHERE source_relative_path = %s ORDER BY id", $source_relative_path ),
			ARRAY_A
		);

		return $this->exact_rows( (array) $rows, 'source_relative_path', $source_relative_path );
	}

	/**
	 * Whether a variant row owns the file at a relative path.
	 *
	 * @param string $relative_path Path relative to uploads.
	 * @return bool
	 */
	public function owns( $relative_path ) {
		global $wpdb;

		return (bool) $wpdb->get_var(
			$wpdb->prepare( "SELECT 1 FROM {$this->table()} WHERE relative_path = %s LIMIT 1", $relative_path )
		);
	}

	/**
	 * Variant rows that have a relative path, of any attachment and status.
	 *
	 * Not cached: the answer decides what happens to a file, so it must be current.
	 *
	 * @param string $relative_path Path relative to uploads.
	 * @return array[]|null Rows ordered by id, null on a database error.
	 */
	public function find_by_path( $relative_path ) {
		global $wpdb;

		// get_results() returns an empty list after an error, and a lost connection leaves no last_error either.
		if ( false === $wpdb->query( $wpdb->prepare( 'SELECT * FROM %i WHERE relative_path = %s ORDER BY id', $this->table(), $relative_path ) ) ) {
			return null;
		}

		return $this->exact_rows( array_map( 'get_object_vars', $wpdb->last_result ), 'relative_path', $relative_path );
	}

	/**
	 * Describe the shared file in the rows that did not write it.
	 *
	 * This is not work on those rows, so their status and updated_at stay.
	 *
	 * @param array[] $rows Rows to change.
	 * @param array   $data Values of FILE_COLUMNS; other keys are ignored.
	 * @return bool False on a database error.
	 */
	public function copy_file_data( array $rows, array $data ) {
		global $wpdb;

		$data = array_intersect_key( $data, array_flip( self::FILE_COLUMNS ) );

		if ( ! $rows || ! $data ) {
			return true;
		}

		$sets = array();
		$args = array( $this->table() );
		foreach ( $data as $column => $value ) {
			list( $placeholder, $arg ) = $this->placeholder( $column, $value );
			$sets[]                    = "{$column} = {$placeholder}";
			if ( null !== $arg ) {
				$args[] = $arg;
			}
		}

		$ids = array_map( 'intval', array_column( $rows, 'id' ) );
		$in  = implode( ', ', array_fill( 0, count( $ids ), '%d' ) );

		// phpcs:ignore PluginCheck.Security.DirectDB.UnescapedDBParameter -- Column names are whitelisted by self::FILE_COLUMNS, every value is a bound placeholder.
		$changed = $wpdb->query( $wpdb->prepare( 'UPDATE %i SET ' . implode( ', ', $sets ) . " WHERE id IN ({$in})", array_merge( $args, $ids ) ) );

		foreach ( array_unique( array_column( $rows, 'attachment_id' ) ) as $attachment_id ) {
			$this->invalidate( $attachment_id );
		}

		return false !== $changed;
	}

	/**
	 * Delete one variant row.
	 *
	 * @param int $id Row id.
	 * @return bool
	 */
	public function delete( $id ) {
		global $wpdb;

		$attachment_id = $this->attachment_id_of( $id );
		$deleted       = 1 === (int) $wpdb->delete( $this->table(), array( 'id' => (int) $id ), array( '%d' ) );

		if ( null !== $attachment_id ) {
			$this->invalidate( $attachment_id );
		}

		return $deleted;
	}

	/**
	 * Delete every variant row of an attachment.
	 *
	 * @param int $attachment_id Attachment ID.
	 */
	public function delete_for_attachment( $attachment_id ) {
		global $wpdb;

		$wpdb->delete( $this->table(), array( 'attachment_id' => (int) $attachment_id ), array( '%d' ) );
		$this->invalidate( (int) $attachment_id );
	}

	/**
	 * IDs of attachments that have variant rows, in ascending order.
	 *
	 * @param int $after_id Return IDs greater than this one.
	 * @param int $limit    Maximum number of IDs.
	 * @return int[]
	 */
	public function get_attachment_ids_after( $after_id, $limit ) {
		global $wpdb;

		return array_map(
			'intval',
			$wpdb->get_col(
				$wpdb->prepare(
					"SELECT DISTINCT attachment_id FROM {$this->table()} WHERE attachment_id > %d ORDER BY attachment_id LIMIT %d",
					(int) $after_id,
					(int) $limit
				)
			)
		);
	}

	/**
	 * Number of rows whose file is still to be removed.
	 *
	 * @return int
	 */
	public function count_removable() {
		global $wpdb;

		return (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$this->table()}" );
	}

	/**
	 * Number of attachments that have variant rows.
	 *
	 * @param int $after_id Count only attachments with a greater ID.
	 * @return int
	 */
	public function count_attachments( $after_id = 0 ) {
		global $wpdb;

		return (int) $wpdb->get_var(
			$wpdb->prepare( "SELECT COUNT(DISTINCT attachment_id) FROM {$this->table()} WHERE attachment_id > %d", (int) $after_id )
		);
	}

	/**
	 * Number of variants per status, over the whole library.
	 *
	 * @return int[] Counts keyed by VariantStatus.
	 */
	public function count_all_by_status() {
		global $wpdb;

		$rows = $wpdb->get_results( "SELECT status, COUNT(*) AS total FROM {$this->table()} GROUP BY status", ARRAY_A );

		return array_map( 'intval', array_column( $rows, 'total', 'status' ) );
	}

	/**
	 * Number of finished variants that no longer match the settings.
	 *
	 * A variant is outdated when its format is switched off or, for a format that can be
	 * created here, when it was encoded with another quality (the rule of
	 * OptimizationSettings::is_stale(), evaluated by the database).
	 *
	 * @param OptimizationSettings $settings Current settings.
	 * @return int
	 */
	public function count_outdated( OptimizationSettings $settings ) {
		global $wpdb;

		$enabled = $settings->enabled_formats();
		$where   = array();
		$args    = array( VariantStatus::DONE );

		if ( $enabled ) {
			$where[] = 'format NOT IN (' . implode( ', ', array_fill( 0, count( $enabled ), '%s' ) ) . ')';
			$args    = array_merge( $args, $enabled );
		} else {
			$where[] = '1 = 1';
		}

		foreach ( $settings->plannable_formats() as $format ) {
			$where[] = '(format = %s AND quality <> %d)';
			$args[]  = $format;
			$args[]  = $settings->quality_for( $format );
		}

		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter -- The conditions are literals with placeholders, every value is bound.
		return (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$this->table()} WHERE status = %s AND (" . implode( ' OR ', $where ) . ')', $args ) );
	}

	/**
	 * Bytes saved by the finished variants of one format: source size minus variant size.
	 *
	 * A file that several rows share is on disk once, so each path counts once.
	 *
	 * Variants that are not smaller than their source are never stored; the guard only
	 * keeps unsigned arithmetic from failing on a row with unknown sizes.
	 *
	 * @param string $format Format extension.
	 * @return int
	 */
	public function sum_saved_bytes( $format ) {
		global $wpdb;

		return (int) $wpdb->get_var(
			$wpdb->prepare(
				'SELECT COALESCE( SUM( files.saved ), 0 ) FROM ( SELECT MAX( CASE WHEN source_file_size > file_size THEN source_file_size - file_size ELSE 0 END ) AS saved FROM %i WHERE status = %s AND format = %s GROUP BY CAST( relative_path AS BINARY ) ) AS files',
				$this->table(),
				VariantStatus::DONE,
				$format
			)
		);
	}

	/**
	 * Number of variants per status for an attachment.
	 *
	 * @param int $attachment_id Attachment ID.
	 * @return int[] Counts keyed by status.
	 */
	public function count_by_status( $attachment_id ) {
		$counts = array();

		foreach ( $this->get_for_attachment( $attachment_id ) as $row ) {
			$counts[ $row['status'] ] = ( $counts[ $row['status'] ] ?? 0 ) + 1;
		}

		return $counts;
	}

	/**
	 * Rows for the given attachments, from cache or one query.
	 *
	 * @param int[] $ids Attachment IDs.
	 * @return array[] Rows keyed by attachment ID.
	 */
	private function load( array $ids ) {
		global $wpdb;

		$result  = array();
		$missing = array();

		foreach ( $ids as $id ) {
			$cached = wp_cache_get( $this->cache_key( $id ), self::CACHE_GROUP );
			if ( false === $cached ) {
				$missing[]     = $id;
				$result[ $id ] = array();
			} else {
				$result[ $id ] = $cached;
			}
		}

		if ( $missing ) {
			$in   = implode( ', ', array_fill( 0, count( $missing ), '%d' ) );
			$rows = $wpdb->get_results(
				$wpdb->prepare( "SELECT * FROM {$this->table()} WHERE attachment_id IN ({$in}) ORDER BY id", $missing ),
				ARRAY_A
			);

			foreach ( (array) $rows as $row ) {
				$row                               = $this->normalize( $row );
				$result[ $row['attachment_id'] ][] = $row;
			}

			foreach ( $missing as $id ) {
				wp_cache_set( $this->cache_key( $id ), $result[ $id ], self::CACHE_GROUP );
			}
		}

		return $result;
	}

	/**
	 * Placeholder and bound argument for a column; NULL is written as a literal.
	 *
	 * @param string $column Column name.
	 * @param mixed  $value  Value.
	 * @return array{0:string,1:mixed} Placeholder SQL and argument (null when none).
	 */
	private function placeholder( $column, $value ) {
		if ( null === $value && in_array( $column, self::NULLABLE_COLUMNS, true ) ) {
			return array( 'NULL', null );
		}

		if ( in_array( $column, self::INT_COLUMNS, true ) ) {
			return array( '%d', (int) $value );
		}

		return array( '%s', (string) $value );
	}

	/**
	 * Keep the rows whose path is strictly the given one.
	 *
	 * The path columns compare without case and accents, while the file system tells such files apart.
	 *
	 * @param array[] $rows   Database rows.
	 * @param string  $column Path column.
	 * @param string  $path   Path the query asked for.
	 * @return array[] Normalized rows.
	 */
	private function exact_rows( array $rows, $column, $path ) {
		$exact = array();

		foreach ( $rows as $row ) {
			if ( (string) $path === $row[ $column ] ) {
				$exact[] = $this->normalize( $row );
			}
		}

		return $exact;
	}

	/**
	 * Cast numeric columns of a row.
	 *
	 * @param array $row Database row.
	 * @return array
	 */
	private function normalize( array $row ) {
		foreach ( self::INT_COLUMNS as $column ) {
			if ( isset( $row[ $column ] ) ) {
				$row[ $column ] = (int) $row[ $column ];
			}
		}

		return $row;
	}

	/**
	 * Attachment ID of a variant row.
	 *
	 * @param int $id Row id.
	 * @return int|null
	 */
	private function attachment_id_of( $id ) {
		global $wpdb;

		$attachment_id = $wpdb->get_var( $wpdb->prepare( "SELECT attachment_id FROM {$this->table()} WHERE id = %d", (int) $id ) );

		return null === $attachment_id ? null : (int) $attachment_id;
	}

	/**
	 * Drop the cache entry of the attachment owning a row.
	 *
	 * @param int $id Row id.
	 */
	private function invalidate_by_id( $id ) {
		$attachment_id = $this->attachment_id_of( $id );

		if ( null !== $attachment_id ) {
			$this->invalidate( $attachment_id );
		}
	}

	/**
	 * Drop the cache entry of an attachment, after a change that did not go through this repository.
	 *
	 * @param int $attachment_id Attachment ID.
	 */
	public function invalidate( $attachment_id ) {
		wp_cache_delete( $this->cache_key( $attachment_id ), self::CACHE_GROUP );
	}

	/**
	 * Cache key.
	 *
	 * @param int $attachment_id Attachment ID.
	 * @return string
	 */
	private function cache_key( $attachment_id ) {
		return 'variants_' . (int) $attachment_id;
	}
}
