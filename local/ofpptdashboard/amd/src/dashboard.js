// This file is part of Moodle - http://moodle.org/
//
// Moodle is free software: you can redistribute it and/or modify
// it under the terms of the GNU General Public License as published by
// the Free Software Foundation, either version 3 of the License, or
// (at your option) any later version.
//
// Moodle is distributed in the hope that it will be useful,
// but WITHOUT ANY WARRANTY; without even the implied warranty of
// MERCHANTABILITY or FITNESS FOR A PARTICULAR PURPOSE.  See the
// GNU General Public License for more details.
//
// You should have received a copy of the GNU General Public License
// along with Moodle.  If not, see <http://www.gnu.org/licenses/>.

/**
 * AMD module for local_ofpptdashboard:
 * - Cascading AJAX filters via Moodle External API
 * - Chart.js visualizations (grouped bars, connection line chart, completion doughnut)
 * - Paginated, sortable, searchable data table
 * - Synchronized Excel & PDF export URLs
 *
 * @module     local_ofpptdashboard/dashboard
 * @copyright  2026 OFPPT
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

import Ajax from 'core/ajax';
import Notification from 'core/notification';
import Chart from 'core/chartjs';

/** Cascade order used to reset child filters when a parent filter changes. */
const CASCADE_ORDER = [
    'drid',
    'efpid',
    'secteurid',
    'filiereid',
    'courseid',
    'groupid',
    'trainerid',
    'studentid',
];

const SELECT_IDS = {
    drid: 'ofppt-filter-dr',
    efpid: 'ofppt-filter-efp',
    secteurid: 'ofppt-filter-secteur',
    filiereid: 'ofppt-filter-filiere',
    courseid: 'ofppt-filter-module',
    groupid: 'ofppt-filter-groupe',
    trainerid: 'ofppt-filter-formateur',
    studentid: 'ofppt-filter-stagiaire',
};

const CASCADE_KEY_MAP = {
    drid: 'dr',
    efpid: 'efp',
    secteurid: 'secteur',
    filiereid: 'filiere',
    courseid: 'module',
    groupid: 'groupe',
    trainerid: 'formateur',
    studentid: 'stagiaire',
};

const state = {
    profile: '',
    exportBaseUrl: '',
    sesskey: '',
    sortby: '',
    sortdir: 'DESC',
    page: 0,
    perpage: 20,
    totalpages: 1,
    charts: {
        comparison: null,
        connections: null,
        completion: null,
    },
};

/**
 * Escapes HTML special characters to prevent XSS.
 *
 * @param {*} str
 * @returns {string}
 */
const escapeHtml = (str) => {
    const div = document.createElement('div');
    div.textContent = (str === null || str === undefined) ? '-' : String(str);
    return div.innerHTML;
};

/**
 * Converts a YYYY-MM-DD input value to Unix timestamp (seconds).
 *
 * @param {string} isoDate
 * @param {boolean} endOfDay
 * @returns {number}
 */
const dateToUnix = (isoDate, endOfDay = false) => {
    if (!isoDate) {
        return 0;
    }
    const suffix = endOfDay ? 'T23:59:59Z' : 'T00:00:00Z';
    const ms = Date.parse(isoDate + suffix);
    return Number.isNaN(ms) ? 0 : Math.floor(ms / 1000);
};

/**
 * Collects all active filter values from the DOM.
 *
 * @returns {Object}
 */
const collectFilters = () => {
    const filters = {
        profile: state.profile,
        drid: parseInt(document.getElementById(SELECT_IDS.drid)?.value || '0', 10),
        efpid: parseInt(document.getElementById(SELECT_IDS.efpid)?.value || '0', 10),
        secteurid: parseInt(document.getElementById(SELECT_IDS.secteurid)?.value || '0', 10),
        filiereid: parseInt(document.getElementById(SELECT_IDS.filiereid)?.value || '0', 10),
        courseid: parseInt(document.getElementById(SELECT_IDS.courseid)?.value || '0', 10),
        groupid: parseInt(document.getElementById(SELECT_IDS.groupid)?.value || '0', 10),
        trainerid: parseInt(document.getElementById(SELECT_IDS.trainerid)?.value || '0', 10),
        studentid: parseInt(document.getElementById(SELECT_IDS.studentid)?.value || '0', 10),
        datefrom: dateToUnix(document.getElementById('ofppt-filter-datefrom')?.value, false),
        dateto: dateToUnix(document.getElementById('ofppt-filter-dateto')?.value, true),
        status: document.getElementById('ofppt-filter-status')?.value || '',
        compareby: document.getElementById('ofppt-compareby-select')?.value || '',
        search: document.getElementById('ofppt-table-search')?.value?.trim() || '',
        sortby: state.sortby,
        sortdir: state.sortdir,
        page: state.page,
        perpage: state.perpage,
    };
    return filters;
};

/**
 * Synchronizes Excel & PDF export button URLs with all active filters.
 *
 * @param {Object} filters
 */
const syncExportUrls = (filters) => {
    const buildUrl = (format) => {
        const url = new URL(state.exportBaseUrl, window.location.origin);
        url.searchParams.set('format', format);
        url.searchParams.set('sesskey', state.sesskey);
        Object.entries(filters).forEach(([k, v]) => {
            if (k !== 'page' && k !== 'perpage' && v !== '' && v !== 0) {
                url.searchParams.set(k, String(v));
            }
        });
        url.searchParams.set('profile', state.profile);
        return url.toString();
    };

    const excelBtn = document.getElementById('ofppt-btn-export-excel');
    const pdfBtn = document.getElementById('ofppt-btn-export-pdf');
    if (excelBtn) {
        excelBtn.href = buildUrl('xlsx');
    }
    if (pdfBtn) {
        pdfBtn.href = buildUrl('pdf');
    }
};

/**
 * Shows or hides the loading spinner overlay.
 *
 * @param {boolean} show
 */
const toggleLoading = (show) => {
    const el = document.getElementById('ofppt-loading');
    if (el) {
        el.classList.toggle('d-none', !show);
    }
};

/**
 * Updates cascading dropdown options and lock states from server response.
 *
 * @param {Object} cascade
 */
const renderCascadeOptions = (cascade) => {
    if (!cascade) {
        return;
    }
    CASCADE_ORDER.forEach((filterKey) => {
        const selectEl = document.getElementById(SELECT_IDS[filterKey]);
        const data = cascade[CASCADE_KEY_MAP[filterKey]];
        if (!selectEl || !data) {
            return;
        }
        const firstOptionText = selectEl.options[0] ? selectEl.options[0].textContent : 'Tous';
        selectEl.innerHTML = '';

        const allOpt = document.createElement('option');
        allOpt.value = '0';
        allOpt.textContent = firstOptionText;
        selectEl.appendChild(allOpt);

        (data.options || []).forEach((opt) => {
            const optionEl = document.createElement('option');
            optionEl.value = String(opt.id);
            optionEl.textContent = opt.name;
            if (opt.selected) {
                optionEl.selected = true;
            }
            selectEl.appendChild(optionEl);
        });

        selectEl.disabled = Boolean(data.locked);
        selectEl.classList.toggle('ofppt-filter-locked', Boolean(data.locked));
    });
};

/**
 * Renders the synthetic KPI cards grid.
 *
 * @param {Array} kpis
 */
const renderKpis = (kpis) => {
    const grid = document.getElementById('ofppt-kpi-grid');
    if (!grid) {
        return;
    }
    grid.innerHTML = (kpis || []).map((kpi) => `
        <div class="col-xl-3 col-md-4 col-sm-6 mb-3">
            <div class="ofppt-kpi-card accent-${escapeHtml(kpi.accent || 'primary')} p-3">
                <div class="ofppt-kpi-label mb-1">${escapeHtml(kpi.label)}</div>
                <div class="ofppt-kpi-value">${escapeHtml(kpi.value)}</div>
                <div class="ofppt-kpi-sub mt-1">${escapeHtml(kpi.sub || '')}</div>
            </div>
        </div>
    `).join('');
};

/**
 * Destroys an existing Chart.js instance if present.
 *
 * @param {string} key
 */
const destroyChart = (key) => {
    if (state.charts[key]) {
        state.charts[key].destroy();
        state.charts[key] = null;
    }
};

/**
 * Renders all 3 Chart.js charts (Comparison Bar, Connection Line, Completion Doughnut).
 *
 * @param {Object} chartsData
 */
const renderCharts = (chartsData) => {
    if (!chartsData) {
        return;
    }

    // 1. Grouped Bar Comparison Chart.
    const compTitle = document.getElementById('ofppt-chart-comparison-title');
    const compCanvas = document.getElementById('ofppt-chart-comparison');
    if (compTitle && chartsData.comparison) {
        compTitle.textContent = chartsData.comparison.title || '';
    }
    if (compCanvas && chartsData.comparison) {
        destroyChart('comparison');
        state.charts.comparison = new Chart(compCanvas.getContext('2d'), {
            type: 'bar',
            data: {
                labels: chartsData.comparison.labels || [],
                datasets: chartsData.comparison.datasets || [],
            },
            options: {
                responsive: true,
                maintainAspectRatio: false,
                plugins: {legend: {position: 'bottom'}},
                scales: {y: {beginAtZero: true}},
            },
        });
    }

    // 2. Connections Evolution Line Chart.
    const connTitle = document.getElementById('ofppt-chart-connections-title');
    const connCanvas = document.getElementById('ofppt-chart-connections');
    if (connTitle && chartsData.connections) {
        connTitle.textContent = chartsData.connections.title || '';
    }
    if (connCanvas && chartsData.connections) {
        destroyChart('connections');
        state.charts.connections = new Chart(connCanvas.getContext('2d'), {
            type: 'line',
            data: {
                labels: chartsData.connections.labels || [],
                datasets: (chartsData.connections.datasets || []).map((ds) => ({
                    ...ds,
                    fill: true,
                    tension: 0.3,
                })),
            },
            options: {
                responsive: true,
                maintainAspectRatio: false,
                plugins: {legend: {position: 'bottom'}},
                scales: {y: {beginAtZero: true}},
            },
        });
    }

    // 3. Completion / Performance Doughnut Gauge.
    const doneTitle = document.getElementById('ofppt-chart-completion-title');
    const doneCanvas = document.getElementById('ofppt-chart-completion');
    if (doneTitle && chartsData.completion) {
        doneTitle.textContent = chartsData.completion.title || '';
    }
    if (doneCanvas && chartsData.completion) {
        destroyChart('completion');
        state.charts.completion = new Chart(doneCanvas.getContext('2d'), {
            type: 'doughnut',
            data: {
                labels: chartsData.completion.labels || [],
                datasets: [{
                    data: chartsData.completion.data || [],
                    backgroundColor: ['#007a3d', '#c89d28', '#c92a2a'],
                }],
            },
            options: {
                responsive: true,
                maintainAspectRatio: false,
                cutout: '62%',
                plugins: {legend: {position: 'bottom'}},
            },
        });
    }
};

/**
 * Renders the paginated, sortable data table.
 *
 * @param {Object} tableData
 */
const renderTable = (tableData) => {
    const thead = document.getElementById('ofppt-table-head');
    const tbody = document.getElementById('ofppt-table-body');
    const info = document.getElementById('ofppt-table-info');
    const prevBtn = document.getElementById('ofppt-page-prev');
    const nextBtn = document.getElementById('ofppt-page-next');
    const promptBox = document.getElementById('ofppt-table-pick-prompt');
    const tableWrap = document.getElementById('ofppt-table-wrapper');

    if (!thead || !tbody || !tableData) {
        return;
    }

    const secVal = parseInt(document.getElementById(SELECT_IDS.secteurid)?.value || '0', 10);
    const filVal = parseInt(document.getElementById(SELECT_IDS.filiereid)?.value || '0', 10);
    const modVal = parseInt(document.getElementById(SELECT_IDS.courseid)?.value || '0', 10);
    const grpVal = parseInt(document.getElementById(SELECT_IDS.groupid)?.value || '0', 10);
    const stuVal = parseInt(document.getElementById(SELECT_IDS.studentid)?.value || '0', 10);
    const stVal = document.getElementById('ofppt-filter-status')?.value || '';
    const srch = document.getElementById('ofppt-table-search')?.value?.trim() || '';
    const activeCount = [secVal > 0, filVal > 0, modVal > 0, grpVal > 0, stuVal > 0, stVal !== '', srch !== ''].filter(Boolean).length;
    if (state.profile === 'formateur' && activeCount < 2 && stuVal === 0 && grpVal === 0) {
        promptBox?.classList.remove('d-none');
        tableWrap?.classList.add('d-none');
        if (info) {
            info.textContent = 'Sélectionnez au moins deux filtres (ou un Stagiaire / Groupe) pour afficher les résultats.';
        }
        return;
    }
    promptBox?.classList.add('d-none');
    tableWrap?.classList.remove('d-none');

    const columns = tableData.columns || [];
    const rows = tableData.rows || [];
    state.totalpages = tableData.totalpages || 1;
    state.page = tableData.page || 0;

    // Header row with sort triggers.
    thead.innerHTML = '<tr>' + columns.map((col) => {
        const isActive = state.sortby === col.key;
        const arrow = isActive ? (state.sortdir === 'ASC' ? ' ▲' : ' ▼') : ' ⇅';
        return `<th class="sortable" data-sort="${escapeHtml(col.key)}">${escapeHtml(col.label)}<span class="small text-muted">${arrow}</span></th>`;
    }).join('') + '</tr>';

    thead.querySelectorAll('th[data-sort]').forEach((th) => {
        th.addEventListener('click', () => {
            const key = th.dataset.sort;
            if (state.sortby === key) {
                state.sortdir = state.sortdir === 'ASC' ? 'DESC' : 'ASC';
            } else {
                state.sortby = key;
                state.sortdir = 'DESC';
            }
            state.page = 0;
            fetchAndRender();
        });
    });

    // Body rows.
    if (rows.length === 0) {
        tbody.innerHTML = `<tr><td colspan="${Math.max(1, columns.length)}" class="text-center text-muted py-3">Aucun enregistrement trouvé.</td></tr>`;
    } else {
        tbody.innerHTML = rows.map((row) => '<tr>' + columns.map((col) => {
            const val = row[col.key];
            if (col.key === 'status_label') {
                return `<td><span class="badge px-2 py-1 ${escapeHtml(row.badge_class || '')}">${escapeHtml(val)}</span></td>`;
            }
            if (col.key === 'progress' && val !== null && val !== undefined) {
                const pct = Math.min(100, Math.max(0, Number(val)));
                const barCls = pct >= 75 ? 'bg-success' : (pct >= 50 ? 'bg-warning' : 'bg-danger');
                return `<td><div class="d-flex align-items-center" style="gap:6px"><div class="progress flex-grow-1" style="height:8px"><div class="progress-bar ${barCls}" style="width:${pct}%"></div></div><span class="small font-weight-bold">${pct}%</span></div></td>`;
            }
            return `<td>${escapeHtml(val)}</td>`;
        }).join('') + '</tr>').join('');
    }

    // Pagination footer.
    const total = tableData.total || 0;
    const start = total === 0 ? 0 : (state.page * state.perpage) + 1;
    const end = Math.min(total, (state.page + 1) * state.perpage);
    if (info) {
        info.textContent = `Affichage de ${start} à ${end} sur ${total} entrées (Page ${state.page + 1} / ${state.totalpages})`;
    }
    if (prevBtn) {
        prevBtn.disabled = state.page <= 0;
    }
    if (nextBtn) {
        nextBtn.disabled = (state.page + 1) >= state.totalpages;
    }
};

/**
 * Fetches fresh dashboard payload via Moodle External Web Service and re-renders UI.
 */
const fetchAndRender = () => {
    const filters = collectFilters();
    syncExportUrls(filters);
    toggleLoading(true);

    Ajax.call([{
        methodname: 'local_ofpptdashboard_get_dashboard_data',
        args: filters,
    }])[0].then((response) => {
        state.profile = response.profile;
        const badge = document.getElementById('ofppt-active-profile-badge');
        if (badge) {
            badge.textContent = response.profilelabel;
        }
        const payload = JSON.parse(response.payloadjson);
        renderCascadeOptions(payload.cascade);
        renderTablePickers(payload.cascade);
        renderKpis(payload.kpis);
        renderCharts(payload.charts);
        renderTable(payload.table);
        renderRoleExtras(payload);
        syncExportUrls(collectFilters());
        toggleLoading(false);
        return payload;
    }).catch((err) => {
        toggleLoading(false);
        Notification.exception(err);
    });
};

const renderTablePickers = (cascade) => {
    const wrap = document.getElementById('ofppt-table-gm-pickers');
    const modSel = document.getElementById('ofppt-table-module');
    const grpSel = document.getElementById('ofppt-table-group');
    if (!wrap || !modSel || !grpSel) {
        return;
    }
    if (state.profile !== 'formateur') {
        wrap.classList.add('d-none');
        wrap.classList.remove('d-flex');
        return;
    }
    wrap.classList.remove('d-none');
    wrap.classList.add('d-flex');
    const mods = cascade?.module?.options || [];
    const grps = cascade?.groupe?.options || [];
    modSel.innerHTML = '<option value="0">-- Module --</option>' + mods.map((o) =>
        `<option value="${o.id}" ${o.selected ? 'selected' : ''}>${escapeHtml(o.name)}</option>`
    ).join('');
    grpSel.innerHTML = '<option value="0">-- Groupe --</option>' + grps.map((o) =>
        `<option value="${o.id}" ${o.selected ? 'selected' : ''}>${escapeHtml(o.name)}</option>`
    ).join('');
};

const renderRoleExtras = (payload) => {
    const cmpBar = document.getElementById('ofppt-compareby-bar');
    if (cmpBar) {
        const showCmp = state.profile === 'mgmt3';
        cmpBar.classList.toggle('d-none', !showCmp);
        cmpBar.classList.toggle('d-flex', showCmp);
    }
    const riskPanel = document.getElementById('ofppt-atrisk-panel');
    const riskList = document.getElementById('ofppt-atrisk-list');
    const risks = payload.at_risk_students || [];
    if (riskPanel && riskList) {
        riskPanel.classList.toggle('d-none', state.profile !== 'formateur' || risks.length === 0);
        riskList.innerHTML = risks.map((a) =>
            `<div class="mb-1"><strong>${escapeHtml(a.student)}</strong> (${escapeHtml(a.groupe)} · ${escapeHtml(a.module)}) — <span class="text-danger">${escapeHtml(a.reasons)}</span></div>`
        ).join('');
    }
    const popPanel = document.getElementById('ofppt-popular-panel');
    const popList = document.getElementById('ofppt-popular-list');
    const pops = payload.popular_courses || [];
    if (popPanel && popList) {
        popPanel.classList.toggle('d-none', pops.length === 0);
        popList.innerHTML = pops.map((c) =>
            `<div class="col-md-4 mb-2"><div class="border rounded p-2 bg-light small"><div class="font-weight-bold text-primary">${escapeHtml(c.course)}</div><div class="text-muted">${escapeHtml(c.sessions)} sessions · ${escapeHtml(c.learners)} stagiaires · ${escapeHtml(c.duration)}</div></div></div>`
        ).join('');
    }
    const stagBox = document.getElementById('ofppt-stagiaire-extras');
    if (stagBox) {
        stagBox.classList.toggle('d-none', state.profile !== 'stagiaire');
        if (state.profile === 'stagiaire') {
            const bl = document.getElementById('ofppt-badges-list');
            const badges = payload.badges || [];
            if (bl) {
                bl.innerHTML = badges.length === 0 ? '<div class="small text-muted">Aucun badge.</div>' : badges.map((b) =>
                    `<div class="border rounded p-2 mb-2 small bg-light"><strong>${escapeHtml(b.name)}</strong><div class="text-muted">${escapeHtml(b.desc)} (${escapeHtml(b.issued)})</div></div>`
                ).join('');
            }
            const ab = document.getElementById('ofppt-academic-body');
            const recs = payload.academic_record || [];
            if (ab) {
                ab.innerHTML = recs.map((r) =>
                    `<tr><td><code>${escapeHtml(r.matricule)}</code></td><td>${escapeHtml(r.module)}</td><td>${escapeHtml(r.note_cc)}</td><td>${escapeHtml(r.note_efm)}</td><td><strong>${escapeHtml(r.finale)}/20</strong></td><td>${escapeHtml(r.session)}</td><td>${escapeHtml(r.mention)}</td></tr>`
                ).join('');
            }
        }
    }
};

/**
 * Initializes the OFPPT dashboard module.
 *
 * @param {Object} config
 */
export const init = (config) => {
    state.profile = config.profile || '';
    state.exportBaseUrl = config.exportBaseUrl || '';
    state.sesskey = config.sesskey || '';

    // Hydrate initial server-rendered JSON payload without an extra AJAX roundtrip.
    const initialEl = document.getElementById('ofppt-initial-payload');
    if (initialEl && initialEl.textContent) {
        try {
            const initial = JSON.parse(initialEl.textContent);
            renderTablePickers(initial.cascade);
            renderCharts(initial.charts);
            renderTable(initial.table);
            renderRoleExtras(initial);
            syncExportUrls(collectFilters());
        } catch (e) {
            Notification.exception(e);
        }
    }

    // Profile switcher (for multi-role / admin users).
    const profileSelect = document.getElementById('ofppt-profile-select');
    if (profileSelect) {
        profileSelect.addEventListener('change', () => {
            state.profile = profileSelect.value;
            state.page = 0;
            state.sortby = '';
            fetchAndRender();
        });
    }

    // Cascading filter selects: reset downstream selects when a parent changes.
    document.querySelectorAll('.ofppt-cascade-select').forEach((selectEl) => {
        selectEl.addEventListener('change', () => {
            const changedKey = selectEl.dataset.filter;
            const idx = CASCADE_ORDER.indexOf(changedKey);
            if (idx >= 0) {
                for (let i = idx + 1; i < CASCADE_ORDER.length; i++) {
                    const childEl = document.getElementById(SELECT_IDS[CASCADE_ORDER[i]]);
                    if (childEl && !childEl.disabled) {
                        childEl.value = '0';
                    }
                }
            }
            state.page = 0;
            fetchAndRender();
        });
    });

    document.getElementById('ofppt-compareby-select')?.addEventListener('change', () => {
        state.page = 0;
        fetchAndRender();
    });
    document.getElementById('ofppt-table-module')?.addEventListener('change', (e) => {
        const topMod = document.getElementById(SELECT_IDS.courseid);
        const topGrp = document.getElementById(SELECT_IDS.groupid);
        if (topMod) { topMod.value = e.target.value; }
        if (topGrp) { topGrp.value = '0'; }
        state.page = 0;
        fetchAndRender();
    });
    document.getElementById('ofppt-table-group')?.addEventListener('change', (e) => {
        const topGrp = document.getElementById(SELECT_IDS.groupid);
        if (topGrp) { topGrp.value = e.target.value; }
        state.page = 0;
        fetchAndRender();
    });

    // Apply button & period/status changes.
    document.getElementById('ofppt-btn-apply')?.addEventListener('click', () => {
        state.page = 0;
        fetchAndRender();
    });
    document.getElementById('ofppt-filter-status')?.addEventListener('change', () => {
        state.page = 0;
        fetchAndRender();
    });

    // Reset unlocked filters.
    document.getElementById('ofppt-btn-reset')?.addEventListener('click', () => {
        CASCADE_ORDER.forEach((key) => {
            const el = document.getElementById(SELECT_IDS[key]);
            if (el && !el.disabled) {
                el.value = '0';
            }
        });
        const statusEl = document.getElementById('ofppt-filter-status');
        if (statusEl) {
            statusEl.value = '';
        }
        const searchEl = document.getElementById('ofppt-table-search');
        if (searchEl) {
            searchEl.value = '';
        }
        state.page = 0;
        state.sortby = '';
        fetchAndRender();
    });

    // Debounced table search.
    let searchTimer = null;
    document.getElementById('ofppt-table-search')?.addEventListener('input', () => {
        clearTimeout(searchTimer);
        searchTimer = setTimeout(() => {
            state.page = 0;
            fetchAndRender();
        }, 350);
    });

    // Pagination buttons.
    document.getElementById('ofppt-page-prev')?.addEventListener('click', () => {
        if (state.page > 0) {
            state.page--;
            fetchAndRender();
        }
    });
    document.getElementById('ofppt-page-next')?.addEventListener('click', () => {
        if ((state.page + 1) < state.totalpages) {
            state.page++;
            fetchAndRender();
        }
    });
};
