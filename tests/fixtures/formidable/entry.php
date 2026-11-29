<?php
/**
 * The matching entry, as frm_items and frm_item_metas hold it after
 * FrmEntry::create() and before frm_after_create_entry fires.
 *
 * - is_draft 0 is a submitted entry; 1 is a Pro draft and 4 is spam, which
 *   Formidable 7 saves rather than refuses.
 * - Arrays (name, address, checkboxes, the repeater's child ids) are
 *   serialize()d by FrmEntryMeta::add_entry_meta(), which drops empty parts
 *   first: the name has no middle key at all.
 * - Values are stored slashed, as $_POST carried them.
 * - A field_id 0 row is Formidable's own: the duplicate check's unique_id.
 * - Entry 513 is the repeater row Pro saves for form 7's section as an entry
 *   of child form 8, pointing back at 512.
 *
 * @package Send4
 */

$send4_serialize = static function ( array $value ) {
	return serialize( $value ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.serialize_serialize
};

return array(
	'entries' => array(
		array(
			'id'             => 512,
			'item_key'       => 'k3x9ab',
			'name'           => 'Jonas',
			'description'    => $send4_serialize(
				array(
					'browser'  => 'Mozilla/5.0',
					'referrer' => 'https://example.org/quote/',
				)
			),
			'ip'             => '203.0.113.7',
			'form_id'        => 7,
			'post_id'        => 0,
			'user_id'        => 1,
			'parent_item_id' => 0,
			'is_draft'       => 0,
			'updated_by'     => 1,
		),
		array(
			'id'             => 513,
			'item_key'       => 'k3x9ac',
			'name'           => '120 m2',
			'description'    => '',
			'ip'             => '203.0.113.7',
			'form_id'        => 8,
			'post_id'        => 0,
			'user_id'        => 1,
			'parent_item_id' => 512,
			'is_draft'       => 0,
			'updated_by'     => 1,
		),
	),
	'metas'   => array(
		array(
			'item_id'    => 512,
			'field_id'   => 21,
			'meta_value' => $send4_serialize(
				array(
					'first' => 'Jonas',
					'last'  => 'Jonaitis',
				)
			),
		),
		array(
			'item_id'    => 512,
			'field_id'   => 22,
			'meta_value' => '+370 600 12345',
		),
		array(
			'item_id'    => 512,
			'field_id'   => 23,
			'meta_value' => 'j@x.lt',
		),
		array(
			'item_id'    => 512,
			'field_id'   => 24,
			'meta_value' => 'I\\\'d like a quote for a new roof',
		),
		array(
			'item_id'    => 512,
			'field_id'   => 25,
			'meta_value' => 'Vilnius',
		),
		array(
			'item_id'    => 512,
			'field_id'   => 26,
			'meta_value' => 'install',
		),
		array(
			'item_id'    => 512,
			'field_id'   => 27,
			'meta_value' => 'Pitched',
		),
		array(
			'item_id'    => 512,
			'field_id'   => 28,
			'meta_value' => $send4_serialize( array( 'Gutters', 'Skylight' ) ),
		),
		array(
			'item_id'    => 512,
			'field_id'   => 29,
			'meta_value' => $send4_serialize(
				array(
					'line1'   => 'Gedimino pr. 1',
					'city'    => 'Vilnius',
					'zip'     => '01103',
					'country' => 'Lithuania',
				)
			),
		),
		array(
			'item_id'    => 512,
			'field_id'   => 32,
			'meta_value' => 'hunter2-secret',
		),
		array(
			'item_id'    => 512,
			'field_id'   => 33,
			'meta_value' => '4242424242424242',
		),
		array(
			'item_id'    => 512,
			'field_id'   => 34,
			'meta_value' => 'google',
		),
		array(
			'item_id'    => 512,
			'field_id'   => 35,
			'meta_value' => '1',
		),
		array(
			'item_id'    => 512,
			'field_id'   => 37,
			'meta_value' => $send4_serialize( array( 513 ) ),
		),
		array(
			'item_id'    => 512,
			'field_id'   => 39,
			'meta_value' => '1',
		),
		array(
			'item_id'    => 512,
			'field_id'   => 0,
			'meta_value' => $send4_serialize( array( 'unique_id' => 'a1b2c3d4e5' ) ),
		),
		array(
			'item_id'    => 513,
			'field_id'   => 40,
			'meta_value' => '120 m2',
		),
	),
);
