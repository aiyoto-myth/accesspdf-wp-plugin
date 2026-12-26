<?php
/**
 * WordPress Admin Dashboard, Batched AJAX Scanner & Full Exports for AccessPDF Auditor (v1.0.2).
 * 100% free, open-source GPLv2+, zero external HTTP calls, zero license locks.
 * - Batched AJAX scanning (10 PDFs/batch) with auto-downgrade poison-pill recovery
 * - Cache-only streaming CSV & HTML exports (never synchronously parses unscanned PDFs on POST)
 * - N+1-free paginated dashboard using update_meta_cache() chunking
 * - CSV formula injection neutralization (=, +, -, @ non-numeric cells)
 *
 * @package AccessPDF_Auditor
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class AccessPDF_Admin {

	const META_KEY  = '_accesspdf_audit_v1';
	const OPT_BRAND = 'accesspdf_auditor_brand';

	/**
	 * Hook admin menu, assets, batched AJAX scanner, and export handlers.
	 */
	public function register_hooks() {
		add_action( 'admin_menu', array( $this, 'add_menu_page' ) );
		add_action( 'admin_enqueue_scripts', array( $this, 'enqueue_assets' ) );
		add_action( 'wp_ajax_accesspdf_scan_batch', array( $this, 'handle_ajax_scan_batch' ) );
		add_action( 'admin_post_accesspdf_export_csv', array( $this, 'handle_export_csv' ) );
		add_action( 'admin_post_accesspdf_export_html', array( $this, 'handle_export_html' ) );
		add_action( 'admin_post_accesspdf_save_brand', array( $this, 'handle_save_brand' ) );
	}

	/**
	 * Register Media -> PDF Accessibility page.
	 */
	public function add_menu_page() {
		add_media_page(
			__( 'PDF Accessibility Audit', 'accesspdf-auditor' ),
			__( 'PDF Accessibility', 'accesspdf-auditor' ),
			'manage_options',
			'accesspdf-auditor',
			array( $this, 'render_page' )
		);
	}

	/**
	 * Enqueue plugin stylesheet and batched AJAX scanner script only on our Media subpage.
	 *
	 * @param string $hook_suffix Current admin page hook.
	 */
	public function enqueue_assets( $hook_suffix ) {
		if ( 'media_page_accesspdf-auditor' !== $hook_suffix ) {
			return;
		}
		wp_enqueue_style(
			'accesspdf-admin',
			ACCESSPDF_PLUGIN_URL . 'assets/admin.css',
			array(),
			ACCESSPDF_VERSION
		);
		wp_enqueue_script(
			'accesspdf-admin-js',
			ACCESSPDF_PLUGIN_URL . 'assets/admin.js',
			array(),
			ACCESSPDF_VERSION,
			true
		);

		$cfg = accesspdf_get_config();
		wp_localize_script(
			'accesspdf-admin-js',
			'accesspdfAdminData',
			array(
				'ajaxUrl'   => admin_url( 'admin-ajax.php' ),
				'nonce'     => wp_create_nonce( 'accesspdf_scan_batch' ),
				'batchSize' => (int) $cfg['batch_size'],
				'i18n'      => array(
					'starting'    => __( 'Starting batched Media Library PDF scan...', 'accesspdf-auditor' ),
					'scanning'    => __( 'Scanning PDFs:', 'accesspdf-auditor' ),
					'retryingOne' => __( 'Server error on batch — retrying 1 PDF at a time to isolate problematic file...', 'accesspdf-auditor' ),
					'skippedNote' => __( 'skipped due to server error', 'accesspdf-auditor' ),
					'complete'    => __( 'Scan complete! Refreshing dashboard...', 'accesspdf-auditor' ),
					'error'       => __( 'Scan paused due to a server error. Click Scan Media Library to resume.', 'accesspdf-auditor' ),
					'noPdfs'      => __( 'No PDF attachments found in your Media Library.', 'accesspdf-auditor' ),
					'cachedNote'  => __( 'unchanged cached', 'accesspdf-auditor' ),
				),
			)
		);
	}

	/**
	 * Inspect (or return fresh cached audit for) a single attachment ID.
	 * Only invoked during batched AJAX scans (never on synchronous page renders or exports).
	 *
	 * @param int  $attachment_id Attachment post ID.
	 * @param bool $force_rescan  Bypass mtime+size cache.
	 * @param bool $was_cached    Set to true by reference when cache was reused.
	 * @return array
	 */
	private function inspect_attachment( $attachment_id, $force_rescan = false, &$was_cached = false ) {
		$was_cached = false;
		$file_path  = get_attached_file( $attachment_id );
		$url        = wp_get_attachment_url( $attachment_id );
		$title      = get_the_title( $attachment_id );
		$mtime      = ( $file_path && file_exists( $file_path ) ) ? (int) filemtime( $file_path ) : 0;
		$fsize      = ( $file_path && file_exists( $file_path ) ) ? (int) filesize( $file_path ) : 0;

		$cached = ! $force_rescan ? get_post_meta( $attachment_id, self::META_KEY, true ) : null;
		if (
			is_array( $cached )
			&& isset( $cached['_mtime'], $cached['_size'], $cached['_ver'] )
			&& (int) $cached['_mtime'] === $mtime
			&& (int) $cached['_size'] === $fsize
			&& ACCESSPDF_INSPECTOR_VER === (string) $cached['_ver']
		) {
			$was_cached = true;
			$audit      = $cached;
		} else {
			$audit           = AccessPDF_Inspector::inspect_file(
				(string) $file_path,
				array(
					'filename' => $file_path ? basename( $file_path ) : ( $title . '.pdf' ),
					'url'      => (string) $url,
					'linkText' => (string) $title,
				)
			);
			$audit['_mtime'] = $mtime;
			$audit['_size']  = $fsize;
			$audit['_ver']   = ACCESSPDF_INSPECTOR_VER;
			update_post_meta( $attachment_id, self::META_KEY, $audit );
		}

		$audit['attachment_id'] = (int) $attachment_id;
		$audit['wp_title']      = (string) $title;
		$audit['edit_link']     = (string) get_edit_post_link( $attachment_id, 'raw' );
		return $audit;
	}

	/**
	 * Read cached audit for an attachment ID without touching PDF bytes (for paginated view & cache-only exports).
	 *
	 * @param int $attachment_id Attachment post ID.
	 * @return array
	 */
	private function get_cached_attachment_row( $attachment_id ) {
		$cached = get_post_meta( $attachment_id, self::META_KEY, true );
		$url    = (string) wp_get_attachment_url( $attachment_id );
		$title  = (string) get_the_title( $attachment_id );
		$path   = get_attached_file( $attachment_id );
		$fname  = $path ? basename( $path ) : ( '' !== $title ? $title . '.pdf' : 'document.pdf' );

		if ( is_array( $cached ) && isset( $cached['status'] ) ) {
			$cached['attachment_id'] = (int) $attachment_id;
			$cached['wp_title']      = $title;
			$cached['edit_link']     = (string) get_edit_post_link( $attachment_id, 'raw' );
			if ( empty( $cached['url'] ) ) {
				$cached['url'] = $url;
			}
			if ( empty( $cached['filename'] ) ) {
				$cached['filename'] = $fname;
			}
			$cached['_scanned'] = true;
			return $cached;
		}

		$fsize = ( $path && file_exists( $path ) ) ? (int) filesize( $path ) : 0;
		return array(
			'ok'            => false,
			'filename'      => $fname,
			'url'           => $url,
			'sizeBytes'     => $fsize,
			'pageCount'     => 0,
			'status'        => 'unscanned',
			'score'         => null,
			'checks'        => array(),
			'issues'        => array(),
			'attachment_id' => (int) $attachment_id,
			'wp_title'      => $title,
			'edit_link'     => (string) get_edit_post_link( $attachment_id, 'raw' ),
			'_scanned'      => false,
		);
	}

	/**
	 * Fetch all PDF attachment IDs in chunks to support 1,000+ PDF Media Libraries without truncation.
	 *
	 * @return array<int>
	 */
	private function get_all_pdf_attachment_ids() {
		$all_ids = array();
		$paged   = 1;
		$chunk   = 200;

		do {
			$query = new WP_Query(
				array(
					'post_type'              => 'attachment',
					'post_mime_type'         => 'application/pdf',
					'post_status'            => 'inherit',
					'posts_per_page'         => $chunk,
					'paged'                  => $paged,
					'fields'                 => 'ids',
					'orderby'                => 'ID',
					'order'                  => 'DESC',
					'no_found_rows'          => true,
					'update_post_meta_cache' => false,
					'update_post_term_cache' => false,
				)
			);
			$batch = $query->posts;
			if ( ! empty( $batch ) ) {
				foreach ( $batch as $pid ) {
					$all_ids[] = (int) $pid;
				}
			}
			$paged++;
		} while ( count( $batch ) === $chunk );

		return $all_ids;
	}

	/**
	 * AJAX handler: scan a batch of PDF attachments safely without server timeout or OOM.
	 */
	public function handle_ajax_scan_batch() {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_send_json_error( array( 'message' => __( 'Permission denied.', 'accesspdf-auditor' ) ), 403 );
		}
		check_ajax_referer( 'accesspdf_scan_batch', 'nonce' );

		$cfg        = accesspdf_get_config();
		$offset     = isset( $_POST['offset'] ) ? max( 0, absint( wp_unslash( $_POST['offset'] ) ) ) : 0;
		$batch_size = isset( $_POST['batch_size'] ) ? absint( wp_unslash( $_POST['batch_size'] ) ) : (int) $cfg['batch_size'];
		if ( $batch_size < 1 || $batch_size > 25 ) {
			$batch_size = (int) $cfg['batch_size'];
		}
		$force = ! empty( $_POST['force'] ) && '1' === sanitize_text_field( wp_unslash( $_POST['force'] ) );

		$query = new WP_Query(
			array(
				'post_type'              => 'attachment',
				'post_mime_type'         => 'application/pdf',
				'post_status'            => 'inherit',
				'posts_per_page'         => $batch_size,
				'offset'                 => $offset,
				'fields'                 => 'ids',
				'orderby'                => 'ID',
				'order'                  => 'DESC',
				'no_found_rows'          => false,
				'update_post_term_cache' => false,
			)
		);

		$ids           = $query->posts;
		$total         = (int) $query->found_posts;
		$scanned_count = 0;
		$cached_count  = 0;

		foreach ( $ids as $attachment_id ) {
			$was_cached = false;
			$this->inspect_attachment( (int) $attachment_id, $force, $was_cached );
			if ( $was_cached ) {
				$cached_count++;
			} else {
				$scanned_count++;
			}
		}

		$next_offset = $offset + count( $ids );
		$done        = ( 0 === count( $ids ) ) || ( $next_offset >= $total );

		wp_send_json_success(
			array(
				'total'        => $total,
				'processed'    => min( $next_offset, $total ),
				'next_offset'  => $next_offset,
				'batch_new'    => $scanned_count,
				'batch_cached' => $cached_count,
				'done'         => $done,
			)
		);
	}

	/**
	 * Format an RFC 4180 CSV line with Excel formula-injection neutralization (=, +, -, @ non-numeric cells).
	 *
	 * @param array $fields Row cell values.
	 * @return string
	 */
	private static function format_csv_line( $fields ) {
		$escaped = array();
		foreach ( $fields as $val ) {
			$s = (string) $val;
			if (
				( preg_match( '/^[=+\-@]/', $s ) && ! preg_match( '/^[+-]?\d+(?:\.\d+)?$/', $s ) )
				|| preg_match( '/^[\t\r]/', $s )
			) {
				$s = "'" . $s;
			}
			if ( preg_match( '/[",\r\n]/', $s ) ) {
				$s = '"' . str_replace( '"', '""', $s ) . '"';
			}
			$escaped[] = $s;
		}
		return implode( ',', $escaped ) . "\r\n";
	}

	/**
	 * Check whether a status represents a blocked/unchecked PDF.
	 *
	 * @param string $status Audit status string.
	 * @return bool
	 */
	private static function is_blocked_status( $status ) {
		return 'unreachable' === $status || 'encrypted' === $status;
	}

	/**
	 * Handle 100% free full CSV export across ALL Media Library PDFs using cached postmeta ONLY.
	 * Never synchronously parses unscanned PDFs on POST (unscanned items are labeled UNSCANNED).
	 */
	public function handle_export_csv() {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'You do not have permission to export reports.', 'accesspdf-auditor' ) );
		}
		check_admin_referer( 'accesspdf_export_csv', 'accesspdf_nonce' );

		$ids = $this->get_all_pdf_attachment_ids();

		nocache_headers();
		header( 'Content-Type: text/csv; charset=utf-8' );
		header( 'Content-Disposition: attachment; filename="wp-pdf-accessibility-audit-' . gmdate( 'Y-m-d' ) . '.csv"' );

		// phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Plain text CSV download with RFC 4180 quoting & formula neutralization.
		echo self::format_csv_line(
			array( 'Attachment ID', 'Filename', 'URL', 'Status', 'Score', 'Pages', 'Tagged', 'Marked', 'PDF/UA XMP', 'Lang', 'Title', 'Scanned Image Risk', 'Dead Form Risk', 'Issues' )
		);

		foreach ( array_chunk( $ids, 200 ) as $chunk ) {
			update_meta_cache( 'post', $chunk );
			if ( function_exists( '_prime_post_caches' ) ) {
				_prime_post_caches( $chunk, false, false );
			}
			foreach ( $chunk as $attachment_id ) {
				$r            = $this->get_cached_attachment_row( $attachment_id );
				$st           = isset( $r['status'] ) ? (string) $r['status'] : 'unscanned';
				$not_inspected = self::is_blocked_status( $st ) || 'unscanned' === $st;
				$c            = isset( $r['checks'] ) && is_array( $r['checks'] ) ? $r['checks'] : array();
				$issues       = array();

				if ( 'unscanned' === $st ) {
					$issues[] = 'UNSCANNED: Run Scan Media Library first to inspect this PDF';
				} elseif ( ! empty( $r['issues'] ) && is_array( $r['issues'] ) ) {
					foreach ( $r['issues'] as $iss ) {
						$issues[] = $iss['code'] . ': ' . $iss['title'];
					}
				}

				// phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Plain text CSV download with RFC 4180 quoting & formula neutralization.
				echo self::format_csv_line(
					array(
						isset( $r['attachment_id'] ) ? $r['attachment_id'] : '',
						isset( $r['filename'] ) ? $r['filename'] : '',
						isset( $r['url'] ) ? $r['url'] : '',
						strtoupper( $st ),
						$not_inspected ? '' : ( isset( $r['score'] ) ? $r['score'] : 0 ),
						$not_inspected ? 0 : ( isset( $r['pageCount'] ) ? $r['pageCount'] : 0 ),
						$not_inspected ? 'Not Inspected' : ( ! empty( $c['hasStructTreeRoot'] ) ? 'Yes' : 'No' ),
						$not_inspected ? 'Not Inspected' : ( ! empty( $c['isMarked'] ) ? 'Yes' : 'No' ),
						$not_inspected ? 'Not Inspected' : ( ! empty( $c['hasPdfUaId'] ) ? 'Yes' : 'No' ),
						$not_inspected ? 'Not Inspected' : ( ! empty( $c['lang'] ) ? $c['lang'] : 'Missing' ),
						$not_inspected ? 'Not Inspected' : ( ! empty( $c['title'] ) ? $c['title'] : 'Missing' ),
						$not_inspected ? 'Not Inspected' : ( ! empty( $c['isScannedImageOnly'] ) ? 'YES' : 'No' ),
						$not_inspected ? 'Not Inspected' : ( ! empty( $c['isDeadFormRisk'] ) ? 'YES' : 'No' ),
						implode( ' | ', $issues ),
					)
				);
			}
		}
		exit;
	}

	/**
	 * Handle 100% free streaming printable HTML report export using cached postmeta ONLY.
	 * Streams rows in chunks of 200 without accumulating all rows in memory or parsing unscanned PDFs.
	 */
	public function handle_export_html() {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'You do not have permission to export reports.', 'accesspdf-auditor' ) );
		}
		check_admin_referer( 'accesspdf_export_html', 'accesspdf_nonce' );

		$brand       = get_option( self::OPT_BRAND, array() );
		$site_name   = get_bloginfo( 'name' );
		$header_name = ! empty( $brand['agency_name'] ) ? $brand['agency_name'] : $site_name;
		$accent      = ! empty( $brand['accent_color'] ) && preg_match( '/^#[0-9a-fA-F]{6}$/', $brand['accent_color'] ) ? $brand['accent_color'] : '#1D4ED8';
		$ids         = $this->get_all_pdf_attachment_ids();

		// Lightweight pass 1: count KPIs from postmeta cache only (zero full row accumulation).
		$pass      = 0;
		$fail      = 0;
		$warn      = 0;
		$blocked   = 0;
		$unscanned = 0;

		foreach ( array_chunk( $ids, 200 ) as $chunk ) {
			update_meta_cache( 'post', $chunk );
			foreach ( $chunk as $attachment_id ) {
				$cached = get_post_meta( $attachment_id, self::META_KEY, true );
				$st     = ( is_array( $cached ) && isset( $cached['status'] ) ) ? (string) $cached['status'] : 'unscanned';
				if ( 'pass' === $st ) {
					$pass++;
				} elseif ( 'warn' === $st ) {
					$warn++;
				} elseif ( 'fail' === $st ) {
					$fail++;
				} elseif ( self::is_blocked_status( $st ) ) {
					$blocked++;
				} else {
					$unscanned++;
				}
			}
		}

		$inspected_total = $pass + $warn + $fail;
		$rate            = $inspected_total > 0 ? round( ( $pass / $inspected_total ) * 100 ) : 0;

		nocache_headers();
		header( 'Content-Type: text/html; charset=utf-8' );
		header( 'Content-Disposition: attachment; filename="pdf-accessibility-report-' . gmdate( 'Y-m-d' ) . '.html"' );

		echo '<!doctype html><html lang="en"><head><meta charset="utf-8"><title>' . esc_html( $site_name ) . ' — PDF Accessibility Pre-Check Report</title>';
		echo '<style>body{font-family:-apple-system,BlinkMacSystemFont,"Segoe UI",Roboto,sans-serif;color:#0F172A;margin:0;padding:32px;background:#F8FAFC}.print-bar{max-width:1020px;margin:0 auto 14px;text-align:right}.btn{background:' . esc_attr( $accent ) . ';color:#fff;border:none;border-radius:6px;padding:9px 16px;font-weight:600;font-size:13px;cursor:pointer}.sheet{max-width:1020px;margin:0 auto;background:#fff;border:1px solid #E2E8F0;border-radius:10px;padding:32px}.top{border-bottom:3px solid ' . esc_attr( $accent ) . ';padding-bottom:14px;margin-bottom:20px}.brand{font-size:12px;font-weight:700;text-transform:uppercase;color:' . esc_attr( $accent ) . '}.alert{background:#FEF2F2;border:1px solid #FECACA;border-left:4px solid #B91C1C;padding:12px 14px;border-radius:6px;margin-bottom:16px;font-size:13px;color:#991B1B}.alert-info{background:#EFF6FF;border:1px solid #BFDBFE;border-left:4px solid #1D4ED8;padding:12px 14px;border-radius:6px;margin-bottom:16px;font-size:13px;color:#1E3A8A}table{width:100%;border-collapse:collapse;font-size:12.5px}th,td{padding:9px;border-bottom:1px solid #E2E8F0;text-align:left;vertical-align:top}th{background:#F1F5F9}.pill{padding:2px 8px;border-radius:999px;font-size:11px;font-weight:700;white-space:nowrap}.pass{background:#DCFCE7;color:#15803D}.warn,.encrypted{background:#FEF3C7;color:#B45309}.fail,.unreachable{background:#FEE2E2;color:#B91C1C}.unscanned{background:#E2E8F0;color:#475569}.disclaimer{margin-top:20px;padding:12px;background:#F8FAFC;border:1px solid #E2E8F0;border-radius:6px;font-size:11.5px;color:#475569}@media print{body{background:#fff;padding:0}.sheet{border:none;padding:0}.print-bar{display:none}}</style></head><body>';
		echo '<div class="print-bar"><button id="accesspdfPrintBtn" class="btn" type="button">Print / Save as PDF</button></div>';
		echo '<div class="sheet">';
		echo '<div class="top"><div class="brand">' . esc_html( $header_name ) . '</div><h1>WordPress Media Library PDF Accessibility Pre-Check</h1><p>Site: ' . esc_html( home_url() ) . ' &middot; Audited: ' . esc_html( gmdate( 'Y-m-d H:i' ) ) . ' UTC &middot; Inspected Pass Rate: <strong>' . esc_html( $inspected_total > 0 ? $rate . '%' : 'N/A' ) . '</strong> (' . esc_html( (string) $pass ) . ' Pass / ' . esc_html( (string) $warn ) . ' Warn / ' . esc_html( (string) $fail ) . ' Fail' . ( $blocked > 0 ? ' / <strong style="color:#B91C1C;">Blocked/Unchecked: ' . esc_html( (string) $blocked ) . '</strong>' : '' ) . ( $unscanned > 0 ? ' / <strong>Unscanned: ' . esc_html( (string) $unscanned ) . '</strong>' : '' ) . ')</p></div>';

		if ( $unscanned > 0 ) {
			echo '<div class="alert-info"><strong>Unscanned PDFs: ' . esc_html( (string) $unscanned ) . '</strong> &mdash; Exports read cached scan results only. Run <strong>Scan Media Library</strong> in WordPress Admin (Media &rarr; PDF Accessibility) before exporting to include full inspection results for these files.</div>';
		}

		if ( $blocked > 0 ) {
			echo '<div class="alert"><strong>Blocked/Unchecked PDFs: ' . esc_html( (string) $blocked ) . '</strong> &mdash; These files were encrypted, unreadable on disk, or exceeded the server memory-safe PHP cap and are NOT counted as Passed.</div>';
		}

		echo '<table><thead><tr><th>Document</th><th>Status</th><th>Pages</th><th>Structure</th><th>Findings</th></tr></thead><tbody>';

		// Streaming pass 2: emit rows chunk-by-chunk without holding the whole library in memory.
		foreach ( array_chunk( $ids, 200 ) as $chunk ) {
			update_meta_cache( 'post', $chunk );
			if ( function_exists( '_prime_post_caches' ) ) {
				_prime_post_caches( $chunk, false, false );
			}
			foreach ( $chunk as $attachment_id ) {
				$a             = $this->get_cached_attachment_row( $attachment_id );
				$c             = isset( $a['checks'] ) && is_array( $a['checks'] ) ? $a['checks'] : array();
				$st            = isset( $a['status'] ) ? (string) $a['status'] : 'unscanned';
				$is_blocked    = self::is_blocked_status( $st );
				$not_inspected = $is_blocked || 'unscanned' === $st;
				$badge_text    = $not_inspected ? strtoupper( $st ) : ( strtoupper( $st ) . ' (' . absint( isset( $a['score'] ) ? $a['score'] : 0 ) . ')' );
				$list          = array();
				if ( 'unscanned' === $st ) {
					$list[] = esc_html__( 'Not scanned yet — run Scan Media Library first.', 'accesspdf-auditor' );
				} elseif ( ! empty( $a['issues'] ) && is_array( $a['issues'] ) ) {
					foreach ( $a['issues'] as $iss ) {
						$list[] = esc_html( $iss['wcagRef'] . ': ' . $iss['title'] );
					}
				}

				echo '<tr><td><strong>' . esc_html( $a['filename'] ) . '</strong><br><small>' . esc_html( $a['url'] ) . '</small></td>';
				echo '<td><span class="pill ' . esc_attr( $st ) . '">' . esc_html( $badge_text ) . '</span></td>';
				echo '<td>' . esc_html( $not_inspected ? '—' : (string) absint( $a['pageCount'] ) ) . '</td>';
				if ( $not_inspected ) {
					echo '<td><em>' . esc_html( 'unscanned' === $st ? __( 'Unscanned', 'accesspdf-auditor' ) : __( 'Not inspected', 'accesspdf-auditor' ) ) . '</em></td>';
				} else {
					echo '<td>Tagged: ' . ( ! empty( $c['hasStructTreeRoot'] ) ? 'Yes' : 'No' ) . '<br>Lang: ' . esc_html( ! empty( $c['lang'] ) ? $c['lang'] : 'Missing' ) . '</td>';
				}
				echo '<td>' . ( ! empty( $list ) ? wp_kses_post( implode( '<br>', $list ) ) : esc_html__( 'Passed automated structural pre-checks (full veraPDF check recommended).', 'accesspdf-auditor' ) ) . '</td></tr>';
			}
		}

		echo '</tbody></table>';
		echo '<div class="disclaimer"><strong>Disclaimer:</strong> Automated technical pre-check only &mdash; not a substitute for full veraPDF validation, manual screen-reader testing, or legal counsel. ADA Title II deadlines: Apr 24, 2026 (pop. &ge;50k) &amp; Apr 26, 2027 (pop. &lt;50k &amp; special districts).</div>';
		echo '</div>';
		echo '<script>(function(){var b=document.getElementById("accesspdfPrintBtn");if(b){b.addEventListener("click",function(){window.print();});}})();</script>';
		echo '</body></html>';
		exit;
	}

	/**
	 * Save optional report header / accent color preferences (100% free).
	 */
	public function handle_save_brand() {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'Permission denied.', 'accesspdf-auditor' ) );
		}
		check_admin_referer( 'accesspdf_save_brand', 'accesspdf_nonce' );

		$agency = isset( $_POST['agency_name'] ) ? sanitize_text_field( wp_unslash( $_POST['agency_name'] ) ) : '';
		$color  = isset( $_POST['accent_color'] ) ? sanitize_hex_color( wp_unslash( $_POST['accent_color'] ) ) : '#1D4ED8';
		if ( ! $color ) {
			$color = '#1D4ED8';
		}

		update_option(
			self::OPT_BRAND,
			array(
				'agency_name'  => $agency,
				'accent_color' => $color,
			),
			false
		);

		wp_safe_redirect(
			add_query_arg(
				array(
					'page'   => 'accesspdf-auditor',
					'notice' => 'brand_saved',
				),
				admin_url( 'upload.php' )
			)
		);
		exit;
	}

	/**
	 * Render Media -> PDF Accessibility admin screen (N+1-free chunked meta cache + paginated 25-row hydration).
	 */
	public function render_page() {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'You do not have sufficient permissions to access this page.', 'accesspdf-auditor' ) );
		}

		$cfg      = accesspdf_get_config();
		$brand    = get_option( self::OPT_BRAND, array() );
		$filter   = isset( $_GET['status_filter'] ) ? sanitize_key( wp_unslash( $_GET['status_filter'] ) ) : 'all'; // phpcs:ignore WordPress.Security.NonceVerification.Recommended
		$notice   = isset( $_GET['notice'] ) ? sanitize_key( wp_unslash( $_GET['notice'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended
		$paged    = isset( $_GET['paged'] ) ? max( 1, absint( wp_unslash( $_GET['paged'] ) ) ) : 1; // phpcs:ignore WordPress.Security.NonceVerification.Recommended
		$per_page = (int) $cfg['items_per_page'];

		$all_ids         = $this->get_all_pdf_attachment_ids();
		$total           = count( $all_ids );
		$pass_count      = 0;
		$warn_count      = 0;
		$fail_count      = 0;
		$blocked_count   = 0;
		$unscanned_count = 0;
		$scan_count      = 0;
		$form_count      = 0;
		$matching_ids    = array();

		// Prime postmeta in chunks of 200 to eliminate N+1 SQL queries; compute KPIs & status filter from meta only.
		foreach ( array_chunk( $all_ids, 200 ) as $chunk ) {
			update_meta_cache( 'post', $chunk );
			foreach ( $chunk as $attachment_id ) {
				$cached = get_post_meta( $attachment_id, self::META_KEY, true );
				$st     = ( is_array( $cached ) && isset( $cached['status'] ) ) ? (string) $cached['status'] : 'unscanned';

				if ( 'pass' === $st ) {
					$pass_count++;
				} elseif ( 'warn' === $st ) {
					$warn_count++;
				} elseif ( 'fail' === $st ) {
					$fail_count++;
				} elseif ( self::is_blocked_status( $st ) ) {
					$blocked_count++;
				} else {
					$unscanned_count++;
				}

				$c = ( is_array( $cached ) && isset( $cached['checks'] ) && is_array( $cached['checks'] ) ) ? $cached['checks'] : array();
				if ( ! empty( $c['isScannedImageOnly'] ) ) {
					$scan_count++;
				}
				if ( ! empty( $c['isDeadFormRisk'] ) ) {
					$form_count++;
				}

				$matches_filter = ( 'all' === $filter )
					|| ( 'blocked' === $filter && self::is_blocked_status( $st ) )
					|| ( $st === $filter );
				if ( $matches_filter ) {
					$matching_ids[] = $attachment_id;
				}
			}
		}

		$inspected_total = $pass_count + $warn_count + $fail_count;
		$pass_rate       = $inspected_total > 0 ? round( ( $pass_count / $inspected_total ) * 100 ) : 0;

		$filtered_total = count( $matching_ids );
		$total_pages    = max( 1, (int) ceil( $filtered_total / $per_page ) );
		if ( $paged > $total_pages ) {
			$paged = $total_pages;
		}

		// Hydrate full attachment metadata (URL, title, path, edit link) ONLY for the current 25 rows on screen!
		$page_ids  = array_slice( $matching_ids, ( $paged - 1 ) * $per_page, $per_page );
		$page_rows = array();
		if ( ! empty( $page_ids ) ) {
			if ( function_exists( '_prime_post_caches' ) ) {
				_prime_post_caches( $page_ids, false, true );
			}
			foreach ( $page_ids as $attachment_id ) {
				$page_rows[] = $this->get_cached_attachment_row( $attachment_id );
			}
		}
		?>
		<div class="wrap accesspdf-wrap">
			<div class="accesspdf-header">
				<div>
					<h1>
						<?php esc_html_e( 'PDF Accessibility Auditor', 'accesspdf-auditor' ); ?>
						<span class="accesspdf-plan-tag is-free"><?php esc_html_e( '100% FREE & LOCAL', 'accesspdf-auditor' ); ?></span>
					</h1>
					<p class="accesspdf-subtitle">
						<?php esc_html_e( 'Pure-PHP Media Library PDF structure pre-checker with zero external API calls. ADA Title II deadlines: Apr 24, 2026 (pop. >=50k) & Apr 26, 2027 (pop. <50k & special districts).', 'accesspdf-auditor' ); ?>
					</p>
				</div>
				<div class="accesspdf-header-actions">
					<button type="button" id="accesspdfScanBtn" class="button button-primary" data-force="0">
						<?php esc_html_e( 'Scan Media Library', 'accesspdf-auditor' ); ?>
					</button>
					<button type="button" id="accesspdfForceRescanBtn" class="button" data-force="1">
						<?php esc_html_e( 'Force Rescan All', 'accesspdf-auditor' ); ?>
					</button>
					<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
						<input type="hidden" name="action" value="accesspdf_export_csv">
						<?php wp_nonce_field( 'accesspdf_export_csv', 'accesspdf_nonce' ); ?>
						<button type="submit" class="button"><?php esc_html_e( 'Export Full CSV', 'accesspdf-auditor' ); ?></button>
					</form>
					<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
						<input type="hidden" name="action" value="accesspdf_export_html">
						<?php wp_nonce_field( 'accesspdf_export_html', 'accesspdf_nonce' ); ?>
						<button type="submit" class="button"><?php esc_html_e( 'Export Printable HTML Report', 'accesspdf-auditor' ); ?></button>
					</form>
				</div>
			</div>

			<div id="accesspdfProgressWrap" class="accesspdf-progress-wrap hidden" role="status" aria-live="polite">
				<div class="accesspdf-progress-head">
					<strong id="accesspdfProgressLabel"><?php esc_html_e( 'Scanning Media Library...', 'accesspdf-auditor' ); ?></strong>
					<span id="accesspdfProgressCount">0%</span>
				</div>
				<div class="accesspdf-progress-track">
					<div id="accesspdfProgressBar" class="accesspdf-progress-bar"></div>
				</div>
			</div>

			<?php if ( 'brand_saved' === $notice ) : ?>
				<div class="notice notice-success is-dismissible"><p><?php esc_html_e( 'Report header settings saved.', 'accesspdf-auditor' ); ?></p></div>
			<?php endif; ?>

			<?php if ( $unscanned_count > 0 ) : ?>
				<div class="notice notice-warning">
					<p>
						<strong><?php esc_html_e( 'Action Required Before Exporting:', 'accesspdf-auditor' ); ?></strong>
						<?php
						printf(
							/* translators: %d: number of unscanned PDF attachments */
							esc_html__( '%d PDF attachment(s) have not been scanned yet. Click "Scan Media Library" to inspect them in safe batches of 10 first — CSV and HTML exports read cached results only and will label unscanned files as UNSCANNED.', 'accesspdf-auditor' ),
							absint( $unscanned_count )
						);
						?>
					</p>
				</div>
			<?php endif; ?>

			<?php if ( $blocked_count > 0 ) : ?>
				<div class="notice notice-warning">
					<p>
						<?php
						printf(
							/* translators: %d: number of blocked or encrypted PDFs */
							esc_html__( 'Blocked/Unchecked PDFs: %d — Encrypted, missing on disk, or oversized files exceeding the server memory-safe PHP cap could not be inspected and are NOT counted as Passed.', 'accesspdf-auditor' ),
							absint( $blocked_count )
						);
						?>
					</p>
				</div>
			<?php endif; ?>

			<div class="accesspdf-kpis">
				<div class="accesspdf-kpi">
					<span class="kpi-label"><?php esc_html_e( 'Pre-Check Pass Rate', 'accesspdf-auditor' ); ?></span>
					<strong class="kpi-val <?php echo $inspected_total > 0 ? ( $pass_rate >= 85 ? 'ok' : ( $pass_rate >= 50 ? 'warn' : 'fail' ) ) : ''; ?>">
						<?php echo $inspected_total > 0 ? esc_html( $pass_rate . '%' ) : esc_html( '—' ); ?>
					</strong>
					<span class="kpi-sub">
						<?php
						printf(
							/* translators: 1: passing PDF count, 2: inspected PDF count */
							esc_html__( '%1$d / %2$d inspected passing', 'accesspdf-auditor' ),
							absint( $pass_count ),
							absint( $inspected_total )
						);
						?>
					</span>
				</div>
				<div class="accesspdf-kpi">
					<span class="kpi-label"><?php esc_html_e( 'Failing PDFs', 'accesspdf-auditor' ); ?></span>
					<strong class="kpi-val fail"><?php echo esc_html( (string) absint( $fail_count ) ); ?></strong>
					<span class="kpi-sub">
						<?php
						printf(
							/* translators: %d: warning PDF count */
							esc_html__( '%d warnings', 'accesspdf-auditor' ),
							absint( $warn_count )
						);
						?>
					</span>
				</div>
				<div class="accesspdf-kpi">
					<span class="kpi-label"><?php esc_html_e( 'Blocked / Encrypted', 'accesspdf-auditor' ); ?></span>
					<strong class="kpi-val <?php echo $blocked_count > 0 ? 'warn' : 'ok'; ?>"><?php echo esc_html( (string) absint( $blocked_count ) ); ?></strong>
					<span class="kpi-sub">
						<?php
						printf(
							/* translators: %d: unscanned PDF count */
							esc_html__( '%d unscanned', 'accesspdf-auditor' ),
							absint( $unscanned_count )
						);
						?>
					</span>
				</div>
				<div class="accesspdf-kpi">
					<span class="kpi-label"><?php esc_html_e( 'Scanned / Dead Forms', 'accesspdf-auditor' ); ?></span>
					<strong class="kpi-val <?php echo ( $scan_count + $form_count ) > 0 ? 'fail' : 'ok'; ?>">
						<?php echo esc_html( absint( $scan_count ) . ' / ' . absint( $form_count ) ); ?>
					</strong>
					<span class="kpi-sub"><?php esc_html_e( 'Image-only / non-fillable', 'accesspdf-auditor' ); ?></span>
				</div>
			</div>

			<div class="accesspdf-filters">
				<?php
				$tabs = array(
					/* translators: %d: total PDF count */
					'all'       => sprintf( __( 'All (%d)', 'accesspdf-auditor' ), $total ),
					/* translators: %d: failing PDF count */
					'fail'      => sprintf( __( 'Failing (%d)', 'accesspdf-auditor' ), $fail_count ),
					/* translators: %d: warning PDF count */
					'warn'      => sprintf( __( 'Warnings (%d)', 'accesspdf-auditor' ), $warn_count ),
					/* translators: %d: passing PDF count */
					'pass'      => sprintf( __( 'Passing (%d)', 'accesspdf-auditor' ), $pass_count ),
					/* translators: %d: blocked or encrypted PDF count */
					'blocked'   => sprintf( __( 'Blocked/Encrypted (%d)', 'accesspdf-auditor' ), $blocked_count ),
					/* translators: %d: unscanned PDF count */
					'unscanned' => sprintf( __( 'Unscanned (%d)', 'accesspdf-auditor' ), $unscanned_count ),
				);
				foreach ( $tabs as $key => $label ) :
					$tab_url = add_query_arg(
						array(
							'page'          => 'accesspdf-auditor',
							'status_filter' => $key,
							'paged'         => 1,
						),
						admin_url( 'upload.php' )
					);
					?>
					<a class="accesspdf-filter-pill <?php echo $filter === $key ? 'is-active' : ''; ?>" href="<?php echo esc_url( $tab_url ); ?>">
						<?php echo esc_html( $label ); ?>
					</a>
				<?php endforeach; ?>
			</div>

			<?php if ( empty( $page_rows ) ) : ?>
				<div class="accesspdf-empty">
					<p><?php esc_html_e( 'No PDF attachments match this filter. Upload a PDF to the WordPress Media Library and click Scan Media Library.', 'accesspdf-auditor' ); ?></p>
				</div>
			<?php else : ?>
				<table class="widefat striped accesspdf-table">
					<thead>
						<tr>
							<th><?php esc_html_e( 'PDF Document', 'accesspdf-auditor' ); ?></th>
							<th><?php esc_html_e( 'Status & Score', 'accesspdf-auditor' ); ?></th>
							<th><?php esc_html_e( 'Pages / Size', 'accesspdf-auditor' ); ?></th>
							<th><?php esc_html_e( 'Structure Pre-Check', 'accesspdf-auditor' ); ?></th>
							<th><?php esc_html_e( 'Accessibility Findings', 'accesspdf-auditor' ); ?></th>
						</tr>
					</thead>
					<tbody>
						<?php foreach ( $page_rows as $row ) : ?>
							<?php
							$c          = isset( $row['checks'] ) && is_array( $row['checks'] ) ? $row['checks'] : array();
							$st         = isset( $row['status'] ) ? (string) $row['status'] : 'unscanned';
							$is_blocked = self::is_blocked_status( $st );
							?>
							<tr>
								<td>
									<strong>
										<a href="<?php echo esc_url( $row['url'] ); ?>" target="_blank" rel="noopener noreferrer">
											<?php echo esc_html( $row['filename'] ); ?>
										</a>
									</strong>
									<div class="row-actions visible">
										<?php if ( ! empty( $row['edit_link'] ) ) : ?>
											<a href="<?php echo esc_url( $row['edit_link'] ); ?>"><?php esc_html_e( 'Edit Attachment', 'accesspdf-auditor' ); ?></a>
										<?php endif; ?>
									</div>
								</td>
								<td>
									<span class="accesspdf-badge badge-<?php echo esc_attr( $st ); ?>">
										<?php
										if ( $is_blocked || 'unscanned' === $st ) {
											echo esc_html( strtoupper( $st ) );
										} else {
											echo esc_html( strtoupper( $st ) . ' · ' . absint( isset( $row['score'] ) ? $row['score'] : 0 ) );
										}
										?>
									</span>
								</td>
								<td>
									<?php echo esc_html( ( $is_blocked || 'unscanned' === $st ) ? '—' : ( absint( $row['pageCount'] ) . ' pg' ) ); ?><br>
									<span class="description"><?php echo esc_html( size_format( (int) $row['sizeBytes'] ) ); ?></span>
								</td>
								<td>
									<?php if ( 'unscanned' === $st ) : ?>
										<span class="description"><?php esc_html_e( 'Click "Scan Media Library" above.', 'accesspdf-auditor' ); ?></span>
									<?php elseif ( $is_blocked ) : ?>
										<div class="accesspdf-chips"><span class="chip chip-warn"><?php echo esc_html( 'encrypted' === $st ? __( 'Encrypted', 'accesspdf-auditor' ) : __( 'Not Inspected', 'accesspdf-auditor' ) ); ?></span></div>
									<?php else : ?>
										<div class="accesspdf-chips">
											<span class="chip <?php echo ! empty( $c['hasStructTreeRoot'] ) && ! empty( $c['isMarked'] ) ? 'chip-ok' : 'chip-bad'; ?>">
												<?php echo ! empty( $c['hasStructTreeRoot'] ) ? ( ! empty( $c['isMarked'] ) ? esc_html__( 'Tagged+Marked', 'accesspdf-auditor' ) : esc_html__( 'Tagged (Unmarked)', 'accesspdf-auditor' ) ) : esc_html__( 'Untagged', 'accesspdf-auditor' ); ?>
											</span>
											<span class="chip <?php echo ! empty( $c['hasPdfUaId'] ) ? 'chip-ok' : 'chip-warn'; ?>">
												<?php echo ! empty( $c['hasPdfUaId'] ) ? esc_html__( 'PDF/UA XMP', 'accesspdf-auditor' ) : esc_html__( 'No PDF/UA XMP', 'accesspdf-auditor' ); ?>
											</span>
											<span class="chip <?php echo ! empty( $c['lang'] ) ? 'chip-ok' : 'chip-bad'; ?>">
												<?php echo ! empty( $c['lang'] ) ? esc_html( 'Lang: ' . $c['lang'] ) : esc_html__( 'No Lang', 'accesspdf-auditor' ); ?>
											</span>
											<span class="chip <?php echo ! empty( $c['title'] ) ? 'chip-ok' : 'chip-bad'; ?>">
												<?php echo ! empty( $c['title'] ) ? esc_html__( 'Title OK', 'accesspdf-auditor' ) : esc_html__( 'No Title', 'accesspdf-auditor' ); ?>
											</span>
											<?php if ( ! empty( $c['isScannedImageOnly'] ) ) : ?>
												<span class="chip chip-bad"><?php esc_html_e( 'Scanned Image', 'accesspdf-auditor' ); ?></span>
											<?php endif; ?>
											<?php if ( ! empty( $c['isDeadFormRisk'] ) ) : ?>
												<span class="chip chip-warn"><?php esc_html_e( 'Dead Form', 'accesspdf-auditor' ); ?></span>
											<?php endif; ?>
										</div>
									<?php endif; ?>
								</td>
								<td>
									<?php if ( 'unscanned' === $st ) : ?>
										<span class="description"><?php esc_html_e( 'Pending initial scan.', 'accesspdf-auditor' ); ?></span>
									<?php elseif ( empty( $row['issues'] ) ) : ?>
										<span class="accesspdf-ok-text"><?php esc_html_e( 'Passed automated structural pre-checks (full veraPDF check recommended).', 'accesspdf-auditor' ); ?></span>
									<?php else : ?>
										<ul class="accesspdf-issue-list">
											<?php foreach ( $row['issues'] as $iss ) : ?>
												<li><strong><?php echo esc_html( $iss['wcagRef'] ); ?>:</strong> <?php echo esc_html( $iss['title'] ); ?></li>
											<?php endforeach; ?>
										</ul>
									<?php endif; ?>
								</td>
							</tr>
						<?php endforeach; ?>
					</tbody>
				</table>

				<?php if ( $total_pages > 1 ) : ?>
					<div class="tablenav bottom">
						<div class="tablenav-pages">
							<?php
							echo wp_kses_post(
								paginate_links(
									array(
										'base'      => add_query_arg(
											array(
												'page'          => 'accesspdf-auditor',
												'status_filter' => $filter,
												'paged'         => '%#%',
											),
											admin_url( 'upload.php' )
										),
										'format'    => '',
										'current'   => $paged,
										'total'     => $total_pages,
										'prev_text' => '&laquo;',
										'next_text' => '&raquo;',
									)
								)
							);
							?>
						</div>
					</div>
				<?php endif; ?>
			<?php endif; ?>

			<div class="accesspdf-card accesspdf-report-prefs">
				<h2><?php esc_html_e( 'Printable Report Header Settings', 'accesspdf-auditor' ); ?></h2>
				<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" class="accesspdf-inline-form">
					<input type="hidden" name="action" value="accesspdf_save_brand">
					<?php wp_nonce_field( 'accesspdf_save_brand', 'accesspdf_nonce' ); ?>
					<label for="accesspdf_agency_name">
						<strong><?php esc_html_e( 'Organization / Site Header', 'accesspdf-auditor' ); ?></strong>
						<input id="accesspdf_agency_name" type="text" name="agency_name" class="regular-text" value="<?php echo esc_attr( isset( $brand['agency_name'] ) ? $brand['agency_name'] : '' ); ?>" placeholder="<?php echo esc_attr( get_bloginfo( 'name' ) ); ?>">
					</label>
					<label for="accesspdf_accent_color">
						<strong><?php esc_html_e( 'Accent Color', 'accesspdf-auditor' ); ?></strong>
						<input id="accesspdf_accent_color" type="color" name="accent_color" value="<?php echo esc_attr( isset( $brand['accent_color'] ) ? $brand['accent_color'] : '#1D4ED8' ); ?>">
					</label>
					<button type="submit" class="button"><?php esc_html_e( 'Save Report Settings', 'accesspdf-auditor' ); ?></button>
				</form>
			</div>

			<div class="accesspdf-footer-note">
				<p>
					<strong><?php esc_html_e( 'Disclaimer:', 'accesspdf-auditor' ); ?></strong>
					<?php esc_html_e( 'Automated technical pre-check only — not a substitute for full veraPDF validation, manual screen-reader testing, or legal counsel. ADA Title II deadlines: Apr 24, 2026 (pop. >=50k) & Apr 26, 2027 (pop. <50k & special districts).', 'accesspdf-auditor' ); ?>
				</p>
				<p>
					<?php esc_html_e( 'Need failing PDFs remediated to PDF/UA or want live webpage + PDF auditing in Chrome?', 'accesspdf-auditor' ); ?>
					<a href="<?php echo esc_url( $cfg['web_checker_url'] ); ?>" target="_blank" rel="noopener noreferrer">samsbench.com/pdf-accessibility-checker/</a>
				</p>
			</div>
		</div>
		<?php
	}
}
