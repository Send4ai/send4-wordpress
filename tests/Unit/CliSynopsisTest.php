<?php
/**
 * WP-CLI reads every `wp send4` command's help without a warning.
 *
 * @package Send4
 */

// Before anything can autoload WP-CLI's own WP_CLI class from vendor/: the
// CLI tests need this recording one, and it steps aside if a WP_CLI exists.
require_once dirname( __DIR__ ) . '/Support/WpCliDouble.php';

/**
 * WP-CLI builds a command's synopsis from its doc comment: every line that a
 * line starting with ": " follows is taken as an argument. A description that
 * runs on to a second ": " line therefore turns its first line into arguments,
 * and WP-CLI prints "invalid synopsis part" for each word, every time the
 * command runs. The command still works, so nothing failed: from 0.2.2 to
 * 0.4.0 `wp send4 connect` printed fourteen of them.
 *
 * This asks WP-CLI's own classes the question its dispatcher asks before it
 * runs a command, so the suite fails where a site owner would see a warning.
 */
class Send4_Cli_Synopsis_Test extends Send4_Test_Case {

	/**
	 * No `wp send4` command has a synopsis part WP-CLI cannot read.
	 *
	 * @return void
	 */
	public function test_every_command_synopsis_parses_without_a_warning() {
		$commands = $this->commands();

		$this->assertNotEmpty( $commands, 'Send4_Cli has commands.' );

		$warnings = array();

		foreach ( $commands as $method ) {
			$subcommand = new WP_CLI\Dispatcher\Subcommand(
				new Send4_Cli_Synopsis_Test_Parent(),
				$method->name,
				new WP_CLI\DocParser( (string) $method->getDocComment() ),
				static function () {}
			);

			$validator = new WP_CLI\SynopsisValidator( $subcommand->get_synopsis() );

			foreach ( $validator->get_unknown() as $token ) {
				$warnings[] = sprintf( 'wp send4 %s: %s', str_replace( '_', '-', $method->name ), $token );
			}
		}

		$this->assertSame(
			array(),
			$warnings,
			'WP-CLI would warn "invalid synopsis part" for these. A description that runs on to another line continues without a leading ": ".'
		);
	}

	/**
	 * The methods WP-CLI registers as `wp send4` subcommands, by its own rule.
	 *
	 * @return ReflectionMethod[]
	 */
	private function commands() {
		$is_command = new ReflectionMethod( WP_CLI\Dispatcher\CommandFactory::class, 'is_good_method' );

		// Needed before PHP 8.1 to call a private method, a no-op after it and deprecated in 8.5.
		if ( PHP_VERSION_ID < 80100 ) {
			$is_command->setAccessible( true );
		}

		$commands = array();

		foreach ( ( new ReflectionClass( 'Send4_Cli' ) )->getMethods() as $method ) {
			if ( 'Send4_Cli' === $method->class && $is_command->invoke( null, $method ) ) {
				$commands[] = $method;
			}
		}

		return $commands;
	}
}

/**
 * The parent command a Subcommand asks for its hook: `wp send4` has none.
 */
class Send4_Cli_Synopsis_Test_Parent {

	/**
	 * When the command runs.
	 *
	 * @return string
	 */
	public function get_hook() {
		return '';
	}
}
