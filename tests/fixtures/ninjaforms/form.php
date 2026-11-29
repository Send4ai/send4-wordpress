<?php
/**
 * A Ninja Forms form as the builder's Publish stores it: the array
 * NF_AJAX_Controllers_Form::save() serializes into nf3_upgrades.cache, and
 * whose fields it writes to nf3_fields and nf3_field_meta.
 *
 * Built from Ninja Forms 3.16.2's own templates (includes/Templates/*.nff).
 * The details an adapter written from memory gets wrong:
 *
 * - Field ids are unique across the site, not per form, and are the keys of
 *   a submission's `fields`. `key` is the builder's editable "Field Key".
 * - `type` is the field's name in the builder (`firstname`, `listselect`),
 *   and `order` is a string.
 * - The fields are listed in the order the builder sent them, which is not
 *   always `order`: here Email comes before Phone.
 * - A list option has a label and a value, and the value is what is posted.
 * - A label may carry basic formatting.
 *
 * @package Send4
 */

/**
 * The settings every field in a Ninja Forms export carries.
 *
 * @param array $settings Field-specific settings.
 * @return array
 */
$send4_nf_field = static function ( array $settings ) {
	return array_merge(
		array(
			'objectType'      => 'Field',
			'objectDomain'    => 'fields',
			'editActive'      => '',
			'label_pos'       => 'above',
			'required'        => '',
			'default'         => '',
			'placeholder'     => '',
			'container_class' => '',
			'element_class'   => '',
			'admin_label'     => '',
			'help_text'       => '',
			'desc_text'       => '',
		),
		$settings
	);
};

/**
 * A list option as the builder stores it.
 *
 * @param string $label Label.
 * @param string $value Value.
 * @param int    $order Position.
 * @return array
 */
$send4_nf_option = static function ( $label, $value, $order ) {
	return array(
		'label'    => $label,
		'value'    => $value,
		'calc'     => '',
		'selected' => '0',
		'order'    => (string) $order,
	);
};

return array(
	'id'       => 3,
	'settings' => array(
		'title'          => 'Roof quote',
		'key'            => '',
		'objectType'     => 'Form Setting',
		'editActive'     => '',
		'show_title'     => '1',
		'clear_complete' => '1',
		'hide_complete'  => '1',
		'currency'       => 'usd',
		'logged_in'      => '',
	),
	'fields'   => array(
		array(
			'id'       => 21,
			'settings' => $send4_nf_field(
				array(
					'type'    => 'html',
					'label'   => 'Intro',
					'key'     => 'html_1700000000001',
					'default' => '<p>Tell us about your roof.</p>',
					'order'   => '0',
				)
			),
		),
		array(
			'id'       => 11,
			'settings' => $send4_nf_field(
				array(
					'type'                    => 'firstname',
					'label'                   => 'First Name',
					'key'                     => 'firstname',
					'required'                => '1',
					'custom_name_attribute'   => 'fname',
					'personally_identifiable' => '1',
					'order'                   => '1',
				)
			),
		),
		array(
			'id'       => 12,
			'settings' => $send4_nf_field(
				array(
					'type'                    => 'lastname',
					'label'                   => 'Last Name',
					'key'                     => 'lastname',
					'custom_name_attribute'   => 'lname',
					'personally_identifiable' => '1',
					'order'                   => '2',
				)
			),
		),
		array(
			'id'       => 14,
			'settings' => $send4_nf_field(
				array(
					'type'                    => 'email',
					'label'                   => 'Email',
					'key'                     => 'email',
					'required'                => '1',
					'custom_name_attribute'   => 'email',
					'personally_identifiable' => '1',
					'order'                   => '4',
				)
			),
		),
		array(
			'id'       => 13,
			'settings' => $send4_nf_field(
				array(
					'type'                    => 'phone',
					'label'                   => 'Phone',
					'key'                     => 'phone',
					'custom_name_attribute'   => 'phone',
					'personally_identifiable' => '1',
					'mask'                    => '',
					'custom_mask'             => '',
					'order'                   => '3',
				)
			),
		),
		array(
			'id'       => 15,
			'settings' => $send4_nf_field(
				array(
					'type'    => 'listselect',
					'label'   => 'Service',
					'key'     => 'service',
					'options' => array(
						$send4_nf_option( 'Installation', 'install', 0 ),
						$send4_nf_option( 'Repair', 'repair', 1 ),
						$send4_nf_option( 'Free quote', 'free-quote', 2 ),
					),
					'order'   => '5',
				)
			),
		),
		array(
			'id'       => 16,
			'settings' => $send4_nf_field(
				array(
					'type'    => 'listcheckbox',
					'label'   => 'Roof type',
					'key'     => 'roof_type',
					'options' => array(
						$send4_nf_option( 'Flat', 'flat', 0 ),
						$send4_nf_option( 'Pitched', 'pitched', 1 ),
						$send4_nf_option( 'Metal', 'metal', 2 ),
					),
					'order'   => '6',
				)
			),
		),
		array(
			'id'       => 17,
			'settings' => $send4_nf_field(
				array(
					'type'  => 'textarea',
					'label' => 'What do you need?',
					'key'   => 'what_do_you_need',
					'order' => '7',
				)
			),
		),
		array(
			'id'       => 25,
			'settings' => $send4_nf_field(
				array(
					'type'        => 'textbox',
					'label'       => '<strong>City</strong>',
					'key'         => 'city',
					'mask'        => '',
					'custom_mask' => '',
					'order'       => '8',
				)
			),
		),
		array(
			'id'       => 18,
			'settings' => $send4_nf_field(
				array(
					'type'                   => 'checkbox',
					'label'                  => 'Send me offers',
					'key'                    => 'offers',
					'checkbox_default_value' => 'unchecked',
					'checked_value'          => 'Checked',
					'unchecked_value'        => 'Unchecked',
					'order'                  => '9',
				)
			),
		),
		array(
			'id'       => 19,
			'settings' => $send4_nf_field(
				array(
					'type'    => 'hidden',
					'label'   => 'Source',
					'key'     => 'source',
					'default' => '{querystring:utm_source}',
					'order'   => '10',
				)
			),
		),
		array(
			'id'       => 20,
			'settings' => $send4_nf_field(
				array(
					'type'  => 'password',
					'label' => 'Account password',
					'key'   => 'password',
					'order' => '11',
				)
			),
		),
		array(
			'id'       => 22,
			'settings' => $send4_nf_field(
				array(
					'type'  => 'creditcardnumber',
					'label' => 'Card number',
					'key'   => 'card_number',
					'order' => '12',
				)
			),
		),
		array(
			'id'       => 23,
			'settings' => $send4_nf_field(
				array(
					'type'  => 'recaptcha',
					'label' => 'Are you human?',
					'key'   => 'recaptcha',
					'order' => '13',
				)
			),
		),
		array(
			'id'       => 24,
			'settings' => $send4_nf_field(
				array(
					'type'             => 'submit',
					'label'            => 'Send',
					'key'              => 'submit',
					'processing_label' => 'Processing',
					'order'            => '14',
				)
			),
		),
	),
	'actions'  => array(
		array(
			'id'       => 1,
			'settings' => array(
				'type'               => 'save',
				'label'              => 'Store Submission',
				'active'             => '1',
				'fields-save-toggle' => 'save_all',
				'objectType'         => 'Action',
				'objectDomain'       => 'actions',
			),
		),
		array(
			'id'       => 2,
			'settings' => array(
				'type'         => 'email',
				'label'        => 'Admin Email',
				'active'       => '1',
				'to'           => '{system:admin_email}',
				'subject'      => 'Ninja Forms Submission',
				'message'      => '{field:all_fields}',
				'objectType'   => 'Action',
				'objectDomain' => 'actions',
			),
		),
	),
);
