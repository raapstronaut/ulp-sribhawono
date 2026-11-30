import L from 'leaflet';
import 'leaflet/dist/leaflet.css';

const COLORS = {
    RECLOSER: '#2563eb',
    LBSM: '#f59e0b',
    FCO: '#16a34a',
    APKUK: '#7c3aed',
    APKUK_PENDING: '#db2777',
    OTHER: '#64748b',
    TIANG_TM: '#dc2626',
    GARDU: '#15803d',
};
const PAGE_SIZE = 40;
const ASSET_MARKER_LIMIT = 4000;
const formatCount = (number) => Number(number || 0).toLocaleString('id-ID');
const normalize = (value) => String(value ?? '').trim().replace(/\s+/g, ' ').toLocaleLowerCase('id-ID');
const text = (value) => value === null || value === undefined || value === '' ? '—' : String(value);

function markerColor(item) {
    if (item.layer === 'apkuk') return item.reconciliation_pending ? COLORS.APKUK_PENDING : COLORS.APKUK;
    return COLORS[String(item.jenis || '').trim().toUpperCase()] || COLORS.OTHER;
}

function assetIcon(item) {
    const pole = item.jenis === 'TIANG_TM';
    const shape = pole ? `<path d="M12 3v18M5 9h14M8 5v4M16 5v4" stroke="currentColor" stroke-width="2.5" stroke-linecap="round" fill="none"/>` : `<rect x="5" y="3" width="14" height="16" rx="2" fill="none" stroke="currentColor" stroke-width="2"/><path d="M8 7h8M8 11h8M8 19v3M16 19v3" stroke="currentColor" stroke-width="2"/><circle cx="12" cy="15" r="2" fill="currentColor"/>`;
    const size = pole ? 16 : 21;
    return L.divIcon({ className: 'pln-map-asset-icon', iconSize: [size, size], iconAnchor: [size / 2, size / 2], html: `<svg viewBox="0 0 24 24" width="${size}" height="${size}" style="color:${markerColor(item)};filter:drop-shadow(0 0 1px white)">${shape}</svg>` });
}

function textElement(tag, value, className = '') {
    const element = document.createElement(tag);
    element.textContent = text(value);
    if (className) element.className = className;
    return element;
}

function detailRow(label, value) {
    const row = document.createElement('div');
    row.className = 'mt-1 text-xs';
    row.append(textElement('span', `${label}: `, 'font-semibold'), textElement('span', value));
    return row;
}

function popupFor(item) {
    const content = document.createElement('div');
    content.style.minWidth = '190px';
    content.appendChild(textElement('strong', item.label, 'block mb-2 text-sm'));
    content.appendChild(detailRow('Kategori', item.layer === 'apkuk' ? 'APKUK' : text(item.jenis)));
    content.appendChild(detailRow('Penyulang', item.penyulang));
    if (item.penyulang_sumber && item.penyulang_sumber !== item.penyulang) content.appendChild(detailRow('Penyulang (sumber)', item.penyulang_sumber));
    if (item.no_tiang) content.appendChild(detailRow('No. Tiang', item.no_tiang));
    if (item.status) content.appendChild(detailRow('Status', item.status));
    if (item.tanggal) content.appendChild(detailRow('Tanggal', item.tanggal));
    if (item.kurang_bh !== null && item.kurang_bh !== undefined) content.appendChild(detailRow('Kurang bh', item.kurang_bh));
    if (item.note) content.appendChild(detailRow('Catatan', item.note));
    if (item.reconciliation_pending) content.appendChild(detailRow('Sumber', 'Tidak ada di APKUK_RAW terbaru — menunggu rekonsiliasi'));
    if (item.layer === 'asset') {
        content.appendChild(detailRow('ID aset sumber', item.source_id));
        content.appendChild(detailRow('Section (sumber)', item.section_raw));
        content.appendChild(detailRow('Posko (sumber)', item.posko_raw));
        content.appendChild(textElement('p', 'Identitas aset belum terverifikasi', 'mt-2 text-xs text-slate-500'));

    }
    content.appendChild(detailRow('Koordinat', `${item.latitude}, ${item.longitude}`));
    const url = String(item.detail_url || '');
    if (/^\/admin\/(?:aset|apkuk|maps\/keypoint)\/\d+$/.test(url)) {
        const link = textElement('a', 'Lihat Detail', 'block mt-3 rounded-md bg-blue-700 px-3 py-2 text-center font-semibold');
        link.style.color = '#fff';
        link.href = url;
        content.appendChild(link);
    }
    return content;
}

document.addEventListener('DOMContentLoaded', () => {
    const element = document.getElementById('admin-network-map');
    if (!element) return;

    const $ = (id) => document.getElementById(id);
    const search = $('maps-search');
    const feeder = $('maps-penyulang-filter');
    const jenis = $('maps-jenis-filter');
    const keypointToggle = $('maps-layer-keypoint');
    const apkukToggle = $('maps-layer-apkuk');
    const poleToggle = $('maps-layer-pole');
    const transformerToggle = $('maps-layer-transformer');
    const status = $('maps-filter-status');
    const resultsElement = $('maps-results');
    const moreButton = $('maps-load-more');
    const tabLocations = $('maps-tab-locations');
    const tabGangguan = $('maps-tab-gangguan');
    const tabIssues = $('maps-tab-issues');
    const caption = $('maps-list-caption');
    const refreshButton = $('maps-refresh');
    const updated = $('maps-updated');

    const map = L.map(element, { preferCanvas: true }).setView([-5.2, 105.8], 11);
    L.tileLayer('https://tile.openstreetmap.org/{z}/{x}/{y}.png', {
        maxZoom: 19,
        attribution: '&copy; OpenStreetMap contributors',
    }).addTo(map);
    const canvas = L.canvas({ padding: 0.4 });
    map.createPane('sourceAssets').style.zIndex = '450';
    const legendDialog = $('maps-legend-dialog');
    $('maps-legend-open').addEventListener('click', () => legendDialog.showModal());
    $('maps-legend-close').addEventListener('click', () => legendDialog.close());
    legendDialog.addEventListener('click', (event) => { if (event.target === legendDialog) legendDialog.close(); });
    const markerLayer = L.layerGroup().addTo(map);

    let allLocations = [];
    let allGangguan = [];
    let allIssues = [];
    let currentLocations = [];
    let assetOmitted = 0;
    let currentGangguan = [];
    let currentIssues = [];
    let markerById = new Map();
    let activeTab = 'locations';
    let visibleRows = PAGE_SIZE;
    let loaded = false;
    let fetchInProgress = false;

    const statusText = (message) => { if (status) status.textContent = message; };
    const stats = (field, value) => { const target = $(field); if (target) target.textContent = formatCount(value); };

    function buildLocations(payload) {
        const area = payload.meta?.operational_bounds;
        const data = [];
        for (const point of payload.keypoints || []) {
            data.push({
                ...point,
                layer: 'keypoint',
                uid: `keypoint-${point.id}`,
                label: text(point.nama),
            });
        }
        for (const point of payload.apkuks || []) {
            data.push({
                ...point,
                layer: 'apkuk',
                uid: `apkuk-${point.id}`,
                label: text(point.no_tiang || point.source_id || `APKUK ${point.id}`),
            });
        }
        for (const point of payload.assets || []) {
            data.push({ ...point, layer: 'asset', uid: `asset-${point.id}`, label: text(point.nama || point.source_id) });
        }
        return data.filter((point) => {
            const lat = Number(point.latitude);
            const lon = Number(point.longitude);
            // Server sudah memisahkan koordinat invalid ke coordinate_issues; batas wilayah diperiksa
            // lagi di sini karena titik yang lolos menentukan batas tampilan peta (fitToPoints).
            return point.latitude !== null && point.longitude !== null
                && Number.isFinite(lat) && Number.isFinite(lon)
                && lat >= -90 && lat <= 90 && lon >= -180 && lon <= 180
                && (!area || (lat >= area.south && lat <= area.north && lon >= area.west && lon <= area.east));
        });
    }

    function updateFilterOptions() {
        const currentFeeder = feeder.value;
        const currentJenis = jenis.value;
        const feeders = [...new Set([
            ...allLocations.map((item) => item.penyulang),
            ...allGangguan.map((item) => item.penyulang),
            ...allIssues.map((item) => item.penyulang),
        ].filter(Boolean))].sort((a, b) => a.localeCompare(b, 'id'));
        const types = [...new Set(allLocations
            .filter((item) => item.layer === 'keypoint')
            .map((item) => item.jenis).filter(Boolean))]
            .sort((a, b) => a.localeCompare(b, 'id'));

        feeder.replaceChildren(new Option('Pilih Penyulang', ''));
        jenis.replaceChildren(new Option('Semua Jenis', ''));
        for (const value of feeders) feeder.add(new Option(value, value));
        for (const value of types) jenis.add(new Option(value, value));
        feeder.value = feeders.includes(currentFeeder) ? currentFeeder : '';
        jenis.value = types.includes(currentJenis) ? currentJenis : '';
    }

    function currentMatches(item) {
        const q = normalize(search.value);
        if (!feeder.value || item.penyulang !== feeder.value) return false;
        if (q && !normalize([
            item.label, item.no_tiang, item.source_id, item.peralatan, item.id,
        ].filter(Boolean).join(' ')).includes(q)) return false;
        return true;
    }

    function filterData() {
        currentLocations = allLocations.filter((item) => {
            if (item.layer === 'keypoint' && !keypointToggle.checked) return false;
            if (item.layer === 'apkuk' && !apkukToggle.checked) return false;
            if (item.layer === 'asset') {
                if (item.jenis === 'TIANG_TM' && !poleToggle.checked) return false;
                if (item.jenis === 'GARDU' && !transformerToggle.checked) return false;
            }
            if (jenis.value && item.layer === 'keypoint' && item.jenis !== jenis.value) return false;
            return currentMatches(item);
        });
        let assetCount = 0;
        assetOmitted = 0;
        currentLocations = currentLocations.filter((item) => {
            if (item.layer !== 'asset') return true;
            if (++assetCount <= ASSET_MARKER_LIMIT) return true;
            assetOmitted++;
            return false;
        });
        currentGangguan = allGangguan.filter(currentMatches);
        currentIssues = allIssues.filter(currentMatches);
    }

    function fitToPoints() {
        if (!currentLocations.length) return;
        const bounds = L.latLngBounds(currentLocations.map((item) => [Number(item.latitude), Number(item.longitude)]));
        if (bounds.isValid()) map.fitBounds(bounds.pad(0.06), { maxZoom: 14, animate: false });
    }

    const stateKey = 'pln.maps.filters.v4';
    let restored = null;
    try { restored = JSON.parse(sessionStorage.getItem(stateKey) || 'null'); } catch (_) {}
    let restoring = Boolean(restored && typeof restored === 'object' && restored.feeder);
    function saveState() {
        if (restoring || !loaded) return;
        try {
            if (!feeder.value) { sessionStorage.removeItem(stateKey); return; }
            const center = map.getCenter();
            sessionStorage.setItem(stateKey, JSON.stringify({
                feeder: feeder.value, search: search.value, jenis: jenis.value,
                pole: poleToggle.checked, gardu: transformerToggle.checked,
                keypoint: keypointToggle.checked, apkuk: apkukToggle.checked,
                tab: activeTab, center: [center.lat, center.lng], zoom: map.getZoom(),
            }));
        } catch (_) {}
    }
    map.on('moveend zoomend', saveState);
    window.addEventListener('pagehide', saveState);

    function renderMap({ fit = true } = {}) {
        markerLayer.clearLayers();
        markerById = new Map();
        map.closePopup();
        if (!feeder.value) {
            map.setView([-5.2, 105.8], 11, { animate: false });
            stats('maps-stat-visible', 0);
            statusText('Pilih penyulang terlebih dahulu');
            return;
        }
        for (const item of [...currentLocations].sort((a, b) => Number(b.layer === 'asset') - Number(a.layer === 'asset'))) {
            const coordinates = [Number(item.latitude), Number(item.longitude)];
            const marker = item.layer === 'asset'
                ? L.marker(coordinates, { icon: assetIcon(item), pane: 'sourceAssets', keyboard: true, interactive: true, bubblingMouseEvents: false, title: item.label })
                : L.circleMarker(coordinates, {
                renderer: canvas,
                radius: item.layer === 'asset' ? (item.jenis === 'TIANG_TM' ? 3 : 6) : (item.layer === 'apkuk' ? 5 : 8),
                color: '#ffffff',
                weight: 1.5,
                fillColor: markerColor(item),
                fillOpacity: 0.92,
                bubblingMouseEvents: false,
            });
            marker.bindPopup(() => popupFor(item), { maxWidth: 330 });
            marker.addTo(markerLayer);
            markerById.set(item.uid, marker);
        }
        stats('maps-stat-visible', currentLocations.length);
        statusText(`${formatCount(currentLocations.length)} marker di peta · ${formatCount(currentGangguan.length)} Gangguan dalam daftar`
            + (currentIssues.length ? ` · ${formatCount(currentIssues.length)} titik tidak dipetakan (koordinat invalid)` : '')
            + (assetOmitted ? ` · ${formatCount(assetOmitted)} aset belum ditampilkan; persempit pencarian` : ''));
        if (fit) {
            fitToPoints();
            // Pencarian hanya memusatkan peta; navigasi memerlukan klik pengguna.
        }
    }

    function listItemForLocation(item) {
        const button = document.createElement('button');
        button.type = 'button';
        button.className = 'block w-full rounded-lg border border-slate-200 px-3 py-2.5 text-left hover:border-blue-300 hover:bg-blue-50 focus:outline-none focus:ring-2 focus:ring-blue-300';
        const top = document.createElement('div');
        top.className = 'flex items-start gap-2';
        const dot = document.createElement('span');
        dot.className = 'mt-1.5 h-2.5 w-2.5 shrink-0 rounded-full';
        dot.style.backgroundColor = markerColor(item);
        const body = document.createElement('div');
        body.className = 'min-w-0';
        body.append(textElement('p', item.label, 'break-words text-sm font-semibold text-slate-900'));
        body.append(textElement('p', `${item.layer === 'apkuk' ? 'APKUK' : text(item.jenis)} · ${text(item.penyulang)}`, 'mt-1 text-xs text-slate-500'));
        if (item.layer === 'apkuk' && item.status) body.append(textElement('p', `Status: ${item.status}`, 'mt-1 text-xs text-slate-500'));
        if (item.reconciliation_pending) body.append(textElement('p', 'Menunggu rekonsiliasi sumber', 'mt-1 text-xs font-semibold text-amber-700'));
        top.append(dot, body);
        button.append(top);
        button.addEventListener('click', () => {
            const marker = markerById.get(item.uid);

            if (!marker) return;
            map.setView(marker.getLatLng(), Math.max(15, map.getZoom()));
            marker.openPopup();
        });
        return button;
    }

    function listItemForGangguan(item) {
        const container = document.createElement('div');
        container.className = 'rounded-lg border border-slate-200 bg-slate-50 px-3 py-2.5';
        container.append(textElement('p', item.peralatan || item.no_tiang || item.id, 'text-sm font-semibold text-slate-800'));
        const feederLabel = item.penyulang_sumber && item.penyulang_sumber !== item.penyulang ? `${text(item.penyulang)} (sumber: ${item.penyulang_sumber})` : text(item.penyulang);
        container.append(textElement('p', `${feederLabel} · ${text(item.tanggal)}`, 'mt-1 text-xs text-slate-500'));
        container.append(textElement('p', `No. Tiang: ${text(item.no_tiang)} · ${text(item.sifat)}`, 'mt-1 text-xs text-slate-500'));
        return container;
    }

    function listItemForIssue(item) {
        const container = document.createElement('div');
        container.className = 'rounded-lg border border-amber-200 bg-amber-50 px-3 py-2.5';
        container.dataset.coordinateIssue = item.uid;
        container.append(textElement('p', item.label, 'break-words text-sm font-semibold text-slate-900'));
        container.append(textElement('p', `${item.layer === 'apkuk' ? 'APKUK' : text(item.jenis)} · ${text(item.penyulang)}${item.source_id ? ` · ID ${item.source_id}` : ''}`, 'mt-1 text-xs text-slate-600'));
        container.append(textElement('p', `Koordinat sumber: ${item.latitude}, ${item.longitude}`, 'mt-1 text-xs text-slate-700'));
        container.append(textElement('p', item.issue_label, 'mt-1 text-xs font-semibold text-amber-800'));
        if (item.source_row_number) container.append(textElement('p', `Baris sumber: ${item.source_row_number}`, 'mt-1 text-xs text-slate-500'));
        return container;
    }

    function renderList() {
        const tabs = {
            locations: { button: tabLocations, source: currentLocations, row: listItemForLocation, caption: (n) => `${n} lokasi cocok. Klik nama untuk melihat popup dan membuka detail. Gunakan daftar jika marker bertumpuk.` },
            gangguan: { button: tabGangguan, source: currentGangguan, row: listItemForGangguan, caption: (n) => `${n} laporan cocok. Gangguan belum memiliki koordinat untuk dipetakan.` },
            issues: { button: tabIssues, source: currentIssues, row: listItemForIssue, caption: (n) => `${n} titik tidak dipetakan karena koordinatnya invalid dan tidak memengaruhi batas tampilan peta. Nilai asli tidak diubah; perbaikan dilakukan di sumber.` },
        };
        const active = tabs[activeTab];
        const source = active.source;
        for (const [key, tab] of Object.entries(tabs)) {
            const selected = key === activeTab;
            tab.button.setAttribute('aria-selected', String(selected));
            tab.button.className = selected
                ? 'flex-1 border-b-2 border-blue-600 px-2 py-3 text-sm font-bold text-blue-700'
                : 'flex-1 border-b-2 border-transparent px-2 py-3 text-sm font-semibold text-slate-600 hover:bg-slate-50';
        }
        tabIssues.textContent = `Koordinat Invalid (${formatCount(currentIssues.length)})`;
        caption.textContent = feeder.value ? active.caption(formatCount(source.length)) : 'Pilih penyulang untuk melihat daftar data.';
        resultsElement.replaceChildren();
        if (!source.length) {
            resultsElement.append(textElement('p', !feeder.value ? 'Pilih penyulang terlebih dahulu.' : (loaded ? 'Tidak ada hasil yang cocok.' : 'Memuat data...'), 'p-4 text-sm text-slate-500'));
        } else {
            const slice = source.slice(0, visibleRows);
            for (const item of slice) {
                const row = active.row(item);
                row.setAttribute('role', 'listitem');
                resultsElement.appendChild(row);
            }
        }
        moreButton.classList.toggle('hidden', source.length <= visibleRows);
        moreButton.textContent = `Tampilkan Lebih Banyak (${formatCount(source.length - visibleRows)} tersisa)`;
    }

    function applyFilters({ fit = true } = {}) {
        visibleRows = PAGE_SIZE;
        const selected = Boolean(feeder.value);
        $('maps-select-prompt').hidden = selected;
        for (const control of [search, jenis, poleToggle, transformerToggle, keypointToggle, apkukToggle, $('maps-fit')]) control.disabled = !selected;
        filterData();
        renderMap({ fit });
        renderList();
        saveState();
    }

    async function loadData() {
        if (fetchInProgress) return;
        fetchInProgress = true;
        refreshButton.disabled = true;
        refreshButton.textContent = 'Memuat...';
        statusText('Mengambil data terbaru dari database...');
        try {
            const response = await fetch(element.dataset.endpoint, {
                credentials: 'same-origin',
                headers: { Accept: 'application/json' },
                cache: 'no-store',
            });
            if (!response.ok) throw new Error(`HTTP ${response.status}`);
            const payload = await response.json();
            if (!Array.isArray(payload.keypoints) || !Array.isArray(payload.apkuks) || !Array.isArray(payload.gangguans)) {
                throw new Error('Format respons Maps tidak sesuai');
            }
            allLocations = buildLocations(payload);
            allGangguan = payload.gangguans;
            allIssues = payload.coordinate_issues || [];
            const meta = payload.meta || {};
            stats('maps-stat-asset', meta.asset_mapped ?? 0);
            $('maps-asset-summary').textContent = `${formatCount(meta.asset_total)} record sumber; ${formatCount(meta.asset_unmapped)} tanpa GPS valid`;
            stats('maps-stat-keypoint', meta.keypoint_mapped ?? payload.keypoints.length);
            stats('maps-stat-apkuk', meta.apkuk_mapped ?? payload.apkuks.length);
            stats('maps-stat-gangguan', meta.gangguan_total ?? payload.gangguans.length);
            updated.textContent = `Data dibaca: ${text(meta.generated_at)} · APKUK tanpa GPS: ${formatCount(meta.apkuk_without_coordinates)}`
                + (allIssues.length ? ` · Koordinat invalid: ${formatCount(allIssues.length)}` : '')
                + (meta.apkuk_pending_reconciliation ? ` · APKUK menunggu rekonsiliasi (tidak dihitung aktif): ${formatCount(meta.apkuk_pending_reconciliation)}` : '');
            loaded = true;
            updateFilterOptions();
            if (restoring) {
                const s = restored;
                if ([...feeder.options].some(o => o.value === s.feeder)) {
                    feeder.value = s.feeder;
                    search.value = typeof s.search === 'string' ? s.search : '';
                    jenis.value = [...jenis.options].some(o => o.value === s.jenis) ? s.jenis : '';
                    poleToggle.checked = s.pole !== false;
                    transformerToggle.checked = s.gardu !== false;
                    keypointToggle.checked = s.keypoint !== false;
                    apkukToggle.checked = s.apkuk === true;
                    activeTab = ['locations', 'gangguan', 'issues'].includes(s.tab) ? s.tab : 'locations';
                }
                const validView = feeder.value && Array.isArray(s.center) && s.center.length === 2
                    && s.center.every(Number.isFinite) && Math.abs(s.center[0]) <= 90
                    && Math.abs(s.center[1]) <= 180 && Number.isFinite(s.zoom) && s.zoom >= 0 && s.zoom <= 19;
                applyFilters({ fit: !validView });
                if (validView) map.setView(s.center, s.zoom, { animate: false });
                restoring = false;
                saveState();
            } else {
                applyFilters();
            }
        } catch (error) {
            console.error('Gagal membaca data Peta Jaringan:', error);
            statusText(`Gagal memuat data: ${error.message}. Coba Segarkan Data.`);
            if (!loaded) {
                resultsElement.replaceChildren(textElement('p', 'Data belum tersedia. Pastikan Laravel dan database aktif.', 'p-4 text-sm text-rose-700'));
            }
        } finally {
            fetchInProgress = false;
            refreshButton.disabled = false;
            refreshButton.textContent = 'Segarkan Data';
        }
    }

    search.addEventListener('input', () => applyFilters());
    feeder.addEventListener('change', () => applyFilters());
    jenis.addEventListener('change', () => applyFilters());
    keypointToggle.addEventListener('change', () => applyFilters());
    apkukToggle.addEventListener('change', () => applyFilters());
    poleToggle.addEventListener('change', () => applyFilters());
    transformerToggle.addEventListener('change', () => applyFilters());

    $('maps-reset-filter').addEventListener('click', () => {
        restoring = false;
        restored = null;
        try { sessionStorage.removeItem(stateKey); } catch (_) {}
        search.value = '';
        feeder.value = '';
        jenis.value = '';
        keypointToggle.checked = true;
        apkukToggle.checked = false;
        poleToggle.checked = true;
        transformerToggle.checked = true;
        activeTab = 'locations';
        applyFilters();
    });
    $('maps-fit').addEventListener('click', fitToPoints);
    refreshButton.addEventListener('click', loadData);
    moreButton.addEventListener('click', () => { visibleRows += PAGE_SIZE; renderList(); });
    tabLocations.addEventListener('click', () => { activeTab = 'locations'; visibleRows = PAGE_SIZE; renderList(); });
    tabGangguan.addEventListener('click', () => { activeTab = 'gangguan'; visibleRows = PAGE_SIZE; renderList(); });
    tabIssues.addEventListener('click', () => { activeTab = 'issues'; visibleRows = PAGE_SIZE; renderList(); });

    map.on('click', (event) => {
        if (!feeder.value) return;
        const { lat, lng } = event.latlng;
        L.popup().setLatLng(event.latlng)
            .setContent(`Latitude: ${lat.toFixed(6)}<br>Longitude: ${lng.toFixed(6)}`)
            .openOn(map);
    });

    applyFilters();
    loadData();
    // Data sinkronisasi bisa berubah melalui cron Railway; pembaruan peta saat halaman terbuka.
    window.setInterval(loadData, 15 * 60 * 1000);
});
