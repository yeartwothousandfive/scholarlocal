/**
 * ScholarLocal Frontend Interactions (v1.3.0)
 * Handles:
 *  0. Global top loading progress bar & universal form/button busy feedback
 *  1. Browse filter auto-submit & mobile collapsible filter drawer
 *  2. Password visibility toggles
 *  3. Student / Faculty signup role toggle
 *  4. 6-digit OTP input boxes & expiry/resend timers
 *  5. Native-app Admin mobile navigation drawer
 *  6. Accessible in-page confirmation modal for destructive forms
 *  7. Dynamic multi-author text fields & Admin automatic PDF/OCR metadata extraction
 *  8. Responsive mobile-safe PDF.js rendering with canvas-baked dynamic watermarking & anti-scraping
 */
document.addEventListener('DOMContentLoaded', () => {
  // 0. Global Top Loading Progress Bar & Universal Button Busy Indicator
  let loaderEl = document.getElementById('slGlobalLoader');
  if (!loaderEl) {
    loaderEl = document.createElement('div');
    loaderEl.id = 'slGlobalLoader';
    loaderEl.className = 'sl-global-loader';
    loaderEl.setAttribute('role', 'progressbar');
    loaderEl.setAttribute('aria-label', 'Loading');
    loaderEl.setAttribute('aria-hidden', 'true');
    loaderEl.innerHTML = '<div class="sl-global-loader-bar"></div>';
    document.body.prepend(loaderEl);
  }

  let pulseTimer = null;
  const loader = {
    start() {
      if (pulseTimer) {
        clearTimeout(pulseTimer);
        pulseTimer = null;
      }
      loaderEl.classList.add('is-active');
      loaderEl.setAttribute('aria-hidden', 'false');
    },
    done() {
      if (pulseTimer) {
        clearTimeout(pulseTimer);
        pulseTimer = null;
      }
      loaderEl.classList.remove('is-active');
      loaderEl.setAttribute('aria-hidden', 'true');
    },
    pulse(ms = 2200) {
      this.start();
      pulseTimer = setTimeout(() => this.done(), ms);
    },
  };
  window.ScholarLocalLoader = loader;

  const origBtnNodes = new WeakMap();

  const setButtonLoading = (btn, customLabel = '') => {
    if (!btn || btn.dataset.slLoading === '1') return;
    btn.dataset.slLoading = '1';
    origBtnNodes.set(btn, Array.from(btn.childNodes));
    btn.classList.add('is-loading');
    const label = customLabel || btn.getAttribute('data-loading-label') || btn.textContent.trim() || 'Working...';
    const spinner = document.createElement('span');
    spinner.className = 'sl-btn-spinner';
    spinner.setAttribute('aria-hidden', 'true');
    const labelSpan = document.createElement('span');
    labelSpan.textContent = label;
    btn.replaceChildren(spinner, labelSpan);
    // Defer disabling by 1 tick so form submission still includes button name/value
    setTimeout(() => {
      btn.disabled = true;
    }, 0);
  };

  const resetAllLoadingStates = () => {
    loader.done();
    document.querySelectorAll('[data-sl-loading="1"]').forEach((btn) => {
      const saved = origBtnNodes.get(btn);
      if (saved) {
        btn.replaceChildren(...saved);
        origBtnNodes.delete(btn);
      }
      btn.disabled = false;
      btn.classList.remove('is-loading');
      delete btn.dataset.slLoading;
    });
  };

  window.addEventListener('pageshow', resetAllLoadingStates);

  // Track which submit button was clicked on multi-button forms (e.g., Approve / Deny)
  document.addEventListener('click', (e) => {
    const submitBtn = e.target.closest('button[type="submit"], input[type="submit"], button:not([type])');
    if (submitBtn && submitBtn.form) {
      submitBtn.form._lastSubmitter = submitBtn;
    }

    // Internal navigation link loading line
    const link = e.target.closest('a[href]');
    if (!link) return;
    if (e.metaKey || e.ctrlKey || e.shiftKey || e.altKey || e.button !== 0) return;
    if (link.target === '_blank' || link.hasAttribute('download')) {
      loader.pulse(1800);
      return;
    }
    const href = link.getAttribute('href') || '';
    if (!href || href.startsWith('#') || href.startsWith('javascript:') || href.startsWith('mailto:') || href.startsWith('tel:')) {
      return;
    }
    if (link.getAttribute('data-download-link') === '1' || href.includes('download-pdf.php') || href.includes('export-audit.php')) {
      loader.pulse(2400);
      return;
    }
    try {
      const dest = new URL(href, window.location.href);
      if (dest.origin === window.location.origin) {
        loader.start();
      }
    } catch (_) {
      // Ignore malformed hrefs
    }
  });

  // Universal form submit loading line & button spinner
  document.addEventListener('submit', (e) => {
    const form = e.target;
    if (!(form instanceof HTMLFormElement)) return;
    // Skip if a confirmation modal cancelled submission
    if (e.defaultPrevented) return;
    if (form.hasAttribute('data-confirm') && form.dataset.confirmed !== '1') return;

    if (form.getAttribute('data-download-form') === '1') {
      loader.pulse(2400);
      return;
    }

    loader.start();
    const submitter = e.submitter || form._lastSubmitter || form.querySelector('button[type="submit"]');
    if (submitter && submitter.tagName === 'BUTTON') {
      setButtonLoading(submitter);
    }
  });

  // 1. Auto-submit filter checkboxes/sort on browse.php, mobile filter toggle & TomSelect init
  if (typeof window.TomSelect !== 'undefined') {
    document.querySelectorAll('select.fancy-select').forEach((el) => {
      new window.TomSelect(el, {
        controlInput: null,
        allowEmptyOption: true,
        dropdownParent: 'body',
      });
    });
  }

  document.querySelectorAll('select[data-auto-submit="1"]').forEach((sel) => {
    sel.addEventListener('change', () => {
      if (sel.form) {
        loader.start();
        sel.form.submit();
      }
    });
  });

  const filterForm = document.getElementById('browseFilterForm');
  if (filterForm) {
    filterForm.querySelectorAll('input[type="checkbox"], select').forEach((el) => {
      el.addEventListener('change', () => {
        loader.start();
        filterForm.submit();
      });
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
          const digits = b.value.replace(/\D/g, '');
          otpContainer?.classList.remove('error');
          if (digits.length > 1) {
            // Handle OS SMS/email OTP autofill (inserts all 6 digits into box 1)
            const spread = digits.slice(0, 6 - i);
            spread.split('').forEach((ch, offset) => {
              if (boxes[i + offset]) boxes[i + offset].value = ch;
            });
            boxes[Math.min(i + spread.length, 5)].focus();
          } else {
            b.value = digits;
            if (b.value && i < 5) boxes[i + 1].focus();
          }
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
      if (expiresIn > 0 || resendIn > 0) {
        const countdownId = setInterval(() => {
          if (expiresIn > 0) expiresIn--;
          if (resendIn > 0) resendIn--;
          paint();
          if (expiresIn <= 0 && resendIn <= 0) {
            clearInterval(countdownId);
          }
        }, 1000);
      }
    }
  }

  // Shared focusable selector for accessible modal & mobile drawer focus traps
  const FOCUSABLE_SEL = 'a[href], button:not([disabled]), input:not([disabled]):not([type="hidden"]), select:not([disabled]), textarea:not([disabled]), [tabindex]:not([tabindex="-1"])';

  const trapFocusIn = (container, e) => {
    if (e.key !== 'Tab') return;
    const focusables = Array.from(container.querySelectorAll(FOCUSABLE_SEL)).filter(
      (el) => el.offsetParent !== null
    );
    if (focusables.length === 0) return;
    const first = focusables[0];
    const last = focusables[focusables.length - 1];
    if (e.shiftKey && document.activeElement === first) {
      e.preventDefault();
      last.focus();
    } else if (!e.shiftKey && document.activeElement === last) {
      e.preventDefault();
      first.focus();
    }
  };

  // 5. Native-app Admin mobile navigation drawer (with inert off-screen state & focus trap)
  const adminSidebar = document.getElementById('adminSidebar');
  const adminBackdrop = document.getElementById('adminDrawerBackdrop');
  const adminOpenBtn = document.getElementById('adminDrawerOpen');
  const adminCloseBtn = document.getElementById('adminDrawerClose');
  const adminExtraOpenBtns = document.querySelectorAll('[data-open-admin-drawer="1"]');

  if (adminSidebar && adminBackdrop) {
    const mobileMedia = window.matchMedia('(max-width: 960px)');
    let drawerTrigger = null;

    const syncDrawerInert = () => {
      const isOpen = adminSidebar.classList.contains('drawer-open');
      if (mobileMedia.matches && !isOpen) {
        adminSidebar.setAttribute('inert', '');
        adminSidebar.setAttribute('aria-hidden', 'true');
      } else {
        adminSidebar.removeAttribute('inert');
        adminSidebar.removeAttribute('aria-hidden');
      }
    };

    const setDrawer = (open, trigger = null) => {
      if (open) {
        drawerTrigger = trigger || document.activeElement;
      }
      adminSidebar.classList.toggle('drawer-open', open);
      adminBackdrop.hidden = !open;
      document.body.classList.toggle('drawer-locked', open);
      adminOpenBtn?.setAttribute('aria-expanded', open ? 'true' : 'false');
      adminExtraOpenBtns.forEach((btn) => btn.setAttribute('aria-expanded', open ? 'true' : 'false'));
      syncDrawerInert();
      if (open) {
        adminCloseBtn?.focus();
      } else if (drawerTrigger && typeof drawerTrigger.focus === 'function') {
        drawerTrigger.focus();
        drawerTrigger = null;
      }
    };

    syncDrawerInert();
    mobileMedia.addEventListener('change', () => {
      if (!mobileMedia.matches && adminSidebar.classList.contains('drawer-open')) {
        setDrawer(false);
      } else {
        syncDrawerInert();
      }
    });

    adminOpenBtn?.addEventListener('click', () => setDrawer(true, adminOpenBtn));
    adminExtraOpenBtns.forEach((btn) => btn.addEventListener('click', () => setDrawer(true, btn)));
    adminCloseBtn?.addEventListener('click', () => setDrawer(false));
    adminBackdrop.addEventListener('click', () => setDrawer(false));
    document.addEventListener('keydown', (e) => {
      if (!adminSidebar.classList.contains('drawer-open')) return;
      if (e.key === 'Escape') {
        setDrawer(false);
      } else {
        trapFocusIn(adminSidebar, e);
      }
    });
  }

  // 6. Accessible in-page confirmation modal for destructive forms (focus trap + safe Cancel default)
  const confirmForms = document.querySelectorAll('form[data-confirm]');
  if (confirmForms.length > 0) {
    let pendingForm = null;
    let pendingSubmitter = null;
    let modalTrigger = null;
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
          '<h2 id="slConfirmTitle">Are you sure?</h2>' +
          '<p id="slConfirmMessage"></p>' +
          '<div class="sl-confirm-actions">' +
            '<button type="button" class="outline-button" id="slConfirmCancel">Cancel</button>' +
            '<button type="button" class="sl-confirm-danger" id="slConfirmProceed">Confirm Delete</button>' +
          '</div>' +
        '</div>';
      document.body.appendChild(backdrop);
    }

    const titleEl = document.getElementById('slConfirmTitle');
    const msgEl = document.getElementById('slConfirmMessage');
    const cancelBtn = document.getElementById('slConfirmCancel');
    const proceedBtn = document.getElementById('slConfirmProceed');

    const closeModal = (restoreFocus = true) => {
      backdrop.hidden = true;
      document.body.classList.remove('drawer-locked');
      pendingForm = null;
      pendingSubmitter = null;
      if (restoreFocus && modalTrigger && typeof modalTrigger.focus === 'function') {
        modalTrigger.focus();
      }
      modalTrigger = null;
    };

    cancelBtn?.addEventListener('click', () => closeModal(true));
    backdrop.addEventListener('click', (ev) => {
      if (ev.target === backdrop) {
        closeModal(true);
      }
    });
    document.addEventListener('keydown', (ev) => {
      if (backdrop.hidden) return;
      if (ev.key === 'Escape') {
        closeModal(true);
      } else {
        trapFocusIn(backdrop, ev);
      }
    });

    proceedBtn?.addEventListener('click', () => {
      if (!pendingForm) return;
      const formToSubmit = pendingForm;
      const submitterToUse = pendingSubmitter;
      formToSubmit.dataset.confirmed = '1';
      closeModal(false);
      loader.start();
      if (submitterToUse && typeof formToSubmit.requestSubmit === 'function') {
        formToSubmit.requestSubmit(submitterToUse);
      } else {
        formToSubmit.submit();
      }
    });

    confirmForms.forEach((form) => {
      form.addEventListener('submit', (e) => {
        if (form.dataset.confirmed === '1') {
          return;
        }
        e.preventDefault();
        pendingForm = form;
        pendingSubmitter = e.submitter || form._lastSubmitter || null;
        modalTrigger = pendingSubmitter || document.activeElement;
        if (titleEl) {
          titleEl.textContent = form.getAttribute('data-confirm-title') || 'Are you sure?';
        }
        if (msgEl) {
          msgEl.textContent = form.getAttribute('data-confirm') || 'Are you sure you want to proceed?';
        }
        if (proceedBtn) {
          proceedBtn.textContent = form.getAttribute('data-confirm-label') || 'Confirm Delete';
        }
        backdrop.hidden = false;
        document.body.classList.add('drawer-locked');
        // Focus Cancel by default to prevent accidental destructive confirmation via Enter
        (cancelBtn || proceedBtn)?.focus();
      });
    });
  }

  // 7. Dynamic Multi-Author Fields & Admin Automatic PDF Text/OCR Metadata Extraction
  const authorsListEl = document.getElementById('authorsList');
  const addAuthorBtn = document.getElementById('addAuthorBtn');
  const authorsCountBadge = document.getElementById('authorsCountBadge');

  const createAuthorRow = (val = '', idx = 1) => {
    const row = document.createElement('div');
    row.className = 'author-input-row';

    const badge = document.createElement('span');
    badge.className = 'author-index';
    badge.setAttribute('aria-hidden', 'true');
    badge.textContent = String(idx);

    const input = document.createElement('input');
    input.name = 'authors[]';
    input.type = 'text';
    input.maxLength = 120;
    input.required = idx === 1;
    input.value = val;
    input.placeholder = `Author ${idx} (e.g., Dela Cruz, Juan M.)`;
    input.setAttribute('aria-label', `Author ${idx}`);

    const removeBtn = document.createElement('button');
    removeBtn.type = 'button';
    removeBtn.className = 'author-remove-btn';
    removeBtn.setAttribute('aria-label', 'Remove author');
    removeBtn.title = 'Remove author';
    removeBtn.innerHTML = '&times;';

    row.appendChild(badge);
    row.appendChild(input);
    row.appendChild(removeBtn);
    return row;
  };

  const syncAuthorsRows = () => {
    if (!authorsListEl) return;
    const rows = Array.from(authorsListEl.querySelectorAll('.author-input-row'));
    rows.forEach((row, i) => {
      const idx = i + 1;
      const badge = row.querySelector('.author-index');
      const inp = row.querySelector('input');
      const rem = row.querySelector('.author-remove-btn');
      if (badge) badge.textContent = String(idx);
      if (inp) {
        inp.required = i === 0;
        inp.placeholder = `Author ${idx} (e.g., Dela Cruz, Juan M.)`;
        inp.setAttribute('aria-label', `Author ${idx}`);
      }
      if (rem) {
        rem.disabled = rows.length <= 1;
      }
    });
    if (authorsCountBadge) {
      authorsCountBadge.textContent = `(${rows.length})`;
    }
  };

  const setAuthorsList = (list) => {
    if (!authorsListEl) return;
    const cleaned = Array.isArray(list)
      ? list.map((a) => String(a || '').trim()).filter((a) => a !== '')
      : [];
    const values = cleaned.length > 0 ? cleaned : [''];
    authorsListEl.innerHTML = '';
    values.forEach((name, idx) => {
      authorsListEl.appendChild(createAuthorRow(name, idx + 1));
    });
    syncAuthorsRows();
  };

  if (authorsListEl) {
    syncAuthorsRows();
    addAuthorBtn?.addEventListener('click', () => {
      const nextIdx = authorsListEl.querySelectorAll('.author-input-row').length + 1;
      const newRow = createAuthorRow('', nextIdx);
      authorsListEl.appendChild(newRow);
      syncAuthorsRows();
      newRow.querySelector('input')?.focus();
    });
    authorsListEl.addEventListener('click', (e) => {
      const btn = e.target.closest('.author-remove-btn');
      if (!btn) return;
      const rows = authorsListEl.querySelectorAll('.author-input-row');
      const row = btn.closest('.author-input-row');
      if (!row) return;
      if (rows.length <= 1) {
        const inp = row.querySelector('input');
        if (inp) inp.value = '';
      } else {
        row.remove();
      }
      syncAuthorsRows();
    });
  }

  const studyForm = document.getElementById('adminStudyForm');
  const pdfAutoInput = document.getElementById('pdfAutoExtractInput');
  const pdfExtractStatus = document.getElementById('pdfExtractStatus');
  const extractTokenInput = document.getElementById('extractTokenInput');

  if (studyForm && pdfAutoInput && pdfExtractStatus) {
    const extractUrl = studyForm.getAttribute('data-extract-url') || '';
    const csrfInput = studyForm.querySelector('input[name="csrf_token"]');
    const publishBtn = studyForm.querySelector('button[type="submit"]');
    let extractAbort = null;
    let extractSeq = 0;

    pdfAutoInput.addEventListener('change', async () => {
      const file = pdfAutoInput.files && pdfAutoInput.files[0];
      if (!file || !extractUrl) return;

      if (extractAbort) {
        extractAbort.abort();
      }
      extractAbort = new AbortController();
      const mySeq = ++extractSeq;

      if (extractTokenInput) {
        extractTokenInput.value = '';
      }

      if (file.size > 20 * 1024 * 1024) {
        pdfExtractStatus.hidden = false;
        pdfExtractStatus.className = 'pdf-extract-status error';
        pdfExtractStatus.textContent = 'Selected PDF exceeds the 20 MB maximum file size.';
        return;
      }

      if (publishBtn) publishBtn.disabled = true;
      loader.start();
      const startedAt = Date.now();
      pdfExtractStatus.hidden = false;
      pdfExtractStatus.className = 'pdf-extract-status loading';
      pdfExtractStatus.innerHTML =
        '<div class="sl-inline-progress"><div class="sl-inline-progress-bar"></div></div>' +
        '<span class="sl-extract-msg">Extracting full-document PDF text, authors, and abstract (0s)...</span>';

      const msgSpan = pdfExtractStatus.querySelector('.sl-extract-msg');
      const timerId = setInterval(() => {
        const secs = Math.floor((Date.now() - startedAt) / 1000);
        if (msgSpan) {
          msgSpan.textContent = secs >= 4
            ? `Extracting full-document PDF text & running OCR if scanned (${secs}s)...`
            : `Extracting full-document PDF text, authors, and abstract (${secs}s)...`;
        }
      }, 1000);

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
          signal: extractAbort.signal,
        });
        if (mySeq !== extractSeq) return;

        if (res.status === 401 || res.status === 403) {
          throw new Error('Your admin session or security token expired. Please refresh this page before publishing.');
        }

        const ct = res.headers.get('content-type') || '';
        let data = null;
        if (ct.includes('application/json')) {
          data = await res.json();
        }
        if (!res.ok || !data || !data.ok) {
          throw new Error((data && data.error) || `Server returned HTTP ${res.status} while extracting PDF metadata.`);
        }

        if (extractTokenInput && data.extract_token) {
          extractTokenInput.value = String(data.extract_token);
        }

        const meta = data.metadata || {};
        const setField = (selector, val) => {
          const el = studyForm.querySelector(selector);
          if (el && val !== null && val !== undefined && String(val).trim() !== '') {
            el.value = String(val).trim();
          }
        };

        setField('input[name="title"]', meta.title);
        setField('select[name="program"]', meta.program);
        setField('input[name="year"]', meta.year);
        setField('input[name="keywords"]', meta.keywords);
        setField('textarea[name="abstract"]', meta.abstract);

        // Populate dynamic multi-author text fields automatically
        if (Array.isArray(meta.authors_list) && meta.authors_list.length > 0) {
          setAuthorsList(meta.authors_list);
        } else if (meta.authors && String(meta.authors).trim() !== '') {
          setAuthorsList([String(meta.authors).trim()]);
        }

        const methodLabel = data.ocr_used
          ? 'Tesseract OCR (scanned PDF)'
          : (data.extraction_method === 'digital' ? 'Full digital PDF text' : 'No text detected');
        const missing = Array.isArray(meta.missing_fields) ? meta.missing_fields : [];
        const authorCount = Array.isArray(meta.authors_list) ? meta.authors_list.length : 0;
        const absSourceMap = {
          background: ' (abstract filled from Background of the Study)',
          summary: ' (abstract filled from Executive/Project Summary)',
          introduction: ' (abstract filled from Introduction)',
          rationale: ' (abstract filled from Rationale/Overview)',
          fallback_prose: ' (abstract filled from opening study summary)',
        };
        const absNote = absSourceMap[meta.abstract_source] || '';
        const secLabel = data.elapsed_ms ? ` in ${(data.elapsed_ms / 1000).toFixed(2)}s` : '';

        if (missing.length > 0) {
          pdfExtractStatus.className = 'pdf-extract-status warning';
          pdfExtractStatus.textContent = `Extracted ${data.char_count || 0} chars${secLabel} via ${methodLabel} (${authorCount} author${authorCount === 1 ? '' : 's'} detected)${absNote}. Complete missing fields manually: ${missing.join(', ')}.`;
        } else {
          pdfExtractStatus.className = 'pdf-extract-status success';
          pdfExtractStatus.textContent = `Auto-populated all metadata${secLabel} (${data.char_count || 0} chars, ${authorCount} author${authorCount === 1 ? '' : 's'} via ${methodLabel})${absNote}. Validate before publishing.`;
        }
      } catch (err) {
        if (err && err.name === 'AbortError') return;
        if (mySeq !== extractSeq) return;
        pdfExtractStatus.className = 'pdf-extract-status error';
        pdfExtractStatus.textContent = `${err.message || 'Automatic extraction failed.'} Please enter metadata manually as fallback.`;
      } finally {
        clearInterval(timerId);
        if (mySeq === extractSeq) {
          if (publishBtn) publishBtn.disabled = false;
          loader.done();
        }
      }
    });
  }

  // 8. Protected PDF Viewer (responsive mobile fit-to-width + canvas-baked watermark + anti-scraping)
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
    const fontSize = Math.max(11, Math.round(width / 55));
    ctx.font = `600 ${fontSize}px "Source Sans 3", sans-serif`;
    ctx.fillStyle = 'rgba(104, 15, 29, 0.14)';
    ctx.textAlign = 'center';
    ctx.translate(width / 2, height / 2);
    ctx.rotate(-Math.PI / 6);
    const stepX = Math.max(260, Math.round(width * 0.55));
    const stepY = Math.max(120, Math.round(height * 0.22));
    for (let y = -height; y <= height; y += stepY) {
      for (let x = -width; x <= width; x += stepX) {
        ctx.fillText(text, x, y);
      }
    }
    ctx.restore();
  };

  const pdfDomWatermark = document.getElementById('pdfDomWatermark');
  const pdfLoadError = document.getElementById('pdfLoadError');
  const pdfLoadErrorText = document.getElementById('pdfLoadErrorText');
  let activeRenderTask = null;

  const renderPdfPage = (num) => {
    if (!pdfDoc || !pdfCanvas) return;
    if (activeRenderTask && typeof activeRenderTask.cancel === 'function') {
      try { activeRenderTask.cancel(); } catch (_) {}
      activeRenderTask = null;
    }
    isRendering = true;
    const watermarkText = pdfViewer ? (pdfViewer.getAttribute('data-watermark') || '') : '';
    let renderedPageRef = null;
    pdfDoc.getPage(num).then((page) => {
      renderedPageRef = page;
      const baseViewport = page.getViewport({ scale: 1.0 });
      const canvasHost = pdfCanvas.parentElement;
      const hostStyle = canvasHost ? window.getComputedStyle(canvasHost) : null;
      const padX = hostStyle ? (parseFloat(hostStyle.paddingLeft || '0') + parseFloat(hostStyle.paddingRight || '0')) : 24;
      const availWidth = Math.max(240, (canvasHost ? canvasHost.clientWidth : window.innerWidth) - padX);
      const fitScale = Math.min(1.25, availWidth / baseViewport.width);
      const cssScale = fitScale * (zoom / 100);
      const dpr = Math.min(window.devicePixelRatio || 1, 2);

      const cssViewport = page.getViewport({ scale: cssScale });
      const renderViewport = page.getViewport({ scale: cssScale * dpr });

      const ctx = pdfCanvas.getContext('2d');
      pdfCanvas.width = Math.floor(renderViewport.width);
      pdfCanvas.height = Math.floor(renderViewport.height);
      pdfCanvas.style.width = `${Math.floor(cssViewport.width)}px`;
      pdfCanvas.style.height = `${Math.floor(cssViewport.height)}px`;

      const renderTask = page.render({ canvasContext: ctx, viewport: renderViewport });
      activeRenderTask = renderTask;
      return renderTask.promise.then(() => {
        activeRenderTask = null;
        bakeCanvasWatermark(ctx, pdfCanvas.width, pdfCanvas.height, watermarkText);
        if (pdfDomWatermark) pdfDomWatermark.hidden = true;
      });
    }).then(() => {
      if (renderedPageRef && typeof renderedPageRef.cleanup === 'function') {
        try { renderedPageRef.cleanup(); } catch (_) {}
      }
      isRendering = false;
      loader.done();
      updateToolbar();
      if (pendingPage !== null) {
        const next = pendingPage;
        pendingPage = null;
        renderPdfPage(next);
      }
    }).catch((err) => {
      isRendering = false;
      loader.done();
      if (err && err.name === 'RenderingCancelledException') return;
      pendingPage = null;
      if (pdfLoadError) {
        if (pdfLoadErrorText) {
          pdfLoadErrorText.textContent = 'Could not render this PDF page. Please try refreshing the page.';
        }
        pdfLoadError.hidden = false;
      }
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
            if (!document.hidden) pdfPrivacyVeil.hidden = true;
          }, 1500);
        }
      });

      if (pdfPrivacyVeil) {
        document.addEventListener('visibilitychange', () => {
          pdfPrivacyVeil.hidden = !document.hidden;
        });
      }
    }

    if (pdfUrl && pdfCanvas) {
      const PDFJS_VER = '4.10.38';
      const pdfMainUrl = `https://cdn.jsdelivr.net/npm/pdfjs-dist@${PDFJS_VER}/legacy/build/pdf.min.mjs`;
      const pdfWorkerCdnUrl = `https://cdn.jsdelivr.net/npm/pdfjs-dist@${PDFJS_VER}/legacy/build/pdf.worker.min.mjs`;
      let pdfWorkerBlobUrl = null;

      loader.start();
      Promise.all([
        import(pdfMainUrl),
        fetch(pdfWorkerCdnUrl, { mode: 'cors' })
          .then((r) => (r.ok ? r.text() : null))
          .catch(() => null),
      ])
        .then(([pdfjsLib, workerCode]) => {
          if (workerCode) {
            const blob = new Blob([workerCode], { type: 'text/javascript' });
            pdfWorkerBlobUrl = URL.createObjectURL(blob);
            pdfjsLib.GlobalWorkerOptions.workerSrc = pdfWorkerBlobUrl;
          } else {
            pdfjsLib.GlobalWorkerOptions.workerSrc = pdfWorkerCdnUrl;
          }
          return pdfjsLib.getDocument({
            url: pdfUrl,
            withCredentials: true,
            isEvalSupported: false,
          }).promise;
        })
        .then((doc) => {
          pdfDoc = doc;
          totalPages = doc.numPages || 1;
          currentPage = 1;
          if (pdfPage) pdfPage.hidden = true;
          if (pdfLoadError) pdfLoadError.hidden = true;
          pdfCanvas.hidden = false;
          updateToolbar();
          renderPdfPage(currentPage);
        })
        .catch(() => {
          loader.done();
          updateToolbar();
          if (pdfLoadError) {
            if (pdfLoadErrorText) {
              pdfLoadErrorText.textContent = 'Could not load the PDF document. Please refresh the page to obtain a new viewer token.';
            }
            pdfLoadError.hidden = false;
          }
        });

      window.addEventListener('pagehide', () => {
        if (pdfDoc && typeof pdfDoc.destroy === 'function') {
          try { pdfDoc.destroy(); } catch (_) {}
          pdfDoc = null;
        }
        if (pdfWorkerBlobUrl) {
          try { URL.revokeObjectURL(pdfWorkerBlobUrl); } catch (_) {}
          pdfWorkerBlobUrl = null;
        }
      });

      // Re-fit PDF canvas cleanly when rotating mobile device or resizing window
      let resizeTimer = null;
      let lastWidth = window.innerWidth;
      window.addEventListener('resize', () => {
        if (!pdfDoc || Math.abs(window.innerWidth - lastWidth) < 24) return;
        lastWidth = window.innerWidth;
        clearTimeout(resizeTimer);
        resizeTimer = setTimeout(() => queueRenderPage(currentPage), 220);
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