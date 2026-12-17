<?php

declare(strict_types=1);

header('Content-Type: text/html; charset=utf-8');
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>LabPulse — Computer Lab Status &amp; Fault Reporting</title>
    <link rel="stylesheet" href="assets/css/style.css">
    <script src="assets/js/grid.js" defer></script>
</head>
<body>
    <header class="site-header">
        <div class="container header-inner">
            <div>
                <h1>LabPulse</h1>
                <p class="subtitle">Select any workstation to report a hardware, software, or network issue.</p>
            </div>
            <div class="header-meta">
                <p id="room-name" class="room-badge">Loading lab…</p>
                <p id="last-updated" class="last-updated"></p>
            </div>
        </div>
    </header>

    <main class="container main-content">
        <div id="status-banner" class="status-banner" role="status" aria-live="polite" hidden></div>

        <section class="controls-bar" aria-labelledby="controls-heading">
            <h2 id="controls-heading" class="sr-only">Filter workstations</h2>
            <div class="filter-group" role="group" aria-label="Filter workstations by status">
                <button type="button" class="filter-btn" data-filter="all" aria-pressed="true">All</button>
                <button type="button" class="filter-btn" data-filter="working" aria-pressed="false">Working</button>
                <button type="button" class="filter-btn" data-filter="needs_repair" aria-pressed="false">Needs Repair</button>
            </div>

            <ul class="legend" aria-label="Workstation status legend">
                <li class="legend-item">
                    <span class="legend-swatch legend-swatch--working" aria-hidden="true"></span>
                    <span>OK (Working)</span>
                </li>
                <li class="legend-item">
                    <span class="legend-swatch legend-swatch--needs-repair" aria-hidden="true"></span>
                    <span>Fault (Needs Repair)</span>
                </li>
                <li class="legend-item">
                    <span class="legend-swatch legend-swatch--maintenance" aria-hidden="true"></span>
                    <span>Maintenance</span>
                </li>
            </ul>
        </section>

        <section class="grid-section" aria-labelledby="grid-heading">
            <h2 id="grid-heading" class="section-heading">Workstation Layout</h2>
            <p id="grid-empty-message" class="empty-state" hidden></p>
            <div class="grid-scroll">
                <div id="lab-grid" class="lab-grid" aria-busy="true"></div>
            </div>
        </section>
    </main>

    <dialog id="report-modal" class="report-modal" aria-labelledby="modal-title">
        <div class="modal-header">
            <h2 id="modal-title">Report Issue for PC <span id="modal-pc-number"></span></h2>
            <button type="button" id="modal-close-btn" class="modal-close-btn" aria-label="Close report dialog">
                <span aria-hidden="true">&times;</span>
            </button>
        </div>

        <form id="report-form" class="report-form" novalidate>
            <input type="hidden" id="report-pc-number" name="pc_number" value="">

            <div class="form-field">
                <label for="issue-type">Issue type <span class="required-mark" aria-hidden="true">*</span></label>
                <select id="issue-type" name="issue_type" aria-describedby="issue-type-error" required>
                    <option value="">-- Select an issue --</option>
                    <option value="keyboard">Keyboard</option>
                    <option value="mouse">Mouse</option>
                    <option value="monitor">Monitor</option>
                    <option value="compiler_missing">Compiler missing</option>
                    <option value="internet">Internet</option>
                    <option value="other">Other</option>
                </select>
                <p id="issue-type-error" class="field-error" role="alert" hidden></p>
            </div>

            <div class="form-field">
                <label for="description">Details (optional)</label>
                <textarea
                    id="description"
                    name="description"
                    rows="4"
                    maxlength="300"
                    aria-describedby="description-counter description-error"
                    placeholder="Briefly describe the fault (optional)…"
                ></textarea>
                <div class="field-meta">
                    <span id="description-counter" class="char-counter">0 / 300</span>
                </div>
                <p id="description-error" class="field-error" role="alert" hidden></p>
            </div>

            <p id="modal-feedback" class="modal-feedback" aria-live="polite" hidden></p>

            <div class="modal-actions">
                <button type="button" id="modal-cancel-btn" class="btn btn-secondary">Cancel</button>
                <button type="submit" id="submit-report-btn" class="btn btn-primary">Submit Report</button>
            </div>
        </form>
    </dialog>
</body>
</html>
