<?php
/**
 * A form field whose id is "0".
 *
 * @package Send4
 */

/**
 * WPForms numbers a form's fields from 0, so the first field of a form built
 * from a blank canvas can carry the id "0". PHP calls that string empty, and
 * anything that asks "is a field mapped?" with empty() or a bare array_filter()
 * answers no for it.
 */
class Send4_Field_Id_Zero_Test extends Send4_Test_Case {

	/**
	 * The form's key.
	 *
	 * @var string
	 */
	private $form_key;

	/**
	 * A WPForms form whose phone field is field 0.
	 *
	 * @return void
	 */
	public function set_up() {
		parent::set_up();

		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );

		$post_id = self::factory()->post->create(
			array(
				'post_type'   => 'wpforms',
				'post_status' => 'publish',
			)
		);

		wp_update_post(
			array(
				'ID'           => $post_id,
				'post_content' => wpforms_encode(
					array(
						'id'       => (string) $post_id,
						'fields'   => array(
							'0' => array(
								'id'    => '0',
								'type'  => 'text',
								'label' => 'Mobile number',
							),
							'1' => array(
								'id'    => '1',
								'type'  => 'email',
								'label' => 'Email address',
							),
							'2' => array(
								'id'    => '2',
								'type'  => 'textarea',
								'label' => 'What do you need',
							),
						),
						'settings' => array( 'form_title' => 'Roof quote' ),
					)
				),
			)
		);

		$this->form_key = 'wpforms:' . $post_id;

		$this->http->fallback(
			Send4_Http_Recorder::response(
				200,
				array(
					'access_token' => 't',
					'expires_in'   => 3600,
				)
			)
		);
	}

	/**
	 * Leave no request behind.
	 *
	 * @return void
	 */
	public function tear_down() {
		unset( $_GET['form'] );

		parent::tear_down();
	}

	/**
	 * The mapping screen lists under "Everything else" the fields that travel
	 * as context. Field 0, mapped as the phone, is sent as the lead's phone
	 * and is not one of them.
	 *
	 * @return void
	 */
	public function test_the_mapping_screen_does_not_list_it_as_unmapped() {
		$this->enableForm(
			$this->form_key,
			array(
				'phone' => '0',
				'email' => '1',
			)
		);

		$_GET['form'] = $this->form_key;

		Send4_Adapters::forget_forms();

		ob_start();

		try {
			( new Send4_Admin() )->render_forms();
		} finally {
			$html = (string) ob_get_clean();
		}

		$this->assertSame( 1, preg_match( '#<ul class="send4-passthrough">(.*?)</ul>#s', $html, $list ), 'The screen lists the other fields.' );

		$this->assertStringContainsString( 'What do you need', $list[1] );
		$this->assertStringNotContainsString( 'Mobile number', $list[1], 'Field 0 is the mapped phone field.' );
		$this->assertStringNotContainsString( 'Email address', $list[1] );
	}
}
