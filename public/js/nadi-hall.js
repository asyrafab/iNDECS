(function () {
    'use strict';

    const root = document.querySelector('[data-nadi-hall]');
    if (!root) return;
    const config = JSON.parse(document.getElementById('nadi-hall-config').textContent);
    const find = selector => root.querySelector(selector);
    const controls = config.mode === 'kawalan';
    const projector = config.mode === 'dewan';
    const stage = find('[data-stage]');
    const agendaSelect = find('[data-agenda-select]');
    const list = find('[data-items]');
    const rejoin = find('[data-return]');
    const pageInput = find('[data-page-input]');
    const deliveries = find('[data-deliveries]');
    const csrf = document.querySelector('meta[name="csrf-token"]').content;
    const [west, south, east, north] = config.regionBbox;
    const initialCamera = { lon: (west + east) / 2, lat: (south + north) / 2, zoom: 11 };
    const imagery = config.imagery || [];
    const defaultBasemap = imagery.some(source => source.key === 'street') ? 'street' : imagery[0]?.key || 'local';

    let hall = null;
    let agenda = null;
    let local = null;
    let saving = false;
    let disconnected = false;
    let scope = '';
    let stageKey = '';
    let listKey = '';
    let viewAbort = null;
    let imageUrl = null;
    let pageCount = 0;
    let map = null;
    let basemapPicker = null;
    let basemapStatus = null;
    let activeBasemap = null;
    let expectedCamera = null;
    let pendingCamera = null;
    let mapSelection = null;
    let syncRequest = 0;
    let rejoining = false;
    let deliveryKey = '';

    async function request(url, options = {}) {
        const response = await fetch(url, {
            credentials: 'same-origin', cache: 'no-store', signal: AbortSignal.timeout?.(8000), ...options,
            headers: { Accept: 'application/json', ...options.headers },
        });
        if (!response.ok) {
            const error = new Error((await response.json().catch(() => ({}))).message || 'Paparan tidak dapat dimuatkan.');
            error.status = response.status;
            throw error;
        }
        return response;
    }

    function notice(message = '') {
        const el = find('[data-hall-error]');
        el.textContent = message;
        el.hidden = !message;
    }

    function stageMessage(message) {
        const el = document.createElement('p');
        el.className = 'muted';
        el.textContent = message;
        stage.replaceChildren(el);
    }

    function clearStage() {
        viewAbort?.abort();
        if (imageUrl) URL.revokeObjectURL(imageUrl);
        map?.destroy();
        viewAbort = imageUrl = map = expectedCamera = null;
        basemapPicker = basemapStatus = activeBasemap = null;
        pageCount = 0;
        stage.replaceChildren();
    }

    const selected = () => local || hall;

    function paint() {
        const active = agenda?.items.find(item => item.id === hall?.item);
        let status = controls ? 'Kawalan Setiausaha OSC' : local ? 'Semak sendiri' : 'Ikut paparan dewan';
        if (agenda) status += ` · Agenda v${agenda.version}`;
        if (active) status += ` · Dewan sedang membentangkan Item ${active.position}`;
        if (disconnected) status += ' · Sambungan terputus. Paparan terakhir dipaparkan.';
        const liveLabel = find('[data-hall-status]');
        if (liveLabel.textContent !== status) liveLabel.textContent = status;
        const decision = find('[data-hall-decision-status]');
        if (decision) {
            const labels = { waiting: 'Menunggu perakuan pembentang', endorsed: 'Diperakukan', decided: 'Keputusan direkodkan' };
            const text = hall?.decision ? labels[hall.decision.status] + (hall.decision.outcome_label ? ` · ${hall.decision.outcome_label}` : '') : '';
            decision.hidden = !text;
            if (decision.textContent !== text) decision.textContent = text;
        }
        if (config.decisionUrl) root.dispatchEvent(new CustomEvent('nadi:decision-state', { detail: hall }));
        if (rejoin) rejoin.hidden = !local;
        if (agendaSelect) find('[data-adopt-button]').disabled = saving || !hall || !!hall.item || !agendaSelect.value;

        const current = selected();
        const item = agenda?.items.find(entry => entry.id === current?.item);
        const newListKey = `${scope}:${item?.id || ''}`;
        if (list && listKey !== newListKey) {
            listKey = newListKey;
            list.replaceChildren(...(agenda?.items || []).map(entry => {
                const row = document.createElement('li');
                const button = document.createElement('button');
                button.type = 'button';
                button.className = 'button button-secondary';
                button.textContent = `${entry.position} · ${entry.title}`;
                if (controls) button.setAttribute('aria-label', `Bentang di dewan · Item ${entry.position} · ${entry.title}`);
                button.dataset.item = entry.id;
                button.setAttribute('aria-current', String(entry.id === item?.id));
                row.append(button);
                return row;
            }));
        }
        list?.querySelectorAll('button').forEach(button => { button.disabled = controls && saving; });

        const reference = find('[data-item-reference]');
        reference.hidden = !item;
        reference.textContent = item ? `Item ${item.position}${item.reference ? ' · ' + item.reference : ''}` : '';
        find('[data-item-title]').textContent = item?.title || 'Menunggu pembentangan';
        const view = item ? current.view : 'waiting';
        const tools = find('[data-views]');
        if (tools) {
            tools.hidden = !item;
            tools.querySelectorAll('button').forEach(button => {
                button.setAttribute('aria-pressed', String(button.dataset.view === view));
                button.disabled = (controls && saving) || (button.dataset.view === 'paper' && !item?.paper)
                    || (button.dataset.view === 'plan' && !item?.plan);
            });
        }
        const key = `${scope}:${item?.id || ''}:${view}:${view === 'paper' ? current.page : ''}`;
        if (key !== stageKey) {
            stageKey = key;
            clearStage();
            if (view === 'paper') loadPaper(item, current.page, key);
            if (view === 'plan') showImage(item.plan.url, 'Pelan susun atur');
            if (view === 'map') loadMap(item, key);
            if (view === 'summary') stageMessage(item.standalone_type || item.reference || 'Perkara agenda');
        }
        if (view === 'map' && map && !(controls && saving)) {
            applyBasemap(current.camera);
            applyCamera(current.camera);
        }
        showPageControls(view === 'paper' ? current.page : null);
    }

    function showPageControls(page) {
        const paperTools = find('[data-paper-tools]');
        const label = find('[data-page-label]');
        label.hidden = page === null;
        label.textContent = page === null ? '' : `Halaman ${page}${pageCount ? ` / ${pageCount}` : ''}`;
        if (!paperTools) return;
        paperTools.hidden = page === null;
        if (page === null) return;
        if (document.activeElement !== pageInput) pageInput.value = page;
        pageInput.max = pageCount || 99999;
        find('[data-paper-prev]').disabled = page <= 1 || (controls && saving);
        find('[data-paper-next]').disabled = !pageCount || page >= pageCount || (controls && saving);
    }

    function showImage(url, description) {
        const image = new Image();
        image.alt = description;
        image.addEventListener('error', () => {
            if (image.parentNode === stage) stageMessage('Imej tidak dapat dimuatkan.');
        });
        image.src = url;
        stage.replaceChildren(image);
    }

    async function loadPaper(item, page, key) {
        stageMessage('Memuatkan halaman…');
        const controller = new AbortController();
        viewAbort = controller;
        try {
            const response = await request(`${item.paper.url}/pages/${page}`, { signal: controller.signal });
            const image = await response.blob();
            if (controller.signal.aborted || key !== stageKey) return;
            pageCount = Number(response.headers.get('X-PDF-Pages'));
            imageUrl = URL.createObjectURL(image);
            showImage(imageUrl, `Kertas kerja · Halaman ${page}`);
            showPageControls(page);
        } catch (error) {
            if (!controller.signal.aborted) stageMessage(error.message);
        }
    }

    async function loadMap(item, key) {
        stageMessage('Memuatkan peta…');
        const controller = new AbortController();
        viewAbort = controller;
        try {
            const pinned = await (await request(item.map_url, { signal: controller.signal })).json();
            if (controller.signal.aborted || key !== stageKey) return;
            const canvas = document.createElement('div');
            canvas.className = 'nadi-map';
            canvas.setAttribute('aria-label', 'Peta tapak');
            if (!projector) canvas.tabIndex = 0;
            const frame = document.createElement('div');
            frame.className = 'nadi-map-frame';
            frame.append(canvas);
            const controlsTemplate = find('[data-map-controls]');
            if (controlsTemplate) frame.append(controlsTemplate.content.cloneNode(true));
            stage.replaceChildren(frame);
            mountBasemapTools(frame);
            map = window.GisMap.create(canvas, {
                regionBbox: config.regionBbox, presentationCamera: true, readOnly: projector, imagery,
                initialBasemap: basemapFor(selected().camera),
                layers: pinned.layers.map(layer => ({
                    id: layer.id, label: layer.label, tileUrlTemplate: layer.tile_url_template,
                    visible: layer.id === 'zoning' ? true : undefined,
                })),
            });
            for (const source of imagery) {
                map.layers.imagery[source.key].getSource().on('tileloaderror', () => {
                    if (key === stageKey && activeBasemap === source.key) {
                        basemapStatus.textContent = 'Peta asas tidak dapat dimuatkan. Lapisan tempatan masih dipaparkan.';
                        basemapStatus.hidden = false;
                    }
                });
            }
            if (pinned.geometry) addSite(readSite(pinned.geometry), frame.querySelector('[data-map-zoom]'));
            applyBasemap(selected().camera);
            applyCamera(selected().camera);
            map.map.on('moveend', () => {
                if (projector || key !== stageKey) return;
                const camera = mapCamera();
                if (sameCamera(camera, expectedCamera)) return;
                expectedCamera = camera;
                if (controls && saving) pendingCamera = { camera, key };
                else changeView('map', { camera });
            });
        } catch (error) {
            if (!controller.signal.aborted) stageMessage(error.message);
        }
    }

    function basemapFor(camera) {
        const key = camera?.basemap;
        return key === 'local' || imagery.some(source => source.key === key) ? key : defaultBasemap;
    }

    function mountBasemapTools(frame) {
        if (imagery.length === 0) return;
        basemapStatus = document.createElement('p');
        basemapStatus.className = 'muted nadi-status';
        basemapStatus.setAttribute('role', 'status');
        basemapStatus.hidden = true;
        stage.append(basemapStatus);
        const picker = frame.querySelector('[data-basemap-picker]');
        if (!picker) return;
        basemapPicker = picker;
        const summary = picker.querySelector('summary');
        picker.addEventListener('toggle', () => {
            if (picker.open && map) refreshBasemapThumbnails(picker);
        });
        picker.addEventListener('click', event => {
            const choice = event.target.closest('button[data-basemap]');
            if (!choice) return;
            changeView('map', { camera: { ...mapCamera(), basemap: choice.dataset.basemap } });
            picker.open = false;
            summary.focus();
        });
        picker.addEventListener('keydown', event => {
            if (event.key !== 'Escape' || !picker.open) return;
            picker.open = false;
            summary.focus();
        });
    }

    function refreshBasemapThumbnails(picker) {
        const view = map.map.getView();
        const zoom = Math.max(9, Math.min(16, Math.floor(view.getZoom())));
        for (const option of picker.querySelectorAll('button[data-basemap]')) {
            const thumbnail = option.querySelector('img');
            if (!thumbnail) continue;
            const source = map.layers.imagery[option.dataset.basemap].getSource();
            const tile = source.getTileGrid().getTileCoordForCoordAndZ(view.getCenter(), zoom);
            const url = source.getTileUrlFunction()(tile, 1, view.getProjection());
            if (!url || thumbnail.getAttribute('src') === url) continue;
            thumbnail.hidden = true;
            thumbnail.onload = () => { thumbnail.hidden = false; };
            thumbnail.src = url;
        }
    }

    function applyBasemap(camera) {
        const key = basemapFor(camera);
        if (!imagery.length || key === activeBasemap) return;
        activeBasemap = key;
        map.setBasemap(key);
        basemapStatus.hidden = true;
        basemapPicker?.querySelectorAll('button[data-basemap]').forEach(option => {
            option.setAttribute('aria-pressed', String(option.dataset.basemap === key));
        });
    }

    function readSite(geojson) {
        return new ol.format.GeoJSON().readGeometry(geojson, { featureProjection: 'EPSG:3857' });
    }

    function siteCamera(geometry, size = [320, 240]) {
        const extent = geometry.getExtent();
        const [lon, lat] = ol.proj.toLonLat(ol.extent.getCenter(extent));
        const innerSize = size.map(length => Math.max(1, length - 96));
        const view = new ol.View();
        const resolution = view.getResolutionForExtent(extent, innerSize);
        const zoom = Math.max(9, Math.min(19, view.getZoomForResolution(resolution)));
        return { lon, lat, zoom };
    }

    function addSite(geometry, focus) {
        const palette = map.palette;
        map.map.addLayer(new ol.layer.Vector({
            zIndex: 40,
            source: new ol.source.Vector({ features: [new ol.Feature(geometry)] }),
            style: () => new ol.style.Style({
                stroke: new ol.style.Stroke({ color: palette.boundary, width: 3 }),
                fill: new ol.style.Fill({ color: palette.boundaryFill }),
                image: new ol.style.Circle({ radius: 6, fill: new ol.style.Fill({ color: palette.boundary }) }),
            }),
        }));
        if (!focus) return;
        const zoomControls = map.map.getTargetElement().querySelector('.ol-zoom');
        if (!zoomControls) return;
        zoomControls.append(focus);
        focus.hidden = false;
        focus.addEventListener('click', () => changeView('map', { camera: siteCamera(geometry, map.map.getSize()) }));
    }

    function mapCamera() {
        const view = map.map.getView();
        const [lon, lat] = ol.proj.toLonLat(view.getCenter());
        return { lon, lat, zoom: view.getZoom() };
    }

    function sameCamera(left, right) {
        return !!right && ['lon', 'lat', 'zoom'].every(field => Math.abs(left[field] - right[field]) < 0.000001);
    }

    function applyCamera(camera) {
        if (!camera || sameCamera(camera, expectedCamera)) return;
        const view = map.map.getView();
        view.cancelAnimations();
        view.setCenter(ol.proj.fromLonLat([camera.lon, camera.lat]));
        view.setZoom(camera.zoom);
        expectedCamera = mapCamera();
    }

    async function acceptState(state) {
        if (hall && state.revision < hall.revision) return;
        hall = state;
        const nextScope = `${state.version}:${state.visible_items.join(',')}`;
        if (scope !== nextScope) {
            agenda = null;
            scope = '';
            paint();
            const fresh = state.version && state.visible_items.length
                ? await (await request(`${config.agendasUrl}/${state.version}`)).json() : null;
            if (hall !== state) return;
            agenda = fresh;
            scope = nextScope;
            if (local && (local.version !== state.version || !state.visible_items.includes(local.item))) local = null;
        }
        paint();
    }

    async function sync() {
        const requestId = ++syncRequest;
        try {
            const state = await (await request(config.stateUrl)).json();
            if (requestId !== syncRequest) return;
            await acceptState(state);
            if (requestId !== syncRequest) return;
            if (disconnected) notice();
            disconnected = false;
        } catch (error) {
            if (requestId !== syncRequest) return;
            disconnected = true;
            if (error.status === 401 || error.status === 403) {
                hall = agenda = local = null;
                scope = '';
                deliveries?.replaceChildren();
                deliveryKey = '';
                notice('Akses paparan dewan tidak tersedia.');
            }
        }
        paint();
        return !disconnected;
    }

    async function send(change) {
        if (saving || !hall) return;
        saving = true;
        notice();
        try {
            const response = await request(config.stateUrl, {
                method: 'PUT', headers: { 'Content-Type': 'application/json', 'X-CSRF-TOKEN': csrf },
                body: JSON.stringify({ ...change, expected_revision: hall.revision }),
            });
            await acceptState(await response.json());
        } catch (error) {
            notice(error.message);
            await sync();
        } finally {
            saving = false;
            paint();
            const pending = pendingCamera;
            pendingCamera = null;
            if (pending && pending.key === stageKey && hall?.view === 'map') changeView('map', { camera: pending.camera });
        }
    }

    function choose(change) {
        mapSelection?.abort();
        if (controls) send(change);
        else {
            local = change;
            paint();
        }
    }

    async function openMap() {
        const current = selected();
        const item = agenda?.items.find(entry => entry.id === current?.item);
        if (!item || current.view === 'map') return;
        mapSelection?.abort();
        const controller = new AbortController();
        mapSelection = controller;
        const key = stageKey;
        try {
            const pinned = await (await request(item.map_url, { signal: AbortSignal.any([controller.signal, AbortSignal.timeout(8000)]) })).json();
            if (controller.signal.aborted || stageKey !== key) return;
            const camera = pinned.geometry ? siteCamera(readSite(pinned.geometry)) : initialCamera;
            changeView('map', { camera });
        } catch (error) {
            if (!controller.signal.aborted && stageKey === key) notice(error.message);
        } finally {
            if (mapSelection === controller) mapSelection = null;
        }
    }

    function changeView(view, options = {}) {
        const current = selected();
        if (!current?.item || !agenda) return;
        const camera = options.camera || current.camera || initialCamera;
        choose({ version: current.version, item: current.item, view,
            page: view === 'paper' ? options.page || 1 : null,
            camera: view === 'map' ? { ...camera, basemap: basemapFor({ basemap: camera.basemap ?? current.camera?.basemap }) } : null,
        });
    }

    function changePage(page) {
        if (Number.isInteger(page) && page >= 1 && (!pageCount || page <= pageCount)) changeView('paper', { page });
    }

    async function loadVersions() {
        try {
            const data = await (await request(config.agendasUrl)).json();
            const version = agendaSelect.value || String(hall?.version || '');
            agendaSelect.replaceChildren(new Option('Pilih agenda', ''), ...data.versions.map(entry => {
                const option = new Option(`Agenda v${entry.version}${entry.readable ? '' : ' · Perlu diterbitkan semula'}`, entry.version);
                option.disabled = !entry.readable;
                return option;
            }));
            agendaSelect.value = version;
            paint();
        } catch (error) {
            notice(error.message);
        }
    }

    find('[data-adopt]')?.addEventListener('submit', event => {
        event.preventDefault();
        if (agendaSelect.value) send({ version: Number(agendaSelect.value), item: null, view: 'waiting' });
    });
    agendaSelect?.addEventListener('change', paint);
    find('[data-refresh-agendas]')?.addEventListener('click', loadVersions);
    list?.addEventListener('click', event => {
        const target = event.target.closest('button[data-item]');
        if (target && agenda) choose({ version: agenda.version, item: target.dataset.item, view: 'summary' });
    });
    find('[data-views]')?.addEventListener('click', event => {
        const target = event.target.closest('button[data-view]');
        if (target?.dataset.view === 'map') openMap();
        else if (target) changeView(target.dataset.view);
    });
    find('[data-paper-tools]')?.addEventListener('submit', event => {
        event.preventDefault();
        changePage(Number(pageInput.value));
    });
    find('[data-paper-prev]')?.addEventListener('click', () => changePage(selected().page - 1));
    find('[data-paper-next]')?.addEventListener('click', () => changePage(selected().page + 1));
    rejoin?.addEventListener('click', async () => {
        if (rejoining) return;
        rejoining = true;
        try {
            if (await sync()) {
                local = null;
                paint();
            }
        } finally {
            rejoining = false;
        }
    });

    async function poll() {
        if (!rejoining) await sync();
        window.setTimeout(poll, disconnected ? 2500 : 1250);
    }

    async function pollDeliveries() {
        if (hall?.version) {
            const version = hall.version;
            const note = find('[data-delivery-note]');
            try {
                const response = await request(config.deliveriesUrl);
                const state = await response.json();
                if (version === hall?.version) {
                    const key = JSON.stringify(state.deliveries);
                    if (key !== deliveryKey) {
                        deliveryKey = key;
                        deliveries.replaceChildren(...state.deliveries.map(entry => {
                            const row = document.createElement('li');
                            const item = document.createElement('strong');
                            const status = document.createElement('span');
                            item.textContent = entry.item_label;
                            status.textContent = entry.acknowledged_at ? `${entry.label} · ${entry.acknowledged_at}` : entry.label;
                            row.append(item, status);
                            if (entry.detail || ['pending', 'needs_review', 'not_queued'].includes(entry.status)) {
                                const detail = document.createElement('small');
                                detail.className = 'muted';
                                detail.textContent = [entry.detail, entry.decision_id].filter(Boolean).join(' · ');
                                row.append(detail);
                            }
                            return row;
                        }));
                    }
                    note.hidden = !!state.deliveries.length;
                    if (!note.hidden) note.textContent = 'Belum ada keputusan untuk dihantar.';
                }
            } catch (error) {
                if (error.status === 401 || error.status === 403) {
                    deliveries.replaceChildren();
                    deliveryKey = '';
                }
                note.hidden = false;
                note.textContent = 'Status penghantaran tidak dapat disemak.';
            }
        }
        window.setTimeout(pollDeliveries, 5000);
    }

    poll();
    if (controls) loadVersions();
    if (deliveries && config.deliveriesUrl) pollDeliveries();
})();
