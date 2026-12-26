<?php
/**
 * Pure-PHP Binary PDF Accessibility Structure Pre-Check Engine (v1.0.2).
 * Mirrors Chrome Extension pdf_inspector.js for 100% consistent results.
 * - Dynamic memory-safe filesize() guard scaled to PHP memory_limit (2-12 MB)
 * - Avoids duplicating full raw + inflated corpus in memory
 * - Never scans raw JPEG/Flate image binary streams for BT/Tj/TJ text operators
 * - Explicit /Encrypt detection (returns ENCRYPTED without fabricating scores)
 * - Single-pass octal + UTF-16BE PDF string decoding & 16000-char /Pages window
 * - Zero external HTTP calls or third-party dependencies
 *
 * @package AccessPDF_Auditor
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class AccessPDF_Inspector {

	const MAX_FILE_SIZE_HARD_CAP   = 12582912; // 12 MB upper cap
	const MIN_FILE_SIZE_CAP        = 2097152;  // 2 MB lower floor
	const MAX_INFLATED_TOTAL_BYTES = 12582912; // 12 MB inflated safety cap per PDF
	const MAX_SINGLE_STREAM_BYTES  = 4194304;  // 4 MB cap per single stream

	/**
	 * Dynamically compute a memory-safe maximum PDF file size based on current PHP memory headroom.
	 *
	 * @return int Safe max file size in bytes (between 2 MB and 12 MB).
	 */
	public static function get_safe_max_file_size() {
		$limit_raw = ini_get( 'memory_limit' );
		if ( false === $limit_raw || '' === $limit_raw || '-1' === trim( (string) $limit_raw ) ) {
			return self::MAX_FILE_SIZE_HARD_CAP;
		}

		if ( function_exists( 'wp_convert_hr_to_bytes' ) ) {
			$limit_bytes = (int) wp_convert_hr_to_bytes( $limit_raw );
		} else {
			$limit_bytes = self::parse_hr_bytes( $limit_raw );
		}

		if ( $limit_bytes <= 0 ) {
			return self::MAX_FILE_SIZE_HARD_CAP;
		}

		$used  = (int) memory_get_usage( true );
		$avail = max( 0, $limit_bytes - $used );
		$calc  = (int) floor( $avail / 6 );

		return (int) min( self::MAX_FILE_SIZE_HARD_CAP, max( self::MIN_FILE_SIZE_CAP, $calc ) );
	}

	/**
	 * Fallback shorthand byte parser if wp_convert_hr_to_bytes() is unavailable.
	 *
	 * @param string $value Shorthand memory_limit string (e.g., 128M).
	 * @return int
	 */
	private static function parse_hr_bytes( $value ) {
		$value = strtolower( trim( (string) $value ) );
		$bytes = (int) $value;
		if ( false !== strpos( $value, 'g' ) ) {
			$bytes *= 1073741824;
		} elseif ( false !== strpos( $value, 'm' ) ) {
			$bytes *= 1048576;
		} elseif ( false !== strpos( $value, 'k' ) ) {
			$bytes *= 1024;
		}
		return $bytes;
	}

	/**
	 * Build a standardized UNREADABLE_FILE inspection notice result.
	 *
	 * @param string $filename Fallback filename.
	 * @param string $url      Fallback URL.
	 * @return array
	 */
	private static function make_unreadable_result( $filename, $url ) {
		return array(
			'ok'                  => false,
			'fetchError'          => 'UNREADABLE_FILE',
			'error'               => 'PDF file missing or unreadable on disk.',
			'filename'            => $filename,
			'url'                 => $url,
			'sizeBytes'           => 0,
			'pageCount'           => 0,
			'status'              => 'unreachable',
			'score'               => null,
			'isTaggedCompliant'   => false,
			'estManualFixCostUsd' => 0,
			'checks'              => array(),
			'issues'              => array(
				array(
					'code'        => 'UNREADABLE_FILE',
					'severity'    => 'serious',
					'wcagRef'     => 'Inspection Notice',
					'title'       => 'PDF file is missing or unreadable on the server — could not be inspected',
					'remediation' => 'Re-upload or remove the broken Media Library attachment.',
				),
			),
		);
	}

	/**
	 * Inspect a local PDF file path with dynamic memory-safe size guard.
	 *
	 * @param string $file_path Absolute path to PDF file.
	 * @param array  $meta      Optional metadata (filename, url, linkText).
	 * @return array
	 */
	public static function inspect_file( $file_path, $meta = array() ) {
		$fallback_name = isset( $meta['filename'] ) && '' !== $meta['filename']
			? (string) $meta['filename']
			: basename( (string) $file_path );
		$fallback_url  = isset( $meta['url'] ) ? (string) $meta['url'] : '';

		if ( ! is_string( $file_path ) || '' === $file_path || ! file_exists( $file_path ) || ! is_readable( $file_path ) ) {
			return self::make_unreadable_result( $fallback_name, $fallback_url );
		}

		// Guard against PHP OOM on large PDFs BEFORE calling file_get_contents().
		$max_bytes = self::get_safe_max_file_size();
		$fsize     = filesize( $file_path );
		if ( false !== $fsize && $fsize > $max_bytes ) {
			$mb     = round( $fsize / 1048576, 1 );
			$cap_mb = round( $max_bytes / 1048576, 1 );
			return array(
				'ok'                  => false,
				'fetchError'          => 'TOO_LARGE_FOR_PHP',
				'error'               => 'PDF exceeds dynamic PHP memory-safe inspection limit.',
				'filename'            => $fallback_name,
				'url'                 => $fallback_url,
				'sizeBytes'           => (int) $fsize,
				'pageCount'           => 0,
				'status'              => 'unreachable',
				'score'               => null,
				'isTaggedCompliant'   => false,
				'estManualFixCostUsd' => 0,
				'checks'              => array(),
				'issues'              => array(
					array(
						'code'        => 'TOO_LARGE_FOR_PHP',
						'severity'    => 'moderate',
						'wcagRef'     => 'Inspection Notice',
						'title'       => 'PDF (' . $mb . ' MB) exceeds safe PHP memory cap (' . $cap_mb . ' MB) — skipped to prevent server OOM',
						'remediation' => 'Inspect this large PDF locally in your browser or validate with veraPDF.',
					),
				),
			);
		}

		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Reading local attachment file after explicit dynamic filesize() guard.
		$bytes = file_get_contents( $file_path );
		if ( false === $bytes ) {
			return self::make_unreadable_result( $fallback_name, $fallback_url );
		}

		if ( empty( $meta['filename'] ) ) {
			$meta['filename'] = basename( $file_path );
		}

		return self::inspect_bytes( $bytes, $meta );
	}

	/**
	 * Inspect raw PDF binary bytes without duplicating the entire raw + inflated corpus.
	 *
	 * @param string $raw  Binary PDF content.
	 * @param array  $meta Optional metadata (filename, url, linkText).
	 * @return array
	 */
	public static function inspect_bytes( $raw, $meta = array() ) {
		$size_bytes = strlen( $raw );
		$filename   = ! empty( $meta['filename'] ) ? (string) $meta['filename'] : 'document.pdf';
		$url        = ! empty( $meta['url'] ) ? (string) $meta['url'] : '';

		if ( $size_bytes < 16 ) {
			return array(
				'ok'                  => false,
				'error'               => 'File is too small to be a valid PDF.',
				'filename'            => $filename,
				'url'                 => $url,
				'sizeBytes'           => $size_bytes,
				'pageCount'           => 0,
				'status'              => 'fail',
				'score'               => 0,
				'isTaggedCompliant'   => false,
				'estManualFixCostUsd' => 0,
				'checks'              => array(),
				'issues'              => array(
					array(
						'code'        => 'INVALID_PDF',
						'severity'    => 'critical',
						'wcagRef'     => 'PDF/UA',
						'title'       => 'Invalid or truncated PDF file',
						'remediation' => 'Verify the attachment is a valid binary PDF document.',
					),
				),
			);
		}

		$header_pos = strpos( substr( $raw, 0, 1024 ), '%PDF-' );
		if ( false === $header_pos ) {
			return array(
				'ok'                  => false,
				'error'               => 'Missing %PDF- header.',
				'filename'            => $filename,
				'url'                 => $url,
				'sizeBytes'           => $size_bytes,
				'pageCount'           => 0,
				'status'              => 'fail',
				'score'               => 0,
				'isTaggedCompliant'   => false,
				'estManualFixCostUsd' => 0,
				'checks'              => array(),
				'issues'              => array(
					array(
						'code'        => 'NOT_A_PDF',
						'severity'    => 'critical',
						'wcagRef'     => 'ADA Title II',
						'title'       => 'Attachment does not contain a valid PDF header',
						'remediation' => 'Replace the attachment with a valid PDF file.',
					),
				),
			);
		}

		$pdf_version = 'unknown';
		if ( preg_match( '/%PDF-(\d+\.\d+)/', substr( $raw, $header_pos, 20 ), $vm ) ) {
			$pdf_version = $vm[1];
		}

		// Explicit /Encrypt detection before inflating any streams (never fabricate scores on encrypted PDFs).
		$is_encrypted = (bool) preg_match( '/\/Encrypt\s+\d+\s+\d+\s+R|\/Encrypt\s*<</', $raw );
		if ( $is_encrypted ) {
			return array(
				'ok'                  => false,
				'fetchError'          => 'ENCRYPTED',
				'filename'            => $filename,
				'url'                 => $url,
				'sizeBytes'           => $size_bytes,
				'pdfVersion'          => $pdf_version,
				'pageCount'           => 0,
				'score'               => null,
				'status'              => 'encrypted',
				'isTaggedCompliant'   => false,
				'estManualFixCostUsd' => 0,
				'checks'              => array(
					'hasStructTreeRoot'    => null,
					'hasMarkInfo'          => null,
					'isMarked'             => null,
					'hasPdfUaId'           => null,
					'lang'                 => null,
					'title'                => null,
					'hasDisplayDocTitle'   => null,
					'hasAcroForm'          => null,
					'widgetCount'          => 0,
					'hasInteractiveFields' => null,
					'isScannedImageOnly'   => null,
					'isDeadFormRisk'       => null,
					'isEncrypted'          => true,
					'imageCount'           => 0,
					'textBlockCount'       => 0,
					'textOpCount'          => 0,
					'hasAltText'           => null,
					'hasOutlines'          => null,
				),
				'issues'              => array(
					array(
						'code'        => 'PDF_ENCRYPTED',
						'severity'    => 'moderate',
						'wcagRef'     => 'Inspection Notice',
						'title'       => 'Encrypted PDF — structural tags cannot be inspected without decryption',
						'remediation' => 'Decrypt or remove security restrictions on the PDF, then re-inspect or validate with veraPDF.',
					),
				),
			);
		}

		// Extract non-stream object dictionaries + inflated/uncompressed non-image streams in one pass.
		$extracted = self::extract_inflated_text( $raw );
		unset( $raw );

		$raw_non_stream = $extracted['non_stream'];
		$inflated       = $extracted['inflated'];
		$uncompressed   = $extracted['uncompressed'];
		unset( $extracted );

		// Inspect structure across separate non-concatenated parts to keep PHP memory footprint low.
		$all_parts  = array( $raw_non_stream, $inflated, $uncompressed );
		$text_parts = array( $inflated, $uncompressed );

		$has_struct_tree_root  = self::any_match( '/\/StructTreeRoot\b/', $all_parts );
		$has_mark_info         = self::any_match( '/\/MarkInfo\b/', $all_parts );
		$is_marked             = self::any_match( '/\/Marked\s+true\b/', $all_parts );
		$has_pdfua_id          = self::any_match( '/pdfuaid:part/i', $all_parts );
		$lang                  = self::extract_lang( $all_parts );
		$title                 = self::extract_title( $all_parts );
		$has_display_doc_title = self::any_match( '/\/DisplayDocTitle\s+true\b/', $all_parts );
		$page_count            = self::count_pages( $all_parts );

		// Count BT/Tj/TJ strictly on non-image text streams (NEVER raw JPEG/Flate image binary payloads!).
		$bt_count     = self::sum_matches( '/\bBT\b/', $text_parts );
		$tj_count     = self::sum_matches( '/\b(?:Tj|TJ)\b/', $text_parts );
		$image_count  = self::sum_matches( '/\/Subtype\s*\/Image\b/', $all_parts );
		$has_alt_text = self::any_match( '/\/Alt\s*(?:\(|<)/', $all_parts );
		$has_outlines = self::any_match( '/\/Outlines\s+\d+\s+\d+\s+R/', $all_parts );

		$has_acro_form          = self::any_match( '/\/AcroForm\b/', $all_parts );
		$widget_count           = self::sum_matches( '/\/Subtype\s*\/Widget\b/', $all_parts );
		$has_interactive_fields = $has_acro_form && $widget_count > 0;

		$is_scanned_image_only = $image_count > 0 && $tj_count <= max( 2, $page_count ) && $bt_count <= max( 2, $page_count * 2 );
		$is_form_like          = self::looks_like_form_document( $meta, $title, $text_parts, $raw_non_stream );
		$is_dead_form_risk     = $is_form_like && ! $has_interactive_fields;

		$issues = array();
		$score  = 100;

		if ( $is_scanned_image_only ) {
			$issues[] = array(
				'code'        => 'SCANNED_IMAGE_ONLY',
				'severity'    => 'critical',
				'wcagRef'     => 'WCAG 1.4.5 / ADA Title II',
				'title'       => 'Scanned image-only PDF (no readable text layer)',
				'remediation' => 'Run OCR and rebuild with semantic PDF/UA tags so screen readers can read the content.',
			);
			$score   -= 45;
		}

		if ( ! $has_struct_tree_root ) {
			$issues[] = array(
				'code'        => 'NO_STRUCT_TREE',
				'severity'    => 'critical',
				'wcagRef'     => 'WCAG 1.3.1 / PDF/UA 7.1',
				'title'       => 'Untagged PDF — missing /StructTreeRoot',
				'remediation' => 'Add full PDF/UA logical structure tags (headings, paragraphs, lists, tables, reading order).',
			);
			$score   -= 40;
		} else {
			if ( ! $is_marked ) {
				$issues[] = array(
					'code'        => 'NOT_MARKED_TRUE',
					'severity'    => 'serious',
					'wcagRef'     => 'PDF/UA 7.1',
					'title'       => 'Catalog missing /MarkInfo /Marked true flag',
					'remediation' => 'Set /MarkInfo << /Marked true >> in the document catalog and verify the tag tree in veraPDF.',
				);
				$score   -= 18;
			}
			if ( ! $has_pdfua_id ) {
				$issues[] = array(
					'code'        => 'NO_PDFUA_IDENTIFIER',
					'severity'    => 'moderate',
					'wcagRef'     => 'PDF/UA 7.1 / ISO 14289-1',
					'title'       => 'Missing PDF/UA XMP identifier (pdfuaid:part) — full veraPDF validation required',
					'remediation' => 'Validate tag semantics, reading order, tables, and alt text with veraPDF and declare pdfuaid:part in XMP metadata.',
				);
				$score   -= 13;
			}
		}

		if ( '' === $lang ) {
			$issues[] = array(
				'code'        => 'MISSING_LANG',
				'severity'    => 'serious',
				'wcagRef'     => 'WCAG 3.1.1 / PDF/UA 7.2',
				'title'       => 'Missing document language (/Lang)',
				'remediation' => 'Set the primary language attribute (e.g., /Lang (en-US)) on the document catalog.',
			);
			$score   -= 15;
		}

		if ( '' === $title ) {
			$issues[] = array(
				'code'        => 'MISSING_TITLE',
				'severity'    => 'serious',
				'wcagRef'     => 'WCAG 2.4.2 / PDF/UA 7.1',
				'title'       => 'Missing document title (/Title / XMP dc:title)',
				'remediation' => 'Add a descriptive human-readable document title in PDF metadata and XMP dc:title.',
			);
			$score   -= 12;
		} elseif ( ! $has_display_doc_title ) {
			$issues[] = array(
				'code'        => 'NO_DISPLAY_DOC_TITLE',
				'severity'    => 'moderate',
				'wcagRef'     => 'WCAG 2.4.2 / PDF/UA 7.1',
				'title'       => 'ViewerPreferences missing /DisplayDocTitle true',
				'remediation' => 'Enable DisplayDocTitle so browsers and PDF viewers show the title instead of the filename.',
			);
			$score   -= 5;
		}

		if ( $is_dead_form_risk ) {
			$issues[] = array(
				'code'        => 'NON_FILLABLE_FORM',
				'severity'    => 'serious',
				'wcagRef'     => 'WCAG 4.1.2 / ADA Title II',
				'title'       => 'Non-fillable "dead form" detected (no interactive AcroForm fields)',
				'remediation' => 'Convert flat fields into accessible interactive AcroForm fields with tooltips (/TU) or an accessible web form.',
			);
			$score   -= 15;
		}

		if ( $image_count > 0 && $has_struct_tree_root && ! $has_alt_text && ! $has_pdfua_id ) {
			$issues[] = array(
				'code'        => 'NO_IMAGE_ALT_SIGNAL',
				'severity'    => 'moderate',
				'wcagRef'     => 'WCAG 1.1.1 / PDF/UA 7.3',
				'title'       => 'Images detected without /Alt descriptions (manual check recommended)',
				'remediation' => 'Add /Alt text to informative figures or mark decorative graphics as /Artifact.',
			);
			$score   -= 6;
		}

		if ( $page_count >= 8 && ! $has_outlines ) {
			$issues[] = array(
				'code'        => 'NO_BOOKMARKS',
				'severity'    => 'moderate',
				'wcagRef'     => 'WCAG 2.4.5',
				'title'       => 'Long document (' . $page_count . ' pages) has no PDF bookmarks (/Outlines)',
				'remediation' => 'Generate PDF outline bookmarks from headings for keyboard and screen-reader navigation.',
			);
			$score   -= 4;
		}

		if ( $score < 0 ) {
			$score = 0;
		}

		$has_critical = false;
		$has_serious  = false;
		foreach ( $issues as $iss ) {
			if ( 'critical' === $iss['severity'] ) {
				$has_critical = true;
			} elseif ( 'serious' === $iss['severity'] ) {
				$has_serious = true;
			}
		}

		$status = 'pass';
		if ( $has_critical || $score < 60 ) {
			$status = 'fail';
		} elseif ( $has_serious || $score < 88 || ! $is_marked || ! $has_pdfua_id ) {
			$status = 'warn';
		}

		$is_tagged_compliant = $has_struct_tree_root && $is_marked && $has_pdfua_id && '' !== $lang && '' !== $title && ! $is_scanned_image_only;

		return array(
			'ok'                  => true,
			'filename'            => $filename,
			'url'                 => $url,
			'sizeBytes'           => $size_bytes,
			'pdfVersion'          => $pdf_version,
			'pageCount'           => $page_count,
			'score'               => $score,
			'status'              => $status,
			'isTaggedCompliant'   => $is_tagged_compliant,
			'estManualFixCostUsd' => 'pass' === $status ? 0 : ( $page_count * 15 ),
			'checks'              => array(
				'hasStructTreeRoot'    => $has_struct_tree_root,
				'hasMarkInfo'          => $has_mark_info,
				'isMarked'             => $is_marked,
				'hasPdfUaId'           => $has_pdfua_id,
				'lang'                 => '' !== $lang ? $lang : null,
				'title'                => '' !== $title ? $title : null,
				'hasDisplayDocTitle'   => $has_display_doc_title,
				'hasAcroForm'          => $has_acro_form,
				'widgetCount'          => $widget_count,
				'hasInteractiveFields' => $has_interactive_fields,
				'isScannedImageOnly'   => $is_scanned_image_only,
				'isDeadFormRisk'       => $is_dead_form_risk,
				'isEncrypted'          => false,
				'imageCount'           => $image_count,
				'textBlockCount'       => $bt_count,
				'textOpCount'          => $tj_count,
				'hasAltText'           => $has_alt_text,
				'hasOutlines'          => $has_outlines,
			),
			'issues'              => $issues,
		);
	}

	/**
	 * Test whether a regex matches any non-empty string part.
	 *
	 * @param string        $pattern Regex pattern.
	 * @param array<string> $parts   Corpus slices.
	 * @return bool
	 */
	private static function any_match( $pattern, $parts ) {
		foreach ( $parts as $part ) {
			if ( '' !== $part && preg_match( $pattern, $part ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Sum regex match counts across multiple non-concatenated parts.
	 *
	 * @param string        $pattern Regex pattern.
	 * @param array<string> $parts   Corpus slices.
	 * @return int
	 */
	private static function sum_matches( $pattern, $parts ) {
		$total = 0;
		foreach ( $parts as $part ) {
			if ( '' !== $part ) {
				$c = preg_match_all( $pattern, $part );
				if ( is_int( $c ) ) {
					$total += $c;
				}
			}
		}
		return $total;
	}

	/**
	 * Safely inflate /FlateDecode streams (including PDF 1.5+ /ObjStm and content streams)
	 * and collect non-stream PDF dictionaries + uncompressed non-image streams in one pass.
	 *
	 * @param string $raw Raw PDF bytes.
	 * @return array{non_stream:string,inflated:string,uncompressed:string}
	 */
	private static function extract_inflated_text( $raw ) {
		$has_zlib           = function_exists( 'gzuncompress' );
		$inflated_parts     = array();
		$uncompressed_parts = array();
		$non_stream_parts   = array();
		$total_inflated     = 0;
		$total_uncompressed = 0;
		$offset             = 0;
		$last_copy_pos      = 0;
		$raw_len            = strlen( $raw );
		$max_inflated       = min( self::MAX_INFLATED_TOTAL_BYTES, self::get_safe_max_file_size() );

		while ( $offset < $raw_len ) {
			if ( ! preg_match( '/(?:>>\s*|[\r\n])stream(?:\r\n|\n)/', $raw, $m, PREG_OFFSET_CAPTURE, $offset ) ) {
				break;
			}
			$full_match = $m[0][0];
			$match_pos  = $m[0][1];
			$kw_offset  = strpos( $full_match, 'stream' );
			$stream_pos = $match_pos + ( false !== $kw_offset ? $kw_offset : 0 );
			$data_start = $match_pos + strlen( $full_match );
			$end_pos    = strpos( $raw, 'endstream', $data_start );
			if ( false === $end_pos ) {
				break;
			}

			$non_stream_parts[] = substr( $raw, $last_copy_pos, $stream_pos - $last_copy_pos );
			$last_copy_pos      = $end_pos + 9;
			$offset             = $end_pos + 9;

			$lookback_start = max( 0, $stream_pos - 600 );
			$header_slice   = substr( $raw, $lookback_start, $stream_pos - $lookback_start );

			// Isolate current object dictionary: truncate after last endobj / endstream.
			$last_endobj    = strrpos( $header_slice, 'endobj' );
			$last_endstream = strrpos( $header_slice, 'endstream' );
			$boundary       = -1;
			if ( false !== $last_endobj ) {
				$boundary = $last_endobj + 6;
			}
			if ( false !== $last_endstream && ( $last_endstream + 9 ) > $boundary ) {
				$boundary = $last_endstream + 9;
			}
			if ( $boundary > 0 ) {
				$header_slice = substr( $header_slice, $boundary );
			}

			// Strictly exclude image streams and embedded font programs.
			if ( preg_match( '/\/Subtype\s*\/Image\b/', $header_slice ) ) {
				continue;
			}
			if ( preg_match( '/\/Filter\s*(?:\[\s*)?\/(?:DCTDecode|JPXDecode|JBIG2Decode|CCITTFaxDecode)\b/', $header_slice ) ) {
				continue;
			}
			if (
				preg_match( '/\/Subtype\s*\/(?:Type1C|CIDFontType0C|OpenType)\b/', $header_slice )
				|| ( preg_match( '/\/Length1\s+\d+/', $header_slice ) && ! preg_match( '/\/Type\s*\/ObjStm\b/', $header_slice ) )
			) {
				continue;
			}

			$data_end = $end_pos;
			while ( $data_end > $data_start && ( "\n" === $raw[ $data_end - 1 ] || "\r" === $raw[ $data_end - 1 ] ) ) {
				$data_end--;
			}
			$stream_len = $data_end - $data_start;
			if ( $stream_len <= 0 || $stream_len > self::MAX_SINGLE_STREAM_BYTES ) {
				continue;
			}

			$has_any_filter = (bool) preg_match( '/\/Filter\b/', $header_slice );
			$looks_flate    = (bool) preg_match( '/\/FlateDecode\b/', $header_slice ) || ( ! $has_any_filter && $stream_len > 2 && "\x78" === $raw[ $data_start ] );

			if ( $looks_flate && $has_zlib && $total_inflated < $max_inflated ) {
				$slice = substr( $raw, $data_start, $stream_len );
				$out   = self::safe_inflate( $slice );
				if ( is_string( $out ) && '' !== $out ) {
					$total_inflated  += strlen( $out );
					$inflated_parts[] = $out;
					continue;
				}
				if ( $has_any_filter ) {
					continue;
				}
			}

			if ( ! $has_any_filter && $total_uncompressed < $max_inflated ) {
				$total_uncompressed  += $stream_len;
				$uncompressed_parts[] = substr( $raw, $data_start, $stream_len );
			}
		}

		if ( $last_copy_pos < $raw_len ) {
			$non_stream_parts[] = substr( $raw, $last_copy_pos );
		}

		return array(
			'non_stream'   => implode( "\n", $non_stream_parts ),
			'inflated'     => implode( "\n", $inflated_parts ),
			'uncompressed' => implode( "\n", $uncompressed_parts ),
		);
	}

	/**
	 * Safely call gzuncompress / gzinflate with tightly scoped error suppression.
	 *
	 * @param string $slice Compressed stream bytes.
	 * @return string|false
	 */
	private static function safe_inflate( $slice ) {
		// phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_set_error_handler -- Narrowly suppress zlib notices on malformed streams and restore immediately.
		set_error_handler(
			function () {
				return true;
			}
		);
		try {
			$out = gzuncompress( $slice, self::MAX_SINGLE_STREAM_BYTES );
			if ( false === $out && function_exists( 'gzinflate' ) ) {
				$out = gzinflate( $slice, self::MAX_SINGLE_STREAM_BYTES );
			}
			return $out;
		} finally {
			restore_error_handler();
		}
	}

	/**
	 * Decode a PDF literal string (...) (supporting single-pass \ddd octal escapes & UTF-16BE BOM)
	 * or hex string <FEFF...>.
	 *
	 * @param string $token PDF string token.
	 * @return string
	 */
	private static function decode_pdf_string( $token ) {
		$token = trim( $token );
		$len   = strlen( $token );
		if ( $len < 2 ) {
			return '';
		}

		if ( '<' === $token[0] && '>' === $token[ $len - 1 ] ) {
			$hex = preg_replace( '/\s+/', '', substr( $token, 1, -1 ) );
			if ( 1 === strlen( $hex ) % 2 ) {
				$hex .= '0';
			}
			$bin = pack( 'H*', $hex );
			if ( "\xFE\xFF" === substr( $bin, 0, 2 ) ) {
				$body = substr( $bin, 2 );
				if ( function_exists( 'mb_convert_encoding' ) ) {
					return trim( mb_convert_encoding( $body, 'UTF-8', 'UTF-16BE' ) );
				}
				return trim( self::utf16be_to_ascii( $body ) );
			}
			if ( "\xFF\xFE" === substr( $bin, 0, 2 ) ) {
				$body = substr( $bin, 2 );
				if ( function_exists( 'mb_convert_encoding' ) ) {
					return trim( mb_convert_encoding( $body, 'UTF-8', 'UTF-16LE' ) );
				}
			}
			return trim( preg_replace( '/[\x00-\x1F\x7F-\xFF]+/', '', $bin ) );
		}

		if ( '(' === $token[0] && ')' === $token[ $len - 1 ] ) {
			$inner = substr( $token, 1, -1 );
			$inner = preg_replace_callback(
				'/\\\\([0-7]{1,3}|n|r|t|b|f|\(|\)|\\\\|\r\n|\r|\n)/',
				function ( $m ) {
					$esc = $m[1];
					if ( preg_match( '/^[0-7]{1,3}$/', $esc ) ) {
						return chr( octdec( $esc ) & 0xFF );
					}
					switch ( $esc ) {
						case 'n':
							return "\n";
						case 'r':
							return "\r";
						case 't':
							return "\t";
						case 'b':
							return "\x08";
						case 'f':
							return "\x0C";
						case '(':
							return '(';
						case ')':
							return ')';
						case '\\':
							return '\\';
						default:
							return '';
					}
				},
				$inner
			);

			if ( "\xFE\xFF" === substr( $inner, 0, 2 ) ) {
				$body = substr( $inner, 2 );
				if ( function_exists( 'mb_convert_encoding' ) ) {
					return trim( mb_convert_encoding( $body, 'UTF-8', 'UTF-16BE' ) );
				}
				return trim( self::utf16be_to_ascii( $body ) );
			}
			if ( "\xFF\xFE" === substr( $inner, 0, 2 ) ) {
				$body = substr( $inner, 2 );
				if ( function_exists( 'mb_convert_encoding' ) ) {
					return trim( mb_convert_encoding( $body, 'UTF-8', 'UTF-16LE' ) );
				}
			}
			return trim( preg_replace( '/[\x00-\x1F]+/', ' ', $inner ) );
		}

		return '';
	}

	/**
	 * Minimal fallback UTF-16BE to ASCII decoder when mbstring is absent.
	 *
	 * @param string $bin Raw UTF-16BE bytes.
	 * @return string
	 */
	private static function utf16be_to_ascii( $bin ) {
		$out = '';
		$len = strlen( $bin );
		for ( $i = 0; $i + 1 < $len; $i += 2 ) {
			$code = ( ord( $bin[ $i ] ) << 8 ) | ord( $bin[ $i + 1 ] );
			if ( $code >= 32 && $code < 127 ) {
				$out .= chr( $code );
			}
		}
		return $out;
	}

	/**
	 * Extract non-placeholder document title from XMP dc:title or /Title across parts.
	 *
	 * @param array<string> $parts PDF corpus parts.
	 * @return string
	 */
	private static function extract_title( $parts ) {
		$placeholder_re = '/^(untitled(?:[\s_-]*\d+)?|document(?:[\s_-]*\d+)?|slide[\s_-]*\d+|no[\s_-]*title)$/i';

		foreach ( $parts as $corpus ) {
			if ( '' === $corpus ) {
				continue;
			}
			if ( preg_match( '/<dc:title[^>]*>([\s\S]*?)<\/dc:title>/i', $corpus, $xm ) ) {
				if ( preg_match( '/<rdf:li[^>]*>([^<]+)<\/rdf:li>/i', $xm[1], $li ) ) {
					$xmp_title = trim( preg_replace( '/\s+/', ' ', $li[1] ) );
					if ( '' !== $xmp_title && ! preg_match( $placeholder_re, $xmp_title ) ) {
						return $xmp_title;
					}
				}
			}
		}

		$fallback = '';
		foreach ( $parts as $corpus ) {
			if ( '' === $corpus ) {
				continue;
			}
			if ( preg_match_all( '/\/Title\s*(\((?:\\\\.|[^\\\\)])*\)|<[0-9A-Fa-f\s]+>)/', $corpus, $matches, PREG_OFFSET_CAPTURE ) ) {
				foreach ( $matches[1] as $idx => $tok_match ) {
					$decoded = self::decode_pdf_string( $tok_match[0] );
					if ( '' === $decoded || preg_match( $placeholder_re, $decoded ) ) {
						continue;
					}
					$pos    = $matches[0][ $idx ][1];
					$around = substr( $corpus, max( 0, $pos - 120 ), 280 );
					if ( preg_match( '/\/(Producer|Creator|Author|CreationDate|ModDate)\b/', $around ) && ! preg_match( '/\/Dest\b/', $around ) ) {
						return $decoded;
					}
					if ( '' === $fallback ) {
						$fallback = $decoded;
					}
				}
			}
		}

		return $fallback;
	}

	/**
	 * Extract primary document language (/Lang taking first valid BCP-47 tag, or XMP dc:language).
	 *
	 * @param array<string> $parts PDF corpus parts.
	 * @return string
	 */
	private static function extract_lang( $parts ) {
		foreach ( $parts as $corpus ) {
			if ( '' === $corpus ) {
				continue;
			}
			if ( preg_match_all( '/\/Lang\s*(\((?:\\\\.|[^\\\\)])+\)|<[0-9A-Fa-f\s]+>)/', $corpus, $matches ) ) {
				foreach ( $matches[1] as $raw_tok ) {
					$decoded = self::decode_pdf_string( $raw_tok );
					if ( '' !== $decoded && preg_match( '/^[a-zA-Z]{2,3}(?:-[a-zA-Z0-9]{2,8})*$/', $decoded ) ) {
						return $decoded;
					}
				}
			}
		}

		foreach ( $parts as $corpus ) {
			if ( '' === $corpus ) {
				continue;
			}
			if ( preg_match( '/<dc:language[^>]*>([\s\S]*?)<\/dc:language>/i', $corpus, $xb ) ) {
				if ( preg_match( '/<rdf:li[^>]*>\s*([a-zA-Z]{2,3}(?:-[a-zA-Z0-9]{2,8})*)\s*<\/rdf:li>/i', $xb[1], $xl ) ) {
					return trim( $xl[1] );
				}
			}
		}

		return '';
	}

	/**
	 * Estimate page count across standard and large (80-500+ page) compressed PDFs
	 * using a balanced << ... >> dictionary scanner with a 16000-char window.
	 *
	 * @param array<string> $parts PDF corpus parts.
	 * @return int
	 */
	private static function count_pages( $parts ) {
		$max_count = 0;
		$leaf      = 0;
		$window    = 16000;

		foreach ( $parts as $corpus ) {
			if ( '' === $corpus ) {
				continue;
			}
			$len = strlen( $corpus );
			if ( preg_match_all( '/\/Type\s*\/Pages\b/', $corpus, $matches, PREG_OFFSET_CAPTURE ) ) {
				foreach ( $matches[0] as $hit ) {
					$pos         = $hit[1];
					$start_limit = max( 0, $pos - $window );
					$depth       = 0;
					$dict_start  = -1;

					for ( $i = $pos - 1; $i >= $start_limit; $i-- ) {
						if ( '>' === $corpus[ $i ] && $i > $start_limit && '>' === $corpus[ $i - 1 ] ) {
							$depth++;
							$i--;
						} elseif ( '<' === $corpus[ $i ] && $i > $start_limit && '<' === $corpus[ $i - 1 ] ) {
							if ( 0 === $depth ) {
								$dict_start = $i - 1;
								break;
							}
							$depth--;
							$i--;
						}
					}
					if ( -1 === $dict_start ) {
						continue;
					}

					$end_limit = min( $len, $pos + $window );
					$depth     = 0;
					$dict_end  = -1;
					for ( $j = $pos; $j < $end_limit - 1; $j++ ) {
						if ( '<' === $corpus[ $j ] && '<' === $corpus[ $j + 1 ] ) {
							$depth++;
							$j++;
						} elseif ( '>' === $corpus[ $j ] && '>' === $corpus[ $j + 1 ] ) {
							if ( 0 === $depth ) {
								$dict_end = $j + 2;
								break;
							}
							$depth--;
							$j++;
						}
					}
					if ( -1 === $dict_end ) {
						continue;
					}

					$dict_slice = substr( $corpus, $dict_start, $dict_end - $dict_start );
					if ( preg_match( '/\/Count\s+(\d+)/', $dict_slice, $cm ) ) {
						$n = (int) $cm[1];
						if ( $n > $max_count && $n < 50000 ) {
							$max_count = $n;
						}
					}
				}
			}

			$c = preg_match_all( '/\/Type\s*\/Page\b(?!s)/', $corpus );
			if ( is_int( $c ) ) {
				$leaf += $c;
			}
		}

		if ( $max_count > 0 ) {
			return $max_count;
		}
		return max( 1, $leaf );
	}

	/**
	 * Detect form-like documents (intake/registration/application/consent/etc.).
	 *
	 * @param array         $meta           Metadata.
	 * @param string        $title          Extracted title.
	 * @param array<string> $text_parts     Non-image text streams.
	 * @param string        $raw_non_stream Non-stream PDF dictionaries.
	 * @return bool
	 */
	private static function looks_like_form_document( $meta, $title, $text_parts, $raw_non_stream ) {
		$hint = strtolower(
			implode(
				' ',
				array(
					isset( $meta['filename'] ) ? $meta['filename'] : '',
					isset( $meta['url'] ) ? $meta['url'] : '',
					isset( $meta['linkText'] ) ? $meta['linkText'] : '',
					$title,
				)
			)
		);

		$form_re = '/\b(form|forms|intake|registration|application|questionnaire|consent|authorization|enrollment|paperwork|waiver|worksheet|petition|claim|w-?9|w-?4|survey|patient[\s_-]*(?:intake|info|information|form|forms|history|registration|packet)|client[\s_-]*(?:intake|info|information|form|forms)|medical[\s_-]*history|health[\s_-]*history|release[\s_-]*of[\s_-]*info|referral[\s_-]*form)\b/i';
		if ( preg_match( $form_re, $hint ) ) {
			return true;
		}

		$scan_parts  = array_merge( $text_parts, array( $raw_non_stream ) );
		$underscores = self::sum_matches( '/_{6,}/', $scan_parts );
		$sig_cues    = self::any_match( '/\b(Signature|Date of Birth|DOB|Patient Name|Applicant Name|Print Name)\b/i', $scan_parts );
		return $underscores >= 3 || ( $underscores >= 1 && $sig_cues );
	}
}
