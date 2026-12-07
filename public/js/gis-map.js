/* Shared OpenLayers map: base imagery, vector-tile reference layers, layer switcher, measuring, swipe.
   Colours are read from CSS custom properties at runtime (never hex), so light and dark follow the tokens. */
(function () {
    'use strict';

    const root = document.documentElement;
    const reduced = () => root.dataset.motion === 'reduced' || window.matchMedia('(prefers-reduced-motion: reduce)').matches;

    /* Resolve a token to an rgb() string, optionally with alpha. A probe element lets the browser resolve var() chains. */
    const probe = document.createElement('span');
    probe.style.display = 'none';
    function token(name, alpha) {
        document.body.append(probe);
        probe.style.color = 'var(' + name + ')';
        const rgb = getComputedStyle(probe).color;
        probe.remove();
        if (alpha === undefined || alpha >= 1) return rgb;
        const m = rgb.match(/[\d.]+/g);
        return m ? 'rgba(' + m[0] + ',' + m[1] + ',' + m[2] + ',' + alpha + ')' : rgb;
    }

    /* DRTSP2030.lyrx CIMUniqueValueRenderer classes (field: legend), referencing tokens.css custom properties only. */
    const DRTSP_CLASSES = [
        { label: 'Perumahan Terancang', fillToken: '--color-drtsp-perumahan-terancang' },
        { label: 'Kampung', fillToken: '--color-drtsp-kampung' },
        { label: 'Perniagaan dan Perkhidmatan', fillToken: '--color-drtsp-perniagaan' },
        { label: 'Industri', fillToken: '--color-drtsp-industri' },
        { label: 'Pembangunan Bercampur', fillToken: '--color-drtsp-bercampur' },
        { label: 'Pendidikan', fillToken: '--color-drtsp-pendidikan', strokeToken: '--color-drtsp-stroke-pendidikan', wide: true },
        { label: 'Keagamaan', fillToken: '--color-drtsp-keagamaan', strokeToken: '--color-drtsp-stroke-keagamaan', wide: true },
        { label: 'Perkuburan', fillToken: '--color-drtsp-perkuburan' },
        { label: 'Keselamatan', fillToken: '--color-drtsp-keselamatan' },
        { label: 'Kesihatan', fillToken: '--color-drtsp-kesihatan' },
        { label: 'Kegunaan Kerajaan', fillToken: '--color-drtsp-kerajaan' },
        { label: 'Kemudahan Awam', fillToken: '--color-drtsp-kemudahan-awam' },
        { label: 'Rumah Kebajikan', fillToken: '--color-drtsp-kebajikan' },
        { label: 'Rumah Persatuan / Pertubuhan', fillToken: '--color-drtsp-persatuan' },
        { label: 'Tanah Lapang dan Rekreasi', fillToken: '--color-drtsp-tanah-lapang' },
        { label: 'Pengangkutan', fillToken: '--color-drtsp-pengangkutan' },
        { label: 'Infrastruktur dan Utiliti', fillToken: '--color-drtsp-infrastruktur', strokeToken: '--color-drtsp-stroke-infrastruktur', wide: true },
        { label: 'Jelapang Padi', fillToken: '--color-drtsp-jelapang-padi' },
        { label: 'Lain-lain Pertanian', fillToken: '--color-drtsp-pertanian-lain' },
        { label: 'Penternakan', fillToken: '--color-drtsp-penternakan' },
        { label: 'Akuakultur', fillToken: '--color-drtsp-akuakultur' },
        { label: 'Hutan', fillToken: '--color-drtsp-hutan' },
        { label: 'Hutan Simpanan Kekal', fillToken: '--color-drtsp-hutan-simpanan' },
        { label: 'Badan Air', fillToken: '--color-drtsp-badan-air' },
    ];

    const DAERAH_NAMES = {
        '0701': '0701 · Seberang Perai Tengah',
        '0702': '0702 · Seberang Perai Utara',
        '0703': '0703 · Seberang Perai Selatan',
    };

    function formatLength(metres) {
        return metres >= 1000 ? (metres / 1000).toFixed(2) + ' km' : Math.round(metres * 10) / 10 + ' m';
    }
    function formatArea(squareMetres) {
        return squareMetres >= 10000 ? (squareMetres / 10000).toFixed(2) + ' ha' : Math.round(squareMetres) + ' m²';
    }

    function cleanText(val) {
        if (val === undefined || val === null) return '';
        const s = String(val).trim();
        return s === '' ? '' : s;
    }

    /* Populate a <ul> with the 24 DRTSP2030.lyrx colour swatches using resolved palette colours. */
    function renderDrtspLegendItems(listEl, palette) {
        if (!listEl || !palette || !palette.drtsp) return;
        listEl.replaceChildren();
        DRTSP_CLASSES.forEach(cls => {
            const spec = palette.drtsp[cls.label] || palette.drtspDefault;
            const li = document.createElement('li');
            li.className = 'map-legend-item';
            const swatch = document.createElement('span');
            swatch.className = 'map-popup-swatch';
            swatch.style.backgroundColor = spec.fill;
            swatch.style.borderColor = spec.stroke;
            if (spec.wide) swatch.style.borderWidth = '1.5px';
            const text = document.createElement('span');
            text.textContent = cls.label;
            li.append(swatch, text);
            listEl.append(li);
        });
    }

    /* Build the DRTSP2030.lyrx TwoColumnTable popup section using textContent only. */
    function buildDrtspPopupSection(props, palette) {
        if (!props) return null;
        const wrap = document.createElement('div');
        wrap.className = 'map-popup-zoning';

        const legendLabel = cleanText(props.legend) || cleanText(props.gtn1) || 'Zon DRTSP 2030';
        const spec = (palette && palette.drtsp && palette.drtsp[legendLabel]) || (palette && palette.drtspDefault) || null;

        const head = document.createElement('div');
        head.className = 'map-popup-zoning-head';
        if (spec) {
            const swatch = document.createElement('span');
            swatch.className = 'map-popup-swatch';
            swatch.style.backgroundColor = spec.fill;
            swatch.style.borderColor = spec.stroke;
            if (spec.wide) swatch.style.borderWidth = '1.5px';
            head.append(swatch);
        }
        const titleWrap = document.createElement('div');
        titleWrap.className = 'map-popup-zoning-title';
        const title = document.createElement('strong');
        title.textContent = legendLabel;
        const subtitle = document.createElement('small');
        subtitle.textContent = cleanText(props.nama_rt) || 'Draf Rancangan Tempatan Seberang Perai 2030';
        titleWrap.append(title, subtitle);
        head.append(titleWrap);
        wrap.append(head);

        const luasVal = Number(props.luas_h);
        const luasText = isFinite(luasVal) && luasVal > 0 ? Number(luasVal.toFixed(4)) + ' ha' : '';
        const bpkParts = [cleanText(props.nama_bp), cleanText(props.nama_bpk)].filter(Boolean);
        const kodDensit = cleanText(props.kod_densit);
        const densiti = Number(props.densiti);
        const makDensit = Number(props.mak_densit);
        const nisbPlot = Number(props.nisb_plot);
        const makNisb = Number(props.mak_nisb_p);
        const daerahCode = cleanText(props.daerah_id);

        const rows = [
            ['Kelas zon', cleanText(props.legend)],
            ['Kod guna tanah', cleanText(props.kod_gtn)],
            ['Guna tanah 1', cleanText(props.gtn1)],
            ['Guna tanah 2', cleanText(props.gtn2)],
            ['Guna tanah 3', cleanText(props.gtn3)],
            ['Status', cleanText(props.status)],
            ['Nama', cleanText(props.nama)],
            ['No. lot', cleanText(props.no_lot)],
            ['UPI', cleanText(props.upi)],
            ['Keluasan', luasText],
            ['Blok Perancangan', cleanText(props.nama_bp) || cleanText(props.bp_id)],
            ['BPK', cleanText(props.nama_bpk) || (Number(props.bpk_id) > 0 ? String(props.bpk_id) : '')],
            ['Kod densiti', kodDensit !== '0' ? kodDensit : ''],
            ['Densiti', isFinite(densiti) && densiti > 0 ? String(densiti) : ''],
            ['Densiti maks.', isFinite(makDensit) && makDensit > 0 ? String(makDensit) : ''],
            ['Nisbah plot', isFinite(nisbPlot) && nisbPlot > 0 ? String(nisbPlot) : ''],
            ['Nisbah plot maks.', isFinite(makNisb) && makNisb > 0 ? String(makNisb) : ''],
            ['Kawalan plinth', cleanText(props.kaw_plinth)],
            ['Had ketinggian', cleanText(props.had_tinggi)],
            ['Kawalan khas', cleanText(props.kwln_khas)],
            ['Daerah', DAERAH_NAMES[daerahCode] || daerahCode],
            ['Kod mukim', cleanText(props.mukim_id)],
            ['Kod seksyen', cleanText(props.seksyen_id)],
            ['Parlimen / DUN', [cleanText(props.parlim_id), cleanText(props.dun_id)].filter(Boolean).join(' / ')],
        ].filter(([, value]) => value !== '');

        if (rows.length > 0) {
            const tableWrap = document.createElement('div');
            tableWrap.className = 'map-popup-table-wrap';
            const table = document.createElement('table');
            table.className = 'map-popup-table';
            const tbody = document.createElement('tbody');
            rows.forEach(([label, value]) => {
                const tr = document.createElement('tr');
                const th = document.createElement('th');
                th.scope = 'row';
                th.textContent = label;
                const td = document.createElement('td');
                td.textContent = value;
                tr.append(th, td);
                tbody.append(tr);
            });
            table.append(tbody);
            tableWrap.append(table);
            wrap.append(tableWrap);
        } else if (bpkParts.length > 0) {
            const p = document.createElement('p');
            p.textContent = bpkParts.join(' · ');
            wrap.append(p);
        }

        return wrap;
    }

    function create(element, config) {
        const labels = config.labels || {};
        const bbox = config.regionBbox || [100.33, 5.10, 100.60, 5.62];
        const regionExtent = ol.proj.transformExtent(bbox, 'EPSG:4326', 'EPSG:3857');
        const palette = {};
        const registry = []; // {id, label, layer, opacity input}
        const refreshers = [];

        function refreshPalette() {
            palette.lot = token('--color-neutral-500');
            palette.lotFill = token('--color-neutral-500', 0.08);
            palette.zoning = token('--status-ai');
            palette.zoningFill = token('--status-ai', 0.12);
            palette.utility = token('--status-info');
            palette.utilityFill = token('--status-info', 0.12);
            palette.accent = token('--color-accent-700');
            palette.accentFill = token('--color-accent-700', 0.18);
            palette.muted = token('--color-neutral-500');
            palette.mutedFill = token('--color-neutral-500', 0.12);
            palette.legacy = token('--status-attention');
            palette.surface = token('--color-surface');
            palette.measure = token('--color-accent-600');
            palette.measureFill = token('--color-accent-600', 0.15);
            palette.boundaryHalo = token('--color-on-accent', 0.62);
            palette.boundary = token('--status-critical');
            palette.boundaryFill = token('--status-critical', 0.08);
            palette.otherBoundaryHalo = token('--color-on-accent', 0.45);
            palette.otherBoundary = token('--status-info');
            palette.otherBoundaryFill = token('--status-info', 0.05);
            palette.highlightHalo = token('--color-on-accent', 0.95);
            palette.highlightStroke = token('--status-attention');
            palette.highlightFill = token('--status-attention', 0.14);
            palette.labelText = token('--color-sidebar-bg');
            palette.labelHalo = token('--color-on-accent', 0.92);
            palette.pkmLabelHalo = token('--color-map-pkm-label-halo', 0.95);
            palette.road = token('--color-map-road');
            palette.roadCasing = token('--color-on-accent', 0.85);
            palette.dun = token('--color-accent-700');
            palette.parlimen = token('--color-navy');
            palette.departments = {
                perancang: {
                    halo: token('--color-department-perancang-light', 0.85),
                    otherHalo: token('--color-department-perancang-light', 0.68),
                    stroke: token('--color-department-perancang-deep'),
                    fill: token('--color-department-perancang-light', 0.09),
                    otherFill: token('--color-department-perancang-light', 0.05),
                    labelText: token('--color-department-perancang-frame'),
                    labelHalo: token('--color-department-perancang-line', 0.96),
                },
                bangunan: {
                    halo: token('--color-department-bangunan-light', 0.85),
                    otherHalo: token('--color-department-bangunan-light', 0.68),
                    stroke: token('--color-department-bangunan-deep'),
                    fill: token('--color-department-bangunan-light', 0.09),
                    otherFill: token('--color-department-bangunan-light', 0.05),
                    labelText: token('--color-department-bangunan-frame'),
                    labelHalo: token('--color-department-bangunan-line', 0.96),
                },
                kejuruteraan: {
                    halo: token('--color-department-kejuruteraan-light', 0.85),
                    otherHalo: token('--color-department-kejuruteraan-light', 0.68),
                    stroke: token('--color-department-kejuruteraan-deep'),
                    fill: token('--color-department-kejuruteraan-light', 0.09),
                    otherFill: token('--color-department-kejuruteraan-light', 0.05),
                    labelText: token('--color-department-kejuruteraan-frame'),
                    labelHalo: token('--color-department-kejuruteraan-line', 0.96),
                },
                landskap: {
                    halo: token('--color-department-landskap-light', 0.85),
                    otherHalo: token('--color-department-landskap-light', 0.68),
                    stroke: token('--color-department-landskap-deep'),
                    fill: token('--color-department-landskap-light', 0.09),
                    otherFill: token('--color-department-landskap-light', 0.05),
                    labelText: token('--color-department-landskap-frame'),
                    labelHalo: token('--color-department-landskap-line', 0.96),
                },
            };
            const defaultStroke = token('--color-drtsp-stroke-default');
            palette.drtspDefault = { fill: token('--color-drtsp-default'), stroke: defaultStroke, wide: false };
            palette.drtspLabelText = token('--color-drtsp-label-text');
            palette.drtspLabelHalo = token('--color-drtsp-label-halo');
            palette.drtsp = {};
            DRTSP_CLASSES.forEach(cls => {
                palette.drtsp[cls.label] = {
                    fill: token(cls.fillToken),
                    stroke: cls.strokeToken ? token(cls.strokeToken) : defaultStroke,
                    wide: cls.wide === true,
                };
            });
        }
        refreshPalette();

        const map = new ol.Map({
            target: element,
            view: new ol.View({ center: ol.extent.getCenter(regionExtent), zoom: 11, extent: ol.extent.buffer(regionExtent, 20000), minZoom: 9, maxZoom: 21,
                ...(config.presentationCamera ? { constrainOnlyCenter: true, enableRotation: false } : {}),
            }),
            ...(config.readOnly ? { interactions: new ol.Collection() } : {}),
            controls: ol.control.defaults.defaults({ rotate: false, zoom: !config.readOnly }),
        });
        map.getView().fit(regionExtent, { size: map.getSize() || [800, 600], duration: 0 });

        /* Imagery error notice: three tile failures within 10 s show it once. */
        const noticeEl = document.getElementById('osc-map-notice');
        let noticeShown = false;
        const failures = [];
        function onTileError() {
            const now = Date.now();
            failures.push(now);
            while (failures.length && now - failures[0] > 10000) failures.shift();
            if (failures.length >= 3 && !noticeShown && noticeEl) {
                noticeShown = true;
                noticeEl.querySelector('[data-map-notice-text]').textContent = labels.imageryUnavailable || '';
                noticeEl.hidden = false;
            }
        }
        if (noticeEl) noticeEl.querySelector('[data-map-notice-close]').addEventListener('click', () => { noticeEl.hidden = true; });

        /* Layer switcher: one checkbox and one opacity slider per layer. Layers are registered with a sort position,
           top to bottom, so the list matches the stacking order. Every layer except the base maps can be reordered by
           dragging its handle or with its up and down buttons; base maps always stay at the bottom. */
        const containerEl = element.parentElement;
        const listEl = (containerEl && containerEl.querySelector('[data-map-layers]')) || document.querySelector('[data-map-layers]');
        const REORDER_FLOOR = 20; // reordered layers take z-indexes just above this, under measuring (100)
        const spriteUrl = ((document.querySelector('svg.icon use') || { getAttribute: () => '' }).getAttribute('href') || '').split('#')[0];
        function icon(name) {
            const svg = document.createElementNS('http://www.w3.org/2000/svg', 'svg');
            svg.setAttribute('class', 'icon');
            svg.setAttribute('aria-hidden', 'true');
            svg.setAttribute('focusable', 'false');
            svg.setAttribute('viewBox', '0 0 24 24');
            svg.setAttribute('fill', 'none');
            svg.setAttribute('stroke', 'currentColor');
            svg.setAttribute('stroke-width', '2');
            svg.setAttribute('stroke-linecap', 'round');
            svg.setAttribute('stroke-linejoin', 'round');
            const use = document.createElementNS('http://www.w3.org/2000/svg', 'use');
            use.setAttribute('href', spriteUrl + '#' + name);
            svg.append(use);
            return svg;
        }
        function addLayer(def) {
            const layer = def.layer;
            layer.setZIndex(def.zIndex);
            layer.setVisible(def.visible !== false);
            layer.setOpacity(def.opacity === undefined ? 1 : def.opacity);
            map.addLayer(layer);
            const entry = { id: def.id, label: def.label, layer: layer, zIndex: def.zIndex, base: def.base === true };
            registry.push(entry);
            registry.sort((a, b) => b.zIndex - a.zIndex);
            renderSwitcher();
            return entry;
        }
        function movable() { return registry.filter(e => !e.base); }
        function moveLayer(entry, toIndex) {
            const order = movable();
            const from = order.indexOf(entry);
            if (from < 0 || toIndex < 0 || toIndex >= order.length || toIndex === from) return false;
            order.splice(from, 1);
            order.splice(toIndex, 0, entry);
            order.forEach((e, i) => { e.zIndex = REORDER_FLOOR + order.length - i; e.layer.setZIndex(e.zIndex); });
            registry.sort((a, b) => b.zIndex - a.zIndex);
            return true;
        }
        let dragged = null;
        function renderSwitcher(focus) {
            if (!listEl) return;
            listEl.replaceChildren();
            const order = movable();
            registry.forEach(entry => {
                if (entry.base && registry.find(e => e.base) === entry) {
                    const heading = document.createElement('li');
                    heading.className = 'map-layer-group';
                    heading.textContent = labels.basemap || 'Peta asas';
                    listEl.append(heading);
                }
                const row = document.createElement('li');
                row.className = 'map-layer-row';
                row.dataset.layerId = entry.id;
                const label = document.createElement('label');
                const check = document.createElement('input');
                check.type = 'checkbox';
                check.checked = entry.layer.getVisible();
                check.addEventListener('change', () => entry.layer.setVisible(check.checked));
                label.append(check, document.createTextNode(entry.label));
                const range = document.createElement('input');
                range.type = 'range';
                range.min = '0'; range.max = '1'; range.step = '0.05';
                range.value = String(entry.layer.getOpacity());
                range.setAttribute('aria-label', entry.label + ' — kelegapan');
                range.addEventListener('input', () => entry.layer.setOpacity(Number(range.value)));
                if (entry.base) {
                    row.append(label, range);
                    listEl.append(row);
                    return;
                }
                const index = order.indexOf(entry);
                const grip = document.createElement('span');
                grip.className = 'map-layer-grip';
                grip.title = labels.dragToReorder || 'Seret untuk susun semula';
                grip.append(icon('grip-vertical'));
                grip.addEventListener('pointerdown', () => { row.draggable = true; });
                grip.addEventListener('pointerup', () => { row.draggable = false; });
                const moves = document.createElement('span');
                moves.className = 'map-layer-move';
                [['up', 'arrow-up', labels.moveUp || 'Naikkan', index - 1], ['down', 'arrow-down', labels.moveDown || 'Turunkan', index + 1]].forEach(([dir, name, text, target]) => {
                    const button = document.createElement('button');
                    button.type = 'button';
                    button.className = 'icon-button';
                    button.dataset.layerMove = dir;
                    button.setAttribute('aria-label', text + ' ' + entry.label);
                    button.title = text;
                    button.disabled = target < 0 || target >= order.length;
                    button.append(icon(name));
                    button.addEventListener('click', () => { if (moveLayer(entry, target)) renderSwitcher({ id: entry.id, dir: dir }); });
                    moves.append(button);
                });
                row.addEventListener('dragstart', event => {
                    dragged = entry;
                    row.classList.add('is-dragging');
                    event.dataTransfer.effectAllowed = 'move';
                    event.dataTransfer.setData('text/plain', entry.id);
                });
                row.addEventListener('dragend', () => {
                    dragged = null;
                    row.draggable = false;
                    row.classList.remove('is-dragging');
                    listEl.querySelectorAll('[data-drop]').forEach(el => el.removeAttribute('data-drop'));
                });
                row.addEventListener('dragover', event => {
                    if (!dragged || dragged === entry) return;
                    event.preventDefault();
                    const rect = row.getBoundingClientRect();
                    row.dataset.drop = event.clientY > rect.top + rect.height / 2 ? 'after' : 'before';
                });
                row.addEventListener('dragleave', () => row.removeAttribute('data-drop'));
                row.addEventListener('drop', event => {
                    event.preventDefault();
                    if (!dragged || dragged === entry) return;
                    let target = order.indexOf(entry) + (row.dataset.drop === 'after' ? 1 : 0);
                    if (order.indexOf(dragged) < target) target -= 1;
                    moveLayer(dragged, target);
                    renderSwitcher();
                });
                row.append(grip, label, range, moves);
                if (entry.id === 'drtsp2030') {
                    const details = document.createElement('details');
                    details.className = 'map-layer-legend';
                    const summary = document.createElement('summary');
                    summary.textContent = 'Petunjuk warna (24 kelas)';
                    const legendUl = document.createElement('ul');
                    legendUl.className = 'map-legend-list';
                    renderDrtspLegendItems(legendUl, palette);
                    details.append(summary, legendUl);
                    row.append(details);
                }
                listEl.append(row);
            });
            if (focus) {
                const buttons = listEl.querySelectorAll('[data-layer-id="' + focus.id + '"] [data-layer-move]');
                const preferred = Array.from(buttons).find(b => b.dataset.layerMove === focus.dir && !b.disabled);
                const fallback = Array.from(buttons).find(b => !b.disabled);
                if (preferred || fallback) (preferred || fallback).focus();
            }
        }

        /* Floating layer panel: the layers button at the bottom left of the map opens and closes it; Escape closes it. */
        const layersToggle = (containerEl && containerEl.querySelector('[data-map-layers-toggle]')) || document.querySelector('[data-map-layers-toggle]');
        const layersPanel = layersToggle && document.getElementById(layersToggle.getAttribute('aria-controls'));
        function setLayersPanel(open) {
            layersPanel.dataset.open = String(open);
            layersPanel.inert = !open;
            layersToggle.setAttribute('aria-expanded', String(open));
        }
        if (layersPanel) {
            layersToggle.addEventListener('click', () => setLayersPanel(layersPanel.dataset.open !== 'true'));
            layersPanel.addEventListener('keydown', event => {
                if (event.key === 'Escape') { setLayersPanel(false); layersToggle.focus(); }
            });
        }

        const layers = { imagery: {}, reference: {} };

        /* Base layers (bottom of the stack). */
        (config.imagery || []).forEach((src, index) => {
            const xyzOpts = { url: src.url, attributions: src.attribution, maxZoom: 20 };
            if (src.crossOrigin !== null) {
                xyzOpts.crossOrigin = src.crossOrigin || 'anonymous';
            }
            const source = new ol.source.XYZ(xyzOpts);
            source.on('tileloaderror', onTileError);
            const layer = new ol.layer.Tile({ source: source });
            layers.imagery[src.key] = layer;
            addLayer({ id: src.key, label: labels[src.key] || src.label, layer: layer, zIndex: 10 + index, visible: src.key === (config.initialBasemap ?? 'imagery'), base: true });
        });

        /* Reference layers: cadastral lots above other layers, which sit above imagery. */
        function styleFor(id, getLayer) {
            const kind = id === 'lots' ? 'lot' : (id === 'zoning' ? 'zoning' : 'utility');
            const width = id === 'lots' ? 1 : 1.5;
            const cache = {};
            const labelCache = {};
            return function (feature, resolution) {
                const targetLayer = getLayer ? getLayer() : null;
                if (id === 'dun' || id === 'parlimen') {
                    if (!cache.boundary) {
                        cache.boundary = new ol.style.Style({
                            stroke: new ol.style.Stroke({ color: palette[id], width: id === 'parlimen' ? 2.5 : 1.5, lineDash: id === 'parlimen' ? [10, 5] : [4, 4] }),
                        });
                    }
                    return cache.boundary;
                }
                if (id === 'lots' && feature.get('layer') === 'lots_labels') {
                    if (!targetLayer || targetLayer.get('showLabels') !== true || resolution > 3.5) {
                        return null;
                    }
                    const lotText = String(feature.get('lot') || '').trim();
                    if (!lotText) return null;
                    if (!labelCache[lotText]) {
                        labelCache[lotText] = new ol.style.Style({
                            text: new ol.style.Text({
                                text: lotText,
                                font: '500 10px "Google Sans", "Segoe UI", system-ui, sans-serif',
                                fill: new ol.style.Fill({ color: palette.labelText }),
                                stroke: new ol.style.Stroke({ color: palette.labelHalo, width: 3 }),
                                overflow: false,
                            }),
                        });
                    }
                    return labelCache[lotText];
                }
                if (id === 'roads') {
                    const rdc = Number(feature.get('rdc') || 9);
                    const major = rdc > 0 && rdc <= 2;
                    const roadKey = major ? 'road-major' : 'road-local';
                    if (!cache[roadKey]) {
                        cache[roadKey] = [
                            new ol.style.Style({
                                stroke: new ol.style.Stroke({ color: palette.roadCasing, width: major ? 4.4 : 3.0, lineCap: 'round', lineJoin: 'round' }),
                            }),
                            new ol.style.Style({
                                stroke: new ol.style.Stroke({ color: palette.road, width: major ? 2.4 : 1.5, lineCap: 'round', lineJoin: 'round' }),
                            }),
                        ];
                    }
                    if (targetLayer && targetLayer.get('showLabels') === true && resolution <= 6) {
                        const roadName = String(feature.get('nama') || '').trim();
                        if (roadName) {
                            const labelKey = roadKey + ':' + roadName;
                            if (!labelCache[labelKey]) {
                                labelCache[labelKey] = cache[roadKey].concat(new ol.style.Style({
                                    text: new ol.style.Text({
                                        text: roadName,
                                        placement: 'line',
                                        maxAngle: Math.PI / 4,
                                        overflow: false,
                                        font: (major ? '600 10px' : '500 10px') + ' "Google Sans", "Segoe UI", system-ui, sans-serif',
                                        fill: new ol.style.Fill({ color: palette.labelText }),
                                        stroke: new ol.style.Stroke({ color: palette.labelHalo, width: 3 }),
                                    }),
                                }));
                            }
                            return labelCache[labelKey];
                        }
                    }
                    return cache[roadKey];
                }
                if (id === 'drtsp2030') {
                    const clsName = cleanText(feature.get('legend'));
                    const spec = (palette.drtsp && palette.drtsp[clsName]) || palette.drtspDefault;
                    const baseKey = clsName || '__default__';
                    if (!cache[baseKey]) {
                        cache[baseKey] = new ol.style.Style({
                            fill: new ol.style.Fill({ color: spec.fill }),
                            stroke: new ol.style.Stroke({
                                color: spec.stroke,
                                width: spec.wide ? 1.25 : 0.45,
                                lineCap: 'round',
                                lineJoin: 'round',
                            }),
                        });
                    }
                    if (targetLayer && targetLayer.get('showLabels') === true && resolution <= 2.8) {
                        const noLot = cleanText(feature.get('no_lot'));
                        if (noLot) {
                            const lKey = baseKey + ':' + noLot;
                            if (!labelCache[lKey]) {
                                labelCache[lKey] = [
                                    cache[baseKey],
                                    new ol.style.Style({
                                        text: new ol.style.Text({
                                            text: noLot,
                                            font: 'italic 500 10px "Google Sans", "Segoe UI", system-ui, sans-serif',
                                            fill: new ol.style.Fill({ color: palette.drtspLabelText }),
                                            stroke: new ol.style.Stroke({ color: palette.drtspLabelHalo, width: 2.5 }),
                                            overflow: false,
                                        }),
                                    }),
                                ];
                            }
                            return labelCache[lKey];
                        }
                    }
                    return cache[baseKey];
                }
                const type = feature.getGeometry().getType();
                const key = kind + type;
                if (!cache[key]) {
                    const stroke = new ol.style.Stroke({ color: palette[kind], width: width });
                    const fill = new ol.style.Fill({ color: palette[kind + 'Fill'] || palette.lotFill });
                    cache[key] = new ol.style.Style({ stroke: stroke, fill: fill, image: new ol.style.Circle({ radius: 3, stroke: stroke, fill: fill }) });
                }
                return cache[key];
            };
        }
        (config.layers || []).forEach(def => {
            const isLots = def.id === 'lots';
            const isRoads = def.id === 'roads';
            const isDrtsp = def.id === 'drtsp2030';
            const isElectoral = def.id === 'dun' || def.id === 'parlimen';
            const source = new ol.source.VectorTile({ format: new ol.format.MVT(), url: def.tileUrlTemplate, maxZoom: 19, minZoom: isElectoral ? 9 : 12 });
            let layer = null;
            const style = styleFor(def.id, () => layer);
            layer = new ol.layer.VectorTile({ source: source, style: style, declutter: isLots || isRoads || isDrtsp, minZoom: isElectoral ? 9 : (isLots ? 15 : (isDrtsp ? 12 : 13)), renderMode: 'hybrid' });
            layer.set('referenceId', def.id);
            layer.set('showLabels', isDrtsp);
            layers.reference[def.id] = layer;
            refreshers.push(() => { layer.setStyle(styleFor(def.id, () => layer)); });
            addLayer({
                id: def.id,
                label: isLots ? (labels.cadastre || def.label) : def.label,
                layer: layer,
                zIndex: isRoads ? 35 : (isLots ? 30 : (def.id === 'parlimen' ? 27 : (def.id === 'dun' ? 26 : (isDrtsp ? 22 : 20)))),
                visible: def.visible ?? (isLots || isRoads),
                opacity: isLots || isRoads ? 1 : 0.78,
            });
        });

        /* Re-read the tokens when the theme changes. */
        refreshers.push(() => {
            if (listEl) listEl.querySelectorAll('.map-legend-list').forEach(ul => renderDrtspLegendItems(ul, palette));
        });
        const updatePalette = () => { refreshPalette(); refreshers.forEach(fn => fn()); map.render(); };
        const observer = new MutationObserver(updatePalette);
        observer.observe(root, { attributes: true, attributeFilter: ['data-theme'] });
        const colorScheme = window.matchMedia?.('(prefers-color-scheme: dark)');
        colorScheme?.addEventListener('change', updatePalette);

        /* Measuring. */
        const measureOut = document.querySelector('[data-map-measure]');
        const measureSource = new ol.source.Vector();
        const measureLayer = new ol.layer.Vector({
            source: measureSource, zIndex: 100,
            style: () => new ol.style.Style({
                stroke: new ol.style.Stroke({ color: palette.measure, width: 2, lineDash: [6, 4] }),
                fill: new ol.style.Fill({ color: palette.measureFill }),
                image: new ol.style.Circle({ radius: 4, fill: new ol.style.Fill({ color: palette.measure }), stroke: new ol.style.Stroke({ color: palette.surface, width: 1 }) }),
            }),
        });
        map.addLayer(measureLayer);
        let drawing = null;
        let activeTool = null;
        const toolButtons = document.querySelectorAll('[data-map-tool]');
        function measureText(geometry) {
            if (geometry instanceof ol.geom.Polygon) return formatArea(ol.sphere.getArea(geometry, { projection: 'EPSG:3857' }));
            return formatLength(ol.sphere.getLength(geometry, { projection: 'EPSG:3857' }));
        }
        function setTool(name) {
            if (drawing) { map.removeInteraction(drawing); drawing = null; }
            measureSource.clear();
            if (measureOut) measureOut.textContent = '';
            activeTool = activeTool === name ? null : name;
            toolButtons.forEach(b => { if (b.dataset.mapTool === 'distance' || b.dataset.mapTool === 'area') b.setAttribute('aria-pressed', String(b.dataset.mapTool === activeTool)); });
            if (!activeTool) return;
            drawing = new ol.interaction.Draw({ source: measureSource, type: activeTool === 'area' ? 'Polygon' : 'LineString' });
            drawing.on('drawstart', event => {
                measureSource.clear();
                event.feature.getGeometry().on('change', e => { if (measureOut) measureOut.textContent = measureText(e.target); });
            });
            drawing.on('drawend', event => { if (measureOut) measureOut.textContent = measureText(event.feature.getGeometry()); });
            map.addInteraction(drawing);
        }
        toolButtons.forEach(b => {
            if (b.dataset.mapTool === 'distance' || b.dataset.mapTool === 'area') b.addEventListener('click', () => setTool(b.dataset.mapTool));
        });

        /* Swipe: layout-image layers are clipped to the left of the divider so they compare against imagery on the right. */
        const swipeEl = document.getElementById('osc-map-swipe');
        const swipeLayers = [];
        let swipeOn = false;
        let swipeFraction = 0.5;
        function prerender(event) {
            if (!swipeOn) return;
            const ctx = event.context;
            ctx.save();
            ctx.beginPath();
            ctx.rect(0, 0, ctx.canvas.width * swipeFraction, ctx.canvas.height);
            ctx.clip();
        }
        function postrender(event) { if (swipeOn) event.context.restore(); }
        function addSwipeLayer(layer) {
            layer.on('prerender', prerender);
            layer.on('postrender', postrender);
            swipeLayers.push(layer);
        }
        function setSwipe(fraction) {
            swipeFraction = Math.min(1, Math.max(0, fraction));
            if (swipeEl) {
                swipeEl.style.left = (swipeFraction * 100) + '%';
                swipeEl.setAttribute('aria-valuenow', String(Math.round(swipeFraction * 100)));
            }
            map.render();
        }
        function toggleSwipe() {
            swipeOn = !swipeOn;
            if (swipeEl) swipeEl.hidden = !swipeOn;
            const button = document.querySelector('[data-map-tool="compare"]');
            if (button) button.setAttribute('aria-pressed', String(swipeOn));
            setSwipe(0.5);
        }
        if (swipeEl) {
            const stage = swipeEl.parentElement;
            const move = event => { const rect = stage.getBoundingClientRect(); setSwipe((event.clientX - rect.left) / rect.width); };
            swipeEl.addEventListener('pointerdown', event => {
                swipeEl.setPointerCapture(event.pointerId);
                swipeEl.addEventListener('pointermove', move);
                const stop = () => { swipeEl.removeEventListener('pointermove', move); swipeEl.removeEventListener('pointerup', stop); swipeEl.removeEventListener('pointercancel', stop); };
                swipeEl.addEventListener('pointerup', stop);
                swipeEl.addEventListener('pointercancel', stop);
            });
            swipeEl.addEventListener('keydown', event => {
                if (event.key === 'ArrowLeft') { setSwipe(swipeFraction - 0.05); event.preventDefault(); }
                if (event.key === 'ArrowRight') { setSwipe(swipeFraction + 0.05); event.preventDefault(); }
            });
        }
        const compareButton = document.querySelector('[data-map-tool="compare"]');
        if (compareButton) compareButton.addEventListener('click', toggleSwipe);

        function fit(geometryOrExtent) {
            const view = map.getView();
            const extent = Array.isArray(geometryOrExtent) ? geometryOrExtent : geometryOrExtent.getExtent();
            view.fit(extent, { size: map.getSize(), padding: [48, 48, 48, 48], maxZoom: 19, duration: reduced() ? 0 : 400 });
        }
        /* setFocus takes an ol geometry in the view projection, or a GeoJSON geometry in EPSG:4326. */
        function setFocus(geometry) {
            if (!geometry) return;
            if (geometry.type && !geometry.getExtent) geometry = new ol.format.GeoJSON().readGeometry(geometry, { dataProjection: 'EPSG:4326', featureProjection: 'EPSG:3857' });
            fit(geometry);
        }

        function setBasemap(key) {
            Object.entries(layers.imagery).forEach(([k, tileLayer]) => {
                tileLayer.setVisible(k === key);
            });
        }

        function destroy() {
            observer.disconnect();
            colorScheme?.removeEventListener('change', updatePalette);
            map.dispose();
        }

        return { map: map, layers: layers, setFocus: setFocus, fit: fit, setBasemap: setBasemap, addLayer: addLayer, addSwipeLayer: addSwipeLayer, palette: palette, refreshers: refreshers, regionExtent: regionExtent, token: token, destroy: destroy };
    }

    window.GisMap = {
        create: create,
        formatLength: formatLength,
        formatArea: formatArea,
        DRTSP_CLASSES: DRTSP_CLASSES,
        renderDrtspLegendItems: renderDrtspLegendItems,
        buildDrtspPopupSection: buildDrtspPopupSection,
    };
})();
