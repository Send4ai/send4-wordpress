<?php
/**
 * Formidable Forms rows, exactly as frm_forms and frm_fields hold them.
 *
 * Written from Formidable 7.1.1: the columns are FrmMigrate::create_tables(),
 * the values what FrmForm::create() and FrmField::create() store. Three
 * details an adapter written from memory gets wrong, all of them here:
 *
 * - `options` and `field_options` are serialize()d arrays, not JSON.
 * - Strings are stored slashed, the way they arrive in $_POST, and
 *   FrmField::getAll() unslashes them on the way out: "What\'s the job?".
 * - A choice is array( 'label', 'value' ), and which half a submission
 *   carries depends on the field's separate_value option, not on whether a
 *   value was typed: Roof type still holds the values it had before
 *   "Use separate values" was switched off, and posts its labels.
 *
 * Besides the form under test (7) there is everything the list must leave
 * out or keep: the child form Pro keeps for form 7's repeater (8), a
 * template (9), a trashed form (10), and a draft (11), which is listed.
 *
 * @package Send4
 */

$send4_options = static function ( array $options ) {
	return serialize( $options ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.serialize_serialize
};

$send4_choices = static function ( array $choices ) use ( $send4_options ) {
	$stored = array();

	foreach ( $choices as $label => $value ) {
		$stored[] = array(
			'label' => $label,
			'value' => $value,
		);
	}

	return $send4_options( $stored );
};

$send4_field = static function ( $id, $form_id, $order, $type, $name, $options = '', array $field_options = array() ) use ( $send4_options ) {
	return array(
		'id'            => $id,
		'field_key'     => 'fld' . $id,
		'name'          => $name,
		'description'   => '',
		'type'          => $type,
		'default_value' => '',
		'options'       => $options,
		'field_order'   => $order,
		'required'      => 0,
		'field_options' => $send4_options(
			array_merge(
				array(
					'label'   => '',
					'blank'   => '',
					'invalid' => '',
				),
				$field_options
			)
		),
		'form_id'       => $form_id,
	);
};

return array(
	'forms'  => array(
		array(
			'id'             => 7,
			'form_key'       => 'roofquote',
			'name'           => 'Roof quote',
			'description'    => '',
			'parent_form_id' => 0,
			'is_template'    => 0,
			'status'         => 'published',
			'options'        => $send4_options(
				array(
					'submit_value' => 'Send',
					'ajax_submit'  => '1',
				)
			),
		),
		array(
			'id'             => 8,
			'form_key'       => 'roofquote_sections',
			'name'           => 'Roof sections',
			'description'    => '',
			'parent_form_id' => 7,
			'is_template'    => 0,
			'status'         => 'published',
			'options'        => $send4_options( array() ),
		),
		array(
			'id'             => 9,
			'form_key'       => 'contactustemplate',
			'name'           => 'Contact Us',
			'description'    => '',
			'parent_form_id' => 0,
			'is_template'    => 1,
			'status'         => 'published',
			'options'        => $send4_options( array() ),
		),
		array(
			'id'             => 10,
			'form_key'       => 'oldcallback',
			'name'           => 'Old callback form',
			'description'    => '',
			'parent_form_id' => 0,
			'is_template'    => 0,
			'status'         => 'trash',
			'options'        => $send4_options( array( 'trash_time' => 1700000000 ) ),
		),
		array(
			'id'             => 11,
			'form_key'       => 'newsletter',
			'name'           => 'Newsletter',
			'description'    => '',
			'parent_form_id' => 0,
			'is_template'    => 0,
			'status'         => 'draft',
			'options'        => $send4_options( array() ),
		),
	),
	'fields' => array(
		$send4_field( 21, 7, 1, 'name', 'Name', '', array( 'name_layout' => 'first_last' ) ),
		// Format '' is "None": Formidable's default pattern still applies.
		$send4_field( 22, 7, 2, 'phone', 'Phone', '', array( 'format' => '' ) ),
		$send4_field( 23, 7, 3, 'email', 'Email' ),
		// field_order, not id, is the order the builder shows.
		$send4_field( 25, 7, 4, 'text', 'City' ),
		$send4_field( 24, 7, 5, 'textarea', 'What\\\'s the job?' ),
		$send4_field(
			26,
			7,
			6,
			'select',
			'Service',
			$send4_choices(
				array(
					'Installation' => 'install',
					'Repair'       => 'repair',
				)
			),
			array( 'separate_value' => 1 )
		),
		$send4_field(
			27,
			7,
			7,
			'radio',
			'Roof type',
			$send4_choices(
				array(
					'Flat'    => 'flat-roof',
					'Pitched' => 'pitched-roof',
				)
			),
			array( 'separate_value' => 0 )
		),
		$send4_field( 28, 7, 8, 'checkbox', 'Extras', $send4_options( array( 'Gutters', 'Skylight' ) ) ),
		$send4_field( 29, 7, 9, 'address', 'Address', '', array( 'address_type' => 'international' ) ),
		$send4_field( 30, 7, 10, 'html', 'Intro' ),
		$send4_field( 31, 7, 11, 'captcha', 'Captcha' ),
		$send4_field( 32, 7, 12, 'password', 'Password' ),
		$send4_field( 33, 7, 13, 'credit_card', 'Payment' ),
		$send4_field( 34, 7, 14, 'hidden', 'UTM source' ),
		$send4_field( 35, 7, 15, 'gdpr', 'I agree to be contacted' ),
		$send4_field(
			37,
			7,
			16,
			'divider',
			'Roof sections',
			'',
			array(
				'repeat'      => 1,
				'form_select' => 8,
			)
		),
		$send4_field( 40, 8, 1, 'text', 'Section area' ),
		$send4_field( 38, 7, 17, 'end_divider', 'Section Buttons' ),
		$send4_field( 39, 7, 18, 'user_id', 'User ID' ),
		$send4_field( 36, 7, 19, 'submit', 'Submit' ),
		$send4_field( 50, 11, 1, 'email', 'Email' ),
	),
);
