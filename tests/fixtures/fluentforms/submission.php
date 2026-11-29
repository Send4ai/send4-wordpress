<?php
/**
 * What fluentform/submission_inserted receives for tests/fixtures/fluentforms/form.php.
 *
 * `form_data` is SubmissionHandlerService's $formData: the posted values after
 * fluentFormSanitizer(), keyed by input name, intersected with the form's
 * inputs plus Helper::getWhiteListedFields() — which is why the nonce, the
 * referrer, the embedding post id and the captcha token are all still in it.
 * Pick-lists carry the chosen option VALUES; composites carry their parts.
 *
 * @package Send4
 */

return array(
	'insert_id' => 8171,
	'form_data' => array(
		'__fluent_form_embded_post_id' => '12',
		'_fluentform_5_fluentformnonce' => 'a1b2c3d4e5',
		'_wp_http_referer'             => '/roof-quote/',
		'names'                        => array(
			'first_name'  => 'Jonas',
			'middle_name' => '',
			'last_name'   => 'Jonaitis',
		),
		'email'                        => 'j@x.lt',
		'phone'                        => '+370 (600) 12-345',
		'city'                         => 'Vilnius',
		'service'                      => 'install',
		'topics'                       => array( 'roof', 'gutters' ),
		'contact_by'                   => 'sms',
		'description'                  => 'I want a quote for a new roof',
		'address_1'                    => array(
			'address_line_1' => 'Gedimino pr. 1',
			'address_line_2' => '',
			'city'           => 'Vilnius',
			'zip'            => '01103',
			'country'        => 'LT',
			'latitude'       => '54.6872',
		),
		'password'                     => 'hunter2',
		'payment_input'                => '49',
		'terms-n-condition'            => 'on',
		'g-recaptcha-response'         => '03AFcWeA6-token',
	),
);
