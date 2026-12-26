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
}
