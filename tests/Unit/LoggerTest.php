<?php
/**
 * The activity log under concurrent writes.
 *
 * @package Send4
 */

/**
 * Every delivery writes a line, so two requests write at once whenever two
 * visitors submit together, or a visitor submits during a queue run.
 */
class Send4_Logger_Test extends Send4_Test_Case {

	/**
	 * A line another request wrote between this request's read and its
	 * write used to be erased by it. Now the write loses the swap, reads
	 * again and adds its line on top.
	 *
	 * @return void
	 */
	public function test_a_line_written_in_between_is_not_lost() {
		Send4_Logger::log( 'info', 'First.' );

		$interleaved = false;
		$interleave  = static function ( $query ) use ( &$interleaved ) {
			if ( $interleaved || 0 !== strpos( ltrim( (string) $query ), 'UPDATE' ) || false === strpos( (string) $query, Send4_Logger::OPTION ) ) {
				return $query;
			}

			$interleaved = true;

			// The other request's line lands first.
			Send4_Logger::log( 'warning', 'Meanwhile.' );

			return $query;
		};

		add_filter( 'query', $interleave );
		Send4_Logger::log( 'error', 'Second.' );
		remove_filter( 'query', $interleave );

		$this->assertTrue( $interleaved );
		$this->assertSame(
			array( 'Second.', 'Meanwhile.', 'First.' ),
			wp_list_pluck( Send4_Logger::entries(), 'message' )
		);
	}

	/**
	 * The log keeps its newest LIMIT lines.
	 *
	 * @return void
	 */
	public function test_it_keeps_the_newest_lines() {
		for ( $i = 0; $i < Send4_Logger::LIMIT + 5; $i++ ) {
			Send4_Logger::log( 'info', 'Line ' . $i . '.' );
		}

		$entries = Send4_Logger::entries();

		$this->assertCount( Send4_Logger::LIMIT, $entries );
		$this->assertSame( 'Line ' . ( Send4_Logger::LIMIT + 4 ) . '.', $entries[0]['message'] );
	}

	/**
	 * The first line creates the option, not autoloaded: nothing reads the
	 * log outside the Send4 screens.
	 *
	 * @return void
	 */
	public function test_the_first_line_creates_an_option_that_is_not_autoloaded() {
		global $wpdb;

		Send4_Logger::clear();
		Send4_Logger::log( 'info', 'Hello.' );

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$autoload = $wpdb->get_var( $wpdb->prepare( "SELECT autoload FROM {$wpdb->options} WHERE option_name = %s", Send4_Logger::OPTION ) );

		$this->assertContains( $autoload, array( 'no', 'off' ) );
		$this->assertSame( 'Hello.', Send4_Logger::entries()[0]['message'] );
	}
}
