<?php
/**
 * The listing's video is where WordPress.org will embed it.
 *
 * @package Send4
 */

/**
 * WordPress.org shows a video in a plugin's Description when its link stands
 * alone: WordPress turns a YouTube link that is a paragraph by itself into
 * the player, and the plugin directory allows that for YouTube, Vimeo and a
 * few more (oembed_whitelist() in its class-plugin-directory.php). Elementor's
 * and WP SMS's readmes do exactly this.
 *
 * Anything else on the line and it stays text. Written as a Markdown link it
 * becomes a link, and with a sentence above or below it, with no empty line
 * between, it is one paragraph with a line break in it. Either way the listing
 * shows an address where the video should be, and nothing fails.
 */
class Send4_Readme_Video_Test extends Send4_Test_Case {

	/**
	 * One YouTube link in the Description, a paragraph of its own.
	 *
	 * @return void
	 */
	public function test_the_video_link_is_a_paragraph_of_its_own_in_the_description() {
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents
		$readme = (string) file_get_contents( dirname( __DIR__, 2 ) . '/readme.txt' );

		$this->assertSame( 1, preg_match( '/^== Description ==$(.*?)^== /ms', $readme, $section ), 'readme.txt has a Description.' );

		$lines = explode( "\n", $section[1] );
		$found = array();

		foreach ( $lines as $index => $line ) {
			if ( false !== strpos( $line, 'youtube.com/watch' ) || false !== strpos( $line, 'youtu.be/' ) ) {
				$found[] = $index;
			}
		}

		$this->assertCount( 1, $found, 'The Description names the video once.' );

		$index = $found[0];

		$this->assertMatchesRegularExpression(
			'#^https://www\.youtube\.com/watch\?v=[A-Za-z0-9_-]{11}$#',
			$lines[ $index ],
			'The link is all there is on its line: no words, no Markdown, no spaces.'
		);
		$this->assertSame( '', trim( $lines[ $index - 1 ] ), 'An empty line above it.' );
		$this->assertSame( '', trim( $lines[ $index + 1 ] ), 'An empty line below it.' );
	}
}
