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
    INCIDENT: '#e11d48',
    INCIDENT_UNVALIDATED: '#f97316',
    INTERNAL_ASSET: '#0f766e',
};
const PAGE_SIZE = 40;
const ASSET_MARKER_LIMIT = 4000;
const formatCount = (number) => Number(number || 0).toLocaleString('id-ID');
const normalize = (value) => String(value ?? '').trim().replace(/\s+/g, ' ').toLocaleLowerCase('id-ID');
const text = (value) => value === null || value === undefined || value === '' ? '—' : String(value);

function markerColor(item) {
    if (item.layer === 'apkuk') return item.reconciliation_pending ? COLORS.APKUK_PENDING : COLORS.APKUK;
    if (item.layer === 'incident') return item.validation_status === 'DISETUJUI' ? COLORS.INCIDENT : COLORS.INCIDENT_UNVALIDATED;
    if (item.layer === 'internal_asset') return COLORS.INTERNAL_ASSET;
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
    if (item.layer === 'incident') {
        content.appendChild(detailRow('Kategori', 'Gangguan internal'));
        content.appendChild(detailRow('Waktu kejadian', item.occurred_at));
        content.appendChild(detailRow('Pulih', item.recovered_at || 'Belum pulih'));
        content.appendChild(detailRow('Penyulang', item.penyulang));
        content.appendChild(detailRow('POSKO', item.posko));
        content.appendChild(detailRow('Aset / tiang', [item.no_tiang, item.asset_label].filter(Boolean).join(' · ')));
        content.appendChild(detailRow('Penyebab', item.cause || 'Belum diketahui'));
        content.appendChild(detailRow('Validasi TL', item.validation_label));
        const url = String(item.detail_url || '');
        if (/^\/admin\/gangguan\/[0-9a-f-]{36}$/.test(url)) {
            const link = textElement('a', 'Lihat Detail', 'block mt-3 rounded-md bg-blue-700 px-3 py-2 text-center font-semibold');
            link.style.color = '#fff';
            link.href = url;
            content.appendChild(link);
        }
        return content;
    }
    if (item.layer === 'internal_asset') {
        content.appendChild(detailRow('Kategori', 'Aset internal TL'));
        content.appendChild(detailRow('Jenis', item.jenis));
        content.appendChild(detailRow('Nama', item.name));
        content.appendChild(detailRow('Penyulang', item.penyulang));
        content.appendChild(detailRow('Asal data', item.origin === 'SPS_REF' ? 'Kode ada di data SPS' : 'Dicatat internal TL'));
        const url = String(item.detail_url || '');
        if (/^\/admin\/data-internal\/aset\?no_tiang=[^&]+$/.test(url)) {
            const link = textElement('a', 'Lihat relasi aset', 'block mt-3 rounded-md bg-blue-700 px-3 py-2 text-center font-semibold');
            link.style.color = '#fff';
            link.href = url;
            content.appendChild(link);
        }
        return content;
    }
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
    const incidentToggle = $('maps-layer-incident');
    const incidentValidatedOnly = $('maps-incident-validated');
    const internalAssetToggle = $('maps-layer-internal-asset');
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

    const jtmToggle = $('maps-layer-jtm');
    map.createPane('sourceJtm');
    map.getPane('sourceJtm').style.zIndex = '425';
    const jtmCanvas = L.svg({ pane: 'sourceJtm', padding: 0.3 });
    const jtmLayer = L.layerGroup().addTo(map);

    let allJtm = [];
    let currentJtm = [];

    function jtmPopup(item) {
        const root = document.createElement('div');
        root.style.cssText = 'font-size:12px;line-height:1.4;color:#334155;min-width:0';

        function add(parent, tag, value, style = '') {
            const el = document.createElement(tag);
            el.textContent = text(value);
            el.style.cssText = style;
            parent.append(el);
            return el;
        }

        add(root, 'div', 'Segmen Jaringan JTM',
            'font-size:14px;font-weight:700;color:#0f172a');

        add(root, 'div',
            `${text(item.penyulang)} | ${text(item.id_jtm)}`,
            'font-size:11px;color:#64748b;margin-top:4px');

        const grid = document.createElement('div');
        grid.style.cssText = 'display:grid;grid-template-columns:1fr 1fr;gap:8px;background:#f8fafc;border:1px solid #e2e8f0;border-radius:8px;padding:9px;margin-top:10px';

        for (const [label, value] of [
            ['Jenis jaringan', item.jenis_jaringan],
            ['Penghantar', item.jenis_penghantar],
            ['Nilai penghantar sumber', item.nilai_penghantar_raw],
            ['Jarak sumber', item.jarak_raw],
        ]) {
            const cell = document.createElement('div');

            add(cell, 'div', label,
                'font-size:10px;color:#64748b');

            add(cell, 'div', value,
                'font-size:13px;font-weight:700;margin-top:2px');

            grid.append(cell);
        }

        root.append(grid);

        function endpoint(label, name, id, coordinates, url) {
            const section = document.createElement('div');
            section.style.cssText = 'border-top:1px solid #e2e8f0;margin-top:10px;padding-top:8px;overflow-wrap:anywhere';

            add(section, 'div', label,
                'font-size:10px;font-weight:700;color:#64748b;text-transform:uppercase');

            add(section, 'div', name,
                'font-size:13px;font-weight:700;color:#0f172a;margin-top:3px');

            add(section, 'div', id,
                'font-size:11px;color:#64748b');

            add(section, 'div', coordinates.join(', '),
                'font-size:10px;color:#64748b;margin-top:2px');

            if (typeof url === 'string'
                && /^\/admin\/aset\/\d+$/.test(url)) {

                const link = document.createElement('a');
                link.href = url;
                link.textContent = `Lihat Detail ${label}`;

                link.style.cssText = 'display:block;padding:7px 9px;margin-top:6px;border:1px solid #bfdbfe;border-radius:6px;background:#eff6ff;color:#1d4ed8;font-weight:600;text-decoration:none';

                link.addEventListener('click', () => {
                    if (typeof saveState === 'function') saveState();
                });

                section.append(link);
            } else {
                add(section, 'div',
                    'Identitas aset belum cocok secara unik.',
                    'font-size:10px;color:#b45309;margin-top:4px');
            }

            root.append(section);
        }

        endpoint(
            'Aset Awal',
            item.nama_awal,
            item.id_awal,
            item.start,
            item.start_asset_url
        );

        endpoint(
            'Aset Akhir',
            item.nama_akhir,
            item.id_akhir,
            item.end,
            item.end_asset_url
        );

        add(root, 'div',
            `Snapshot: ${text(item.snapshot)} | Baris SPS: ${text(item.source_row_number)}`,
            'font-size:10px;color:#64748b;border-top:1px solid #e2e8f0;margin-top:10px;padding-top:7px');

        add(root, 'div',
            'Data sumber. Satuan dan konektivitas listrik belum diverifikasi.',
            'font-size:10px;color:#b45309;margin-top:5px');

        return root;
    }

    function renderJtm() {
        jtmLayer.clearLayers();

        currentJtm = !feeder.value || !jtmToggle.checked ? [] : allJtm.filter(item => {
            if (item.penyulang !== feeder.value) return false;
            const q = normalize(search.value);
            return !q || normalize([
                item.id_jtm, item.id_awal, item.id_akhir,
                item.nama_awal, item.nama_akhir
            ].filter(Boolean).join(' ')).includes(q);
        });

        for (const item of currentJtm) {
            const type = String(item.jenis_jaringan || '').toUpperCase();
            const color = type === 'SUTM' ? '#2563eb'
                : type === 'SKUTM' ? '#d97706'
                : type === 'SKTM' ? '#9333ea' : '#64748b';

            const line = L.polyline([item.start, item.end], {
                pane: 'sourceJtm',
                renderer: jtmCanvas,
                color,
                weight: 3,
                opacity: 0.85,
                dashArray: type === 'SKUTM' ? '7 4' : type === 'SKTM' ? '2 5' : null,
                bubblingMouseEvents: false,
            });

            line.bindPopup(() => jtmPopup(item), { maxWidth: 340, minWidth: 250, maxHeight: 330, autoPan: true });

            line.on('click', event => {
                if (event.originalEvent) {
                    L.DomEvent.stopPropagation(event.originalEvent);
                }

                line.openPopup(event.latlng);
            });

            line.on('mouseover', () => {
                line.setStyle({ weight: 6, opacity: 1 });
            });

            line.on('mouseout', () => {
                line.setStyle({ weight: 3, opacity: 0.85 });
            });

            line.addTo(jtmLayer);
        }

        stats('maps-jtm-visible', currentJtm.length);
    }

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
        for (const point of payload.incidents_internal || []) {
            data.push({ ...point, layer: 'incident', uid: `incident-${point.id}`, label: text(point.code) });
        }
        for (const point of payload.assets_internal || []) {
            data.push({ ...point, layer: 'internal_asset', uid: `internal-asset-${point.id}`, label: text(point.code) });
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
            ...allJtm.map((item) => item.penyulang),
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
            if (item.layer === 'incident' && (!incidentToggle || !incidentToggle.checked)) return false;
            if (item.layer === 'incident' && incidentValidatedOnly?.checked && item.validation_status !== 'DISETUJUI') return false;
            if (item.layer === 'internal_asset' && (!internalAssetToggle || !internalAssetToggle.checked)) return false;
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
        const coordinates = [
            ...currentLocations.map(item => [Number(item.latitude), Number(item.longitude)]),
            ...currentJtm.flatMap(item => [item.start, item.end]),
        ];
        if (!coordinates.length) return;
        const bounds = L.latLngBounds(coordinates);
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
                jtm: jtmToggle.checked,
                incident: Boolean(incidentToggle?.checked), incidentValidated: Boolean(incidentValidatedOnly?.checked),
                internalAsset: Boolean(internalAssetToggle?.checked),
                tab: activeTab, center: [center.lat, center.lng], zoom: map.getZoom(),
            }));
        } catch (_) {}
    }
    map.on('moveend zoomend', saveState);
    window.addEventListener('pagehide', saveState);

    function renderMap({ fit = true } = {}) {
        renderJtm();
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
                radius: item.layer === 'asset' ? (item.jenis === 'TIANG_TM' ? 3 : 6) : (item.layer === 'apkuk' ? 5 : (item.layer === 'incident' ? 7 : 8)),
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
        body.append(textElement('p', `${item.layer === 'apkuk' ? 'APKUK' : (item.layer === 'incident' ? `Gangguan internal · ${text(item.occurred_at)}` : (item.layer === 'internal_asset' ? `Aset internal TL · ${text(item.jenis)}` : text(item.jenis)))} · ${text(item.penyulang)}`, 'mt-1 text-xs text-slate-500'));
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
        for (const control of [search, jenis, poleToggle, transformerToggle, keypointToggle, apkukToggle, jtmToggle, incidentToggle, incidentValidatedOnly, internalAssetToggle, $('maps-fit')].filter(Boolean)) control.disabled = !selected;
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
            allJtm = Array.isArray(payload.jtm_segments) ? payload.jtm_segments : [];
            $('maps-jtm-summary').textContent =
                `${formatCount(payload.meta?.jtm_mapped ?? 0)} segmen dapat dipetakan; ${formatCount(payload.meta?.jtm_unmapped ?? 0)} ditahan`;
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
                    jtmToggle.checked = s.jtm !== false;
                    if (incidentToggle) incidentToggle.checked = s.incident === true;
                    if (incidentValidatedOnly) incidentValidatedOnly.checked = s.incidentValidated === true;
                    if (internalAssetToggle) internalAssetToggle.checked = s.internalAsset === true;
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
    jtmToggle.addEventListener('change', () => applyFilters({ fit: false }));
    incidentToggle?.addEventListener('change', () => applyFilters({ fit: false }));
    incidentValidatedOnly?.addEventListener('change', () => applyFilters({ fit: false }));
    internalAssetToggle?.addEventListener('change', () => applyFilters({ fit: false }));

    $('maps-reset-filter').addEventListener('click', () => {
        restoring = false;
        restored = null;
        try { sessionStorage.removeItem(stateKey); } catch (_) {}
        search.value = '';
        feeder.value = '';
        jenis.value = '';
        keypointToggle.checked = true;
        apkukToggle.checked = false;
        jtmToggle.checked = true;
        if (incidentToggle) incidentToggle.checked = false;
        if (incidentValidatedOnly) incidentValidatedOnly.checked = false;
        if (internalAssetToggle) internalAssetToggle.checked = false;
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
