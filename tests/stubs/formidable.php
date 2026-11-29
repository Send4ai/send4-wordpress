<?php
/**
 * Hand-written Formidable Forms stubs, for static analysis only.
 *
 * The adapter reads Formidable's tables itself (see the class docblock of
 * Send4_Adapter_Formidable), and names the plugin's classes in one place: the
 * class_exists() pair in is_available(). These declare those two classes, so
 * an adapter that one day calls into them is checked against something.
 *
 * @see https://formidableforms.com/knowledgebase/php-examples/
 * @package Send4
 */

/**
 * Marker class the adapter checks for (Formidable 7.1.1,
 * classes/models/FrmForm.php).
 */
class FrmForm {}

/**
 * Marker class the adapter checks for (classes/models/FrmEntry.php).
 */
class FrmEntry {}
