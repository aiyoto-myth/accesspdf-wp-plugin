/**
 * AccessPDF Media Library Auditor — Resilient Batched AJAX Scanner (v1.0.2)
 * - Scans PDF attachments in batches of 10 via wp_ajax_accesspdf_scan_batch
 * - Preserves checkpoint offset across retries so paused scans resume cleanly
 * - Auto-downgrades batchSize to 1 on HTTP 5xx server errors to isolate poison-pill PDFs,
 *   skips a single failing item (offset++) instead of deadlocking, and restores batchSize afterward
 */
(function () {
  'use strict';

  function initScanner() {
    var cfg = window.accesspdfAdminData;
    if (!cfg || !cfg.ajaxUrl) return;

    var scanBtn = document.getElementById('accesspdfScanBtn');
    var forceBtn = document.getElementById('accesspdfForceRescanBtn');
    var wrap = document.getElementById('accesspdfProgressWrap');
    var labelEl = document.getElementById('accesspdfProgressLabel');
    var countEl = document.getElementById('accesspdfProgressCount');
    var barEl = document.getElementById('accesspdfProgressBar');

    if (!scanBtn || !wrap) return;

    var running = false;
    var resumeOffset = 0;

    function setButtonsDisabled(disabled) {
      if (scanBtn) scanBtn.disabled = disabled;
      if (forceBtn) forceBtn.disabled = disabled;
    }

    async function runBatchScan(force) {
      if (running) return;
      running = true;
      setButtonsDisabled(true);

      wrap.classList.remove('hidden');
      labelEl.textContent = cfg.i18n.starting;
      countEl.textContent = '0%';
      barEl.style.width = '4%';

      var defaultBatchSize = Math.max(1, parseInt(cfg.batchSize || 10, 10));
      var batchSize = defaultBatchSize;
      var offset = force ? 0 : resumeOffset;
      var recoverUntil = 0;
      var knownTotal = null;
      var totalCached = 0;
      var skippedCount = 0;
      var consecutiveUnknownErrors = 0;

      try {
        while (true) {
          if (knownTotal !== null && offset >= knownTotal) {
            resumeOffset = 0;
            labelEl.textContent = cfg.i18n.complete + (skippedCount > 0 ? ' (' + skippedCount + ' ' + (cfg.i18n.skippedNote || 'skipped') + ')' : '');
            countEl.textContent = '100%';
            barEl.style.width = '100%';
            window.location.reload();
            return;
          }

          var form = new URLSearchParams();
          form.append('action', 'accesspdf_scan_batch');
          form.append('nonce', cfg.nonce);
          form.append('offset', String(offset));
          form.append('batch_size', String(batchSize));
          form.append('force', force ? '1' : '0');

          var res = await fetch(cfg.ajaxUrl, {
            method: 'POST',
            credentials: 'same-origin',
            headers: { 'Content-Type': 'application/x-www-form-urlencoded; charset=UTF-8' },
            body: form.toString()
          });

          if (res.status >= 500) {
            if (batchSize > 1) {
              recoverUntil = offset + batchSize;
              batchSize = 1;
              labelEl.textContent = cfg.i18n.retryingOne || ('HTTP ' + res.status + ' on batch — retrying 1 PDF at a time...');
              continue;
            }
            // Single-item scan still hit HTTP 5xx (poison-pill PDF): skip it and keep going!
            skippedCount++;
            offset++;
            resumeOffset = offset;
            if (knownTotal === null) {
              consecutiveUnknownErrors++;
              if (consecutiveUnknownErrors >= 5) {
                throw new Error('HTTP ' + res.status);
              }
            }
            if (knownTotal !== null && knownTotal > 0) {
              var skipPct = Math.min(100, Math.round((offset / knownTotal) * 100));
              countEl.textContent = skipPct + '%';
              barEl.style.width = skipPct + '%';
            }
            labelEl.textContent = cfg.i18n.scanning + ' ' + offset + (knownTotal !== null ? (' / ' + knownTotal) : '') + ' (' + skippedCount + ' ' + (cfg.i18n.skippedNote || 'skipped') + ')';
            continue;
          }

          if (!res.ok) {
            resumeOffset = offset;
            throw new Error('HTTP ' + res.status);
          }

          var json = await res.json();
          if (!json || !json.success || !json.data) {
            resumeOffset = offset;
            throw new Error((json && json.data && json.data.message) || 'Batch scan error');
          }

          consecutiveUnknownErrors = 0;
          var d = json.data;
          knownTotal = typeof d.total === 'number' ? d.total : knownTotal;
          totalCached += (d.batch_cached || 0);

          if (d.total === 0) {
            resumeOffset = 0;
            labelEl.textContent = cfg.i18n.noPdfs;
            countEl.textContent = '100%';
            barEl.style.width = '100%';
            running = false;
            setButtonsDisabled(false);
            return;
          }

          var pct = Math.min(100, Math.round((d.processed / d.total) * 100));
          var notes = [];
          if (totalCached > 0) notes.push(totalCached + ' ' + cfg.i18n.cachedNote);
          if (skippedCount > 0) notes.push(skippedCount + ' ' + (cfg.i18n.skippedNote || 'skipped'));
          labelEl.textContent = cfg.i18n.scanning + ' ' + d.processed + ' / ' + d.total + (notes.length ? ' (' + notes.join(', ') + ')' : '');
          countEl.textContent = pct + '%';
          barEl.style.width = pct + '%';

          if (d.done) {
            resumeOffset = 0;
            labelEl.textContent = cfg.i18n.complete;
            window.location.reload();
            return;
          }

          offset = d.next_offset;
          resumeOffset = offset;
          if (batchSize === 1 && offset >= recoverUntil) {
            batchSize = defaultBatchSize;
          }
        }
      } catch (_err) {
        resumeOffset = offset;
        labelEl.textContent = cfg.i18n.error;
        running = false;
        setButtonsDisabled(false);
      }
    }

    scanBtn.addEventListener('click', function () {
      runBatchScan(false);
    });

    if (forceBtn) {
      forceBtn.addEventListener('click', function () {
        resumeOffset = 0;
        runBatchScan(true);
      });
    }
  }

  document.addEventListener('DOMContentLoaded', initScanner);
})();
