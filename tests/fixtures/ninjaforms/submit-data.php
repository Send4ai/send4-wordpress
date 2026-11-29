<?php
/**
 * Ninja Forms: what the ninja_forms_submit_data filter receives, before any
 * field is processed, for tests/fixtures/ninjaforms/form.php.
 *
 * This is the browser's own JSON (controllers/submit.js builds
 * `{ id, fields: { [id]: { id, value } }, settings, extra }`), decoded, with
 * each field's `key` added by NF_AJAX_Controllers_Submission::submit(). A
 * second copy of the form on the page posts `id` as `3_1`; Ninja Forms strips
 * the suffix from the field ids before this filter, but not from `id`.
 *
 * @package Send4
 */

return array(
	'id'       => '3',
	'fields'   => array(
		21 => array(
			'id'    => 21,
			'value' => '',
			'key'   => 'html_1700000000001',
		),
		11 => array(
			'id'    => 11,
			'value' => 'Jonas',
			'key'   => 'firstname',
		),
		12 => array(
			'id'    => 12,
			'value' => 'Jonaitis',
			'key'   => 'lastname',
		),
		14 => array(
			'id'    => 14,
			'value' => 'j@x.lt',
			'key'   => 'email',
		),
		13 => array(
			'id'    => 13,
			'value' => '+370 600 12345',
			'key'   => 'phone',
		),
		25 => array(
			'id'    => 25,
			'value' => 'Vilnius',
			'key'   => 'city',
		),
		24 => array(
			'id'    => 24,
			'value' => '',
			'key'   => 'submit',
		),
	),
	'settings' => array(
		'title'           => 'Roof quote',
		'is_preview'      => false,
		'decimal_point'   => '.',
		'thousands_sep'   => ',',
		'formContentData' => array( 'firstname', 'lastname', 'phone', 'email', 'city', 'submit' ),
	),
	'extra'    => array(),
);
