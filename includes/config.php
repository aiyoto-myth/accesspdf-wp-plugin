<?php
/**
 * Configuration for AccessPDF Media Library Auditor (v1.0.2).
 * 100% free, open-source GPLv2+, zero external API calls.
 *
 * @package AccessPDF_Auditor
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Return plugin configuration array.
 *
 * @return array
 */
function accesspdf_get_config() {
	return array(
		'product_name'           => 'AccessPDF — Media Library PDF Accessibility Auditor',
		'version'                => '1.0.2',
		'ada_large_deadline'     => '2026-04-24',
		'ada_small_deadline'     => '2027-04-26',
		'batch_size'             => 10,
		'items_per_page'         => 25,
		'max_file_size_bytes'    => 12582912, // 12 MB hard upper bound (scaled dynamically by PHP memory_limit)
		'web_checker_url'        => 'https://samsbench.com/pdf-accessibility-checker/',
		'est_manual_cost_per_pg' => 15,
	);
}
