<?php
/**
 * The main plugin class: the composition root.
 *
 * @package TrustOptimize
 */

namespace TrustOptimize\Core;

use TrustOptimize\Admin\Admin;
use TrustOptimize\Admin\Settings;
use TrustOptimize\Admin\Notices;
use TrustOptimize\Admin\Statistics;
use TrustOptimize\API\RestController;
use TrustOptimize\Bulk\BulkJobRepository;
use TrustOptimize\Bulk\BulkProducer;
use TrustOptimize\Bulk\EligibilityQuery;
use TrustOptimize\Bulk\Inventory;
use TrustOptimize\Bulk\JobHealth;
use TrustOptimize\Bulk\JobProgress;
use TrustOptimize\Capabilities\CapabilityService;
use TrustOptimize\CLI\Command;
use TrustOptimize\Database\DatabaseManager;
use TrustOptimize\Diagnostics\ConversionDiagnostics;
use TrustOptimize\Features\Optimization\ImageConverter;
use TrustOptimize\Files\AtomicImageWriter;
use TrustOptimize\Files\FileOwnership;
use TrustOptimize\Frontend\ContentPrimer;
use TrustOptimize\Frontend\ImageDelivery;
use TrustOptimize\Frontend\PictureRenderer;
use TrustOptimize\Frontend\SourceResolver;
use TrustOptimize\Frontend\UploadsUrl;
use TrustOptimize\Health\SiteHealth;
use TrustOptimize\Planning\VariantPlanner;
use TrustOptimize\Processing\AttachmentProcessor;
use TrustOptimize\Queue\ConversionQueue;
use TrustOptimize\Queue\Lifecycle;
use TrustOptimize\Queue\Maintenance;
use TrustOptimize\Service\ImageCleanupService;
use TrustOptimize\Storage\AttachmentRepository;
use TrustOptimize\Storage\VariantRepository;

/**
 * Class Plugin
 *
 * Creates every service once, hands dependencies over through constructors and
 * lets each component register its own hooks.
 */
class Plugin {

	/**
	 * The single instance of the class.
	 *
	 * @var Plugin|null
	 */
	protected static $instance = null;

	/**
	 * Admin interface.
	 *
	 * @var Admin
	 */
	public $admin;

	/**
	 * Variant planner.
	 *
	 * @var VariantPlanner
	 */
	public $planner;

	/**
	 * Attachment processor.
	 *
	 * @var AttachmentProcessor
	 */
	public $processor;

	/**
	 * Cleanup service.
	 *
	 * @var ImageCleanupService
	 */
	public $cleanup;

	/**
	 * Conversion queue.
	 *
	 * @var ConversionQueue
	 */
	public $conversion_queue;

	/**
	 * Library inventory.
	 *
	 * @var Inventory
	 */
	public $inventory;

	/**
	 * Bulk job producer.
	 *
	 * @var BulkProducer
	 */
	public $bulk_producer;

	/**
	 * Job health checks.
	 *
	 * @var JobHealth
	 */
	public $job_health;

	/**
	 * REST controller.
	 *
	 * @var RestController
	 */
	public $rest_controller;

	/**
	 * Get the single instance of the plugin.
	 *
	 * @return Plugin
	 */
	public static function get_instance() {
		if ( is_null( self::$instance ) ) {
			self::$instance = new self();
		}
		return self::$instance;
	}

	/**
	 * Build the services and register their hooks.
	 */
	public function init() {
		$database     = new DatabaseManager();
		$settings     = new Settings();
		$capabilities = new CapabilityService();
		$variants     = new VariantRepository( $database );
		$attachments  = new AttachmentRepository( $database, $variants );
		$ownership    = new FileOwnership( $variants );
		$diagnostics  = new ConversionDiagnostics( $settings );
		$converter    = new ImageConverter( $variants, new AtomicImageWriter( $ownership ), $capabilities, $attachments, $ownership, $diagnostics );
		$jobs         = new BulkJobRepository( $database );
		$eligibility  = new EligibilityQuery( $variants );
		$progress     = new JobProgress( $attachments, $eligibility );
		$primer       = new ContentPrimer( $variants, $settings );
		$urls         = new UploadsUrl();

		$this->planner          = new VariantPlanner( $variants, $attachments, $settings, $capabilities );
		$this->cleanup          = new ImageCleanupService( $variants, $attachments, $ownership );
		$this->processor        = new AttachmentProcessor( $attachments, $variants, $converter, $this->planner, $this->cleanup, $settings, $capabilities, $database, $diagnostics );
		$this->conversion_queue = new ConversionQueue( $attachments, $this->processor, $this->planner, $database, $variants );
		$this->inventory        = new Inventory( $eligibility, $attachments, $variants, $settings, $capabilities );
		$this->job_health       = new JobHealth( $attachments, $jobs, $this->conversion_queue, $database, $variants );
		$this->bulk_producer    = new BulkProducer( $jobs, $eligibility, $progress, $attachments, $this->conversion_queue, $this->cleanup, $this->inventory, $settings, $capabilities, $database, $this->job_health );
		$statistics             = new Statistics( $this->inventory, $variants );
		$health                 = new SiteHealth( $capabilities );
		$this->admin            = new Admin( $settings, $attachments, $eligibility, $capabilities, $variants, $statistics, $health );
		$this->rest_controller  = new RestController( $attachments, $this->processor, $this->cleanup, $jobs, $progress, $this->bulk_producer, $this->job_health );

		foreach ( array(
			$database,
			$settings,
			$diagnostics,
			$capabilities,
			$primer,
			new ImageDelivery( new PictureRenderer( $variants, $urls ), $primer, new SourceResolver( $variants, $urls ), $settings ),
			$this->cleanup,
			$this->conversion_queue,
			new Maintenance( $attachments, $this->conversion_queue, $this->job_health ),
			new Lifecycle( $attachments, $this->conversion_queue ),
			$health,
			$this->bulk_producer,
			$this->job_health,
			$statistics,
			$this->admin,
			new Notices( $jobs, $this->bulk_producer, $capabilities, $database, $this->job_health ),
			$this->rest_controller,
		) as $component ) {
			$component->register();
		}

		if ( defined( 'WP_CLI' ) && WP_CLI ) {
			\WP_CLI::add_command( 'trust-optimize', new Command( $jobs, $eligibility, $this->inventory, $progress, $this->bulk_producer, $this->processor, $this->cleanup, $this->job_health, $database ) );
		}
	}
}
