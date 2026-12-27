<?php
/**
 * Attachments that share one source file share its variant files.
 *
 * @package TrustOptimize\Tests
 */

use TrustOptimize\Capabilities\CapabilityService;
use TrustOptimize\Core\Plugin;
use TrustOptimize\Database\DatabaseManager;
use TrustOptimize\Domain\AttachmentState;
use TrustOptimize\Domain\VariantStatus;
use TrustOptimize\Queue\ConversionQueue;
use TrustOptimize\Storage\AttachmentRepository;
use TrustOptimize\Storage\VariantRepository;

/**
 * @covers \TrustOptimize\Features\Optimization\ImageConverter
 * @covers \TrustOptimize\Files\FileOwnership
 */
class SharedVariantTest extends WP_UnitTestCase {

	/**
	 * Variants.
	 *
	 * @var VariantRepository
	 */
	private $variants;

	/**
	 * Attachments.
	 *
	 * @var AttachmentRepository
	 */
	private $attachments;

	public function set_up() {
		parent::set_up();
		update_option( CapabilityService::OPTION, array( 'webp' => true, 'avif' => false ) );
		$this->quality( 80 );
		$database          = new DatabaseManager();
		$this->variants    = new VariantRepository( $database );
		$this->attachments = new AttachmentRepository( $database, $this->variants );
	}

	private function quality( $quality ) {
		update_option(
			'trust_optimize_options',
			array(
				'convert_to_webp'        => 1,
				'convert_to_avif'        => 0,
				'webp_quality'           => $quality,
				'enable_adaptive_images' => 1,
			)
		);
	}

	/**
	 * An uploaded image and a second attachment of the same file, neither converted nor queued.
	 *
	 * @return int[]
	 */
	private function pair() {
		$file = get_temp_dir() . 'shared-' . wp_generate_uuid4() . '.jpg';
		copy( DIR_TESTDATA . '/images/canola.jpg', $file );
		$first = self::factory()->attachment->create_upload_object( $file );
		unlink( $file );

		$second = wp_insert_attachment(
			array(
				'post_mime_type' => 'image/jpeg',
				'post_title'     => 'duplicate',
				'post_status'    => 'inherit',
			),
			get_attached_file( $first )
		);
		update_post_meta( $second, '_wp_attachment_metadata', wp_get_attachment_metadata( $first ) );

		as_unschedule_all_actions( ConversionQueue::HOOK_PROCESS );
		$this->attachments->set_state( $first, AttachmentState::NONE );

		return array( $first, $second );
	}

	private function sync( $id ) {
		$result = Plugin::get_instance()->processor->sync( $id );
		$this->assertSame( AttachmentState::OPTIMIZED, $this->attachments->get_state( $id ), wp_json_encode( $result->to_array() ) );
	}

	/**
	 * Sync with no editor available, so that success proves nothing was encoded.
	 *
	 * @param int $id Attachment ID.
	 */
	private function sync_without_an_editor( $id ) {
		add_filter( 'wp_image_editors', '__return_empty_array' );
		try {
			$this->sync( $id );
		} finally {
			remove_filter( 'wp_image_editors', '__return_empty_array' );
		}
	}

	private function assert_rows_describe_their_files( array $ids, $quality ) {
		foreach ( $ids as $id ) {
			foreach ( $this->variants->get_for_attachment( $id ) as $row ) {
				$path = wp_upload_dir()['basedir'] . '/' . $row['relative_path'];
				$this->assertSame( array( VariantStatus::DONE, $quality ), array( $row['status'], $row['quality'] ), $row['size_name'] );
				$this->assertSame( hash_file( 'sha256', $path ), $row['file_hash'], $row['size_name'] );
				$this->assertSame( filesize( $path ), $row['file_size'], $row['size_name'] );
				$this->assertSame( (int) wp_filesize( wp_upload_dir()['basedir'] . '/' . $row['source_relative_path'] ), $row['source_file_size'], $row['size_name'] );
			}
		}
	}

	private function assert_picture( $id ) {
		$html = apply_filters( 'the_content', '<img src="' . wp_get_attachment_url( $id ) . '" class="wp-image-' . $id . '" alt="x">' );

		$this->assertStringContainsString( '<picture>', $html );
	}

	public static function order_provider() {
		return array(
			'original first'  => array( 0, 1 ),
			'duplicate first' => array( 1, 0 ),
		);
	}

	/**
	 * @dataProvider order_provider
	 */
	public function test_both_attachments_are_optimized_and_each_file_is_encoded_once( $leader, $follower ) {
		$ids = $this->pair();

		$this->sync( $ids[ $leader ] );
		$this->sync_without_an_editor( $ids[ $follower ] );

		$this->assert_rows_describe_their_files( $ids, 80 );
		set_current_screen( 'front' );
		$this->assert_picture( $ids[0] );
		$this->assert_picture( $ids[1] );
	}

	public function test_a_duplicate_that_failed_as_foreign_is_healed_by_a_sync() {
		list( $first, $second ) = $this->pair();
		$this->sync( $first );
		Plugin::get_instance()->planner->plan( $second );
		foreach ( $this->variants->get_for_attachment( $second ) as $row ) {
			$this->variants->transition( $row['id'], VariantStatus::PENDING, VariantStatus::FAILED, array( 'reason' => 'target_exists_foreign' ) );
		}

		$this->sync_without_an_editor( $second );

		$this->assert_rows_describe_their_files( array( $second ), 80 );
	}

	public function test_a_new_quality_is_encoded_once_and_described_on_both_at_once() {
		$ids = $this->pair();
		$this->sync( $ids[0] );
		$this->sync( $ids[1] );
		$this->quality( 60 );

		$this->sync( $ids[0] );

		$this->assert_rows_describe_their_files( $ids, 60 );
		$this->sync_without_an_editor( $ids[1] );
	}

	public function test_a_source_replaced_in_place_is_encoded_once_and_described_on_both() {
		$ids = $this->pair();
		$this->sync( $ids[0] );
		$this->sync( $ids[1] );
		$source = get_attached_file( $ids[0] );
		$size   = filesize( $source );
		$image  = imagecreatefromjpeg( $source );
		imagefilter( $image, IMG_FILTER_NEGATE );
		imagejpeg( $image, $source, 95 );
		clearstatcache();
		$this->assertNotSame( $size, filesize( $source ) );

		$this->sync( $ids[0] );
		$this->sync_without_an_editor( $ids[1] );

		$this->assert_rows_describe_their_files( $ids, 80 );
	}

	public function test_deleting_one_while_the_other_takes_over_keeps_the_file() {
		list( $first, $second ) = $this->pair();
		$this->sync( $first );
		Plugin::get_instance()->planner->plan( $second );
		$row  = $this->variants->get_for_attachment( $second )[0];
		$path = $this->variants->get_for_attachment( $first )[0]['relative_path'];
		// The duplicate has reserved the path and not yet looked for data to take over.
		$this->variants->transition( $row['id'], VariantStatus::PENDING, VariantStatus::PROCESSING, array( 'relative_path' => $path ) );

		Plugin::get_instance()->cleanup->cleanup_attachment( $first );

		$this->assertFileExists( wp_upload_dir()['basedir'] . '/' . $path );
		$ownership = new TrustOptimize\Files\FileOwnership( $this->variants );
		$this->assertNull( $ownership->find_donor( $row, $path, (int) wp_filesize( get_attached_file( $second ) ), 80 ) );
	}
}
