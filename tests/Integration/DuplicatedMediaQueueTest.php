<?php
/**
 * Attachments that share one source file (WPML, Polylang) are queued together.
 *
 * @package TrustOptimize\Tests
 */

use TrustOptimize\Capabilities\CapabilityService;
use TrustOptimize\Core\Plugin;
use TrustOptimize\Database\DatabaseManager;
use TrustOptimize\Domain\AttachmentState;
use TrustOptimize\Domain\VariantStatus;
use TrustOptimize\Queue\ConversionQueue;
use TrustOptimize\Queue\Maintenance;
use TrustOptimize\Storage\AttachmentRepository;
use TrustOptimize\Storage\VariantRepository;

/**
 * @covers \TrustOptimize\Queue\ConversionQueue::handle_new_metadata
 * @covers \TrustOptimize\Queue\ConversionQueue::handle_added_meta
 */
class DuplicatedMediaQueueTest extends WP_UnitTestCase {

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

	/**
	 * Duplicates made by the simulated translation plugin.
	 *
	 * @var int[]
	 */
	private $duplicates = array();

	public function set_up() {
		parent::set_up();
		update_option( CapabilityService::OPTION, array( 'webp' => true, 'avif' => false ) );
		update_option( 'trust_optimize_options', array( 'convert_to_webp' => 1, 'convert_to_avif' => 0 ) );
		as_unschedule_all_actions( ConversionQueue::HOOK_PROCESS );
		$database          = new DatabaseManager();
		$this->variants    = new VariantRepository( $database );
		$this->attachments = new AttachmentRepository( $database, $this->variants );
		$this->duplicates  = array();
	}

	private function upload( $name = '' ) {
		$file = get_temp_dir() . ( $name ? $name : 'translated-' . wp_generate_uuid4() ) . '.jpg';
		copy( DIR_TESTDATA . '/images/canola.jpg', $file );
		$id = self::factory()->attachment->create_upload_object( $file );
		unlink( $file );

		return $id;
	}

	/**
	 * What WPML does: during the metadata filter, before the plugin, fill the metadata of the other languages.
	 *
	 * It leaves an attachment alone that already has metadata with a file.
	 *
	 * @param callable $make Creates the duplicates of an attachment and returns their IDs.
	 */
	private function simulate_translation_plugin( callable $make ) {
		add_filter(
			'wp_generate_attachment_metadata',
			function ( $metadata, $id ) use ( $make ) {
				if ( ! $this->duplicates ) {
					$this->duplicates = $make( $id );
				}

				foreach ( $this->duplicates as $duplicate ) {
					if ( '' === get_post_meta( $duplicate, '_wp_attachment_metadata', true ) && metadata_exists( 'post', $duplicate, '_wp_attachment_metadata' ) ) {
						update_post_meta( $duplicate, '_wp_attachment_metadata', $metadata );
					}
				}

				return $metadata;
			},
			10,
			2
		);
	}

	private function duplicate( $of, array $keys = array( '_wp_attached_file', '_wp_attachment_metadata' ), array $post = array() ) {
		$id = self::factory()->post->create(
			$post + array(
				'post_type'      => 'attachment',
				'post_status'    => 'inherit',
				'post_mime_type' => 'image/jpeg',
			)
		);

		foreach ( $keys as $key ) {
			add_post_meta( $id, $key, get_post_meta( $of, $key, true ) );
		}

		return $id;
	}

	/**
	 * An upload that comes with duplicates.
	 *
	 * @param int $count Number of duplicates.
	 * @return int[] The uploaded attachment first.
	 */
	private function upload_translated( $count = 1 ) {
		$this->simulate_translation_plugin(
			function ( $id ) use ( $count ) {
				$ids = array();
				for ( $i = 0; $i < $count; $i++ ) {
					$duplicate = $this->duplicate( $id, array( '_wp_attached_file' ) );
					add_post_meta( $duplicate, '_wp_attachment_metadata', '' );
					$ids[] = $duplicate;
				}

				return $ids;
			}
		);

		return array_merge( array( $this->upload() ), $this->duplicates );
	}

	/**
	 * Attachment IDs of the pending tasks, in the order the tasks were created.
	 *
	 * @return int[]
	 */
	private function queued() {
		$actions = as_get_scheduled_actions(
			array(
				'hook'     => ConversionQueue::HOOK_PROCESS,
				'status'   => ActionScheduler_Store::STATUS_PENDING,
				'per_page' => -1,
			)
		);
		ksort( $actions );

		return array_values(
			array_map(
				static function ( $action ) {
					return (int) $action->get_args()['attachment_id'];
				},
				$actions
			)
		);
	}

	/**
	 * Run the queue.
	 *
	 * @return int Number of files the image editor saved.
	 */
	private function run_queue() {
		$encodes = 0;
		$count   = static function ( $filename ) use ( &$encodes ) {
			++$encodes;
			return $filename;
		};
		add_filter( 'image_make_intermediate_size', $count );
		ActionScheduler_QueueRunner::instance()->run();
		remove_filter( 'image_make_intermediate_size', $count );

		return $encodes;
	}

	private function files( $id ) {
		$files = array();
		foreach ( $this->variants->get_for_attachment( $id ) as $row ) {
			$files[ $row['size_name'] ] = array( $row['status'], $row['relative_path'], $row['file_hash'] );
		}
		ksort( $files );

		return $files;
	}

	private function assert_optimized_with_the_same_files( array $ids ) {
		$expected = $this->files( $ids[0] );
		$this->assertNotEmpty( $expected );

		foreach ( $ids as $id ) {
			$this->assertSame( AttachmentState::OPTIMIZED, $this->attachments->get_state( $id ) );
			$this->assertSame( $expected, $this->files( $id ) );
		}
	}

	private function assert_untouched( $id ) {
		$this->assertNotContains( $id, $this->queued() );
		$this->assertNull( $this->attachments->get( $id ), 'No state row.' );
		$this->assertSame( array(), $this->variants->get_for_attachment( $id ) );
	}

	public function test_five_languages_are_queued_together_and_each_file_is_encoded_once() {
		$ids = $this->upload_translated( 4 );

		$this->assertSame( $ids, $this->queued() );
		$encodes = $this->run_queue();

		$this->assert_optimized_with_the_same_files( $ids );
		$this->assertSame( count( $this->files( $ids[0] ) ), $encodes );
		$this->assertSame( array(), $this->queued() );
	}

	public function test_an_upload_without_duplicates_queues_one_task() {
		$id = $this->upload();

		$this->assertSame( array( $id ), $this->queued() );
	}

	public function test_a_file_name_that_differs_in_case_is_another_file() {
		$this->simulate_translation_plugin(
			function ( $id ) {
				$other = $this->duplicate( $id, array( '_wp_attachment_metadata' ) );
				$file  = get_post_meta( $id, '_wp_attached_file', true );
				add_post_meta( $other, '_wp_attached_file', dirname( $file ) . '/' . ucfirst( basename( $file ) ) );

				return array( $other );
			}
		);

		$id = $this->upload();

		$this->assertSame( array( $id ), $this->queued() );
		$this->assert_untouched( $this->duplicates[0] );
	}

	public function test_another_post_type_with_the_same_file_is_not_touched() {
		$page = array(
			'post_type'   => 'page',
			'post_status' => 'publish',
		);
		$this->simulate_translation_plugin(
			function ( $id ) use ( $page ) {
				return array( $this->duplicate( $id, array( '_wp_attached_file', '_wp_attachment_metadata' ), $page ) );
			}
		);

		$id   = $this->upload();
		$late = $this->duplicate( $id, array( '_wp_attached_file', '_wp_attachment_metadata' ), $page );

		$this->assertSame( array( $id ), $this->queued() );
		$this->assert_untouched( $this->duplicates[0] );
		$this->assert_untouched( $late );
	}

	public static function not_convertible_provider() {
		return array(
			'pdf' => array( 'application/pdf' ),
			'svg' => array( 'image/svg+xml' ),
		);
	}

	/**
	 * @dataProvider not_convertible_provider
	 */
	public function test_a_file_that_is_not_converted_causes_no_duplicate_lookup( $mime ) {
		$id = self::factory()->post->create(
			array(
				'post_type'      => 'attachment',
				'post_status'    => 'inherit',
				'post_mime_type' => $mime,
			)
		);
		add_post_meta( $id, '_wp_attached_file', '2026/12/document' );
		$lookups = array();
		$watch   = static function ( $sql ) use ( &$lookups ) {
			if ( false !== strpos( $sql, "meta_value = '2026/12/document'" ) ) {
				$lookups[] = $sql;
			}
			return $sql;
		};
		add_filter( 'query', $watch );
		apply_filters( 'wp_generate_attachment_metadata', array(), $id, 'create' );
		remove_filter( 'query', $watch );

		$this->assertSame( array(), $lookups );
	}

	public function test_a_duplicate_without_metadata_is_queued_when_the_metadata_arrives() {
		$this->simulate_translation_plugin(
			function ( $id ) {
				return array( $this->duplicate( $id, array( '_wp_attached_file' ) ) );
			}
		);
		$id        = $this->upload();
		$duplicate = $this->duplicates[0];

		$this->assertSame( array( $id ), $this->queued() );
		$this->assert_untouched( $duplicate );

		add_post_meta( $duplicate, '_wp_attachment_metadata', wp_get_attachment_metadata( $id ) );

		$this->assertSame( array( $id, $duplicate ), $this->queued() );
		$this->run_queue();
		$this->assert_optimized_with_the_same_files( array( $id, $duplicate ) );
	}

	public static function key_order_provider() {
		return array(
			'file first'     => array( array( '_wp_attached_file', '_wp_attachment_metadata' ) ),
			'metadata first' => array( array( '_wp_attachment_metadata', '_wp_attached_file' ) ),
		);
	}

	/**
	 * @dataProvider key_order_provider
	 */
	public function test_a_late_duplicate_takes_over_the_files_without_encoding( array $keys ) {
		$id = $this->upload();
		$this->run_queue();

		$duplicate = $this->duplicate( $id, array( $keys[0] ) );
		$this->assert_untouched( $duplicate );
		add_post_meta( $duplicate, $keys[1], get_post_meta( $id, $keys[1], true ) );

		$this->assertSame( array( $duplicate ), $this->queued() );
		$this->assertSame( 0, $this->run_queue() );
		$this->assert_optimized_with_the_same_files( array( $id, $duplicate ) );
	}

	public function test_a_late_duplicate_is_queued_while_the_first_is_still_queued() {
		$id = $this->upload();

		$duplicate = $this->duplicate( $id );

		$this->assertSame( array( $id, $duplicate ), $this->queued() );
	}

	public function test_a_late_duplicate_of_a_file_without_variants_is_not_queued() {
		update_option( 'trust_optimize_options', array( 'convert_to_webp' => 0, 'convert_to_avif' => 0 ) );
		$id = $this->upload();
		update_option( 'trust_optimize_options', array( 'convert_to_webp' => 1, 'convert_to_avif' => 0 ) );
		$this->assertSame( array(), $this->variants->get_for_attachment( $id ) );

		$duplicate = $this->duplicate( $id );

		$this->assertSame( array(), $this->queued() );
		$this->assert_untouched( $duplicate );
	}

	public function test_a_new_upload_is_not_queued_by_its_own_keys() {
		$early = null;
		add_filter(
			'wp_generate_attachment_metadata',
			function ( $metadata, $id ) use ( &$early ) {
				$this->assertTrue( metadata_exists( 'post', $id, '_wp_attached_file' ) );
				$this->assertTrue( metadata_exists( 'post', $id, '_wp_attachment_metadata' ) );
				$early = $this->queued();
				return $metadata;
			},
			10,
			2
		);

		$id = $this->upload();

		$this->assertSame( array(), $early );
		$this->assertSame( array( $id ), $this->queued() );
	}

	public function test_metadata_added_again_to_the_only_attachment_of_a_file_queues_nothing() {
		$id = $this->upload();
		$this->run_queue();
		$metadata = wp_get_attachment_metadata( $id );
		file_put_contents( get_attached_file( $id ), 'x', FILE_APPEND );
		clearstatcache();

		delete_post_meta( $id, '_wp_attachment_metadata' );
		add_post_meta( $id, '_wp_attachment_metadata', $metadata );

		$this->assertSame( array(), $this->queued() );
	}

	public function test_a_source_replaced_in_place_queues_both_and_both_get_the_new_data() {
		$ids = $this->upload_translated();
		$this->run_queue();
		$old    = $this->files( $ids[0] );
		$source = get_attached_file( $ids[0] );
		$size   = filesize( $source );
		$image  = imagecreatefromjpeg( $source );
		imagefilter( $image, IMG_FILTER_NEGATE );
		imagejpeg( $image, $source, 95 );
		clearstatcache();
		$this->assertNotSame( $size, filesize( $source ) );

		apply_filters( 'wp_generate_attachment_metadata', wp_get_attachment_metadata( $ids[0] ), $ids[0], 'update' );

		$this->assertSame( $ids, $this->queued() );
		$this->run_queue();
		$this->assert_optimized_with_the_same_files( $ids );
		$this->assertNotSame( $old['original'], $this->files( $ids[1] )['original'] );
		foreach ( $ids as $id ) {
			foreach ( $this->variants->get_for_attachment( $id ) as $row ) {
				if ( 'original' === $row['size_name'] ) {
					$this->assertSame( filesize( $source ), $row['source_file_size'] );
				}
				$this->assertSame( hash_file( 'sha256', wp_upload_dir()['basedir'] . '/' . $row['relative_path'] ), $row['file_hash'] );
			}
		}
	}

	public function test_a_variant_that_always_fails_leaves_no_task_behind() {
		$ids = $this->upload_translated();
		add_filter( 'wp_image_editors', '__return_empty_array' );
		$actions = as_get_scheduled_actions(
			array(
				'hook'   => ConversionQueue::HOOK_PROCESS,
				'status' => ActionScheduler_Store::STATUS_PENDING,
			),
			'ids'
		);
		$this->assertCount( 2, $actions );

		// Only the tasks the upload made: failures that queued each other would keep a runner busy for good.
		foreach ( $actions as $action ) {
			ActionScheduler_QueueRunner::instance()->process_action( $action );
		}

		$this->assertSame( array(), $this->queued() );
		foreach ( $ids as $id ) {
			$this->assertNotEmpty( $this->files( $id ) );
			$this->assertSame( array( VariantStatus::FAILED ), array_values( array_unique( array_column( $this->variants->get_for_attachment( $id ), 'status' ) ) ) );
		}
	}

	public function test_a_duplicate_removed_on_purpose_stays_removed() {
		list( $id, $duplicate ) = $this->upload_translated();
		$this->run_queue();

		Plugin::get_instance()->cleanup->cleanup_attachment( $duplicate );
		$this->assertTrue( Plugin::get_instance()->conversion_queue->enqueue( $id ) );
		$this->run_queue();
		do_action( Maintenance::HOOK );
		$this->run_queue();

		$this->assert_untouched( $duplicate );
		$this->assertSame( AttachmentState::OPTIMIZED, $this->attachments->get_state( $id ) );
	}

	public function test_the_filter_run_again_queues_and_encodes_nothing_twice() {
		$ids      = $this->upload_translated();
		$metadata = wp_get_attachment_metadata( $ids[0] );

		apply_filters( 'wp_generate_attachment_metadata', $metadata, $ids[0], 'update' );

		$this->assertSame( $ids, $this->queued() );
		$this->run_queue();

		apply_filters( 'wp_generate_attachment_metadata', $metadata, $ids[0], 'update' );

		$this->assertSame( array(), $this->queued() );
		$this->assertSame( 0, $this->run_queue() );
		$this->assert_optimized_with_the_same_files( $ids );
	}
}
