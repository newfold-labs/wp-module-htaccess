<?php

namespace NewfoldLabs\WP\Module\Htaccess;

/**
 * Tests for Api static helper class.
 *
 * @covers \NewfoldLabs\WP\Module\Htaccess\Api
 */
class ApiWPUnitTest extends \lucatume\WPBrowser\TestCase\WPTestCase {

	/**
	 * Returns a Registry instance from Api::registry().
	 *
	 * @return void
	 */
	public function test_registry_returns_registry_instance() {
		$registry = Api::registry();
		$this->assertInstanceOf( Registry::class, $registry );
	}

	/**
	 * Returns array from registry via Api::enabled_fragments().
	 *
	 * @return void
	 */
	public function test_enabled_fragments_delegates_to_registry() {
		$fragments = Api::enabled_fragments( null );
		$this->assertIsArray( $fragments );
	}

	/**
	 * Manager reference saved while a test runs without one.
	 *
	 * @var mixed
	 */
	private $saved_manager;

	/**
	 * Run as if the module were switched off: no manager.
	 *
	 * @return void
	 */
	public function setUp(): void {
		parent::setUp();
		$prop = new \ReflectionProperty( Api::class, 'manager' );
		$prop->setAccessible( true );
		$this->saved_manager = $prop->getValue();
		$prop->setValue( null, null );
		delete_site_option( Options::get_option_name( 'early_fragments' ) );
		delete_site_transient( Options::get_option_name( 'needs_update' ) );
	}

	/**
	 * Restore the manager reference.
	 *
	 * @return void
	 */
	public function tearDown(): void {
		$prop = new \ReflectionProperty( Api::class, 'manager' );
		$prop->setAccessible( true );
		$prop->setValue( null, $this->saved_manager );
		Api::registry()->unregister( 'test-a' );
		Api::registry()->unregister( 'test-b' );
		Api::registry()->unregister( 'test-c' );
		delete_site_option( Options::get_option_name( 'early_fragments' ) );
		delete_site_transient( Options::get_option_name( 'needs_update' ) );
		parent::tearDown();
	}

	/**
	 * Without a manager, registering the same fragment again does not grow the stash.
	 *
	 * @return void
	 */
	public function test_early_stash_keeps_one_entry_per_fragment_id() {
		for ( $i = 0; $i < 5; $i++ ) {
			Api::register( new ApiTestFragment( 'test-a', 'Header set A "' . $i . '"' ) );
			Api::register( new ApiTestFragment( 'test-b', 'Header set B "1"' ) );
		}

		$stash = (array) get_site_option( Options::get_option_name( 'early_fragments' ), array() );
		$this->assertCount( 2, $stash );
		$ids = array_map(
			function ( $f ) {
				return $f->id();
			},
			$stash
		);
		sort( $ids );
		$this->assertSame( array( 'test-a', 'test-b' ), $ids );

		// The latest registration of a fragment wins.
		foreach ( $stash as $fragment ) {
			if ( 'test-a' === $fragment->id() ) {
				$this->assertSame( 'Header set A "4"', $fragment->render( null ) );
			}
		}
	}

	/**
	 * Re-registering the same fragments in the same order doesn't rewrite the stash.
	 *
	 * @return void
	 */
	public function test_early_stash_is_not_rewritten_when_unchanged() {
		Api::register( new ApiTestFragment( 'test-a', 'Header set A "1"' ) );
		Api::register( new ApiTestFragment( 'test-b', 'Header set B "1"' ) );

		$writes = 0;
		$count  = function () use ( &$writes ) {
			++$writes;
		};
		$option = Options::get_option_name( 'early_fragments' );
		add_action( 'update_option_' . $option, $count );
		add_action( 'update_site_option_' . $option, $count );

		Api::register( new ApiTestFragment( 'test-a', 'Header set A "1"' ) );
		Api::register( new ApiTestFragment( 'test-b', 'Header set B "1"' ) );

		remove_action( 'update_option_' . $option, $count );
		remove_action( 'update_site_option_' . $option, $count );

		$this->assertSame( 0, $writes );
	}

	/**
	 * Duplicates left in the stash by older versions are collapsed on the next register.
	 *
	 * @return void
	 */
	public function test_early_stash_collapses_existing_duplicates() {
		update_site_option(
			Options::get_option_name( 'early_fragments' ),
			array(
				new ApiTestFragment( 'test-a', 'Header set A "1"' ),
				new ApiTestFragment( 'test-b', 'Header set B "1"' ),
				new ApiTestFragment( 'test-a', 'Header set A "2"' ),
			)
		);

		Api::register( new ApiTestFragment( 'test-c', 'Header set C "1"' ) );

		$stash = array_values( (array) get_site_option( Options::get_option_name( 'early_fragments' ), array() ) );
		$this->assertCount( 3, $stash );
		$this->assertSame( 'test-a', $stash[0]->id() );
		$this->assertSame( 'Header set A "2"', $stash[0]->render( null ) );
		$this->assertSame( 'test-b', $stash[1]->id() );
		$this->assertSame( 'test-c', $stash[2]->id() );
	}

	/**
	 * Without a manager, repeated queue_apply() calls keep the first marker.
	 *
	 * @return void
	 */
	public function test_queue_apply_without_manager_keeps_the_existing_marker() {
		Api::queue_apply( 'first' );
		Api::queue_apply( 'second' );

		$marker = get_site_transient( Options::get_option_name( 'needs_update' ) );
		$this->assertIsArray( $marker );
		$this->assertSame( 'first', $marker['reason'] );
	}
}

// phpcs:disable Generic.Files.OneObjectStructurePerFile.MultipleFound, Squiz.Commenting.FunctionComment.Missing -- small serializable test fixture (anonymous classes cannot be stored in an option)
/**
 * Minimal named Fragment for the stash tests.
 */
class ApiTestFragment implements Fragment {
	/**
	 * Fragment ID.
	 *
	 * @var string
	 */
	private $id;

	/**
	 * Rendered body.
	 *
	 * @var string
	 */
	private $body;
	public function __construct( $id, $body ) {
		$this->id   = $id;
		$this->body = $body;
	}
	public function id() {
		return $this->id;
	}
	public function priority() {
		return 50;
	}
	public function exclusive() {
		return true;
	}
	public function is_enabled( $context ) {
		return true;
	}
	public function render( $context ) {
		return $this->body;
	}
	public function patches( $context ) {
		return array();
	}
}
