<?php
/**
 * Ninja Forms: what ninja_forms_after_submission receives, for a visitor who
 * filled in tests/fixtures/ninjaforms/form.php.
 *
 * Built the way NF_AJAX_Controllers_Submission::process() builds $this->_data
 * in 3.16.2: each field is the form's own copy of it with the submitted
 * `value` added, its settings then flattened onto it beside `id`, `settings`
 * and `value` (`array_merge( $field, $field['settings'] )`). The Save action
 * adds the stored submission's id under actions.save.sub_id.
 *
 * Every secret the form collects is filled in, so a test can prove none of
 * them leaves the site.
 *
 * @package Send4
 */

$send4_nf_form   = require __DIR__ . '/form.php';
$send4_nf_values = array(
	21 => '',
	11 => 'Jonas',
	12 => 'Jonaitis',
	14 => 'j@x.lt',
	13 => '+370 600 12345',
	15 => 'install',
	16 => array( 'flat', 'metal' ),
	17 => 'I want a quote for a new roof',
	25 => 'Vilnius',
	18 => 1,
	19 => 'google-ads',
	20 => 'hunter2-NEVER-SENT',
	22 => '4242424242424242',
	23 => '03AGdBq2-NEVER-SENT',
	24 => '',
);

$send4_nf_fields = array();
$send4_nf_by_key = array();

foreach ( $send4_nf_form['fields'] as $send4_nf_field ) {
	$send4_nf_id       = $send4_nf_field['id'];
	$send4_nf_settings = $send4_nf_field['settings'];

	$send4_nf_settings['parent_id'] = $send4_nf_form['id'];
	$send4_nf_settings['value']     = $send4_nf_values[ $send4_nf_id ];
	$send4_nf_settings['id']        = $send4_nf_id;

	$send4_nf_flat = array_merge(
		array(
			'id'       => $send4_nf_id,
			'settings' => $send4_nf_settings,
			'value'    => $send4_nf_values[ $send4_nf_id ],
		),
		$send4_nf_settings
	);

	$send4_nf_fields[ $send4_nf_id ]                = $send4_nf_flat;
	$send4_nf_by_key[ $send4_nf_settings['key'] ] = $send4_nf_flat;
}

return array(
	'form_id'           => $send4_nf_form['id'],
	'settings'          => array_merge( $send4_nf_form['settings'], array( 'is_preview' => false ) ),
	'extra'             => array(),
	'fields'            => $send4_nf_fields,
	'fields_by_key'     => $send4_nf_by_key,
	'processed_actions' => array( 1, 2 ),
	'actions'           => array(
		'save'  => array(
			'hidden' => array( 'html', 'password', 'creditcardnumber', 'recaptcha', 'submit' ),
			'sub_id' => 845,
		),
		'email' => array( 'sent' => true ),
	),
);
