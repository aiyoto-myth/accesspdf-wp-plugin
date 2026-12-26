<?php
/**
 * Uninstall handler for AccessPDF — Media Library PDF Accessibility Auditor.
 *
 * Cleans up saved plugin options and cached attachment audit postmeta when deleted.
 *
 * @package AccessPDF_Auditor
 */

if ( ! defined( 'WP_UNINSTALL_PLUGIN' ) ) {
	exit;
}

delete_option( 'accesspdf_auditor_brand' );
delete_metadata( 'post', 0, '_accesspdf_audit_v1', '', true );
