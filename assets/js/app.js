/**
 * ScholarLocal Frontend Interactions
 * Handles automatic PDF/OCR metadata extraction in Admin, real PDF.js rendering
 * with canvas-baked dynamic watermarking, filter auto-submit, accessible admin
 * confirmation modals, and anti-scraping / anti-screenshotting deterrents.
 */
document.addEventListener('DOMContentLoaded', () => {
  // 1. Auto-submit filter checkboxes and sort dropdown on browse.php
  const filterForm = document.getElementById('browseFilterForm');
  if (filterForm) {
    filterForm.querySelectorAll('input[type="checkbox"], select').forEach((el) => {
      el.addEventListener('change', () => filterForm.submit());
    });
  }

  // 2. Accessible in-page confirmation modal for destructive forms (works in browsers & WebViews)
  const confirmForms = document.querySelectorAll('form[data-confirm]');
  if (confirmForms.length > 0) {
    let pendingForm = null;
    let backdrop = document.getElementById('slConfirmModal');

    if (!backdrop) {
      backdrop = document.createElement('div');
      backdrop.id = 'slConfirmModal';
      backdrop.className = 'sl-confirm-backdrop';
      backdrop.hidden = true;
      backdrop.setAttribute('role', 'dialog');
      backdrop.setAttribute('aria-modal', 'true');
      backdrop.setAttribute('aria-labelledby', 'slConfirmTitle');
      backdrop.setAttribute('aria-describedby', 'slConfirmMessage');
      backdrop.innerHTML =
        '<div class="sl-confirm-dialog">' +
          '<p class="eyebrow maroon">CONFIRM ACTION</p>' +
          '<h3 id="slConfirmTitle">Are you sure?</h3>' +
          '<p id="slConfirmMessage"></p>' +
          '<div class="sl-confirm-actions">' +
            '<button type="button" class="outline-button" id="slConfirmCancel">Cancel</button>' +
            '<button type="button" class="sl-confirm-danger" id="slConfirmProceed">Confirm Delete</button>' +
          '</div>' +
        '</div>';
      document.body.appendChild(backdrop);
    }

    const msgEl = document.getElementById('slConfirmMessage');
    const cancelBtn = document.getElementById('slConfirmCancel');
    const proceedBtn = document.getElementById('slConfirmProceed');

    const closeModal = () => {
      backdrop.hidden = true;
      pendingForm = null;
    };

    cancelBtn?.addEventListener('click', closeModal);
    backdrop.addEventListener('click', (ev) => {
      if (ev.target === backdrop) {
        closeModal();
      }
    });
    document.addEventListener('keydown', (ev) => {
      if (ev.key === 'Escape' && !backdrop.hidden) {
        closeModal();
      }
    });

    proceedBtn?.addEventListener('click', () => {
      if (!pendingForm) return;
      const formToSubmit = pendingForm;
      formToSubmit.dataset.confirmed = '1';
      closeModal();
      formToSubmit.submit();
    });

    confirmForms.forEach((form) => {
      form.addEventListener('submit', (e) => {
        if (form.dataset.confirmed === '1') {
          return;
        }
        e.preventDefault();
        pendingForm = form;
        if (msgEl) {
          msgEl.textContent = form.getAttribute('data-confirm') || 'Are you sure you want to proceed?';
        }
        backdrop.hidden = false;
        proceedBtn?.focus();
      });
    });
  }

  // 3. Admin Automatic PDF Text/OCR & Metadata Extraction
  const studyForm = document.getElementById('adminStudyForm');
  const pdfAutoInput = document.getElementById('pdfAutoExtractInput');
  const pdfExtractStatus = document.getElementById('pdfExtractStatus');

  if (studyForm && pdfAutoInput && pdfExtractStatus) {
    const extractUrl = studyForm.getAttribute('data-extract-url') || '';
    const csrfInput = studyForm.querySelector('input[name="csrf_token"]');

    pdfAutoInput.addEventListener('change', async () => {
      const file = pdfAutoInput.files && pdfAutoInput.files[0];
      if (!file || !extractUrl) return;

      if (file.size > 20 * 1024 * 1024) {
        pdfExtractStatus.hidden = false;
        pdfExtractStatus.className = 'pdf-extract-status error';
        pdfExtractStatus.textContent = 'Selected PDF exceeds the 20 MB maximum file size.';
        return;
      }

      pdfExtractStatus.hidden = false;
      pdfExtractStatus.className = 'pdf-extract-status loading';
      pdfExtractStatus.textContent = 'Extracting PDF text and metadata (running automatic Tesseract OCR if scanned)...';

      const formData = new FormData();
      formData.append('pdf_file', file);
      if (csrfInput) {
        formData.append('csrf_token', csrfInput.value);
      }

      try {
        const res = await fetch(extractUrl, {
          method: 'POST',
          body: formData,
          credentials: 'same-origin',
        });
        const data = await res.json();
        if (!res.ok || !data.ok) {
          throw new Error(data.error || 'Could not extract PDF metadata.');
        }

        const meta = data.metadata || {};
        const setField = (selector, val) => {
          const el = studyForm.querySelector(selector);
          if (el && val !== null && val !== undefined && String(val).trim() !== '') {
            el.value = String(val).trim();
          }
        };

        setField('input[name="title"]', meta.title);
        setField('input[name="authors"]', meta.authors);
        setField('select[name="program"]', meta.program);
        setField('input[name="year"]', meta.year);
        setField('input[name="keywords"]', meta.keywords);
        setField('textarea[name="abstract"]', meta.abstract);

        const methodLabel = data.ocr_used
          ? 'Tesseract OCR (scanned PDF)'
          : (data.extraction_method === 'digital' ? 'Digital PDF text' : 'No text detected');
        const missing = Array.isArray(meta.missing_fields) ? meta.missing_fields : [];

        if (missing.length > 0) {
          pdfExtractStatus.className = 'pdf-extract-status warning';
          pdfExtractStatus.textContent = `Extracted ${data.char_count || 0} chars via ${methodLabel}. Review and complete missing fields manually: ${missing.join(', ')}.`;
        } else {
          pdfExtractStatus.className = 'pdf-extract-status success';
          pdfExtractStatus.textContent = `Auto-populated all metadata (${data.char_count || 0} chars via ${methodLabel}). Please validate before publishing.`;
        }
      } catch (err) {
        pdfExtractStatus.className = 'pdf-extract-status error';
        pdfExtractStatus.textContent = `${err.message || 'Automatic extraction failed.'} Please enter metadata manually as fallback.`;
      }
    });
  }

  // 4. Protected PDF Viewer (real PDF.js rendering + canvas-baked watermark + anti-scraping)
  const pdfViewer = document.getElementById('protectedPdfViewer');
  const pdfCanvas = document.getElementById('pdfRenderCanvas');
  const pdfPage = document.getElementById('pdfPagePreview');
  const pdfPrivacyVeil = document.getElementById('pdfPrivacyVeil');
  const zoomLabel = document.getElementById('pdfZoomLabel');
  const pageLabel = document.getElementById('pdfPageLabel');
  const pageNumFooter = document.getElementById('pdfPageFooter');
  const btnZoomIn = document.getElementById('btnZoomIn');
  const btnZoomOut = document.getElementById('btnZoomOut');
  const btnPrevPage = document.getElementById('btnPrevPage');
  const btnNextPage = document.getElementById('btnNextPage');

  let zoom = 100;
  let currentPage = 1;
  let totalPages = 1;
  let pdfDoc = null;
  let isRendering = false;
  let pendingPage = null;

  const updateToolbar = () => {
    if (zoomLabel) zoomLabel.textContent = `${zoom}%`;
    if (pageLabel) pageLabel.textContent = `${currentPage} / ${totalPages}`;
    if (pageNumFooter) pageNumFooter.textContent = String(currentPage);
    if (btnPrevPage) btnPrevPage.disabled = !pdfDoc || currentPage <= 1;
    if (btnNextPage) btnNextPage.disabled = !pdfDoc || currentPage >= totalPages;
  };

  const bakeCanvasWatermark = (ctx, width, height, text) => {
    if (!text) return;
    ctx.save();
    ctx.font = '600 13px "Source Sans 3", sans-serif';
    ctx.fillStyle = 'rgba(104, 15, 29, 0.14)';
    ctx.textAlign = 'center';
    ctx.translate(width / 2, height / 2);
    ctx.rotate(-Math.PI / 6);
    const stepX = 380;
    const stepY = 160;
    for (let y = -height; y <= height; y += stepY) {
      for (let x = -width; x <= width; x += stepX) {
        ctx.fillText(text, x, y);
      }
    }
    ctx.restore();
  };

  const renderPdfPage = (num) => {
    if (!pdfDoc || !pdfCanvas) return;
    isRendering = true;
    const watermarkText = pdfViewer ? (pdfViewer.getAttribute('data-watermark') || '') : '';
    pdfDoc.getPage(num).then((page) => {
      const scale = (zoom / 100) * 1.25;
      const viewport = page.getViewport({ scale });
      const ctx = pdfCanvas.getContext('2d');
      pdfCanvas.height = viewport.height;
      pdfCanvas.width = viewport.width;

      const renderTask = page.render({ canvasContext: ctx, viewport });
      return renderTask.promise.then(() => {
        bakeCanvasWatermark(ctx, pdfCanvas.width, pdfCanvas.height, watermarkText);
      });
    }).then(() => {
      isRendering = false;
      updateToolbar();
      if (pendingPage !== null) {
        const next = pendingPage;
        pendingPage = null;
        renderPdfPage(next);
      }
    }).catch(() => {
      isRendering = false;
    });
  };

  const queueRenderPage = (num) => {
    if (isRendering) {
      pendingPage = num;
    } else {
      renderPdfPage(num);
    }
  };

  const applyFallbackZoom = () => {
    if (pdfPage) {
      pdfPage.style.transform = `scale(${zoom / 100})`;
    }
    updateToolbar();
  };

  if (pdfViewer) {
    // Anti-scraping, print, copy, and screenshot deterrents inside protected PDF viewer
    pdfViewer.addEventListener('contextmenu', (e) => e.preventDefault());
    pdfViewer.addEventListener('dragstart', (e) => e.preventDefault());
    pdfViewer.addEventListener('selectstart', (e) => e.preventDefault());
    pdfViewer.addEventListener('copy', (e) => e.preventDefault());

    const pdfUrl = pdfViewer.getAttribute('data-pdf-url') || '';
    if (pdfUrl) {
      document.addEventListener('keydown', (e) => {
        const key = (e.key || '').toLowerCase();
        if ((e.ctrlKey || e.metaKey) && (key === 's' || key === 'p' || key === 'u')) {
          e.preventDefault();
        }
        if (key === 'printscreen' && pdfPrivacyVeil) {
          pdfPrivacyVeil.hidden = false;
          setTimeout(() => {
            if (document.hasFocus()) pdfPrivacyVeil.hidden = true;
          }, 1500);
        }
      });

      if (pdfPrivacyVeil) {
        window.addEventListener('blur', () => {
          pdfPrivacyVeil.hidden = false;
        });
        window.addEventListener('focus', () => {
          pdfPrivacyVeil.hidden = true;
        });
      }
    }

    if (pdfUrl && pdfCanvas && typeof window.pdfjsLib !== 'undefined') {
      window.pdfjsLib.GlobalWorkerOptions.workerSrc =
        'https://cdn.jsdelivr.net/npm/pdfjs-dist@3.11.174/build/pdf.worker.min.js';

      window.pdfjsLib.getDocument({ url: pdfUrl, withCredentials: true }).promise
        .then((doc) => {
          pdfDoc = doc;
          totalPages = doc.numPages || 1;
          currentPage = 1;
          if (pdfPage) pdfPage.hidden = true;
          pdfCanvas.hidden = false;
          updateToolbar();
          renderPdfPage(currentPage);
        })
        .catch(() => {
          updateToolbar();
        });
    } else {
      updateToolbar();
    }

    btnZoomIn?.addEventListener('click', () => {
      zoom = Math.min(200, zoom + 25);
      if (pdfDoc) {
        queueRenderPage(currentPage);
      } else {
        applyFallbackZoom();
      }
    });

    btnZoomOut?.addEventListener('click', () => {
      zoom = Math.max(50, zoom - 25);
      if (pdfDoc) {
        queueRenderPage(currentPage);
      } else {
        applyFallbackZoom();
      }
    });

    btnPrevPage?.addEventListener('click', () => {
      if (!pdfDoc || currentPage <= 1) return;
      currentPage -= 1;
      queueRenderPage(currentPage);
    });

    btnNextPage?.addEventListener('click', () => {
      if (!pdfDoc || currentPage >= totalPages) return;
      currentPage += 1;
      queueRenderPage(currentPage);
    });
  }
});