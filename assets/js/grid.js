(() => {
    'use strict';

    /**
     * LabPulse Student Grid & Report Modal Controller
     *
     * Functions in this module:
     * - readFilterFromHash()       : Reads #filter=... from the URL hash and validates it.
     * - applyFilter()              : Sets active filter, updates aria-pressed & URL hash, and re-renders.
     * - showStatusBanner()         : Displays polite status/error messages above the lab grid.
     * - fetchMachines()            : Fetches api/machines.php (no-store) and updates the grid.
     * - formatStatusLabel()        : Maps DB machine status values to short visible labels and aria text.
     * - createMachineTile()        : Builds an accessible <button> tile using textContent only.
     * - renderGrid()               : Draws filtered machine tiles in CSS Grid cells or empty messages.
     * - getCooldownRemaining()     : Checks sessionStorage UX cooldown for a PC (< 60s since last report).
     * - setCooldownTimestamp()     : Stores submission/retry timestamp in sessionStorage for UX countdown.
     * - startCooldownCountdown()   : Disables submit and ticks a live seconds countdown while open.
     * - openReportModal()          : Resets fields, checks cooldown, opens <dialog>, and focuses input.
     * - closeReportModal()         : Closes modal cleanly (native close handler restores trigger focus).
     * - updateCharCounter()        : Updates the live "N / 300" description character counter.
     * - setFieldError()            : Shows or clears field-level validation text linked via aria-describedby.
     * - validateForm()             : Validates issue_type and description length before submitting.
     * - handleFormSubmit()         : Posts FormData to api/submit_report.php and handles 200/201/422/429/500.
     * - startAutoRefresh()         : Refreshes the grid every 30s unless the modal is currently open.
     */

    const MACHINES_ENDPOINT = 'api/machines.php';
    const SUBMIT_ENDPOINT = 'api/submit_report.php';
    const REFRESH_INTERVAL_MS = 30000;
    const COOLDOWN_SECONDS = 60;
    const COOLDOWN_KEY_PREFIX = 'labpulse_cooldown_';
    const VALID_FILTERS = ['all', 'working', 'needs_repair'];
    const ALLOWED_ISSUES = ['keyboard', 'mouse', 'monitor', 'compiler_missing', 'internet', 'other'];
    const MAX_DESCRIPTION_LEN = 300;

    const roomNameEl = document.getElementById('room-name');
    const lastUpdatedEl = document.getElementById('last-updated');
    const statusBannerEl = document.getElementById('status-banner');
    const filterButtons = Array.from(document.querySelectorAll('.filter-btn'));
    const gridEl = document.getElementById('lab-grid');
    const gridEmptyEl = document.getElementById('grid-empty-message');

    const modalEl = document.getElementById('report-modal');
    const modalPcNumberEl = document.getElementById('modal-pc-number');
    const modalCloseBtn = document.getElementById('modal-close-btn');
    const modalCancelBtn = document.getElementById('modal-cancel-btn');
    const reportForm = document.getElementById('report-form');
    const pcNumberInput = document.getElementById('report-pc-number');
    const issueTypeSelect = document.getElementById('issue-type');
    const issueTypeErrorEl = document.getElementById('issue-type-error');
    const descriptionInput = document.getElementById('description');
    const descriptionCounterEl = document.getElementById('description-counter');
    const descriptionErrorEl = document.getElementById('description-error');
    const modalFeedbackEl = document.getElementById('modal-feedback');
    const submitBtn = document.getElementById('submit-report-btn');

    let machinesData = [];
    let hasLoadedOnce = false;
    let activeFilter = 'all';
    let currentModalPc = null;
    let activeTriggerBtn = null;
    let cooldownTimerId = null;
    let isSubmitting = false;

    function readFilterFromHash() {
        const rawHash = window.location.hash.replace(/^#/, '');
        const params = new URLSearchParams(rawHash);
        const filter = params.get('filter');
        return filter && VALID_FILTERS.includes(filter) ? filter : 'all';
    }

    function applyFilter(nextFilter, updateHash = true) {
        activeFilter = VALID_FILTERS.includes(nextFilter) ? nextFilter : 'all';

        filterButtons.forEach((btn) => {
            const isActive = btn.dataset.filter === activeFilter;
            btn.setAttribute('aria-pressed', isActive ? 'true' : 'false');
        });

        if (updateHash) {
            const targetHash = '#filter=' + encodeURIComponent(activeFilter);
            if (window.location.hash !== targetHash) {
                window.location.hash = targetHash;
            }
        }

        renderGrid();
    }

    function showStatusBanner(message, type) {
        statusBannerEl.textContent = message;
        statusBannerEl.className = 'status-banner';
        if (type === 'success') {
            statusBannerEl.classList.add('status-banner--success');
        } else if (type === 'error') {
            statusBannerEl.classList.add('status-banner--error');
        }
        statusBannerEl.hidden = false;
    }

    function hideStatusBanner() {
        statusBannerEl.hidden = true;
        statusBannerEl.textContent = '';
    }

    async function fetchMachines() {
        gridEl.setAttribute('aria-busy', 'true');
        try {
            const response = await fetch(MACHINES_ENDPOINT, { cache: 'no-store' });
            if (!response.ok) {
                throw new Error('HTTP ' + response.status);
            }

            const data = await response.json();
            if (!data || !Array.isArray(data.machines)) {
                throw new Error('Malformed machine response');
            }

            machinesData = data.machines;
            hasLoadedOnce = true;

            const uniqueRooms = [...new Set(machinesData.map((m) => String(m.room_name || '')).filter(Boolean))];
            roomNameEl.textContent = uniqueRooms.length === 1 ? uniqueRooms[0] : 'All Computer Labs';

            if (data.generated_at) {
                const parsedDate = new Date(data.generated_at);
                if (!Number.isNaN(parsedDate.getTime())) {
                    lastUpdatedEl.textContent = 'Updated ' + parsedDate.toLocaleTimeString();
                }
            }

            if (statusBannerEl.classList.contains('status-banner--error')) {
                hideStatusBanner();
            }

            renderGrid();
        } catch (err) {
            showStatusBanner('Could not load the lab. Refresh to try again.', 'error');
            if (machinesData.length === 0) {
                roomNameEl.textContent = 'Lab unavailable';
                gridEmptyEl.hidden = true;
            }
        } finally {
            gridEl.setAttribute('aria-busy', 'false');
        }
    }

    function formatStatusLabel(status) {
        if (status === 'working') {
            return { short: 'OK', spoken: 'working' };
        }
        if (status === 'needs_repair') {
            return { short: 'Fault', spoken: 'needs repair' };
        }
        return { short: 'Maintenance', spoken: 'under maintenance' };
    }

    function createMachineTile(machine) {
        const btn = document.createElement('button');
        btn.type = 'button';

        const status = String(machine.status || 'working');
        const pcNum = Number(machine.pc_number);
        const openCount = Number(machine.open_reports) || 0;
        const statusText = formatStatusLabel(status);

        btn.className = 'pc-tile pc-tile--' + status;
        btn.style.gridRow = String(machine.row_pos);
        btn.style.gridColumn = String(machine.col_pos);
        btn.dataset.pcNumber = String(pcNum);

        const reportWord = openCount === 1 ? 'open report' : 'open reports';
        btn.setAttribute('aria-label', `PC ${pcNum}, ${statusText.spoken}, ${openCount} ${reportWord}`);

        const numberEl = document.createElement('span');
        numberEl.className = 'pc-tile__number';
        numberEl.textContent = `PC ${pcNum}`;

        const badgeEl = document.createElement('span');
        badgeEl.className = 'pc-tile__status';
        badgeEl.textContent = statusText.short;

        btn.appendChild(numberEl);
        btn.appendChild(badgeEl);

        if (openCount > 0) {
            const countEl = document.createElement('span');
            countEl.className = 'pc-tile__reports';
            countEl.textContent = `${openCount} open`;
            btn.appendChild(countEl);
        }

        btn.addEventListener('click', () => openReportModal(machine, btn));
        return btn;
    }

    function renderGrid() {
        gridEl.replaceChildren();

        if (!hasLoadedOnce) {
            return;
        }

        if (machinesData.length === 0) {
            gridEmptyEl.textContent = 'No PCs found for this lab.';
            gridEmptyEl.hidden = false;
            return;
        }

        const filtered = machinesData.filter((machine) => {
            if (activeFilter === 'all') {
                return true;
            }
            return machine.status === activeFilter;
        });

        if (filtered.length === 0) {
            gridEmptyEl.textContent = 'No PCs match this filter.';
            gridEmptyEl.hidden = false;
            return;
        }

        gridEmptyEl.hidden = true;
        const fragment = document.createDocumentFragment();
        filtered.forEach((machine) => {
            fragment.appendChild(createMachineTile(machine));
        });
        gridEl.appendChild(fragment);
    }

    // The server enforces the real 60-second rate limit per client and PC in MySQL.
    // sessionStorage only mirrors that cooldown on the client to show a helpful countdown.
    function getCooldownRemaining(pcNumber) {
        try {
            const raw = window.sessionStorage.getItem(COOLDOWN_KEY_PREFIX + pcNumber);
            if (!raw) {
                return 0;
            }
            const recordedAt = Number(raw);
            if (!Number.isFinite(recordedAt)) {
                return 0;
            }
            const elapsedSec = Math.floor((Date.now() - recordedAt) / 1000);
            const remaining = COOLDOWN_SECONDS - elapsedSec;
            if (remaining <= 0) {
                window.sessionStorage.removeItem(COOLDOWN_KEY_PREFIX + pcNumber);
                return 0;
            }
            return remaining;
        } catch (err) {
            return 0;
        }
    }

    function setCooldownTimestamp(pcNumber, remainingSeconds = COOLDOWN_SECONDS) {
        try {
            const clamped = Math.max(1, Math.min(COOLDOWN_SECONDS, Number(remainingSeconds) || COOLDOWN_SECONDS));
            const effectiveStart = Date.now() - (COOLDOWN_SECONDS - clamped) * 1000;
            window.sessionStorage.setItem(COOLDOWN_KEY_PREFIX + pcNumber, String(effectiveStart));
        } catch (err) {
            // Ignore storage errors if sessionStorage is unavailable.
        }
    }

    function stopCooldownTimer() {
        if (cooldownTimerId !== null) {
            window.clearInterval(cooldownTimerId);
            cooldownTimerId = null;
        }
    }

    function showModalFeedback(message, variant) {
        modalFeedbackEl.textContent = message;
        modalFeedbackEl.className = 'modal-feedback';
        if (variant === 'error') {
            modalFeedbackEl.classList.add('modal-feedback--error');
        } else if (variant === 'cooldown') {
            modalFeedbackEl.classList.add('modal-feedback--cooldown');
        }
        modalFeedbackEl.hidden = false;
    }

    function clearModalFeedback() {
        modalFeedbackEl.hidden = true;
        modalFeedbackEl.textContent = '';
        modalFeedbackEl.className = 'modal-feedback';
    }

    function startCooldownCountdown(pcNumber, initialSeconds) {
        stopCooldownTimer();
        let remaining = initialSeconds;

        const updateCountdownUi = () => {
            if (remaining <= 0) {
                stopCooldownTimer();
                clearModalFeedback();
                if (!isSubmitting) {
                    submitBtn.disabled = false;
                    submitBtn.textContent = 'Submit Report';
                }
                return;
            }

            submitBtn.disabled = true;
            submitBtn.textContent = `Wait ${remaining}s`;
            showModalFeedback(
                `You already reported PC ${pcNumber} recently. Please wait ${remaining} seconds.`,
                'cooldown'
            );
        };

        updateCountdownUi();
        cooldownTimerId = window.setInterval(() => {
            remaining -= 1;
            updateCountdownUi();
        }, 1000);
    }

    function updateCharCounter() {
        const len = Array.from(descriptionInput.value).length;
        descriptionCounterEl.textContent = `${len} / ${MAX_DESCRIPTION_LEN}`;
    }

    function setFieldError(inputEl, errorEl, message) {
        if (message) {
            errorEl.textContent = message;
            errorEl.hidden = false;
            inputEl.setAttribute('aria-invalid', 'true');
        } else {
            errorEl.textContent = '';
            errorEl.hidden = true;
            inputEl.removeAttribute('aria-invalid');
        }
    }

    function clearAllFieldErrors() {
        setFieldError(issueTypeSelect, issueTypeErrorEl, '');
        setFieldError(descriptionInput, descriptionErrorEl, '');
    }

    function openReportModal(machine, triggerBtn) {
        stopCooldownTimer();
        reportForm.reset();
        clearAllFieldErrors();
        clearModalFeedback();
        updateCharCounter();

        currentModalPc = Number(machine.pc_number);
        activeTriggerBtn = triggerBtn;

        modalPcNumberEl.textContent = String(currentModalPc);
        pcNumberInput.value = String(currentModalPc);
        submitBtn.disabled = false;
        submitBtn.textContent = 'Submit Report';

        const remainingCooldown = getCooldownRemaining(currentModalPc);
        if (remainingCooldown > 0) {
            startCooldownCountdown(currentModalPc, remainingCooldown);
        }

        if (typeof modalEl.showModal === 'function') {
            modalEl.showModal();
        } else {
            modalEl.setAttribute('open', '');
        }

        issueTypeSelect.focus();
    }

    function closeReportModal() {
        if (typeof modalEl.close === 'function') {
            if (modalEl.open) {
                modalEl.close();
            }
        } else {
            modalEl.removeAttribute('open');
            handleModalCloseCleanup();
        }
    }

    function handleModalCloseCleanup() {
        stopCooldownTimer();
        const pcToFocus = currentModalPc;
        const previousBtn = activeTriggerBtn;
        currentModalPc = null;
        activeTriggerBtn = null;

        // Re-query the tile in case fetchMachines() replaced DOM nodes after submission.
        const matchingTile = pcToFocus !== null
            ? gridEl.querySelector(`button[data-pc-number="${pcToFocus}"]`)
            : null;

        if (matchingTile instanceof HTMLElement) {
            matchingTile.focus();
        } else if (previousBtn instanceof HTMLElement && previousBtn.isConnected) {
            previousBtn.focus();
        } else {
            const activeFilterBtn = filterButtons.find((btn) => btn.getAttribute('aria-pressed') === 'true');
            if (activeFilterBtn) {
                activeFilterBtn.focus();
            }
        }
    }

    function validateForm() {
        clearAllFieldErrors();
        let firstInvalid = null;

        const issueVal = issueTypeSelect.value.trim();
        if (!ALLOWED_ISSUES.includes(issueVal)) {
            setFieldError(issueTypeSelect, issueTypeErrorEl, 'Please select an issue type.');
            firstInvalid = issueTypeSelect;
        }

        const trimmedDesc = descriptionInput.value.trim();
        if (Array.from(trimmedDesc).length > MAX_DESCRIPTION_LEN) {
            setFieldError(
                descriptionInput,
                descriptionErrorEl,
                `Description must be ${MAX_DESCRIPTION_LEN} characters or fewer.`
            );
            if (!firstInvalid) {
                firstInvalid = descriptionInput;
            }
        }

        if (firstInvalid) {
            firstInvalid.focus();
            return false;
        }
        return true;
    }

    async function handleFormSubmit(event) {
        event.preventDefault();
        if (isSubmitting || currentModalPc === null) {
            return;
        }

        clearModalFeedback();
        if (!validateForm()) {
            return;
        }

        isSubmitting = true;
        submitBtn.disabled = true;
        submitBtn.textContent = 'Sending…';

        const submittedPc = currentModalPc;
        const formData = new FormData(reportForm);

        try {
            const response = await fetch(SUBMIT_ENDPOINT, {
                method: 'POST',
                body: formData,
                cache: 'no-store',
            });

            let data = null;
            try {
                data = await response.json();
            } catch (parseErr) {
                data = null;
            }

            if (response.status === 200 || response.status === 201) {
                setCooldownTimestamp(submittedPc, COOLDOWN_SECONDS);

                const count = data && Number(data.report_count) ? Number(data.report_count) : 1;
                const successMsg = data && data.action === 'created'
                    ? 'Thanks. New report created.'
                    : `Thanks. Report recorded (${count} reports for this fault).`;

                showStatusBanner(successMsg, 'success');
                await fetchMachines();
                isSubmitting = false;
                closeReportModal();
                return;
            }

            if (response.status === 422 && data && data.errors && typeof data.errors === 'object') {
                let firstErrInput = null;
                if (data.errors.issue_type) {
                    setFieldError(issueTypeSelect, issueTypeErrorEl, String(data.errors.issue_type));
                    firstErrInput = issueTypeSelect;
                }
                if (data.errors.description) {
                    setFieldError(descriptionInput, descriptionErrorEl, String(data.errors.description));
                    if (!firstErrInput) {
                        firstErrInput = descriptionInput;
                    }
                }
                if (data.errors.pc_number) {
                    showModalFeedback(String(data.errors.pc_number), 'error');
                }
                if (firstErrInput) {
                    firstErrInput.focus();
                }
                return;
            }

            if (response.status === 429) {
                const retryAfter = data && Number(data.retry_after) > 0
                    ? Number(data.retry_after)
                    : COOLDOWN_SECONDS;
                setCooldownTimestamp(submittedPc, retryAfter);
                startCooldownCountdown(submittedPc, retryAfter);
                return;
            }

            showModalFeedback('Something went wrong. Please try again.', 'error');
        } catch (err) {
            showModalFeedback('Something went wrong. Please try again.', 'error');
        } finally {
            isSubmitting = false;
            if (cooldownTimerId === null) {
                submitBtn.disabled = false;
                submitBtn.textContent = 'Submit Report';
            }
        }
    }

    function startAutoRefresh() {
        window.setInterval(() => {
            if (!modalEl.open && !isSubmitting) {
                fetchMachines();
            }
        }, REFRESH_INTERVAL_MS);
    }

    filterButtons.forEach((btn) => {
        btn.addEventListener('click', () => {
            applyFilter(btn.dataset.filter || 'all', true);
        });
    });

    window.addEventListener('hashchange', () => {
        applyFilter(readFilterFromHash(), false);
    });

    issueTypeSelect.addEventListener('change', () => {
        if (issueTypeSelect.value.trim() !== '') {
            setFieldError(issueTypeSelect, issueTypeErrorEl, '');
        }
    });

    descriptionInput.addEventListener('input', () => {
        updateCharCounter();
        if (Array.from(descriptionInput.value.trim()).length <= MAX_DESCRIPTION_LEN) {
            setFieldError(descriptionInput, descriptionErrorEl, '');
        }
    });

    reportForm.addEventListener('submit', handleFormSubmit);
    modalCloseBtn.addEventListener('click', closeReportModal);
    modalCancelBtn.addEventListener('click', closeReportModal);

    modalEl.addEventListener('cancel', (event) => {
        if (isSubmitting) {
            event.preventDefault();
        }
    });

    modalEl.addEventListener('close', handleModalCloseCleanup);

    applyFilter(readFilterFromHash(), false);
    fetchMachines();
    startAutoRefresh();
})();
