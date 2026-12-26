<?php
/**
 * FileOwnership tests.
 *
 * @package TrustOptimize\Tests
 */

use TrustOptimize\Database\DatabaseManager;
use TrustOptimize\Domain\VariantStatus;
use TrustOptimize\Files\FileOwnership;
use TrustOptimize\Storage\VariantRepository;

/**
 * @covers \TrustOptimize\Files\FileOwnership
 */
class FileOwnershipTest extends WP_UnitTestCase {

	/**
	 * Variants.
	 *
	 * @var VariantRepository
	 */
	private $variants;

	/**
	 * Service.
	 *
	 * @var FileOwnership
	 */
	private $ownership;

	public function set_up() {
		parent::set_up();
		$this->variants  = new VariantRepository( new DatabaseManager() );
		$this->ownership = new FileOwnership( $this->variants );
	}

	/**
	 * Create a variant row pointing at a path.
	 */
	private function variant( $attachment_id, $relative_path ) {
		return $this->variants->upsert(
			array(
				'attachment_id'        => $attachment_id,
				'size_name'            => 'original',
				'format'               => 'webp',
				'status'               => VariantStatus::DONE,
				'source_relative_path' => 'ownership/photo.jpg',
				'relative_path'        => $relative_path,
			)
		);
	}

	public function test_a_file_is_left_to_the_rows_of_other_attachments_only() {
		$this->variant( 2001, 'ownership/photo.jpg.webp' );

		$this->assertFalse( $this->ownership->leave_to_other_rows( 'ownership/photo.jpg.webp', 'abc', 2001 ), 'Its own row is not another owner.' );
		$this->assertFalse( $this->ownership->leave_to_other_rows( 'ownership/other.jpg.webp', 'abc', 2001 ) );
		$this->assertNull( $this->variants->get_for_attachment( 2001 )[0]['file_hash'], 'Nothing is copied to its own row.' );

		$this->variant( 2002, 'ownership/photo.jpg.webp' );

		$this->assertTrue( $this->ownership->leave_to_other_rows( 'ownership/photo.jpg.webp', null, 2001 ), 'A row without a hash is an owner too.' );
		$this->assertNull( $this->variants->get_for_attachment( 2002 )[0]['file_hash'], 'Nothing unconfirmed is copied.' );
		$this->assertTrue( $this->ownership->leave_to_other_rows( 'ownership/photo.jpg.webp', 'abc', 2001 ) );
		$this->assertSame( 'abc', $this->variants->get_for_attachment( 2002 )[0]['file_hash'] );
		$this->assertTrue( $this->ownership->leave_to_other_rows( 'ownership/photo.jpg.webp', 'abc' ), 'Without an excluded attachment every row counts.' );
	}

	public function test_an_empty_path_is_never_an_attachment_file() {
		$this->assertFalse( $this->ownership->is_attachment_file( '' ) );
	}

	public function test_a_path_is_an_attachment_file_by_exact_match_only() {
		$id = self::factory()->post->create(
			array(
				'post_type'  => 'attachment',
				'meta_input' => array( '_wp_attached_file' => 'ownership/photo.jpg.webp' ),
			)
		);

		$this->assertTrue( $this->ownership->is_attachment_file( 'ownership/photo.jpg.webp' ) );
		$this->assertFalse( $this->ownership->is_attachment_file( 'ownership/photo.jpg' ), 'A different name is not the same file.' );
		$this->assertFalse( $this->ownership->is_attachment_file( 'ownership/photo.jpg.web' ) );
		$this->assertFalse( $this->ownership->is_attachment_file( 'ownership/photo.jpg.webp', $id ), 'The attachment itself is excluded.' );
	}

	/**
	 * An empty query fails without an error message, as a lost connection does.
	 *
	 * @testWith ["SELECT 1 FROM trust_optimize_no_such_table"]
	 *           [""]
	 *
	 * @param string $broken What runs instead of the lookup.
	 */
	public function test_a_file_counts_as_an_original_when_the_lookup_fails( $broken ) {
		global $wpdb;

		$break = static function ( $query ) use ( $broken ) {
			return false !== strpos( $query, '_wp_attached_file' ) ? $broken : $query;
		};
		add_filter( 'query', $break );
		$wpdb->suppress_errors( true );

		try {
			$this->assertTrue( $this->ownership->is_attachment_file( 'ownership/photo.jpg.webp' ) );
		} finally {
			remove_filter( 'query', $break );
			$wpdb->suppress_errors( false );
		}
	}

	public function test_the_file_of_several_attachments_belongs_to_the_others_when_one_is_excluded() {
		$first  = self::factory()->post->create(
			array(
				'post_type'  => 'attachment',
				'meta_input' => array( '_wp_attached_file' => 'ownership/shared.jpg' ),
			)
		);
		$second = self::factory()->post->create(
			array(
				'post_type'  => 'attachment',
				'meta_input' => array( '_wp_attached_file' => 'ownership/shared.jpg' ),
			)
		);

		$this->assertTrue( $this->ownership->is_attachment_file( 'ownership/shared.jpg', $first ) );
		$this->assertTrue( $this->ownership->is_attachment_file( 'ownership/shared.jpg', $second ) );

		wp_delete_post( $second, true );

		$this->assertFalse( $this->ownership->is_attachment_file( 'ownership/shared.jpg', $first ) );
	}

	/**
	 * A finished row of the shared file, and a pending row of another attachment that wants it.
	 *
	 * @return array{0:int,1:string,2:array} Donor row id, path and the converting row.
	 */
	private function shared_file_rows() {
		$relative = 'ownership-' . wp_generate_uuid4() . '.jpg.webp';
		file_put_contents( wp_upload_dir()['basedir'] . '/' . $relative, 'shared bytes' );
		$donor = $this->variants->upsert(
			array(
				'attachment_id'        => 2101,
				'size_name'            => 'original',
				'format'               => 'webp',
				'status'               => VariantStatus::DONE,
				'source_relative_path' => 'ownership/photo.jpg',
				'relative_path'        => $relative,
				'file_hash'            => hash( 'sha256', 'shared bytes' ),
				'quality'              => 80,
				'source_file_size'     => 1000,
			)
		);
		$this->variants->upsert(
			array(
				'attachment_id'        => 2102,
				'size_name'            => 'original',
				'format'               => 'webp',
				'status'               => VariantStatus::PROCESSING,
				'source_relative_path' => 'ownership/photo.jpg',
				'relative_path'        => $relative,
			)
		);

		return array( $donor, $relative, $this->variants->get_for_attachment( 2102 )[0] );
	}

	public function test_a_hash_is_confirmed_by_the_row_itself_or_any_other_row_with_the_path() {
		list( $donor, $relative, $row ) = $this->shared_file_rows();
		$hash                           = hash( 'sha256', 'shared bytes' );

		$this->assertSame( $hash, $this->ownership->confirmed_hash( $row, $relative ), 'The other row recorded it.' );

		$this->variants->delete( $donor );
		$this->assertNull( $this->ownership->confirmed_hash( $row, $relative ), 'A reserved path confirms nothing.' );
		$this->assertSame( $hash, $this->ownership->confirmed_hash( array( 'file_hash' => $hash ) + $row, $relative ), 'Its own recorded hash.' );
		$this->assertNull( $this->ownership->confirmed_hash( array( 'file_hash' => $hash, 'relative_path' => 'elsewhere.webp' ) + $row, $relative ), 'A hash recorded for another path.' );

		unlink( wp_upload_dir()['basedir'] . '/' . $relative );
		$this->assertNull( $this->ownership->confirmed_hash( array( 'file_hash' => $hash ) + $row, $relative ), 'No file.' );
	}

	public function test_a_donor_matches_the_file_the_source_and_the_quality() {
		list( $donor, $relative, $row ) = $this->shared_file_rows();

		$this->assertSame( $donor, $this->ownership->find_donor( $row, $relative, 1000, 80 )['id'] );
		$this->assertNull( $this->ownership->find_donor( $row, $relative, 1001, 80 ), 'The source changed.' );
		$this->assertNull( $this->ownership->find_donor( $row, $relative, 1000, 60 ), 'Another quality.' );
		$this->assertNull( $this->ownership->find_donor( array( 'format' => 'avif' ) + $row, $relative, 1000, 80 ) );
		$this->assertNull( $this->ownership->find_donor( array( 'source_relative_path' => 'ownership/other.jpg' ) + $row, $relative, 1000, 80 ) );
		$this->assertNull( $this->ownership->find_donor( array( 'attachment_id' => 2101 ) + $row, $relative, 1000, 80 ), 'Not its own attachment.' );

		$this->variants->transition( $donor, VariantStatus::DONE, VariantStatus::FAILED );
		$this->assertNull( $this->ownership->find_donor( $row, $relative, 1000, 80 ), 'Only a finished row gives data.' );
		$this->variants->transition( $donor, VariantStatus::FAILED, VariantStatus::DONE );

		file_put_contents( wp_upload_dir()['basedir'] . '/' . $relative, 'other bytes' );
		$this->assertNull( $this->ownership->find_donor( $row, $relative, 1000, 80 ), 'The file is not what the row recorded.' );

		file_put_contents( wp_upload_dir()['basedir'] . '/' . $relative, 'shared bytes' );
		self::factory()->post->create(
			array(
				'post_type'  => 'attachment',
				'meta_input' => array( '_wp_attached_file' => $relative ),
			)
		);
		$this->assertNull( $this->ownership->find_donor( $row, $relative, 1000, 80 ), 'An original is never taken over.' );

		unlink( wp_upload_dir()['basedir'] . '/' . $relative );
	}
}
