/* Boundary drawing field: draw one polygon, modify it, snap to cadastral lots, write GeoJSON (EPSG:4326) into a hidden input.
   Builds on GisMap.create; without JavaScript the form submits without a boundary. Colours come from tokens at runtime. */
(function () {
    'use strict';
    if (!window.GisMap || !window.ol) return;

    const SNAP_LIMIT = 3000;

    function init(root) {
        const mapEl = root.querySelector('[data-boundary-map]');
        const input = root.querySelector('[data-boundary-input]');
        const configEl = root.querySelector('[data-boundary-config]');
        const toolbar = root.querySelector('.boundary-field-toolbar');
        const stage = root.querySelector('[data-boundary-stage]');
        const areaOut = root.querySelector('[data-boundary-area]');
        if (!mapEl || !input || !configEl) return;

        toolbar.hidden = false;
        stage.hidden = false;
        const gis = window.GisMap.create(mapEl, JSON.parse(configEl.textContent));
        const map = gis.map;
        const palette = gis.palette;
        const format = new ol.format.GeoJSON();
        const projection = { dataProjection: 'EPSG:4326', featureProjection: 'EPSG:3857' };

        let styleCache = {};
        let otherStyleCache = {};
        let highlightStyleCache = null;
        let selectedOwnFeature = null;
        let selectedOtherFeature = null;
        let selectedOtherRef = '';
        const pkmLabelToggleEl = root.querySelector('[data-label-pkm-toggle]');
        let showPkmLabels = pkmLabelToggleEl ? pkmLabelToggleEl.getAttribute('aria-pressed') === 'true' : true;
        const ownRef = (root.dataset.appReference || '').trim();
        const ownExtRef = (root.dataset.appExternalReference || '').trim();
        const ownDept = (root.dataset.appDepartment || '').trim();
        const visibleDepartments = new Set(['perancang', 'bangunan', 'kejuruteraan', 'landskap']);
        const config = JSON.parse(configEl.textContent);
        const regionExtent = ol.proj.transformExtent(config.regionBbox || [100.33, 5.10, 100.60, 5.62], 'EPSG:4326', 'EPSG:3857');
        gis.refreshers.push(() => { styleCache = {}; otherStyleCache = {}; highlightStyleCache = null; });

        function resolveDepartment(feature, isOwn) {
            const explicit = String((feature && feature.get('department')) || (isOwn ? ownDept : '') || '').trim().toLowerCase();
            if (explicit === 'perancang' || explicit === 'bangunan' || explicit === 'kejuruteraan' || explicit === 'landskap') {
                return explicit;
            }
            const ref = String((feature && (feature.get('application_type_id') || feature.get('reference'))) || (isOwn ? ownRef : '') || '').trim().toUpperCase();
            if (ref.startsWith('PKM')) return 'perancang';
            if (ref.startsWith('PB') || ref.startsWith('PMT') || ref.startsWith('TEL')) return 'bangunan';
            if (ref.startsWith('PKT') || ref.startsWith('PKP') || ref.startsWith('LJUP')) return 'kejuruteraan';
            if (ref.startsWith('PL')) return 'landskap';
            return ownDept || 'perancang';
        }
        function deptPalette(deptKey) {
            const depts = palette.departments || {};
            return depts[deptKey] || depts.perancang || {
                halo: palette.boundaryHalo,
                otherHalo: palette.otherBoundaryHalo,
                stroke: palette.boundary,
                fill: palette.boundaryFill,
                otherFill: palette.otherBoundaryFill,
                labelText: palette.labelText,
                labelHalo: palette.pkmLabelHalo || palette.labelHalo,
            };
        }
        function pkmLabelText(ref) {
            return (ref || '').trim();
        }
        function makePkmLabelStyle(text, isOwn, deptKey, isPoint) {
            const dp = deptPalette(deptKey);
            return new ol.style.Style({
                text: new ol.style.Text({
                    text: text,
                    font: (isOwn ? '600 11px' : '500 10px') + ' "Google Sans", "Segoe UI", system-ui, sans-serif',
                    fill: new ol.style.Fill({ color: dp.labelText || dp.stroke || palette.labelText }),
                    stroke: new ol.style.Stroke({ color: dp.labelHalo || palette.pkmLabelHalo || palette.labelHalo, width: 3.5 }),
                    overflow: true,
                    textAlign: 'center',
                    offsetY: isPoint ? -14 : 0,
                }),
            });
        }
        function getHighlightStyles() {
            if (!highlightStyleCache) {
                highlightStyleCache = [
                    new ol.style.Style({
                        stroke: new ol.style.Stroke({ color: palette.highlightHalo, width: 7.2, lineJoin: 'round', lineCap: 'round' }),
                        fill: new ol.style.Fill({ color: palette.highlightFill }),
                        image: new ol.style.Circle({ radius: 9.5, fill: new ol.style.Fill({ color: palette.highlightHalo }) }),
                        zIndex: 10,
                    }),
                    new ol.style.Style({
                        stroke: new ol.style.Stroke({ color: palette.highlightStroke, width: 3.6, lineJoin: 'round', lineCap: 'round' }),
                        image: new ol.style.Circle({ radius: 6, fill: new ol.style.Fill({ color: palette.highlightStroke }), stroke: new ol.style.Stroke({ color: palette.highlightHalo, width: 2 }) }),
                        zIndex: 11,
                    }),
                ];
            }
            return highlightStyleCache;
        }
        function style(feature, resolution) {
            const deptKey = resolveDepartment(feature, true);
            if (!styleCache[deptKey]) {
                const dp = deptPalette(deptKey);
                styleCache[deptKey] = [
                    new ol.style.Style({
                        stroke: new ol.style.Stroke({ color: dp.halo, width: 6.4, lineJoin: 'round', lineCap: 'round' }),
                        fill: new ol.style.Fill({ color: dp.fill }),
                    }),
                    new ol.style.Style({
                        stroke: new ol.style.Stroke({ color: dp.stroke, width: 3, lineJoin: 'round', lineCap: 'round' }),
                        image: new ol.style.Circle({ radius: 5, fill: new ol.style.Fill({ color: dp.stroke }), stroke: new ol.style.Stroke({ color: dp.halo, width: 2 }) }),
                    }),
                ];
            }
            const base = feature === selectedOwnFeature ? getHighlightStyles() : styleCache[deptKey];
            if (showPkmLabels && resolution <= 12) {
                const label = pkmLabelText(feature.get('reference') || ownRef);
                if (label) {
                    return base.concat(makePkmLabelStyle(label, true, deptKey, false));
                }
            }
            return base;
        }
        function otherBoundaryStyle(feature, resolution) {
            const deptKey = resolveDepartment(feature, false);
            if (!visibleDepartments.has(deptKey)) {
                return null;
            }
            const geom = feature.getGeometry();
            const isPoint = Boolean(geom && geom.getType() === 'Point');
            if (!otherStyleCache[deptKey]) {
                const dp = deptPalette(deptKey);
                otherStyleCache[deptKey] = [
                    new ol.style.Style({
                        stroke: new ol.style.Stroke({ color: dp.otherHalo, width: 5.0, lineJoin: 'round', lineCap: 'round' }),
                        fill: new ol.style.Fill({ color: dp.otherFill }),
                        image: new ol.style.Circle({
                            radius: 8,
                            fill: new ol.style.Fill({ color: dp.otherHalo }),
                        }),
                    }),
                    new ol.style.Style({
                        stroke: new ol.style.Stroke({ color: dp.stroke, width: 2.2, lineJoin: 'round', lineCap: 'round' }),
                        image: new ol.style.Circle({
                            radius: 4.8,
                            fill: new ol.style.Fill({ color: dp.stroke }),
                            stroke: new ol.style.Stroke({ color: palette.surface, width: 1.5 }),
                        }),
                    }),
                ];
            }
            const base = feature === selectedOtherFeature ? getHighlightStyles() : otherStyleCache[deptKey];
            if (showPkmLabels && resolution <= 12) {
                const label = pkmLabelText(feature.get('reference') || '');
                if (label) {
                    return base.concat(makePkmLabelStyle(label, false, deptKey, isPoint));
                }
            }
            return base;
        }

        const source = new ol.source.Vector();
        const layer = new ol.layer.Vector({ source: source, zIndex: 100, style: style });
        map.addLayer(layer);

        /* Other applications' boundaries shown in blue outline for spatial context. */
        const othersSource = new ol.source.Vector();
        const othersLayer = new ol.layer.Vector({ source: othersSource, zIndex: 92, style: otherBoundaryStyle, declutter: true });
        map.addLayer(othersLayer);

        function addGeometryToSource(geometry) {
            if (!geometry) return;
            const type = geometry.getType();
            const polys = type === 'MultiPolygon' ? geometry.getPolygons() : (type === 'Polygon' ? [geometry] : []);
            polys.forEach(poly => {
                const feat = new ol.Feature(poly);
                if (ownRef) feat.set('reference', ownRef);
                if (ownExtRef) feat.set('external_reference', ownExtRef);
                source.addFeature(feat);
            });
        }

        /* Existing boundary (edit on the application page, or old input after a failed submit). */
        let hasBoundary = false;
        if (input.value) {
            try {
                const geometry = format.readGeometry(JSON.parse(input.value), projection);
                addGeometryToSource(geometry);
                gis.fit(geometry);
                hasBoundary = source.getFeatures().length > 0;
            } catch (e) { input.value = ''; }
        }

        /* Georeferenced layout plan (.jgw) draped onto the map when available. */
        let hasLayout = false;
        let planLayer = null;
        let planExtent = null;
        if (root.dataset.siteLayout) {
            try {
                const layout = JSON.parse(root.dataset.siteLayout);
                if (layout && layout.url && Array.isArray(layout.corners) && layout.corners.length === 4) {
                    const points = layout.corners.map(c => ol.proj.fromLonLat([Number(c[0]), Number(c[1])]));
                    planExtent = ol.extent.boundingExtent(points);
                    const planImage = new Image();
                    const planSource = new ol.source.ImageCanvas({
                        canvasFunction: function (canvasExtent, resolution, pixelRatio, size) {
                            const canvas = document.createElement('canvas');
                            canvas.width = size[0];
                            canvas.height = size[1];
                            if (!planImage.getAttribute('src')) { planImage.src = layout.url; return canvas; }
                            if (!planImage.complete || !planImage.naturalWidth) return canvas;
                            const ctx = canvas.getContext('2d');
                            const scale = resolution / pixelRatio;
                            const px = p => [(p[0] - canvasExtent[0]) / scale, (canvasExtent[3] - p[1]) / scale];
                            const tl = px(points[0]);
                            const tr = px(points[1]);
                            const bl = px(points[3]);
                            const w = planImage.naturalWidth;
                            const h = planImage.naturalHeight;
                            ctx.setTransform((tr[0] - tl[0]) / w, (tr[1] - tl[1]) / w, (bl[0] - tl[0]) / h, (bl[1] - tl[1]) / h, tl[0], tl[1]);
                            ctx.drawImage(planImage, 0, 0);
                            return canvas;
                        },
                        ratio: 1,
                    });
                    planImage.addEventListener('load', () => planSource.changed());
                    const transparencyEl = root.querySelector('[data-boundary-layout-transparency]');
                    const transparencyValEl = root.querySelector('[data-boundary-transparency-value]');
                    const initialTransparency = transparencyEl ? Number(transparencyEl.value) : 25;
                    planLayer = new ol.layer.Image({
                        source: planSource,
                        extent: planExtent,
                        zIndex: 85,
                        opacity: Math.max(0, Math.min(1, 1 - initialTransparency / 100)),
                    });
                    map.addLayer(planLayer);
                    hasLayout = true;
                    if (!hasBoundary) {
                        map.getView().fit(planExtent, { size: map.getSize() || [800, 500], padding: [40, 40, 40, 40], maxZoom: 19, duration: 0 });
                    }
                    const toggleEl = root.querySelector('[data-boundary-layout-toggle]');
                    if (toggleEl) {
                        toggleEl.addEventListener('change', () => {
                            planLayer.setVisible(toggleEl.checked);
                            if (transparencyEl) transparencyEl.disabled = !toggleEl.checked;
                        });
                    }
                    if (transparencyEl) {
                        transparencyEl.addEventListener('input', () => {
                            const val = Math.max(0, Math.min(100, Number(transparencyEl.value)));
                            planLayer.setOpacity(1 - val / 100);
                            if (transparencyValEl) transparencyValEl.textContent = val + '%';
                        });
                    }
                }
            } catch (e) {}
        }

        let pointLayer = null;
        let sitePointCoord = null;
        if (root.dataset.sitePoint) {
            try {
                const lonLat = JSON.parse(root.dataset.sitePoint);
                if (Array.isArray(lonLat) && lonLat.length === 2 && isFinite(lonLat[0]) && isFinite(lonLat[1])) {
                    sitePointCoord = ol.proj.fromLonLat([Number(lonLat[0]), Number(lonLat[1])]);
                    const pointSource = new ol.source.Vector({
                        features: [new ol.Feature(new ol.geom.Point(sitePointCoord))],
                    });
                    pointLayer = new ol.layer.Vector({
                        source: pointSource,
                        zIndex: 99,
                        style: (feat, resolution) => {
                            const deptKey = resolveDepartment(feat, true);
                            const dp = deptPalette(deptKey);
                            const styles = [
                                new ol.style.Style({
                                    image: new ol.style.Circle({
                                        radius: 10.5,
                                        fill: new ol.style.Fill({ color: dp.halo }),
                                    }),
                                }),
                                new ol.style.Style({
                                    image: new ol.style.Circle({
                                        radius: 6.5,
                                        fill: new ol.style.Fill({ color: dp.stroke }),
                                        stroke: new ol.style.Stroke({ color: palette.surface, width: 2 }),
                                    }),
                                }),
                            ];
                            if (source.getFeatures().length === 0 && showPkmLabels && resolution <= 12 && ownRef) {
                                styles.push(makePkmLabelStyle(ownRef, true, deptKey, true));
                            }
                            return styles;
                        },
                    });
                    map.addLayer(pointLayer);
                    if (!hasBoundary && !hasLayout) {
                        map.getView().setCenter(sitePointCoord);
                        map.getView().setZoom(17);
                    }
                }
            } catch (e) {}
        }

        function areaOf(geometry) {
            if (!geometry) return 0;
            const type = geometry.getType();
            return type === 'Polygon' || type === 'MultiPolygon' ? ol.sphere.getArea(geometry, { projection: 'EPSG:3857' }) : 0;
        }
        function showAreaValue(m2) {
            areaOut.textContent = m2 > 0 ? 'Keluasan: ' + window.GisMap.formatArea(m2) : '';
        }
        function showArea(geometry) {
            showAreaValue(areaOf(geometry));
        }
        function collectSourcePolygons() {
            const coords = [];
            source.getFeatures().forEach(f => {
                const g = f.getGeometry();
                if (!g) return;
                if (g.getType() === 'Polygon') {
                    coords.push(g.getCoordinates());
                } else if (g.getType() === 'MultiPolygon') {
                    g.getPolygons().forEach(p => coords.push(p.getCoordinates()));
                }
            });
            return coords;
        }
        function totalSourceArea() {
            return source.getFeatures().reduce((sum, f) => sum + areaOf(f.getGeometry()), 0);
        }

        let pickLotMode = false;
        let drawMode = false;
        let isSketching = false;
        let streetViewPickMode = false;
        let streetViewDragging = false;
        let snapEnabled = true;
        const MAX_HISTORY = 30;
        const history = [];
        let restoringHistory = false;

        const drawControlsEl = root.querySelector('[data-boundary-draw-controls]');
        const selectBarBtn = root.querySelector('[data-boundary-select]');
        const selectMenuBtn = root.querySelector('[data-draw-select]');
        const drawToggleBtn = root.querySelector('[data-boundary-draw-toggle]');
        const drawPanel = root.querySelector('[data-boundary-draw-panel]');
        const addPolygonBtn = root.querySelector('[data-draw-add-polygon]');
        const deletePolygonBtn = root.querySelector('[data-draw-delete-polygon]');
        const undoMenuBtn = root.querySelector('[data-draw-undo]');
        const undoBarBtn = root.querySelector('[data-boundary-undo]');
        const snapToggle = root.querySelector('[data-draw-snap-toggle]');
        const snapStateEl = root.querySelector('[data-draw-snap-state]');

        function syncSelectButtons() {
            const isSelect = !drawMode && !pickLotMode && !streetViewPickMode;
            [selectBarBtn, selectMenuBtn].forEach(btn => {
                if (!btn) return;
                btn.setAttribute('aria-pressed', isSelect ? 'true' : 'false');
                btn.classList.toggle('is-active', isSelect);
            });
        }
        function activateSelectMode() {
            if (drawMode) setDrawMode(false);
            if (pickLotMode) setPickLotMode(false);
            if (streetViewPickMode) setStreetViewPickMode(false);
            syncSelectButtons();
        }

        function syncDeleteButton() {
            if (!deletePolygonBtn) return;
            const canDelete = Boolean(selectedOwnFeature && source.hasFeature(selectedOwnFeature));
            deletePolygonBtn.disabled = !canDelete;
            deletePolygonBtn.title = canDelete
                ? 'Buang poligon sempadan yang dipilih'
                : 'Klik poligon pada peta dahulu untuk dibuang';
        }

        function syncUndoButtons() {
            const canUndo = (drawMode && isSketching) || history.length > 1;
            [undoMenuBtn, undoBarBtn].forEach(btn => {
                if (!btn) return;
                btn.disabled = !canUndo;
            });
        }

        function recordHistory() {
            if (restoringHistory) return;
            const current = input.value || '';
            if (history.length > 0 && history[history.length - 1] === current) {
                syncUndoButtons();
                return;
            }
            history.push(current);
            if (history.length > MAX_HISTORY) history.shift();
            syncUndoButtons();
        }

        function performUndo() {
            if (drawMode && isSketching) {
                try { draw.removeLastPoint(); } catch (err) {}
                syncUndoButtons();
                return;
            }
            if (history.length <= 1) return;
            history.pop();
            const previous = history[history.length - 1] || '';
            restoringHistory = true;
            try {
                if (drawMode) setDrawMode(false);
                pickedLots.clear();
                if (pickedFidsInput) pickedFidsInput.value = '';
                clearSelection();
                source.clear(true);
                if (previous) {
                    const geometry = format.readGeometry(JSON.parse(previous), projection);
                    addGeometryToSource(geometry);
                }
                sync();
            } catch (err) {
                sync();
            } finally {
                restoringHistory = false;
                syncUndoButtons();
            }
        }

        function sync() {
            if (selectedOwnFeature && !source.hasFeature(selectedOwnFeature)) {
                selectedOwnFeature = null;
            }
            const polyCoords = collectSourcePolygons();
            if (polyCoords.length === 0) {
                input.value = '';
                showAreaValue(0);
            } else {
                const combined = polyCoords.length === 1
                    ? new ol.geom.Polygon(polyCoords[0])
                    : new ol.geom.MultiPolygon(polyCoords);
                input.value = format.writeGeometry(combined, Object.assign({ decimals: 7 }, projection));
                showArea(combined);
            }
            syncDeleteButton();
            syncUndoButtons();
        }

        const modify = new ol.interaction.Modify({ source: source });
        modify.on('modifyend', () => {
            sync();
            recordHistory();
        });
        const draw = new ol.interaction.Draw({ source: source, type: 'Polygon' });
        draw.setActive(false);
        draw.on('drawstart', event => {
            isSketching = true;
            syncUndoButtons();
            const baseArea = totalSourceArea();
            event.feature.getGeometry().on('change', e => showAreaValue(baseArea + areaOf(e.target)));
        });
        draw.on('drawabort', () => {
            isSketching = false;
            syncUndoButtons();
        });
        draw.on('drawend', event => {
            isSketching = false;
            if (ownRef) event.feature.set('reference', ownRef);
            if (ownExtRef) event.feature.set('external_reference', ownExtRef);
            pickedLots.clear();
            if (pickedFidsInput) pickedFidsInput.value = '';
            setTimeout(() => {
                setDrawMode(false);
                selectOwnFeature(event.feature);
                sync();
                recordHistory();
            }, 0);
        });
        map.addInteraction(modify);
        map.addInteraction(draw);

        /* Load nearby other applications' boundaries in blue outline for the current viewport. */
        const othersUrl = root.dataset.otherBoundariesUrl || '';
        const othersToggle = root.querySelector('[data-boundary-others-toggle]');
        const pickedEl = root.querySelector('[data-boundary-picked]');
        const overlapNextBarBtn = root.querySelector('[data-boundary-overlap-next]');
        const overlapNextBarLabel = root.querySelector('[data-boundary-overlap-label]');
        let othersTimer = null;
        let othersAbort = null;
        let overlapStack = [];
        let overlapIndex = -1;

        function syncOverlapUi() {
            const multi = overlapStack.length > 1 && overlapIndex >= 0;
            if (overlapNextBarBtn) {
                overlapNextBarBtn.hidden = !multi;
                if (overlapNextBarLabel && multi) {
                    overlapNextBarLabel.textContent = 'Seterusnya (' + (overlapIndex + 1) + '/' + overlapStack.length + ')';
                }
            }
        }

        function appendOverlapControl(container) {
            if (overlapStack.length <= 1 || overlapIndex < 0) return;
            const sep = document.createElement('span');
            sep.className = 'muted';
            sep.textContent = ' · Bertindih ' + (overlapIndex + 1) + '/' + overlapStack.length;
            container.append(sep);
            const btn = document.createElement('button');
            btn.type = 'button';
            btn.className = 'button button-secondary button-small boundary-overlap-next';
            btn.textContent = 'Pilih seterusnya';
            btn.addEventListener('click', () => cycleNextOverlap());
            container.append(btn);
        }

        function hidePicked() {
            if (!pickedEl) return;
            pickedEl.hidden = true;
            pickedEl.textContent = '';
        }

        function showOwnSelected(feature) {
            if (!pickedEl) return;
            pickedEl.textContent = '';
            const features = source.getFeatures();
            const idx = features.indexOf(feature);
            const strong = document.createElement('strong');
            strong.textContent = features.length > 1 && idx >= 0
                ? 'Poligon sempadan ' + (idx + 1) + ' daripada ' + features.length + ' dipilih'
                : 'Poligon sempadan dipilih';
            pickedEl.append(strong);
            const m2 = areaOf(feature.getGeometry());
            if (m2 > 0) {
                const areaSpan = document.createElement('span');
                areaSpan.textContent = ' (' + window.GisMap.formatArea(m2) + ')';
                pickedEl.append(areaSpan);
            }
            const note = document.createElement('span');
            note.className = 'muted';
            note.textContent = ' — klik Buang dalam menu lukis untuk memadam poligon ini.';
            pickedEl.append(note);
            appendOverlapControl(pickedEl);
            pickedEl.hidden = false;
        }

        function showPicked(feature) {
            if (!pickedEl) return;
            pickedEl.textContent = '';
            const ref = feature.get('reference') || '';
            const ext = feature.get('external_reference') || '';
            const title = feature.get('title') || '';
            const url = feature.get('url') || '';

            const strong = document.createElement('strong');
            strong.textContent = ref;
            pickedEl.append(strong);
            if (ext && ext !== ref) {
                const extSpan = document.createElement('span');
                extSpan.className = 'muted';
                extSpan.textContent = ' · ' + ext;
                pickedEl.append(extSpan);
            }
            if (title) {
                const titleSpan = document.createElement('span');
                titleSpan.textContent = ' — ' + title;
                pickedEl.append(titleSpan);
            }
            if (url) {
                const link = document.createElement('a');
                link.href = url;
                link.className = 'text-link';
                link.textContent = 'Buka permohonan';
                pickedEl.append(' ', link);
            }
            appendOverlapControl(pickedEl);
            pickedEl.hidden = false;
        }

        function clearSelection(keepPicked) {
            selectedOwnFeature = null;
            selectedOtherFeature = null;
            selectedOtherRef = '';
            overlapStack = [];
            overlapIndex = -1;
            othersLayer.setZIndex(92);
            layer.changed();
            othersLayer.changed();
            syncDeleteButton();
            syncOverlapUi();
            if (!keepPicked && !pickLotMode) {
                hidePicked();
            }
        }

        function selectOwnFeature(feature, preserveOverlap) {
            if (!preserveOverlap) {
                overlapStack = [];
                overlapIndex = -1;
            }
            selectedOwnFeature = feature;
            selectedOtherFeature = null;
            selectedOtherRef = '';
            othersLayer.setZIndex(92);
            layer.changed();
            othersLayer.changed();
            syncDeleteButton();
            syncOverlapUi();
            showOwnSelected(feature);
        }

        function selectOtherFeature(feature, preserveOverlap) {
            if (!preserveOverlap) {
                overlapStack = [];
                overlapIndex = -1;
            }
            selectedOwnFeature = null;
            selectedOtherFeature = feature;
            selectedOtherRef = feature.get('reference') || '';
            othersLayer.setZIndex(101);
            layer.changed();
            othersLayer.changed();
            syncDeleteButton();
            syncOverlapUi();
            showPicked(feature);
        }

        function applyOverlapSelection() {
            const item = overlapStack[overlapIndex];
            if (!item) { clearSelection(); return; }
            if (item.kind === 'own') {
                selectOwnFeature(item.feature, true);
            } else {
                selectOtherFeature(item.feature, true);
            }
        }

        function cycleNextOverlap() {
            if (overlapStack.length <= 1) return;
            overlapStack = overlapStack.filter(item => (item.kind === 'own' ? source.hasFeature(item.feature) : othersSource.hasFeature(item.feature)));
            if (overlapStack.length === 0) { clearSelection(); return; }
            overlapIndex = (overlapIndex + 1) % overlapStack.length;
            applyOverlapSelection();
        }

        if (overlapNextBarBtn) {
            overlapNextBarBtn.addEventListener('click', () => cycleNextOverlap());
        }

        function collectOverlappingHits(pixel, coordinate) {
            const hits = [];
            const seen = new Set();
            function addHit(kind, feat) {
                if (!feat || seen.has(feat)) return;
                seen.add(feat);
                hits.push({ kind: kind, feature: feat });
            }
            if (layer.getVisible()) {
                map.forEachFeatureAtPixel(pixel, f => { addHit('own', f); }, { layerFilter: l => l === layer, hitTolerance: 4 });
                source.getFeaturesAtCoordinate(coordinate).forEach(f => addHit('own', f));
            }
            if (othersLayer.getVisible()) {
                map.forEachFeatureAtPixel(pixel, f => {
                    if (visibleDepartments.has(resolveDepartment(f, false))) addHit('other', f);
                }, { layerFilter: l => l === othersLayer, hitTolerance: 4 });
                othersSource.getFeaturesAtCoordinate(coordinate).forEach(f => {
                    if (visibleDepartments.has(resolveDepartment(f, false))) addHit('other', f);
                });
            }
            return hits;
        }

        function loadOtherBoundaries() {
            if (!othersUrl || !othersLayer.getVisible()) return;
            const zoom = map.getView().getZoom() || 0;
            if (zoom < 13) {
                othersSource.clear();
                selectedOtherFeature = null;
                return;
            }
            const size = map.getSize();
            if (!size || size[0] <= 0 || size[1] <= 0) return;
            const extent4326 = ol.proj.transformExtent(map.getView().calculateExtent(size), 'EPSG:3857', 'EPSG:4326');
            if ((extent4326[2] - extent4326[0]) > 0.34 || (extent4326[3] - extent4326[1]) > 0.34) {
                othersSource.clear();
                selectedOtherFeature = null;
                return;
            }
            if (othersAbort) othersAbort.abort();
            othersAbort = new AbortController();
            const sep = othersUrl.includes('?') ? '&' : '?';
            const url = othersUrl + sep + 'bbox=' + extent4326.map(n => n.toFixed(6)).join(',');
            fetch(url, {
                headers: { 'Accept': 'application/json', 'X-Requested-With': 'XMLHttpRequest' },
                signal: othersAbort.signal,
            })
                .then(r => (r.ok ? r.json() : null))
                .then(data => {
                    if (!data || !Array.isArray(data.features)) return;
                    othersSource.clear();
                    const loaded = format.readFeatures(data, projection);
                    othersSource.addFeatures(loaded);
                    selectedOtherFeature = selectedOtherRef
                        ? (loaded.find(f => (f.get('reference') || '') === selectedOtherRef) || null)
                        : null;
                    othersLayer.changed();
                })
                .catch(() => {});
        }

        function scheduleOtherBoundaries() {
            clearTimeout(othersTimer);
            othersTimer = setTimeout(loadOtherBoundaries, 220);
        }

        const drtsp = gis.layers.reference.drtsp2030 || null;
        const boundaryPopupEl = root.querySelector('[data-boundary-popup]');
        const boundaryPopupBody = boundaryPopupEl && boundaryPopupEl.querySelector('[data-boundary-popup-body]');
        const boundaryPopupClose = boundaryPopupEl && boundaryPopupEl.querySelector('[data-boundary-popup-close]');
        let boundaryPopupOverlay = null;
        if (boundaryPopupEl) {
            boundaryPopupEl.hidden = false;
            boundaryPopupEl.style.display = 'none';
            boundaryPopupOverlay = new ol.Overlay({
                element: boundaryPopupEl,
                positioning: 'bottom-left',
                offset: [0, -12],
                autoPan: { animation: { duration: 0 } },
            });
            map.addOverlay(boundaryPopupOverlay);
        }
        function closeBoundaryPopup() {
            if (!boundaryPopupOverlay || !boundaryPopupEl) return;
            boundaryPopupOverlay.setPosition(undefined);
            boundaryPopupEl.style.display = 'none';
        }
        function showDrtspBoundaryPopup(coordinate, drtspProps) {
            if (!boundaryPopupOverlay || !boundaryPopupEl || !boundaryPopupBody || !window.GisMap.buildDrtspPopupSection) return;
            const section = window.GisMap.buildDrtspPopupSection(drtspProps, palette);
            if (!section) { closeBoundaryPopup(); return; }
            boundaryPopupBody.replaceChildren(section);
            boundaryPopupEl.style.display = '';
            boundaryPopupOverlay.setPosition(coordinate);
        }
        if (boundaryPopupClose) {
            boundaryPopupClose.addEventListener('click', closeBoundaryPopup);
        }

        map.on('pointermove', evt => {
            if (evt.dragging || drawMode || pickLotMode || streetViewPickMode || streetViewDragging) return;
            const hitOwn = map.forEachFeatureAtPixel(evt.pixel, f => f, { layerFilter: l => l === layer });
            if (hitOwn) {
                mapEl.style.cursor = 'pointer';
                mapEl.title = ownRef ? ownRef + ' — Klik untuk sorot sempadan' : 'Klik untuk sorot sempadan';
                return;
            }
            const hitOther = othersLayer.getVisible()
                ? map.forEachFeatureAtPixel(evt.pixel, f => f, { layerFilter: l => l === othersLayer })
                : null;
            if (hitOther) {
                mapEl.style.cursor = 'pointer';
                mapEl.title = [hitOther.get('reference'), hitOther.get('title')].filter(Boolean).join(' — ');
                return;
            }
            const hitDrtsp = drtsp && drtsp.getVisible()
                ? map.forEachFeatureAtPixel(evt.pixel, f => f, { layerFilter: l => l === drtsp, hitTolerance: 2 })
                : null;
            mapEl.style.cursor = hitDrtsp ? 'pointer' : '';
            mapEl.title = hitDrtsp ? (hitDrtsp.get('legend') || 'Zon DRTSP 2030') : '';
        });

        map.on('singleclick', evt => {
            if (streetViewPickMode) {
                openStreetViewAtCoord(evt.coordinate);
                setStreetViewPickMode(false);
                return;
            }
            if (drawMode || pickLotMode) return;
            const drtspHit = drtsp && drtsp.getVisible()
                ? map.forEachFeatureAtPixel(evt.pixel, f => f, { layerFilter: l => l === drtsp, hitTolerance: 2 })
                : null;
            if (drtspHit) {
                showDrtspBoundaryPopup(evt.coordinate, drtspHit.getProperties());
            } else {
                closeBoundaryPopup();
            }
            const hits = collectOverlappingHits(evt.pixel, evt.coordinate);
            if (hits.length === 0) {
                clearSelection();
                return;
            }
            const currentFeature = selectedOwnFeature || selectedOtherFeature;
            const existingIdx = currentFeature ? hits.findIndex(h => h.feature === currentFeature) : -1;
            overlapStack = hits;
            overlapIndex = existingIdx >= 0 && hits.length > 1
                ? (existingIdx + 1) % hits.length
                : 0;
            applyOverlapSelection();
        });

        if (othersUrl) {
            map.on('moveend', scheduleOtherBoundaries);
            if (othersToggle) {
                othersToggle.addEventListener('change', () => {
                    othersLayer.setVisible(othersToggle.checked);
                    if (othersToggle.checked) {
                        scheduleOtherBoundaries();
                    } else {
                        if (selectedOtherFeature) clearSelection();
                    }
                });
            }
            scheduleOtherBoundaries();
        }

        /* Click-to-pick cadastral lots mode: click 1+ cadastral lots on the map to dissolve into the site boundary. */
        const pickLotBtn = root.querySelector('[data-boundary-pick-lots]');
        const pickedFidsInput = root.querySelector('[data-boundary-picked-fids]');
        const pickLotUrl = root.dataset.pickLotUrl || '';
        const unionLotsUrl = root.dataset.unionLotsUrl || '';
        const csrfToken = root.dataset.csrfToken || '';
        const pickedLots = new Map();
        let pickBusy = false;

        function renderPickedLots(notice) {
            if (!pickedEl) return;
            pickedEl.textContent = '';
            if (!pickLotMode && pickedLots.size === 0) {
                pickedEl.hidden = true;
                return;
            }
            if (pickedLots.size === 0) {
                const msg = document.createElement('span');
                msg.textContent = notice || 'Mod Pilih lot aktif: klik satu atau lebih lot kadaster di atas peta untuk membina sempadan tapak. Klik lot sama sekali lagi untuk nyahpilih.';
                pickedEl.append(msg);
                pickedEl.hidden = false;
                return;
            }
            const label = document.createElement('strong');
            label.textContent = 'Lot kadaster dipilih (' + pickedLots.size + '): ';
            pickedEl.append(label);
            const list = Array.from(pickedLots.values()).map(l => {
                const loc = [l.section, l.mukim].filter(Boolean).join(', ');
                return 'Lot ' + l.lot_number + (loc ? ' (' + loc + ')' : '');
            });
            const listSpan = document.createElement('span');
            listSpan.textContent = list.join(', ');
            pickedEl.append(listSpan);
            if (notice) {
                const noteSpan = document.createElement('span');
                noteSpan.className = 'muted';
                noteSpan.textContent = ' · ' + notice;
                pickedEl.append(noteSpan);
            }
            pickedEl.hidden = false;
        }

        function setDrawMode(active) {
            drawMode = Boolean(active);
            if (drawMode) {
                if (pickLotMode) setPickLotMode(false);
                if (streetViewPickMode) setStreetViewPickMode(false);
                clearSelection();
                modify.setActive(false);
                draw.setActive(true);
                mapEl.style.cursor = 'crosshair';
                mapEl.title = 'Klik untuk meletakkan bucu poligon; klik dua kali untuk selesai';
            } else {
                draw.abortDrawing();
                draw.setActive(false);
                if (!pickLotMode && !streetViewPickMode) {
                    modify.setActive(true);
                    mapEl.style.cursor = '';
                    mapEl.title = '';
                }
            }
            if (addPolygonBtn) {
                addPolygonBtn.setAttribute('aria-pressed', drawMode ? 'true' : 'false');
                addPolygonBtn.classList.toggle('is-active', drawMode);
            }
            if (drawToggleBtn && drawPanel) {
                drawToggleBtn.classList.toggle('is-active', !drawPanel.hidden || drawMode);
            }
            syncSelectButtons();
        }

        function setPickLotMode(active) {
            pickLotMode = Boolean(active);
            if (pickLotBtn) {
                pickLotBtn.setAttribute('aria-pressed', pickLotMode ? 'true' : 'false');
                pickLotBtn.classList.toggle('is-active', pickLotMode);
            }
            if (pickLotMode) {
                if (drawMode) setDrawMode(false);
                if (streetViewPickMode) setStreetViewPickMode(false);
                clearSelection(true);
                modify.setActive(false);
                mapEl.style.cursor = 'crosshair';
                mapEl.title = '';
                renderPickedLots();
            } else {
                if (!drawMode && !streetViewPickMode) {
                    modify.setActive(true);
                    mapEl.style.cursor = '';
                }
                if (pickedLots.size === 0) hidePicked();
            }
            syncSelectButtons();
        }

        function applyPickedGeometry(geojsonGeom) {
            clearSelection(true);
            source.clear(true);
            if (geojsonGeom) {
                const geometry = format.readGeometry(geojsonGeom, projection);
                addGeometryToSource(geometry);
            }
            sync();
            recordHistory();
        }

        function rebuildPickedUnion() {
            const fids = Array.from(pickedLots.keys());
            if (pickedFidsInput) pickedFidsInput.value = fids.join(',');
            if (fids.length === 0) {
                applyPickedGeometry(null);
                renderPickedLots();
                return;
            }
            if (fids.length === 1) {
                const only = pickedLots.get(fids[0]);
                applyPickedGeometry(only.geometry);
                renderPickedLots();
                return;
            }
            if (!unionLotsUrl) return;
            renderPickedLots('Menggabungkan poligon lot…');
            fetch(unionLotsUrl, {
                method: 'POST',
                headers: {
                    'Content-Type': 'application/json',
                    'Accept': 'application/json',
                    'X-CSRF-TOKEN': csrfToken,
                    'X-Requested-With': 'XMLHttpRequest',
                },
                body: JSON.stringify({ fids: fids }),
            })
                .then(r => (r.ok ? r.json() : null))
                .then(data => {
                    if (data && data.geometry) {
                        applyPickedGeometry(data.geometry);
                    }
                    renderPickedLots();
                })
                .catch(() => renderPickedLots('Gagal menggabungkan lot.'));
        }

        if (pickLotBtn && pickLotUrl) {
            pickLotBtn.addEventListener('click', () => setPickLotMode(!pickLotMode));
            map.on('singleclick', evt => {
                if (!pickLotMode || pickBusy) return;
                const lonLat = ol.proj.toLonLat(evt.coordinate);
                pickBusy = true;
                const sep = pickLotUrl.includes('?') ? '&' : '?';
                const url = pickLotUrl + sep + 'lon=' + lonLat[0].toFixed(7) + '&lat=' + lonLat[1].toFixed(7);
                fetch(url, {
                    headers: { 'Accept': 'application/json', 'X-Requested-With': 'XMLHttpRequest' },
                })
                    .then(r => (r.ok ? r.json() : null))
                    .then(data => {
                        if (!data || !data.lot) {
                            renderPickedLots('Tiada lot kadaster ditemui pada titik yang diklik.');
                            return;
                        }
                        const lot = data.lot;
                        if (pickedLots.has(lot.fid)) {
                            pickedLots.delete(lot.fid);
                        } else {
                            pickedLots.set(lot.fid, lot);
                        }
                        rebuildPickedUnion();
                    })
                    .catch(() => renderPickedLots('Ralat memuatkan lot kadaster.'))
                    .finally(() => { pickBusy = false; });
            });
        }

        /* Snap targets: cadastral lot geometries plus own boundary vertices, toggled via Snap (on/off). */
        const snapSource = new ol.source.Vector();
        const snap = new ol.interaction.Snap({ source: snapSource, pixelTolerance: 12 });
        const ownSnap = new ol.interaction.Snap({ source: source, pixelTolerance: 12 });
        map.addInteraction(snap);
        map.addInteraction(ownSnap);
        const lots = gis.layers.reference.lots;
        let snapTimer = null;
        function toGeometry(rendered) {
            const flat = rendered.getFlatCoordinates();
            switch (rendered.getType()) {
                case 'Polygon': return new ol.geom.Polygon(flat, 'XY', rendered.getEnds());
                case 'MultiPolygon': return new ol.geom.MultiPolygon(flat, 'XY', rendered.getEndss());
                case 'LineString': return new ol.geom.LineString(flat, 'XY');
                case 'MultiLineString': return new ol.geom.MultiLineString(flat, 'XY', rendered.getEnds());
                default: return null;
            }
        }
        function collectLots() {
            if (!snapEnabled || !lots || !lots.getVisible() || map.getView().getZoom() < 15) { snapSource.clear(true); return; }
            const extent = map.getView().calculateExtent(map.getSize());
            const features = lots.getRenderer().getFeaturesInExtent(extent);
            const collected = [];
            const seen = new Set();
            for (const rendered of features) {
                if (collected.length >= SNAP_LIMIT) break;
                const geometry = toGeometry(rendered);
                if (!geometry) continue;
                const key = String(rendered.getId ? rendered.getId() : '') + geometry.getExtent().join(',');
                if (seen.has(key)) continue;
                seen.add(key);
                collected.push(new ol.Feature(geometry));
            }
            snapSource.clear(true);
            snapSource.addFeatures(collected);
        }
        function scheduleCollect() { clearTimeout(snapTimer); snapTimer = setTimeout(collectLots, 150); }
        map.on('moveend', scheduleCollect);
        map.on('rendercomplete', scheduleCollect);

        source.on(['addfeature', 'changefeature', 'removefeature'], () => {
            sync();
            if (selectedOwnFeature && source.hasFeature(selectedOwnFeature)) {
                showOwnSelected(selectedOwnFeature);
            }
        });
        sync();
        recordHistory();

        root.querySelector('[data-boundary-clear]').addEventListener('click', () => {
            if (drawMode) setDrawMode(false);
            pickedLots.clear();
            if (pickedFidsInput) pickedFidsInput.value = '';
            clearSelection();
            source.clear();
            sync();
            recordHistory();
            renderPickedLots();
        });
        root.querySelector('[data-boundary-done]').addEventListener('click', () => {
            if (pickLotMode) setPickLotMode(false);
            if (streetViewPickMode) setStreetViewPickMode(false);
            if (drawMode) {
                draw.finishDrawing();
                setDrawMode(false);
            }
            sync();
            input.dispatchEvent(new Event('change', { bubbles: true }));
        });

        /* Upper-left floating Layer, Basemap, Zoom ke lokasi, Street View & Fullscreen controls. */
        const mapControlsEl = root.querySelector('[data-boundary-map-controls]');
        const layersBtn = root.querySelector('[data-boundary-layers-toggle]');
        const layersPanel = root.querySelector('[data-boundary-layers-panel]');
        const basemapBtn = root.querySelector('[data-boundary-basemap-toggle]');
        const basemapPanel = root.querySelector('[data-boundary-basemap-panel]');
        const lotSearchBtn = root.querySelector('[data-boundary-lot-search-toggle]');
        const lotSearchPanel = root.querySelector('[data-boundary-lot-search-panel]');

        function setPopover(btn, panel, open) {
            if (!btn || !panel) return;
            panel.hidden = !open;
            btn.setAttribute('aria-expanded', open ? 'true' : 'false');
            btn.classList.toggle('is-active', open);
        }
        function setDrawMenuOpen(open) {
            if (!drawToggleBtn || !drawPanel) return;
            drawPanel.hidden = !open;
            drawToggleBtn.setAttribute('aria-expanded', open ? 'true' : 'false');
            drawToggleBtn.classList.toggle('is-active', open || drawMode);
        }
        function closePopovers() {
            setPopover(layersBtn, layersPanel, false);
            setPopover(basemapBtn, basemapPanel, false);
            setPopover(lotSearchBtn, lotSearchPanel, false);
            setDrawMenuOpen(false);
        }
        if (layersBtn && layersPanel) {
            layersBtn.addEventListener('click', e => {
                e.stopPropagation();
                const open = layersPanel.hidden;
                closePopovers();
                setPopover(layersBtn, layersPanel, open);
            });
        }
        if (basemapBtn && basemapPanel) {
            basemapBtn.addEventListener('click', e => {
                e.stopPropagation();
                const open = basemapPanel.hidden;
                closePopovers();
                setPopover(basemapBtn, basemapPanel, open);
            });
        }
        if (drawToggleBtn && drawPanel) {
            drawToggleBtn.addEventListener('click', e => {
                e.stopPropagation();
                const open = drawPanel.hidden;
                closePopovers();
                setDrawMenuOpen(open);
            });
        }

        /* Bottom-left Carian Lot: cascading Daerah -> Mukim -> Seksyen -> No. Lot (type) with auto-zoom & highlight. */
        const hierarchyUrl = root.dataset.cadastralHierarchyUrl || '';
        const lotSearchUrl = root.dataset.cadastralSearchUrl || '';
        const daerahSelect = root.querySelector('[data-lot-search-daerah]');
        const mukimSelect = root.querySelector('[data-lot-search-mukim]');
        const seksyenSelect = root.querySelector('[data-lot-search-seksyen]');
        const lotNumberInput = root.querySelector('[data-lot-search-number]');
        const lotSearchSubmit = root.querySelector('[data-lot-search-submit]');
        const lotSearchReset = root.querySelector('[data-lot-search-reset]');
        const lotSearchStatus = root.querySelector('[data-lot-search-status]');
        const lotSearchResults = root.querySelector('[data-lot-search-results]');

        const searchHighlightSource = new ol.source.Vector();
        const searchHighlightLayer = new ol.layer.Vector({
            source: searchHighlightSource,
            zIndex: 96,
            style: () => [
                new ol.style.Style({
                    stroke: new ol.style.Stroke({ color: palette.highlightHalo, width: 6.4, lineJoin: 'round', lineCap: 'round' }),
                    fill: new ol.style.Fill({ color: palette.accentFill }),
                }),
                new ol.style.Style({
                    stroke: new ol.style.Stroke({ color: palette.accent, width: 3.2, lineJoin: 'round', lineCap: 'round' }),
                }),
            ],
        });
        map.addLayer(searchHighlightLayer);

        let cadastralHierarchy = null;
        let hierarchyLoading = false;
        let lotSearchAbort = null;

        function setLotSearchStatus(text) {
            if (!lotSearchStatus) return;
            lotSearchStatus.textContent = text || '';
            lotSearchStatus.hidden = !text;
        }
        function setSelectOptions(selectEl, placeholder, items, disableWhenEmpty) {
            if (!selectEl) return;
            selectEl.textContent = '';
            const first = document.createElement('option');
            first.value = '';
            first.textContent = placeholder;
            selectEl.append(first);
            items.forEach(item => {
                const opt = document.createElement('option');
                opt.value = item.code;
                opt.textContent = item.label;
                selectEl.append(opt);
            });
            selectEl.value = '';
            selectEl.disabled = Boolean(disableWhenEmpty && items.length === 0);
        }
        function refreshMukimOptions() {
            const dCode = daerahSelect ? daerahSelect.value : '';
            const district = (cadastralHierarchy || []).find(d => d.code === dCode) || null;
            if (!district) {
                setSelectOptions(mukimSelect, 'Pilih Daerah dahulu', [], true);
                setSelectOptions(seksyenSelect, 'Pilih Mukim dahulu', [], true);
                return;
            }
            setSelectOptions(mukimSelect, 'Semua Mukim', district.mukims || [], true);
            setSelectOptions(seksyenSelect, 'Pilih Mukim dahulu', [], true);
        }
        function refreshSeksyenOptions() {
            const dCode = daerahSelect ? daerahSelect.value : '';
            const mCode = mukimSelect ? mukimSelect.value : '';
            const district = (cadastralHierarchy || []).find(d => d.code === dCode) || null;
            const mukim = district ? (district.mukims || []).find(m => m.code === mCode) || null : null;
            if (!mukim) {
                setSelectOptions(seksyenSelect, 'Pilih Mukim dahulu', [], true);
                return;
            }
            const seksyens = mukim.seksyens || [];
            setSelectOptions(seksyenSelect, seksyens.length > 1 ? 'Semua Seksyen' : 'Tiada seksyen', seksyens, seksyens.length <= 1);
            if (seksyens.length === 1 && seksyenSelect) {
                seksyenSelect.value = seksyens[0].code;
            }
        }
        function ensureHierarchyLoaded() {
            if (cadastralHierarchy !== null || hierarchyLoading || !hierarchyUrl) return;
            hierarchyLoading = true;
            setLotSearchStatus('Memuatkan senarai Daerah & Mukim…');
            fetch(hierarchyUrl, {
                headers: { 'Accept': 'application/json', 'X-Requested-With': 'XMLHttpRequest' },
            })
                .then(r => (r.ok ? r.json() : null))
                .then(data => {
                    cadastralHierarchy = data && Array.isArray(data.districts) ? data.districts : [];
                    setSelectOptions(daerahSelect, 'Semua Daerah', cadastralHierarchy, false);
                    refreshMukimOptions();
                    setLotSearchStatus('');
                })
                .catch(() => {
                    setLotSearchStatus('Gagal memuatkan senarai Daerah.');
                })
                .finally(() => { hierarchyLoading = false; });
        }
        function focusSearchedLot(lot, activeBtn) {
            searchHighlightSource.clear();
            if (lot && lot.geometry) {
                const geom = format.readGeometry(lot.geometry, projection);
                searchHighlightSource.addFeature(new ol.Feature(geom));
                const ext = geom.getExtent();
                if (!ol.extent.isEmpty(ext)) {
                    map.getView().fit(ext, { size: map.getSize() || [800, 500], padding: [56, 56, 56, 56], maxZoom: 19, duration: 300 });
                }
            } else if (lot && Array.isArray(lot.bbox) && lot.bbox.length === 4) {
                const ext = ol.proj.transformExtent(lot.bbox, 'EPSG:4326', 'EPSG:3857');
                map.getView().fit(ext, { size: map.getSize() || [800, 500], padding: [56, 56, 56, 56], maxZoom: 19, duration: 300 });
            }
            if (lotSearchResults) {
                lotSearchResults.querySelectorAll('.boundary-lot-search-item').forEach(el => {
                    el.classList.toggle('is-active', el === activeBtn);
                });
            }
        }
        function executeLotSearch() {
            if (!lotSearchUrl || !lotNumberInput) return;
            const lotText = lotNumberInput.value.trim();
            if (!lotText) {
                setLotSearchStatus('Sila masukkan nombor lot.');
                lotNumberInput.focus();
                return;
            }
            if (lotSearchAbort) lotSearchAbort.abort();
            lotSearchAbort = new AbortController();
            const qs = new URLSearchParams();
            if (daerahSelect && daerahSelect.value) qs.set('daerah', daerahSelect.value);
            if (mukimSelect && mukimSelect.value) qs.set('mukim', mukimSelect.value);
            if (seksyenSelect && !seksyenSelect.disabled && seksyenSelect.value) qs.set('seksyen', seksyenSelect.value);
            qs.set('lot', lotText);

            setLotSearchStatus('Mencari lot…');
            if (lotSearchResults) {
                lotSearchResults.textContent = '';
                lotSearchResults.hidden = true;
            }
            const sep = lotSearchUrl.includes('?') ? '&' : '?';
            fetch(lotSearchUrl + sep + qs.toString(), {
                headers: { 'Accept': 'application/json', 'X-Requested-With': 'XMLHttpRequest' },
                signal: lotSearchAbort.signal,
            })
                .then(r => (r.ok ? r.json() : null))
                .then(data => {
                    const lotsFound = data && Array.isArray(data.lots) ? data.lots : [];
                    if (lotsFound.length === 0) {
                        searchHighlightSource.clear();
                        setLotSearchStatus('Tiada lot ditemui untuk carian ini.');
                        return;
                    }
                    setLotSearchStatus(lotsFound.length === 1
                        ? '1 lot ditemui — zum ke lot.'
                        : lotsFound.length + ' lot ditemui — pilih untuk zum.');
                    if (lotSearchResults) {
                        lotSearchResults.textContent = '';
                        let firstBtn = null;
                        lotsFound.forEach((lot, index) => {
                            const btn = document.createElement('button');
                            btn.type = 'button';
                            btn.className = 'boundary-lot-search-item';
                            const title = document.createElement('strong');
                            title.textContent = 'Lot ' + lot.lot_number + (lot.source_year ? ' (' + lot.source_year + ')' : '');
                            const meta = document.createElement('span');
                            const locParts = [lot.section, lot.mukim, lot.district].filter(Boolean);
                            const areaText = lot.area_m2 > 0 ? window.GisMap.formatArea(lot.area_m2) : '';
                            meta.textContent = locParts.join(', ') + (areaText ? ' · ' + areaText : '');
                            btn.append(title, meta);
                            btn.addEventListener('click', () => focusSearchedLot(lot, btn));
                            lotSearchResults.append(btn);
                            if (index === 0) firstBtn = btn;
                        });
                        lotSearchResults.hidden = false;
                        focusSearchedLot(lotsFound[0], firstBtn);
                    } else {
                        focusSearchedLot(lotsFound[0], null);
                    }
                })
                .catch(err => {
                    if (err && err.name === 'AbortError') return;
                    setLotSearchStatus('Ralat semasa mencari lot.');
                });
        }
        if (lotSearchBtn && lotSearchPanel) {
            lotSearchBtn.addEventListener('click', e => {
                e.stopPropagation();
                const open = lotSearchPanel.hidden;
                closePopovers();
                setPopover(lotSearchBtn, lotSearchPanel, open);
                if (open) {
                    ensureHierarchyLoaded();
                    if (lotNumberInput && daerahSelect && daerahSelect.value) {
                        lotNumberInput.focus();
                    }
                }
            });
        }
        if (daerahSelect) daerahSelect.addEventListener('change', refreshMukimOptions);
        if (mukimSelect) mukimSelect.addEventListener('change', refreshSeksyenOptions);
        if (lotSearchSubmit) lotSearchSubmit.addEventListener('click', executeLotSearch);
        if (lotNumberInput) {
            lotNumberInput.addEventListener('keydown', e => {
                if (e.key === 'Enter') {
                    e.preventDefault();
                    executeLotSearch();
                }
            });
        }
        if (lotSearchReset) {
            lotSearchReset.addEventListener('click', () => {
                if (daerahSelect) daerahSelect.value = '';
                refreshMukimOptions();
                if (lotNumberInput) lotNumberInput.value = '';
                searchHighlightSource.clear();
                setLotSearchStatus('');
                if (lotSearchResults) {
                    lotSearchResults.textContent = '';
                    lotSearchResults.hidden = true;
                }
            });
        }
        [selectBarBtn, selectMenuBtn].forEach(btn => {
            if (!btn) return;
            btn.addEventListener('click', () => {
                activateSelectMode();
                if (btn === selectBarBtn) closePopovers();
            });
        });
        syncSelectButtons();
        if (addPolygonBtn) {
            addPolygonBtn.addEventListener('click', () => {
                setDrawMode(!drawMode);
            });
        }
        if (deletePolygonBtn) {
            deletePolygonBtn.addEventListener('click', () => {
                if (!selectedOwnFeature || !source.hasFeature(selectedOwnFeature)) return;
                const toDelete = selectedOwnFeature;
                pickedLots.clear();
                if (pickedFidsInput) pickedFidsInput.value = '';
                clearSelection();
                source.removeFeature(toDelete);
                sync();
                recordHistory();
            });
        }
        [undoMenuBtn, undoBarBtn].forEach(btn => {
            if (!btn) return;
            btn.addEventListener('click', () => performUndo());
        });
        if (snapToggle) {
            snapEnabled = snapToggle.checked;
            snap.setActive(snapEnabled);
            ownSnap.setActive(snapEnabled);
            snapToggle.addEventListener('change', () => {
                snapEnabled = snapToggle.checked;
                snap.setActive(snapEnabled);
                ownSnap.setActive(snapEnabled);
                if (snapStateEl) snapStateEl.textContent = snapEnabled ? 'Aktif' : 'Nyahaktif';
                if (snapEnabled) {
                    scheduleCollect();
                } else {
                    snapSource.clear(true);
                }
            });
        }

        document.addEventListener('click', e => {
            if (mapControlsEl && mapControlsEl.contains(e.target)) return;
            if (drawControlsEl && drawControlsEl.contains(e.target)) return;
            closePopovers();
        });
        document.addEventListener('keydown', e => {
            if ((e.ctrlKey || e.metaKey) && !e.shiftKey && !e.altKey && e.key.toLowerCase() === 'z') {
                const target = e.target;
                if (target && target.closest && target.closest('input, textarea, select, [contenteditable]')) return;
                if ((drawMode && isSketching) || history.length > 1) {
                    e.preventDefault();
                    performUndo();
                }
                return;
            }
            if (e.key !== 'Escape') return;
            closePopovers();
            closeBoundaryPopup();
            if (drawMode) setDrawMode(false);
            if (streetViewPickMode) setStreetViewPickMode(false);
        });

        /* 1. Departmental application layers + label icon toggle */
        const deptToggles = root.querySelectorAll('[data-layer-dept-toggle]');
        if (deptToggles.length > 0) {
            deptToggles.forEach(toggle => {
                const dept = (toggle.dataset.layerDeptToggle || '').trim().toLowerCase();
                if (!dept) return;
                if (toggle.checked) visibleDepartments.add(dept); else visibleDepartments.delete(dept);
                toggle.addEventListener('change', () => {
                    if (toggle.checked) visibleDepartments.add(dept); else visibleDepartments.delete(dept);
                    const anyOn = visibleDepartments.size > 0;
                    othersLayer.setVisible(anyOn);
                    if (selectedOtherFeature && !visibleDepartments.has(resolveDepartment(selectedOtherFeature, false))) {
                        clearSelection();
                    }
                    othersLayer.changed();
                    if (anyOn) scheduleOtherBoundaries();
                });
            });
        } else {
            const pkmLayerToggle = root.querySelector('[data-layer-pkm-toggle]');
            if (pkmLayerToggle) {
                pkmLayerToggle.addEventListener('change', () => {
                    const on = pkmLayerToggle.checked;
                    layer.setVisible(on);
                    othersLayer.setVisible(on);
                    if (pointLayer) pointLayer.setVisible(on);
                    if (pkmLabelToggleEl) pkmLabelToggleEl.disabled = !on;
                    if (on) {
                        scheduleOtherBoundaries();
                    } else {
                        clearSelection();
                    }
                });
            }
        }
        if (pkmLabelToggleEl) {
            pkmLabelToggleEl.addEventListener('click', () => {
                showPkmLabels = pkmLabelToggleEl.getAttribute('aria-pressed') !== 'true';
                pkmLabelToggleEl.setAttribute('aria-pressed', showPkmLabels ? 'true' : 'false');
                pkmLabelToggleEl.classList.toggle('is-active', showPkmLabels);
                layer.changed();
                othersLayer.changed();
                if (pointLayer) pointLayer.changed();
            });
        }

        /* 2. Cadastral Lot layer + simple label icon toggle */
        const lotsLayerToggle = root.querySelector('[data-layer-lots-toggle]');
        const lotsLabelToggle = root.querySelector('[data-label-lots-toggle]');
        if (lots) {
            if (lotsLabelToggle) {
                const initialLotsLabels = lotsLabelToggle.getAttribute('aria-pressed') === 'true';
                lots.set('showLabels', initialLotsLabels);
                lots.changed();
                lotsLabelToggle.addEventListener('click', () => {
                    const next = lotsLabelToggle.getAttribute('aria-pressed') !== 'true';
                    lotsLabelToggle.setAttribute('aria-pressed', next ? 'true' : 'false');
                    lotsLabelToggle.classList.toggle('is-active', next);
                    lots.set('showLabels', next);
                    lots.changed();
                });
            }
            if (lotsLayerToggle) {
                lotsLayerToggle.addEventListener('change', () => {
                    const on = lotsLayerToggle.checked;
                    lots.setVisible(on);
                    if (lotsLabelToggle) lotsLabelToggle.disabled = !on;
                    scheduleCollect();
                });
            }
        }

        root.querySelectorAll('[data-layer-electoral-toggle]').forEach(toggle => {
            const reference = gis.layers.reference[toggle.dataset.layerElectoralToggle];
            toggle.disabled = !reference;
            if (!reference) return;
            reference.setVisible(toggle.checked);
            toggle.addEventListener('change', () => reference.setVisible(toggle.checked));
        });

        /* 2c. Zon DRTSP 2030 (DRTSP2030.lyrx symbology, [no_lot] labels, opacity & legend) */
        const drtspLayerToggle = root.querySelector('[data-layer-drtsp-toggle]');
        const drtspLabelToggle = root.querySelector('[data-label-drtsp-toggle]');
        const drtspOpacityEl = root.querySelector('[data-layer-drtsp-opacity]');
        const drtspOpacityValEl = root.querySelector('[data-drtsp-opacity-value]');
        const drtspLegendList = root.querySelector('[data-drtsp-legend-list]');
        if (drtspLegendList && window.GisMap.renderDrtspLegendItems) {
            window.GisMap.renderDrtspLegendItems(drtspLegendList, palette);
            gis.refreshers.push(() => window.GisMap.renderDrtspLegendItems(drtspLegendList, palette));
        }
        if (drtsp) {
            if (drtspLabelToggle) {
                const initialDrtspLabels = drtspLabelToggle.getAttribute('aria-pressed') === 'true';
                drtsp.set('showLabels', initialDrtspLabels);
                drtspLabelToggle.addEventListener('click', () => {
                    const next = drtspLabelToggle.getAttribute('aria-pressed') !== 'true';
                    drtspLabelToggle.setAttribute('aria-pressed', next ? 'true' : 'false');
                    drtspLabelToggle.classList.toggle('is-active', next);
                    drtsp.set('showLabels', next);
                    drtsp.changed();
                });
            }
            if (drtspOpacityEl) {
                const pct = Math.max(0, Math.min(100, Number(drtspOpacityEl.value)));
                drtsp.setOpacity(pct / 100);
                drtspOpacityEl.addEventListener('input', () => {
                    const val = Math.max(0, Math.min(100, Number(drtspOpacityEl.value)));
                    drtsp.setOpacity(val / 100);
                    if (drtspOpacityValEl) drtspOpacityValEl.textContent = val + '%';
                });
            }
            if (drtspLayerToggle) {
                drtsp.setVisible(drtspLayerToggle.checked);
                if (drtspLabelToggle) drtspLabelToggle.disabled = !drtspLayerToggle.checked;
                if (drtspOpacityEl) drtspOpacityEl.disabled = !drtspLayerToggle.checked;
                drtspLayerToggle.addEventListener('change', () => {
                    const on = drtspLayerToggle.checked;
                    drtsp.setVisible(on);
                    if (drtspLabelToggle) drtspLabelToggle.disabled = !on;
                    if (drtspOpacityEl) drtspOpacityEl.disabled = !on;
                    if (!on) closeBoundaryPopup();
                });
            }
        } else if (drtspLayerToggle) {
            drtspLayerToggle.checked = false;
            drtspLayerToggle.disabled = true;
            if (drtspLabelToggle) drtspLabelToggle.disabled = true;
            if (drtspOpacityEl) drtspOpacityEl.disabled = true;
        }

        /* 2b. Jalan (MYSA road layer) + simple label icon toggle */
        const roads = gis.layers.reference.roads;
        const roadsLayerToggle = root.querySelector('[data-layer-roads-toggle]');
        const roadsLabelToggle = root.querySelector('[data-label-roads-toggle]');
        if (roads) {
            if (roadsLabelToggle) {
                const initialRoadsLabels = roadsLabelToggle.getAttribute('aria-pressed') === 'true';
                roads.set('showLabels', initialRoadsLabels);
                roads.changed();
                roadsLabelToggle.addEventListener('click', () => {
                    const next = roadsLabelToggle.getAttribute('aria-pressed') !== 'true';
                    roadsLabelToggle.setAttribute('aria-pressed', next ? 'true' : 'false');
                    roadsLabelToggle.classList.toggle('is-active', next);
                    roads.set('showLabels', next);
                    roads.changed();
                });
            }
            if (roadsLayerToggle) {
                roads.setVisible(roadsLayerToggle.checked);
                roadsLayerToggle.addEventListener('change', () => {
                    const on = roadsLayerToggle.checked;
                    roads.setVisible(on);
                    if (roadsLabelToggle) roadsLabelToggle.disabled = !on;
                });
            }
        } else if (roadsLayerToggle) {
            roadsLayerToggle.checked = false;
            roadsLayerToggle.disabled = true;
            if (roadsLabelToggle) roadsLabelToggle.disabled = true;
        }

        /* 3. Basemap switcher */
        root.querySelectorAll('[data-boundary-basemap-radio]').forEach(radio => {
            radio.addEventListener('change', () => {
                if (radio.checked && gis.setBasemap) {
                    gis.setBasemap(radio.value);
                }
            });
        });

        /* 4. Zoom ke lokasi */
        const zoomLocationBtn = root.querySelector('[data-boundary-zoom-location]');
        if (zoomLocationBtn) {
            zoomLocationBtn.addEventListener('click', () => {
                const size = map.getSize() || [800, 500];
                if (source.getFeatures().length > 0 && !ol.extent.isEmpty(source.getExtent())) {
                    map.getView().fit(source.getExtent(), { size: size, padding: [40, 40, 40, 40], maxZoom: 19, duration: 250 });
                } else if (planExtent) {
                    map.getView().fit(planExtent, { size: size, padding: [40, 40, 40, 40], maxZoom: 19, duration: 250 });
                } else if (sitePointCoord) {
                    map.getView().animate({ center: sitePointCoord, zoom: 18, duration: 250 });
                } else {
                    map.getView().fit(regionExtent, { size: size, duration: 250 });
                }
            });
        }

        /* 5. Google Street View drag-and-drop from icon onto the map (with click-to-drop fallback) */
        const streetViewBtn = root.querySelector('[data-boundary-streetview]');
        const streetViewGhost = root.querySelector('[data-streetview-ghost]');
        const streetViewHint = root.querySelector('[data-streetview-hint]');

        function setStreetViewHint(text) {
            if (!streetViewHint) return;
            streetViewHint.textContent = text || '';
            streetViewHint.hidden = !text;
        }
        function openStreetViewAtCoord(coord) {
            if (!coord) return;
            const lonLat = ol.proj.toLonLat(coord);
            if (!Array.isArray(lonLat) || lonLat.length !== 2 || !isFinite(lonLat[0]) || !isFinite(lonLat[1])) return;
            const lat = lonLat[1].toFixed(6);
            const lon = lonLat[0].toFixed(6);
            window.open(
                'https://www.google.com/maps/@?api=1&map_action=pano&viewpoint=' + encodeURIComponent(lat + ',' + lon),
                '_blank',
                'noopener,noreferrer',
            );
        }
        function setStreetViewPickMode(active) {
            streetViewPickMode = Boolean(active);
            if (streetViewBtn) {
                streetViewBtn.setAttribute('aria-pressed', streetViewPickMode ? 'true' : 'false');
                streetViewBtn.classList.toggle('is-active', streetViewPickMode);
            }
            if (streetViewPickMode) {
                if (drawMode) setDrawMode(false);
                if (pickLotMode) setPickLotMode(false);
                closePopovers();
                modify.setActive(false);
                mapEl.style.cursor = 'crosshair';
                setStreetViewHint('Klik lokasi pada peta untuk buka Google Street View (atau seret ikon ini)');
            } else {
                if (!drawMode && !pickLotMode) {
                    modify.setActive(true);
                    mapEl.style.cursor = '';
                }
                if (!streetViewDragging) setStreetViewHint('');
            }
            syncSelectButtons();
        }
        function isPointOverMapCanvas(clientX, clientY) {
            const mapRect = mapEl.getBoundingClientRect();
            if (clientX < mapRect.left || clientX > mapRect.right || clientY < mapRect.top || clientY > mapRect.bottom) {
                return false;
            }
            if (mapControlsEl) {
                const cr = mapControlsEl.getBoundingClientRect();
                if (clientX >= cr.left && clientX <= cr.right && clientY >= cr.top && clientY <= cr.bottom) return false;
            }
            if (drawControlsEl) {
                const dr = drawControlsEl.getBoundingClientRect();
                if (clientX >= dr.left && clientX <= dr.right && clientY >= dr.top && clientY <= dr.bottom) return false;
            }
            return true;
        }
        if (streetViewBtn) {
            let dragPointerId = null;
            let dragStartX = 0;
            let dragStartY = 0;

            function endStreetViewDrag() {
                dragPointerId = null;
                streetViewDragging = false;
                streetViewBtn.classList.remove('is-dragging');
                stage.classList.remove('is-streetview-drag');
                if (streetViewGhost) {
                    streetViewGhost.hidden = true;
                    streetViewGhost.classList.remove('is-over-map');
                }
                if (!streetViewPickMode) setStreetViewHint('');
            }

            streetViewBtn.addEventListener('dragstart', e => e.preventDefault());
            streetViewBtn.addEventListener('pointerdown', e => {
                if (e.button !== 0) return;
                dragPointerId = e.pointerId;
                dragStartX = e.clientX;
                dragStartY = e.clientY;
                streetViewDragging = false;
                try { streetViewBtn.setPointerCapture(e.pointerId); } catch (err) {}
                e.preventDefault();
            });
            streetViewBtn.addEventListener('pointermove', e => {
                if (dragPointerId !== e.pointerId) return;
                const dist = Math.hypot(e.clientX - dragStartX, e.clientY - dragStartY);
                if (!streetViewDragging && dist >= 6) {
                    streetViewDragging = true;
                    if (streetViewPickMode) setStreetViewPickMode(false);
                    closePopovers();
                    streetViewBtn.classList.add('is-dragging');
                    stage.classList.add('is-streetview-drag');
                    if (streetViewGhost) streetViewGhost.hidden = false;
                    setStreetViewHint('Lepaskan pada lokasi di peta untuk buka Google Street View');
                }
                if (streetViewDragging && streetViewGhost) {
                    const stageRect = stage.getBoundingClientRect();
                    streetViewGhost.style.left = (e.clientX - stageRect.left) + 'px';
                    streetViewGhost.style.top = (e.clientY - stageRect.top) + 'px';
                    streetViewGhost.classList.toggle('is-over-map', isPointOverMapCanvas(e.clientX, e.clientY));
                }
            });
            streetViewBtn.addEventListener('pointerup', e => {
                if (dragPointerId !== e.pointerId) return;
                try { streetViewBtn.releasePointerCapture(e.pointerId); } catch (err) {}
                const wasDragging = streetViewDragging;
                endStreetViewDrag();
                if (wasDragging) {
                    if (isPointOverMapCanvas(e.clientX, e.clientY)) {
                        const mapRect = mapEl.getBoundingClientRect();
                        const coord = map.getCoordinateFromPixel([e.clientX - mapRect.left, e.clientY - mapRect.top]);
                        openStreetViewAtCoord(coord);
                    }
                } else {
                    setStreetViewPickMode(!streetViewPickMode);
                }
            });
            streetViewBtn.addEventListener('pointercancel', e => {
                if (dragPointerId !== e.pointerId) return;
                try { streetViewBtn.releasePointerCapture(e.pointerId); } catch (err) {}
                endStreetViewDrag();
            });
            streetViewBtn.addEventListener('keydown', e => {
                if (e.key === 'Enter' || e.key === ' ') {
                    e.preventDefault();
                    setStreetViewPickMode(!streetViewPickMode);
                }
            });
        }

        /* 6. Fullscreen mode on the map stage */
        const fullscreenBtn = root.querySelector('[data-boundary-fullscreen]');
        const fsEnterIcon = fullscreenBtn && fullscreenBtn.querySelector('[data-fullscreen-enter-icon]');
        const fsExitIcon = fullscreenBtn && fullscreenBtn.querySelector('[data-fullscreen-exit-icon]');
        function syncFullscreenUi(active) {
            stage.classList.toggle('is-fullscreen', active);
            if (fullscreenBtn) {
                fullscreenBtn.setAttribute('aria-pressed', active ? 'true' : 'false');
                fullscreenBtn.classList.toggle('is-active', active);
                fullscreenBtn.setAttribute('aria-label', active ? 'Keluar skrin penuh' : 'Skrin penuh');
                fullscreenBtn.title = active ? 'Keluar skrin penuh' : 'Skrin penuh';
            }
            if (fsEnterIcon) fsEnterIcon.hidden = active;
            if (fsExitIcon) fsExitIcon.hidden = !active;
            setTimeout(() => map.updateSize(), 60);
        }
        if (fullscreenBtn) {
            fullscreenBtn.addEventListener('click', () => {
                const isNativeFs = document.fullscreenElement === stage;
                const isFallbackFs = stage.classList.contains('is-fullscreen');
                if (isNativeFs) {
                    if (document.exitFullscreen) document.exitFullscreen().catch(() => syncFullscreenUi(false));
                } else if (isFallbackFs) {
                    syncFullscreenUi(false);
                } else if (stage.requestFullscreen) {
                    stage.requestFullscreen().catch(() => syncFullscreenUi(true));
                } else {
                    syncFullscreenUi(true);
                }
            });
            document.addEventListener('fullscreenchange', () => {
                syncFullscreenUi(document.fullscreenElement === stage);
            });
        }

        root.boundaryField = { map: map, source: source, snapSource: snapSource, draw: draw, modify: modify, snap: snap, collectLots: collectLots };
    }

    /* Control-points mode: place a scanned plan from three matching points. The user clicks a point on the image, then the
       same point on the map, three times. A live preview drapes the image over the map using the affine fit through the
       three pairs (in EPSG:3857, pixel-centre convention like a world file); the server recomputes the corners from the
       submitted points and is the authority. Hidden inputs control_points[i][pixel|map][0|1] carry the pairs. */
    function initControlPoints(root) {
        const mapEl = root.querySelector('[data-layout-map]');
        const configEl = root.querySelector('[data-layout-config]');
        const fileInput = root.querySelector('[data-layout-file]');
        const imageStage = root.querySelector('[data-layout-stage]');
        const img = root.querySelector('[data-layout-image]');
        const pointsEl = root.querySelector('[data-layout-points]');
        const statusEl = root.querySelector('[data-layout-status]');
        const saveButton = root.querySelector('[data-layout-save]');
        const resetButton = root.querySelector('[data-layout-reset]');
        if (!mapEl || !configEl || !fileInput || !img || !pointsEl) return;

        root.querySelectorAll('[data-layout-needs-js]').forEach(el => { el.hidden = false; });
        const gis = window.GisMap.create(mapEl, JSON.parse(configEl.textContent));
        const map = gis.map;
        const palette = gis.palette;
        const messages = JSON.parse(configEl.textContent).messages || {};

        let pairs = [];
        let objectUrl = null;
        let loaded = false;
        let styleCache = null;
        gis.refreshers.push(() => { styleCache = null; });

        const markerSource = new ol.source.Vector();
        map.addLayer(new ol.layer.Vector({
            source: markerSource, zIndex: 120,
            style: feature => {
                if (!styleCache) styleCache = {};
                const n = String(feature.get('n'));
                if (!styleCache[n]) {
                    styleCache[n] = new ol.style.Style({
                        image: new ol.style.Circle({ radius: 11, fill: new ol.style.Fill({ color: palette.measure }), stroke: new ol.style.Stroke({ color: palette.surface, width: 2 }) }),
                        text: new ol.style.Text({ text: n, fill: new ol.style.Fill({ color: palette.surface }), font: '600 12px sans-serif' }),
                    });
                }
                return styleCache[n];
            },
        }));

        /* The draped preview: the same canvas transform osc-map.js uses for positioned plans. */
        const previewImage = new Image();
        let previewPoints = null;
        const previewSource = new ol.source.ImageCanvas({
            canvasFunction: function (extent, resolution, pixelRatio, size) {
                const canvas = document.createElement('canvas');
                canvas.width = size[0];
                canvas.height = size[1];
                if (!previewPoints || !previewImage.complete || !previewImage.naturalWidth) return canvas;
                const ctx = canvas.getContext('2d');
                const scale = resolution / pixelRatio;
                const px = p => [(p[0] - extent[0]) / scale, (extent[3] - p[1]) / scale];
                const tl = px(previewPoints[0]);
                const tr = px(previewPoints[1]);
                const bl = px(previewPoints[3]);
                const w = previewImage.naturalWidth;
                const h = previewImage.naturalHeight;
                ctx.setTransform((tr[0] - tl[0]) / w, (tr[1] - tl[1]) / w, (bl[0] - tl[0]) / h, (bl[1] - tl[1]) / h, tl[0], tl[1]);
                ctx.drawImage(previewImage, 0, 0);
                return canvas;
            },
            ratio: 1,
        });
        previewImage.addEventListener('load', () => previewSource.changed());
        map.addLayer(new ol.layer.Image({ source: previewSource, zIndex: 110, opacity: 0.65 }));

        function say(text) { if (statusEl) statusEl.textContent = text; }

        /* Affine fit through three pairs by Cramer's rule; null when the pixel triangle is under 0.5 % of the image area
           (nearly collinear), matching AffinePlacement on the server. */
        function corners() {
            const p = pairs.map(pair => pair.pixel);
            const m = pairs.map(pair => ol.proj.fromLonLat(pair.map));
            const det = p[0][0] * (p[1][1] - p[2][1]) - p[0][1] * (p[1][0] - p[2][0]) + (p[1][0] * p[2][1] - p[2][0] * p[1][1]);
            if (Math.abs(det) / 2 < 0.005 * Math.max(1, img.naturalWidth) * Math.max(1, img.naturalHeight)) return null;
            const solve = (v0, v1, v2) => [
                (v0 * (p[1][1] - p[2][1]) - p[0][1] * (v1 - v2) + (v1 * p[2][1] - v2 * p[1][1])) / det,
                (p[0][0] * (v1 - v2) - v0 * (p[1][0] - p[2][0]) + (p[1][0] * v2 - p[2][0] * v1)) / det,
                (p[0][0] * (p[1][1] * v2 - p[2][1] * v1) - p[0][1] * (p[1][0] * v2 - p[2][0] * v1) + v0 * (p[1][0] * p[2][1] - p[2][0] * p[1][1])) / det,
            ];
            const fx = solve(m[0][0], m[1][0], m[2][0]);
            const fy = solve(m[0][1], m[1][1], m[2][1]);
            const w = img.naturalWidth;
            const h = img.naturalHeight;
            return [[-0.5, -0.5], [w - 0.5, -0.5], [w - 0.5, h - 0.5], [-0.5, h - 0.5]]
                .map(c => [fx[0] * c[0] + fx[1] * c[1] + fx[2], fy[0] * c[0] + fy[1] * c[1] + fy[2]]);
        }

        function marker(n, pixel) {
            const el = document.createElement('span');
            el.className = 'layout-marker';
            el.textContent = String(n);
            el.style.left = ((pixel[0] + 0.5) / img.naturalWidth * 100) + '%';
            el.style.top = ((pixel[1] + 0.5) / img.naturalHeight * 100) + '%';
            return el;
        }

        function render() {
            imageStage.querySelectorAll('.layout-marker').forEach(el => el.remove());
            markerSource.clear();
            pointsEl.replaceChildren();
            pairs.forEach((pair, i) => {
                if (pair.pixel) imageStage.querySelector('[data-layout-wrap]').append(marker(i + 1, pair.pixel));
                if (pair.map) {
                    const feature = new ol.Feature(new ol.geom.Point(ol.proj.fromLonLat(pair.map)));
                    feature.set('n', i + 1);
                    markerSource.addFeature(feature);
                }
                if (pair.pixel && pair.map) {
                    [['pixel', 0, pair.pixel[0]], ['pixel', 1, pair.pixel[1]], ['map', 0, pair.map[0]], ['map', 1, pair.map[1]]].forEach(([kind, axis, value]) => {
                        const input = document.createElement('input');
                        input.type = 'hidden';
                        input.name = 'control_points[' + i + '][' + kind + '][' + axis + ']';
                        input.value = String(Math.round(value * 1e7) / 1e7);
                        pointsEl.append(input);
                    });
                }
            });
            const done = pairs.length === 3 && pairs[2].map !== null;
            previewPoints = null;
            if (done) {
                const result = corners();
                if (result) previewPoints = result;
                else { say(messages.invalid || ''); pairs = []; render(); say(messages.invalid || ''); return; }
                say(messages.ready || '');
            } else if (!loaded) {
                say(messages.choose || '');
            } else {
                const current = pairs[pairs.length - 1];
                const n = current && !current.map ? pairs.length : pairs.length + 1;
                say(current && !current.map ? (messages.pickMap || '').replace(':n', String(n)) : (messages.pickImage || '').replace(':n', String(n)));
            }
            saveButton.disabled = !(done && previewPoints);
            previewSource.changed();
        }

        function reset() { pairs = []; render(); }

        fileInput.addEventListener('change', () => {
            if (objectUrl) URL.revokeObjectURL(objectUrl);
            loaded = false;
            const file = fileInput.files[0];
            if (!file) { img.removeAttribute('src'); img.hidden = true; previewImage.removeAttribute('src'); reset(); return; }
            objectUrl = URL.createObjectURL(file);
            img.hidden = false;
            img.src = objectUrl;
            previewImage.src = objectUrl;
        });
        img.addEventListener('load', () => { loaded = true; reset(); });
        img.addEventListener('error', () => { loaded = false; say(messages.unreadable || ''); });

        img.addEventListener('click', event => {
            if (!loaded || pairs.length > 3) return;
            const last = pairs[pairs.length - 1];
            if (pairs.length === 3 && last.map) return;
            const rect = img.getBoundingClientRect();
            const clamp = (v, max) => Math.min(max - 0.5, Math.max(-0.5, v));
            const pixel = [
                clamp((event.clientX - rect.left) / rect.width * img.naturalWidth - 0.5, img.naturalWidth),
                clamp((event.clientY - rect.top) / rect.height * img.naturalHeight - 0.5, img.naturalHeight),
            ];
            if (last && !last.map) last.pixel = pixel; // re-pick the pending image point
            else pairs.push({ pixel: pixel, map: null });
            render();
        });
        const layoutPopupEl = root.querySelector('[data-layout-popup]');
        const layoutPopupBody = layoutPopupEl && layoutPopupEl.querySelector('[data-layout-popup-body]');
        const layoutPopupClose = layoutPopupEl && layoutPopupEl.querySelector('[data-layout-popup-close]');
        let layoutPopupOverlay = null;
        if (layoutPopupEl) {
            layoutPopupEl.hidden = false;
            layoutPopupEl.style.display = 'none';
            layoutPopupOverlay = new ol.Overlay({
                element: layoutPopupEl,
                positioning: 'bottom-left',
                offset: [0, -12],
                autoPan: { animation: { duration: 0 } },
            });
            map.addOverlay(layoutPopupOverlay);
        }
        function closeLayoutPopup() {
            if (!layoutPopupOverlay || !layoutPopupEl) return;
            layoutPopupOverlay.setPosition(undefined);
            layoutPopupEl.style.display = 'none';
        }
        if (layoutPopupClose) {
            layoutPopupClose.addEventListener('click', closeLayoutPopup);
        }

        map.on('singleclick', event => {
            const last = pairs[pairs.length - 1];
            if (!loaded || !last || last.map) {
                const drtspLayer = gis.layers.reference.drtsp2030;
                const drtspHit = drtspLayer && drtspLayer.getVisible()
                    ? map.forEachFeatureAtPixel(event.pixel, f => f, { layerFilter: l => l === drtspLayer, hitTolerance: 2 })
                    : null;
                if (drtspHit && layoutPopupOverlay && layoutPopupBody && window.GisMap.buildDrtspPopupSection) {
                    const section = window.GisMap.buildDrtspPopupSection(drtspHit.getProperties(), palette);
                    if (section) {
                        layoutPopupBody.replaceChildren(section);
                        layoutPopupEl.style.display = '';
                        layoutPopupOverlay.setPosition(event.coordinate);
                    }
                } else {
                    closeLayoutPopup();
                }
                if (loaded) say(messages.pickImageFirst || '');
                return;
            }
            closeLayoutPopup();
            const lonLat = ol.proj.toLonLat(event.coordinate);
            last.map = lonLat;
            render();
        });
        resetButton.addEventListener('click', reset);
        render();

        root.layoutEditor = { map: map, pairs: () => pairs, reset: reset };
    }

    function start() {
        document.querySelectorAll('[data-boundary-field]').forEach(init);
        document.querySelectorAll('[data-layout-editor]').forEach(initControlPoints);
    }
    if (document.readyState === 'loading') document.addEventListener('DOMContentLoaded', start); else start();
})();
