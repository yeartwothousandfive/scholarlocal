/**
 * ScholarLocal Frontend Interactions (v1.2.0)
 * Handles:
 *  1. Browse filter auto-submit & mobile collapsible filter drawer
 *  2. Password visibility toggles
 *  3. Student / Faculty signup role toggle
 *  4. 6-digit OTP input boxes & expiry/resend timers
 *  5. Native-app Admin mobile navigation drawer
 *  6. Accessible in-page confirmation modal for destructive forms
 *  7. Admin automatic PDF/OCR metadata extraction
 *  8. Real PDF.js rendering with canvas-baked dynamic watermarking & anti-scraping
 */
document.addEventListener('DOMContentLoaded', () => {
  // 1. Auto-submit filter checkboxes on browse.php + mobile filter toggle
  const filterForm = document.getElementById('browseFilterForm');
  if (filterForm) {
    filterForm.querySelectorAll('input[type="checkbox"], select').forEach((el) => {
      el.addEventListener('change', () => filterForm.submit());
    });
  }

  const filterToggleBtn = document.getElementById('mobileFilterToggle');
  const filterSidebar = document.getElementById('filterSidebar');
  if (filterToggleBtn && filterSidebar) {
    filterToggleBtn.addEventListener('click', () => {
      const open = filterSidebar.classList.toggle('is-open');
      filterToggleBtn.setAttribute('aria-expanded', open ? 'true' : 'false');
    });
  }

  // 2. Password visibility toggles across all auth & account forms
  document.querySelectorAll('.toggle-password').forEach((btn) => {
    btn.addEventListener('click', () => {
      const input = btn.parentElement?.querySelector('input');
      if (!input) return;
      const show = input.type === 'password';
      input.type = show ? 'text' : 'password';
      btn.setAttribute('aria-pressed', show ? 'true' : 'false');
      btn.setAttribute('aria-label', show ? 'Hide password' : 'Show password');
      const eye = btn.querySelector('.icon-eye');
      const eyeOff = btn.querySelector('.icon-eye-off');
      if (eye) eye.style.display = show ? 'none' : '';
      if (eyeOff) eyeOff.style.display = show ? '' : 'none';
    });
  });

  // 3. Student / Faculty segmented toggle on login.php signup form
  const roleToggle = document.getElementById('signupRoleToggle');
  if (roleToggle) {
    const idLabel = document.getElementById('signupIdLabel');
    const idInput = document.getElementById('signupIdInput');
    const emailInput = document.getElementById('signupEmailInput');
    const updateSignupHints = (val) => {
      const isFaculty = val === 'faculty';
      if (idLabel) idLabel.textContent = isFaculty ? 'Faculty ID' : 'Student Number';
      if (idInput) idInput.placeholder = isFaculty ? 'FAC-00105' : '2024-00000-MN-0';
      if (emailInput) emailInput.placeholder = isFaculty ? 'name@pup.edu.ph' : 'name@iskolarngbayan.pup.edu.ph';
    };
    roleToggle.querySelectorAll('input[name="account_type"]').forEach((radio) => {
      radio.addEventListener('change', () => {
        if (radio.checked) updateSignupHints(radio.value);
      });
    });
  }

  // 4. Unified 6-digit OTP input & countdown handler (verify.php & forgot-password.php)
  const otpForm = document.querySelector('form[data-otp-form="1"]');
  if (otpForm) {
    const boxes = Array.prototype.slice.call(otpForm.querySelectorAll('#otp input'));
    const otpContainer = document.getElementById('otp');
    const hidden = document.getElementById('code');
    const submitBtn = document.getElementById('verify-btn');

    if (boxes.length === 6 && hidden) {
      const value = () => boxes.map((b) => b.value).join('');
      const sync = () => {
        boxes.forEach((b) => b.classList.toggle('filled', !!b.value));
        hidden.value = value();
        if (submitBtn) submitBtn.disabled = value().length !== 6;
      };

      boxes.forEach((b, i) => {
        b.addEventListener('input', () => {
          b.value = b.value.replace(/\D/g, '').slice(-1);
          otpContainer?.classList.remove('error');
          if (b.value && i < 5) boxes[i + 1].focus();
          sync();
        });
        b.addEventListener('keydown', (e) => {
          if (e.key === 'Backspace' && !b.value && i > 0) {
            boxes[i - 1].value = '';
            boxes[i - 1].focus();
            sync();
          }
          if (e.key === 'ArrowLeft' && i > 0) boxes[i - 1].focus();
          if (e.key === 'ArrowRight' && i < 5) boxes[i + 1].focus();
        });
        b.addEventListener('focus', () => b.select());
        b.addEventListener('paste', (e) => {
          e.preventDefault();
          const d = ((e.clipboardData || window.clipboardData).getData('text') || '')
            .replace(/\D/g, '')
            .slice(0, 6);
          d.split('').forEach((c, k) => {
            if (boxes[k]) boxes[k].value = c;
          });
          if (d.length) boxes[Math.min(d.length, 5)].focus();
          sync();
        });
      });

      otpForm.addEventListener('submit', sync);
      sync();
    }

    const expiryEl = document.getElementById('expiry');
    const resendEl = document.getElementById('resend');
    if (expiryEl || resendEl) {
      let expiresIn = expiryEl ? (parseInt(expiryEl.dataset.seconds || '0', 10) || 0) : 0;
      let resendIn = resendEl ? (parseInt(resendEl.dataset.seconds || '0', 10) || 0) : 0;
      const fmt = (s) => `${Math.floor(s / 60)}:${`0${s % 60}`.slice(-2)}`;
      const paint = () => {
        if (expiryEl) {
          expiryEl.textContent = expiresIn > 0 ? `Code expires in ${fmt(expiresIn)}` : 'Code expired';
        }
        if (resendEl) {
          resendEl.disabled = resendIn > 0;
          resendEl.textContent = resendIn > 0 ? `Resend code in ${resendIn}s` : 'Resend code';
        }
      };
      paint();
      setInterval(() => {
        if (expiresIn > 0) expiresIn--;
        if (resendIn > 0) resendIn--;
        paint();
      }, 1000);
    }
  }

  // 5. Native-app Admin mobile navigation drawer
  const adminSidebar = document.getElementById('adminSidebar');
  const adminBackdrop = document.getElementById('adminDrawerBackdrop');
  const adminOpenBtn = document.getElementById('adminDrawerOpen');
  const adminCloseBtn = document.getElementById('adminDrawerClose');
  const adminExtraOpenBtns = document.querySelectorAll('[data-open-admin-drawer="1"]');

  if (adminSidebar && adminBackdrop) {
    const setDrawer = (open) => {
      adminSidebar.classList.toggle('drawer-open', open);
      adminBackdrop.hidden = !open;
      document.body.classList.toggle('drawer-locked', open);
      adminOpenBtn?.setAttribute('aria-expanded', open ? 'true' : 'false');
      if (open) {
        adminCloseBtn?.focus();
      }
    };

    adminOpenBtn?.addEventListener('click', () => setDrawer(true));
    adminExtraOpenBtns.forEach((btn) => btn.addEventListener('click', () => setDrawer(true)));
    adminCloseBtn?.addEventListener('click', () => setDrawer(false));
    adminBackdrop.addEventListener('click', () => setDrawer(false));
    document.addEventListener('keydown', (e) => {
      if (e.key === 'Escape' && adminSidebar.classList.contains('drawer-open')) {
        setDrawer(false);
      }
    });
  }

  // 6. Accessible in-page confirmation modal for destructive forms (works in browsers & WebViews)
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

  // 7. Admin Automatic PDF Text/OCR & Metadata Extraction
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
      pdfExtractStatus.textContent = 'Extracting full-document PDF text and metadata (running automatic Tesseract OCR if scanned)...';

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
          : (data.extraction_method === 'digital' ? 'Full digital PDF text' : 'No text detected');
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

  // 8. Protected PDF Viewer (real PDF.js rendering + canvas-baked watermark + anti-scraping)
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