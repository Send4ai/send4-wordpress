<?php
/**
 * What the phone picker's script accepts as its configuration.
 *
 * @package Send4
 */

/**
 * The script imports the file its configuration names, so what counts as the
 * configuration is a security boundary, not a detail.
 *
 * The server prints it as a script element in the footer. Looked up by id
 * alone, the first element with that id won, and a post's content comes before
 * the footer: an Author, who may not write scripts, published a post with
 * <pre id="send4-phone-config"> holding a configuration of their own beside a
 * form shortcode, and every visitor's browser imported the file it named.
 *
 * The suite has no browser, so this holds the two halves the fix rests on:
 * the script asks for a script element, and WordPress leaves no script
 * element in what such an author writes.
 */
class Send4_Phone_Config_Block_Test extends Send4_Test_Case {

	/**
	 * The script's source.
	 *
	 * @return string
	 */
	private function script(): string {
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents
		return (string) file_get_contents( dirname( __DIR__, 2 ) . '/public/js/phone-field.js' );
	}

	/**
	 * The configuration is read from a script element, never from whichever
	 * element carries the id.
	 *
	 * @return void
	 */
	public function test_the_configuration_is_read_from_a_script_element_only() {
		$script = $this->script();

		$this->assertStringContainsString( "var CONFIG_ID      = '" . Send4_Phone_Field::CONFIG_ID . "';", $script, 'The script and the server agree on the id.' );
		$this->assertStringContainsString( "document.querySelector( 'script#' + CONFIG_ID )", $script );
		$this->assertStringNotContainsString( 'getElementById( CONFIG_ID )', $script, 'By id alone, an element in the page content is read first.' );
	}

	/**
	 * What an author without unfiltered_html can save holds no script element,
	 * whatever id and type they give it, while the stand-in the attack used
	 * survives untouched: that one has to be refused by the script.
	 *
	 * @return void
	 */
	public function test_an_author_cannot_write_the_element_the_script_reads() {
		$id = Send4_Phone_Field::CONFIG_ID;

		$script = wp_kses_post( '<script type="application/json" id="' . $id . '">{"utilsUrl":"https://example.com/x.js"}</script>' );

		$this->assertStringNotContainsString( '<script', $script );

		$stand_in = '<pre id="' . $id . '">{"utilsUrl":"https://example.com/x.js"}</pre>';

		$this->assertSame( $stand_in, wp_kses_post( $stand_in ), 'An element with the same id is ordinary post content.' );
	}
}
