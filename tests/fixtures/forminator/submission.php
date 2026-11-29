<?php
/**
 * The processed fields Forminator hands forminator_custom_form_submit_before_set_fields,
 * for one submission of tests/fixtures/forminator/form.php.
 *
 * Built the way Forminator_CForm_Front_Action builds self::$info['field_data_array']
 * (library/modules/custom-forms/front/front-action.php, Forminator 1.58.6):
 *
 * - check_fields_visibility() runs first and appends each calculation's
 *   result as a bare array( name, value ), so it comes before every field.
 * - set_field_data() then appends each field in form order, skipping the
 *   ones it never stores (stripe, paypal, calculation, group) and any that
 *   are empty: array( name, value, field_type, key, field_array,
 *   form_field_obj ). `form_field_obj` is the field's handler object; the
 *   adapter never reads it, so it is left out here.
 * - maybe_handle_custom_option() appends an "Other" choice's text as
 *   `custom-<id>` just before its field.
 * - A composite field's value is an array keyed by part, in the order of
 *   Forminator_Form_Entry_Model::field_suffix(): a date's year comes before
 *   its day and month.
 * - A repeater's extra row is `<id>-2`, carrying a copy of the definition.
 * - An upload's value gains `file` once process_uploads() has moved it,
 *   with the file's server path beside its URL.
 * - handle_stripe() appends the charge; filter_field_data_array() appends the
 *   visitor's IP.
 *
 * remove_password() has already taken the password out by the time the hook
 * fires, so it is not here. The tests that need one add it.
 *
 * @package Send4
 */

$send4_form        = require __DIR__ . '/form.php';
$send4_definitions = array();

foreach ( $send4_form['meta']['fields'] as $send4_index => $send4_field ) {
	$send4_definitions[ $send4_field['element_id'] ] = array( $send4_index, $send4_field );
}

$send4_field = static function ( $name, $value, $definition_id = null ) use ( $send4_definitions ) {
	list( $index, $definition ) = $send4_definitions[ null === $definition_id ? $name : $definition_id ];

	if ( null !== $definition_id ) {
		$definition['element_id']  = $name;
		$definition['original_id'] = $definition_id . '-1';
	}

	return array(
		'name'        => $name,
		'value'       => $value,
		'field_type'  => $definition['type'],
		'key'         => $index,
		'field_array' => $definition,
	);
};

return array(
	array(
		'name'  => 'calculation-1',
		'value' => 1250.5,
	),
	$send4_field(
		'name-1',
		array(
			'first-name' => 'Jonas',
			'last-name'  => 'Jonaitis',
		)
	),
	$send4_field( 'email-1', 'j@x.lt' ),
	$send4_field( 'phone-1', '+37060012345' ),
	$send4_field( 'textarea-1', 'I want a quote for a new roof' ),
	$send4_field(
		'address-1',
		array(
			'street_address' => 'Gedimino pr. 1',
			'city'           => 'Vilnius',
			'zip'            => '01103',
			'country'        => 'Lithuania',
		)
	),
	$send4_field( 'select-1', 'repair' ),
	array(
		'name'  => 'custom-radio-1',
		'value' => 'WhatsApp',
	),
	$send4_field( 'radio-1', 'custom_option' ),
	// "Gutters" has no value, so the browser posted its label.
	$send4_field( 'checkbox-1', array( 'roof', 'Gutters' ) ),
	$send4_field(
		'upload-1',
		array(
			'file' => array(
				'success'   => true,
				'file_url'  => 'https://example.org/wp-content/uploads/forminator/12_3f1a/roof.jpg',
				'file_path' => '/var/www/html/wp-content/uploads/forminator/12_3f1a/roof.jpg',
			),
		)
	),
	$send4_field(
		'date-1',
		array(
			'year'  => '2026',
			'day'   => '5',
			'month' => '12',
		)
	),
	$send4_field(
		'time-1',
		array(
			'hours'   => '9',
			'minutes' => '30',
			'ampm'    => 'am',
		)
	),
	$send4_field( 'text-1', '120x80' ),
	$send4_field( 'text-1-2', '60x40', 'text-1' ),
	$send4_field( 'consent-1', 'checked' ),
	$send4_field( 'hidden-1', 'google' ),
	array(
		'name'  => 'stripe-ocs-1',
		'value' => array(
			'mode'           => 'live',
			'product_name'   => 'Deposit',
			'payment_type'   => 'One Time',
			'amount'         => '50.00',
			'currency'       => 'EUR',
			'transaction_id' => 'pi_3Q0example',
			'status'         => 'succeeded',
		),
	),
	array(
		'name'  => '_forminator_user_ip',
		'value' => '203.0.113.7',
	),
);
