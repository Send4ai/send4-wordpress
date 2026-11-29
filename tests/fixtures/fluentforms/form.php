<?php
/**
 * A Fluent Forms form, as a row of {prefix}fluentform_forms.
 *
 * Built from the element shapes in Fluent Forms 6.2.17
 * (app/Services/FormBuilder/DefaultElements.php), abridged to the keys the
 * adapter or a reader of this file needs. `form_fields` is stored as JSON
 * text, exactly as the table holds it, and is what both
 * fluentform/submission_inserted and fluentform/validation_errors receive on
 * the form model.
 *
 * What it covers, because an adapter written from memory gets each one wrong:
 *
 * - The id of a field is its input `name`, not its position or uniqElKey.
 * - Name and address are composites: one `name` (`names`, `address_1`) whose
 *   parts sit under `fields`, and which submit as one array.
 * - Fields inside a container live in `columns[].fields`.
 * - The captcha has a name, and its token is in the submitted data.
 * - Pick-list choices carry a label AND a value, and the value is what posts.
 * - The phone field is the Pro element `phone`. On a free site the same
 *   number usually lives in a Simple Text field (`input_text`).
 *
 * @package Send4
 */

$send4_choices = static function ( array $pairs ) {
	$choices = array();

	foreach ( $pairs as $value => $label ) {
		$choices[] = array(
			'label'      => $label,
			'value'      => (string) $value,
			'calc_value' => '',
		);
	}

	return $choices;
};

$send4_fields = array(
	array(
		'index'      => 0,
		'element'    => 'input_name',
		'attributes' => array(
			'name'      => 'names',
			'data-type' => 'name-element',
		),
		'settings'   => array(
			'admin_field_label'  => 'Name',
			'conditional_logics' => array(),
		),
		'fields'     => array(
			'first_name'  => array(
				'element'    => 'input_text',
				'attributes' => array(
					'type' => 'text',
					'name' => 'first_name',
				),
				'settings'   => array(
					'label'   => 'First Name',
					'visible' => true,
				),
			),
			'middle_name' => array(
				'element'    => 'input_text',
				'attributes' => array(
					'type' => 'text',
					'name' => 'middle_name',
				),
				'settings'   => array(
					'label'   => 'Middle Name',
					'visible' => false,
				),
			),
			'last_name'   => array(
				'element'    => 'input_text',
				'attributes' => array(
					'type' => 'text',
					'name' => 'last_name',
				),
				'settings'   => array(
					'label'   => 'Last Name',
					'visible' => true,
				),
			),
		),
		'uniqElKey'  => 'el_1700000000001',
	),
	array(
		'index'      => 1,
		'element'    => 'input_email',
		'attributes' => array(
			'type' => 'email',
			'name' => 'email',
		),
		'settings'   => array(
			'label'             => 'Email',
			'admin_field_label' => '',
		),
		'uniqElKey'  => 'el_1700000000002',
	),
	array(
		'index'      => 2,
		'element'    => 'phone',
		'attributes' => array(
			'type' => 'tel',
			'name' => 'phone',
		),
		'settings'   => array(
			'label'               => 'Phone',
			'auto_select_country' => 'no',
			'default_country'     => '',
			'validation_rules'    => array(
				'required'           => array(
					'value'   => true,
					'message' => 'This field is required',
				),
				// Off: Pro then draws no picker of its own, and leaves the
				// number as typed.
				'valid_phone_number' => array(
					'value'   => false,
					'message' => 'Phone number is not valid',
				),
			),
		),
		'uniqElKey'  => 'el_1700000000003',
	),
	array(
		'index'      => 3,
		'element'    => 'section_break',
		'attributes' => array( 'class' => '' ),
		'settings'   => array(
			'label'       => 'About the job',
			'description' => '',
		),
		'uniqElKey'  => 'el_1700000000004',
	),
	array(
		'index'      => 4,
		'element'    => 'container',
		'attributes' => array(),
		'columns'    => array(
			array(
				'width'  => 50,
				'fields' => array(
					array(
						'index'      => 5,
						'element'    => 'input_text',
						'attributes' => array(
							'type' => 'text',
							'name' => 'city',
						),
						'settings'   => array( 'label' => 'City' ),
						'uniqElKey'  => 'el_1700000000005',
					),
				),
			),
			array(
				'width'  => 50,
				'fields' => array(
					array(
						'index'      => 6,
						'element'    => 'select',
						'attributes' => array(
							'name'  => 'service',
							'value' => '',
						),
						'settings'   => array(
							'label'            => 'Service',
							'placeholder'      => '- Select -',
							'advanced_options' => $send4_choices(
								array(
									'install' => 'Installation',
									'repair'  => 'Repair',
									'0'       => 'Not sure',
								)
							),
						),
						'uniqElKey'  => 'el_1700000000006',
					),
				),
			),
		),
		'uniqElKey'  => 'el_1700000000007',
	),
	array(
		'index'      => 7,
		'element'    => 'input_checkbox',
		'attributes' => array(
			'type'  => 'checkbox',
			'name'  => 'topics',
			'value' => array(),
		),
		'settings'   => array(
			'label'            => 'What needs doing?',
			'advanced_options' => $send4_choices(
				array(
					'roof'    => 'Roof',
					'gutters' => 'Gutters',
				)
			),
		),
		'uniqElKey'  => 'el_1700000000008',
	),
	array(
		'index'      => 8,
		'element'    => 'input_radio',
		'attributes' => array(
			'type'  => 'radio',
			'name'  => 'contact_by',
			'value' => '',
		),
		'settings'   => array(
			'label'            => 'Contact me by',
			'advanced_options' => $send4_choices(
				array(
					'sms'   => 'Text message',
					'email' => 'Email',
				)
			),
		),
		'uniqElKey'  => 'el_1700000000009',
	),
	array(
		'index'      => 9,
		'element'    => 'textarea',
		'attributes' => array(
			'name' => 'description',
			'rows' => 4,
		),
		'settings'   => array( 'label' => 'What do you need?' ),
		'uniqElKey'  => 'el_1700000000010',
	),
	array(
		'index'      => 10,
		'element'    => 'address',
		'attributes' => array(
			'name'      => 'address_1',
			'data-type' => 'address-element',
		),
		'settings'   => array(
			'label'             => 'Address',
			'admin_field_label' => 'Address',
		),
		'fields'     => array(
			'address_line_1' => array(
				'element'    => 'input_text',
				'attributes' => array( 'name' => 'address_line_1' ),
				'settings'   => array( 'label' => 'Address Line 1' ),
			),
			'address_line_2' => array(
				'element'    => 'input_text',
				'attributes' => array( 'name' => 'address_line_2' ),
				'settings'   => array( 'label' => 'Address Line 2' ),
			),
			'city'           => array(
				'element'    => 'input_text',
				'attributes' => array( 'name' => 'city' ),
				'settings'   => array( 'label' => 'City' ),
			),
			'zip'            => array(
				'element'    => 'input_text',
				'attributes' => array( 'name' => 'zip' ),
				'settings'   => array( 'label' => 'Zip Code' ),
			),
			'country'        => array(
				'element'    => 'select_country',
				'attributes' => array( 'name' => 'country' ),
				'settings'   => array( 'label' => 'Country' ),
			),
			// Added by Fluent Forms Pro for its map lookup.
			'latitude'       => array(
				'element'    => 'input_hidden',
				'attributes' => array(
					'type' => 'hidden',
					'name' => 'latitude',
				),
				'settings'   => array(
					'label'   => 'Latitude',
					'visible' => false,
				),
			),
		),
		'uniqElKey'  => 'el_1700000000011',
	),
	array(
		'index'      => 11,
		'element'    => 'input_password',
		'attributes' => array(
			'type' => 'password',
			'name' => 'password',
		),
		'settings'   => array( 'label' => 'Choose a password' ),
		'uniqElKey'  => 'el_1700000000012',
	),
	array(
		'index'      => 12,
		'element'    => 'multi_payment_component',
		'attributes' => array(
			'type' => 'single',
			'name' => 'payment_input',
		),
		'settings'   => array(
			'label'           => 'Inspection fee',
			'pricing_options' => array(
				array(
					'label' => 'Inspection',
					'value' => '49',
				),
			),
		),
		'uniqElKey'  => 'el_1700000000013',
	),
	array(
		'index'      => 13,
		'element'    => 'custom_html',
		'attributes' => array(),
		'settings'   => array( 'html_codes' => '<p>We answer within the hour.</p>' ),
		'uniqElKey'  => 'el_1700000000014',
	),
	array(
		'index'      => 14,
		'element'    => 'terms_and_condition',
		'attributes' => array(
			'type' => 'checkbox',
			'name' => 'terms-n-condition',
		),
		'settings'   => array(
			'admin_field_label' => 'Terms and Conditions',
			'tnc_html'          => 'I have read and agree to the <a href="#">Terms</a>',
		),
		'uniqElKey'  => 'el_1700000000015',
	),
	array(
		'index'      => 15,
		'element'    => 'recaptcha',
		'attributes' => array( 'name' => 'g-recaptcha-response' ),
		'settings'   => array( 'label' => '' ),
		'uniqElKey'  => 'el_1700000000016',
	),
);

return array(
	'id'          => 5,
	'title'       => 'Roof quote',
	'status'      => 'published',
	'type'        => 'form',
	'form_fields' => (string) wp_json_encode(
		array(
			'fields'       => $send4_fields,
			'submitButton' => array(
				'uniqElKey'  => 'el_1700000000099',
				'element'    => 'button',
				'attributes' => array(
					'type'  => 'submit',
					'class' => '',
				),
				'settings'   => array(
					'button_style' => 'default',
					'button_size'  => 'md',
					'btn_text'     => 'Get my quote',
				),
			),
		)
	),
);
