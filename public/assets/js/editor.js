/* Deep Shot — template editor (admin)
   The canvas image is always the real server render, so what the admin sees is
   exactly what users get. The boxes on top are only handles for moving things.

   Users only fill "inputs" (state.fields): texts use them as {{key}}, photo slots
   are bound to image inputs. Everything else in the design is locked for users.

   1. Setup & helpers   2. State & history   3. Server preview   4. Stage & boxes
   5. Mouse: move, resize, select (groups)   6. Keyboard   7. Properties panel + Inputs tab
   8. Layers panel   9. Add panel & components   10. Asset picker & uploads
   11. Video frames   12. Save, publish, variants, history   13. Zoom & mobile   14. Start */
(() => {
    'use strict';

    /* 1. Setup & helpers ---------------------------------------------------- */
    const cfg = JSON.parse(document.getElementById('editor-config').textContent);
    const csrf = document.querySelector('meta[name="csrf-token"]').content;
    const $ = (s, r = document) => r.querySelector(s);
    const $$ = (s, r = document) => Array.from(r.querySelectorAll(s));
    const clamp = (v, min, max) => Math.min(max, Math.max(min, v));
    const uid = () => 'L' + Math.random().toString(36).slice(2, 8);
    const clone = (v) => JSON.parse(JSON.stringify(v));

    // Workspace look: dark by default, light if the admin picked it (remembered on this device)
    const uiKey = 'ds-editor-ui';
    try { document.body.classList.toggle('ui-light', localStorage.getItem(uiKey) === 'light'); } catch { /* private mode */ }
    document.querySelector('[data-ui-toggle]')?.addEventListener('click', () => {
        const light = document.body.classList.toggle('ui-light');
        try { localStorage.setItem(uiKey, light ? 'light' : 'dark'); } catch { /* private mode */ }
    });

    /** Small element builder: h('div', {class: 'x', onclick: fn}, child, 'text') */
    function h(tag, attrs = {}, ...children) {
        const el = document.createElement(tag);
        for (const [k, v] of Object.entries(attrs)) {
            if (v === null || v === undefined || v === false) continue;
            if (k === 'class') el.className = v;
            else if (k === 'dataset') Object.assign(el.dataset, v);
            else if (k.startsWith('on')) el.addEventListener(k.slice(2), v);
            else if (k === 'html') el.innerHTML = v;
            else if (k in el && typeof v !== 'string') el[k] = v;
            else el.setAttribute(k, v === true ? '' : v);
        }
        for (const c of children.flat()) if (c !== null && c !== undefined && c !== false) el.append(c instanceof Node ? c : document.createTextNode(c));
        return el;
    }

    const ICONS = {
        text: '<path d="M5 6V4h14v2"/><path d="M12 4v16"/><path d="M9 20h6"/>',
        shape: '<rect x="4" y="4" width="16" height="16" rx="3"/>',
        ellipse: '<circle cx="12" cy="12" r="8"/>',
        image: '<rect x="3" y="3" width="18" height="18" rx="3"/><circle cx="9" cy="9" r="2"/><path d="m21 15-4.5-4.5L5 21"/>',
        photo: '<circle cx="12" cy="8" r="4"/><path d="M4 21a8 8 0 0 1 16 0"/>',
        video: '<rect x="3" y="6" width="13" height="12" rx="2"/><path d="m16 10 5-3v10l-5-3"/>',
        eye: '<path d="M2 12s3.5-7 10-7 10 7 10 7-3.5 7-10 7S2 12 2 12Z"/><circle cx="12" cy="12" r="3"/>',
        eyeOff: '<path d="M3 3l18 18"/><path d="M10.6 5.1A10 10 0 0 1 12 5c6.5 0 10 7 10 7a17 17 0 0 1-3.2 4.2M6.6 6.6A17 17 0 0 0 2 12s3.5 7 10 7a9.7 9.7 0 0 0 5.4-1.6"/>',
        lock: '<rect x="4" y="11" width="16" height="10" rx="2"/><path d="M8 11V7a4 4 0 0 1 8 0v4"/>',
        unlock: '<rect x="4" y="11" width="16" height="10" rx="2"/><path d="M8 11V7a4 4 0 0 1 7.5-2"/>',
        up: '<path d="m6 15 6-6 6 6"/>', down: '<path d="m6 9 6 6 6-6"/>',
        toFront: '<path d="M5 4h14"/><path d="m7 14 5-5 5 5"/><path d="M12 9v11"/>', toBack: '<path d="M5 20h14"/><path d="m7 10 5 5 5-5"/><path d="M12 15V4"/>',
        trash: '<path d="M4 7h16"/><path d="M6 7l1 13h10l1-13"/><path d="M9 7V4h6v3"/>',
        copy: '<rect x="9" y="9" width="12" height="12" rx="2"/><path d="M5 15H4V4h11v1"/>',
        alignL: '<path d="M4 3v18"/><rect x="7" y="6" width="12" height="4" rx="1"/><rect x="7" y="14" width="7" height="4" rx="1"/>',
        alignC: '<path d="M12 3v18"/><rect x="5" y="6" width="14" height="4" rx="1"/><rect x="8" y="14" width="8" height="4" rx="1"/>',
        alignR: '<path d="M20 3v18"/><rect x="5" y="6" width="12" height="4" rx="1"/><rect x="10" y="14" width="7" height="4" rx="1"/>',
        alignT: '<path d="M3 4h18"/><rect x="6" y="7" width="4" height="12" rx="1"/><rect x="14" y="7" width="4" height="7" rx="1"/>',
        alignM: '<path d="M3 12h18"/><rect x="6" y="5" width="4" height="14" rx="1"/><rect x="14" y="8" width="4" height="8" rx="1"/>',
        alignB: '<path d="M3 20h18"/><rect x="6" y="5" width="4" height="12" rx="1"/><rect x="14" y="10" width="4" height="7" rx="1"/>',
        tLeft: '<path d="M4 6h16M4 12h10M4 18h14"/>', tCenter: '<path d="M4 6h16M7 12h10M5 18h14"/>', tRight: '<path d="M4 6h16M10 12h10M6 18h14"/>',
        vTop: '<path d="M4 4h16"/><path d="M12 8v12M8 12l4-4 4 4"/>', vMid: '<path d="M4 12h16"/><path d="M12 3v5M12 16v5"/>', vBot: '<path d="M4 20h16"/><path d="M12 4v12M8 12l4 4 4-4"/>',
        path: '<path d="M4 20l4-1 11-11-3-3L5 16l-1 4Z"/><path d="m14 6 3 3"/>',
        pencil: '<path d="M4 20l4-1 11-11-3-3L5 16l-1 4Z"/><path d="m14 6 3 3"/>',
        pen: '<path d="m12 19 7-7 3 3-7 7-3-3Z"/><path d="m18 13-1.5-7.5L2 2l3.5 14.5L13 18l5-5Z"/><path d="m2 2 7.6 7.6"/><circle cx="11" cy="11" r="2"/>',
        eraser: '<path d="m7 21-4.3-4.3a1 1 0 0 1 0-1.4l10-10a1 1 0 0 1 1.4 0l5.6 5.6a1 1 0 0 1 0 1.4L11 21"/><path d="M22 21H7"/><path d="m5 11 9 9"/>',
        pipette: '<path d="m2 22 1-1h3l9-9"/><path d="M3 21v-3l9-9"/><path d="m15 6 3.4-3.4a2.1 2.1 0 1 1 3 3L18 9l.4.4a2.1 2.1 0 1 1-3 3l-3.8-3.8a2.1 2.1 0 1 1 3-3l.4.4Z"/>',
        flipH: '<path d="M12 3v18"/><path d="M8 7 3 12l5 5V7ZM16 7l5 5-5 5V7Z"/>', flipV: '<path d="M3 12h18"/><path d="M7 8l5-5 5 5H7ZM7 16l5 5 5-5H7Z"/>',
    };
    const icon = (name, size = 16) => {
        const s = document.createElementNS('http://www.w3.org/2000/svg', 'svg');
        s.setAttribute('viewBox', '0 0 24 24');
        s.setAttribute('width', size);
        s.setAttribute('height', size);
        s.setAttribute('fill', 'none');
        s.setAttribute('stroke', 'currentColor');
        s.setAttribute('stroke-width', '2');
        s.setAttribute('stroke-linecap', 'round');
        s.setAttribute('stroke-linejoin', 'round');
        s.innerHTML = ICONS[name] || '';
        return s;
    };

    const els = {
        stage: $('[data-stage]'), render: $('[data-render]'), overlay: $('[data-overlay]'), guides: $('[data-guides]'),
        wrap: $('[data-wrap]'), props: $('[data-props]'), layers: $('[data-layers]'), add: $('[data-tab-panel="add"]'),
        name: $('[data-name]'), status: $('[data-status]'), family: $('[data-family]'), publish: $('[data-publish]'),
        save: $('[data-save]'), saveLabel: $('[data-save-label]'), undo: $('[data-undo]'), redo: $('[data-redo]'),
        zoomLabel: $('[data-zoom="fit"]'), cursor: $('[data-cursor]'), size: $('[data-canvas-size]'),
        renderState: $('[data-render-state]'), toast: $('[data-toast]'), context: $('[data-context]'),
        picker: $('[data-picker]'), userView: $('[data-user-view]'),
    };

    function toast(message, type = 'info') {
        els.toast.textContent = message;
        els.toast.dataset.type = type;
        els.toast.hidden = false;
        clearTimeout(toast.timer);
        toast.timer = setTimeout(() => { els.toast.hidden = true; }, 3200);
    }

    async function api(url, options = {}) {
        const response = await fetch(url, {
            credentials: 'same-origin',
            ...options,
            headers: { 'X-CSRF-TOKEN': csrf, Accept: 'application/json', ...(options.headers || {}) },
        });
        if (response.status === 419 || response.status === 401) {
            toast('Your session expired. Reload the page (your last save is kept).', 'error');
            throw new Error('session');
        }
        if (!response.ok) {
            let message = `Request failed (${response.status})`;
            try { const data = await response.json(); message = data.message || Object.values(data.errors || {})[0]?.[0] || message; } catch (e) { /* not JSON */ }
            toast(message, 'error');
            throw new Error(message);
        }
        return response;
    }

    /* 2. State & history ---------------------------------------------------- */
    const T = cfg.template;
    const state = {
        name: T.name, description: T.description || '', category_id: T.category_id,
        width: T.width, height: T.height, background: T.background,
        fields: clone(T.fields || []), // inputs users fill in: {{key}} in texts, bound photo slots
        layers: clone(T.layers || []),
    };
    let status = T.status;
    let selected = [];
    let zoom = 1;
    let dirty = false;
    const history = { stack: [], index: -1 };

    const PICTURE = { fit: 'cover', focusX: 50, focusY: 50, radius: 0, mask: 'none', flipX: false, flipY: false, grayscale: false, brightness: 0, contrast: 0, blur: 0, tint: '' };
    const DEFAULTS = {
        text: { text: 'Your text', font: 'sans-bold', size: 64, color: '#111111', align: 'center', valign: 'middle', lineHeight: 1.2, letterSpacing: 0, uppercase: false, wrap: false, fit: 'none', strokeColor: '', strokeWidth: 0, shadowColor: '', shadowX: 0, shadowY: 0, shadowBlur: 0, bgColor: '', bgPadding: 0, bgRadius: 0, thicken: 0, slant: 0 },
        path: { points: [], stroke: '#111111', strokeWidth: 6, fill: '', closed: false, smooth: true },
        shape: { shape: 'rect', fill: '#7c3aed', fill2: '', gradient: 'none', radius: 0, stroke: '', strokeWidth: 0 },
        image: { asset: '', bind: '', ...PICTURE, fit: 'contain' },
        photo: { bind: '', ...PICTURE },
        video: { asset: '', poster: '', frameTime: 0, ...PICTURE },
    };
    const COMMON = { rotation: 0, opacity: 100, visible: true, locked: false, group: '' };

    const byId = (id) => state.layers.find((l) => l.id === id);
    const selLayers = () => selected.map(byId).filter(Boolean);
    const primary = () => (selected.length === 1 ? byId(selected[0]) : null);
    const s = () => state.width / 1080; // scale for presets made on a 1080px wide canvas

    function makeLayer(type, props = {}) {
        return { id: uid(), type, name: props.name || type[0].toUpperCase() + type.slice(1), ...COMMON, ...clone(DEFAULTS[type]), ...props };
    }

    const snapshot = () => JSON.stringify({ width: state.width, height: state.height, background: state.background, fields: state.fields, layers: state.layers });

    function commit() {
        const snap = snapshot();
        if (history.stack[history.index] === snap) return;
        history.stack = history.stack.slice(0, history.index + 1);
        history.stack.push(snap);
        if (history.stack.length > 150) history.stack.shift();
        history.index = history.stack.length - 1;
        setDirty(true);
        updateUndo();
    }

    function restore(index) {
        history.index = index;
        Object.assign(state, JSON.parse(history.stack[index]));
        selected = selected.filter((id) => byId(id));
        setDirty(true);
        refresh();
        renderInputs();
        updateUndo();
    }
    const undo = () => { if (history.index > 0) restore(history.index - 1); };
    const redo = () => { if (history.index < history.stack.length - 1) restore(history.index + 1); };

    function updateUndo() {
        els.undo.disabled = history.index <= 0;
        els.redo.disabled = history.index >= history.stack.length - 1;
    }

    function setDirty(value) {
        dirty = value;
        els.save.classList.toggle('is-dirty', dirty);
        els.saveLabel.textContent = dirty ? 'Save' : 'Saved';
    }

    /** Full refresh after a structural change */
    function refresh() {
        layoutStage();
        renderLayers();
        renderProps();
        requestRender();
    }

    /* 3. Server preview ----------------------------------------------------- */
    let renderTimer = null;
    let renderAbort = null;
    let renderUrl = null;
    let renderSeq = 0;

    const design = () => ({ width: state.width, height: state.height, background: state.background, fields: state.fields, layers: state.layers });

    function requestRender(delay = 70) {
        clearTimeout(renderTimer);
        renderTimer = setTimeout(doRender, delay);
    }

    async function doRender() {
        renderAbort?.abort();
        renderAbort = new AbortController();
        const seq = ++renderSeq;
        const scale = Math.min(1, Math.ceil(zoom * (window.devicePixelRatio || 1) * 4) / 4);
        const started = performance.now();
        els.renderState.textContent = 'Rendering…';
        els.stage.classList.add('is-rendering');

        try {
            const response = await api(cfg.urls.preview, {
                method: 'POST',
                headers: { 'Content-Type': 'application/json', Accept: 'image/png' },
                body: JSON.stringify({ design: design(), scale }),
                signal: renderAbort.signal,
            });
            const blob = await response.blob();
            if (seq !== renderSeq) return;
            const url = URL.createObjectURL(blob);
            const old = renderUrl;
            renderUrl = url;
            els.render.src = url;
            els.render.onload = () => { if (old) URL.revokeObjectURL(old); };
            els.renderState.textContent = `Rendered in ${Math.round(performance.now() - started)} ms`;
        } catch (e) {
            if (e.name !== 'AbortError') els.renderState.textContent = 'Preview failed';
        } finally {
            if (seq === renderSeq) els.stage.classList.remove('is-rendering');
        }
    }

    /* 4. Stage & boxes ------------------------------------------------------ */
    const HANDLES = ['nw', 'n', 'ne', 'e', 'se', 's', 'sw', 'w'];

    function layoutStage() {
        els.stage.style.width = `${state.width * zoom}px`;
        els.stage.style.height = `${state.height * zoom}px`;
        els.stage.style.backgroundColor = state.background.length === 9 ? 'transparent' : state.background;
        els.zoomLabel.textContent = `${Math.round(zoom * 100)}%`;
        els.size.textContent = `${state.width} × ${state.height} px`;
        drawBoxes();
    }

    function drawBoxes() {
        const boxes = [];
        for (const layer of state.layers) {
            if (layer.visible === false) continue;
            const isSel = selected.includes(layer.id);
            const box = h('div', {
                class: `ed-box${isSel ? ' is-selected' : ''}${layer.locked ? ' is-locked' : ''}${usesInput(layer) ? ' is-field' : ''}`,
                dataset: { id: layer.id },
            });
            if (isSel && selected.length === 1 && !layer.locked) {
                HANDLES.forEach((dir) => box.append(h('span', { class: `ed-handle h-${dir}`, dataset: { handle: dir } })));
                box.append(h('span', { class: 'ed-box-tag' }, `${layer.name} · ${layer.w}×${layer.h}`));
            }
            positionBox(box, layer);
            boxes.push(box);
        }
        // Several layers (or a group) selected: one outline around all of them
        if (selected.length > 1) {
            const b = bbox(selLayers());
            const label = isGroup(selected) ? 'Group' : `${selected.length} layers`;
            const outline = h('div', { class: 'ed-selbox' }, h('span', { class: 'ed-box-tag' }, `${label} · ${b.w}×${b.h}`));
            Object.assign(outline.style, { left: `${b.x * zoom}px`, top: `${b.y * zoom}px`, width: `${b.w * zoom}px`, height: `${b.h * zoom}px` });
            boxes.push(outline);
        }
        els.overlay.replaceChildren(...boxes);
    }

    /** Text that contains {{inputs}}, or a picture filled by the user */
    const usesInput = (l) => (l.type === 'text' && /\{\{\s*[a-z]/.test(l.text || '')) || l.type === 'photo' || (l.type === 'image' && !!l.bind);

    /* Groups: layers sharing a group id move and select together */
    const groupIds = (id) => {
        const g = byId(id)?.group;
        return g ? state.layers.filter((l) => l.group === g && l.visible !== false && !l.locked).map((l) => l.id) : [id];
    };
    const isGroup = (ids) => {
        const g = byId(ids[0])?.group;
        return !!g && ids.every((id) => byId(id)?.group === g) && state.layers.filter((l) => l.group === g).length === ids.length;
    };

    function positionBox(box, layer) {
        box.style.left = `${layer.x * zoom}px`;
        box.style.top = `${layer.y * zoom}px`;
        box.style.width = `${Math.max(1, layer.w * zoom)}px`;
        box.style.height = `${Math.max(1, layer.h * zoom)}px`;
        box.style.transform = layer.rotation ? `rotate(${layer.rotation}deg)` : '';
        const tag = box.querySelector('.ed-box-tag');
        if (tag) tag.textContent = `${layer.name} · ${layer.w}×${layer.h}`;
    }

    function updateBoxes(layers) {
        for (const layer of layers) {
            const box = els.overlay.querySelector(`[data-id="${layer.id}"]`);
            if (box) positionBox(box, layer);
        }
    }

    function showGuides(lines) {
        els.guides.replaceChildren(...lines.map(([axis, pos]) => {
            const g = h('div', { class: `ed-guide ed-guide-${axis}` });
            if (axis === 'v') g.style.left = `${pos * zoom}px`; else g.style.top = `${pos * zoom}px`;
            return g;
        }));
    }

    function select(ids, { add = false } = {}) {
        if (add) {
            for (const id of ids) {
                selected = selected.includes(id) ? selected.filter((x) => x !== id) : [...selected, id];
            }
        } else {
            selected = [...ids];
        }
        drawBoxes();
        renderLayers();
        renderProps();
    }

    /* 5. Mouse: move, resize, select --------------------------------------- */
    let drag = null;

    const stagePoint = (e) => {
        const r = els.stage.getBoundingClientRect();
        return { x: (e.clientX - r.left) / zoom, y: (e.clientY - r.top) / zoom };
    };

    els.overlay.addEventListener('pointerdown', (e) => {
        if (e.button !== 0) return;
        hideContext();
        const handle = e.target.closest('[data-handle]');
        const box = e.target.closest('.ed-box');
        const p = stagePoint(e);

        if (handle) {
            const layer = primary();
            drag = { type: 'resize', dir: handle.dataset.handle, start: p, origin: { x: layer.x, y: layer.y, w: layer.w, h: layer.h }, layer, moved: false };
        } else if (box && !box.classList.contains('is-locked')) {
            const id = box.dataset.id;
            const single = e.ctrlKey || e.metaKey; // Ctrl+click picks one layer inside a group
            const ids = single ? [id] : groupIds(id);
            if (e.shiftKey) {
                select(ids, { add: true });
            } else if (!selected.includes(id) || (single && selected.length > 1)) {
                select(ids);
            }
            const layers = selLayers().filter((l) => !l.locked);
            drag = { type: 'move', start: p, layers, origins: layers.map((l) => ({ x: l.x, y: l.y })), moved: false, clicked: id, shift: e.shiftKey, single };
            const bb = bbox(layers);
            drag.bbox = bb;
        } else {
            if (!e.shiftKey) select([]);
            drag = { type: 'marquee', start: p, el: h('div', { class: 'ed-marquee' }) };
            els.overlay.append(drag.el);
        }
        els.overlay.setPointerCapture(e.pointerId);
        e.preventDefault();
    });

    els.overlay.addEventListener('pointermove', (e) => {
        const p = stagePoint(e);
        els.cursor.textContent = `x ${Math.round(p.x)}  y ${Math.round(p.y)}`;
        if (!drag) return;
        const dx = p.x - drag.start.x;
        const dy = p.y - drag.start.y;
        if (!drag.moved && Math.hypot(dx * zoom, dy * zoom) < 3) return;
        drag.moved = true;

        if (drag.type === 'move') {
            let mx = Math.round(dx);
            let my = Math.round(dy);
            const guides = [];
            if (!e.altKey) {
                const snapped = snapMove(drag.bbox, mx, my, drag.layers);
                mx = snapped.dx; my = snapped.dy; guides.push(...snapped.guides);
            }
            drag.layers.forEach((l, i) => { l.x = drag.origins[i].x + mx; l.y = drag.origins[i].y + my; });
            updateBoxes(drag.layers);
            showGuides(guides);
            syncProps();
        } else if (drag.type === 'resize') {
            resizeTo(drag, dx, dy, e.shiftKey, e.altKey);
            updateBoxes([drag.layer]);
            syncProps();
        } else if (drag.type === 'marquee') {
            const x = Math.min(p.x, drag.start.x), y = Math.min(p.y, drag.start.y);
            const w = Math.abs(dx), hh = Math.abs(dy);
            Object.assign(drag.el.style, { left: `${x * zoom}px`, top: `${y * zoom}px`, width: `${w * zoom}px`, height: `${hh * zoom}px` });
            drag.rect = { x, y, w, h: hh };
        }
    });

    const endDrag = () => {
        if (!drag) return;
        const d = drag;
        drag = null;
        showGuides([]);
        if (d.type === 'marquee') {
            d.el.remove();
            if (d.rect) {
                const r = d.rect;
                const hits = state.layers.filter((l) => l.visible !== false && !l.locked && l.x < r.x + r.w && l.x + l.w > r.x && l.y < r.y + r.h && l.y + l.h > r.y).map((l) => l.id);
                select(hits, { add: false });
            }
            return;
        }
        if (d.moved) {
            drawBoxes();
            commit();
            requestRender(0);
            renderLayers();
        } else if (d.type === 'move' && !d.shift && selected.length > 1) {
            // A plain click inside a multi-selection picks that layer (or its whole group)
            const ids = d.single ? [d.clicked] : groupIds(d.clicked);
            if (ids.length !== selected.length || !ids.every((id) => selected.includes(id))) select(ids);
        }
    };
    els.overlay.addEventListener('pointerup', endDrag);
    els.overlay.addEventListener('pointercancel', endDrag);
    els.overlay.addEventListener('pointerleave', () => { if (!drag) els.cursor.textContent = '—'; });

    els.overlay.addEventListener('dblclick', (e) => {
        const box = e.target.closest('.ed-box');
        const layer = box && byId(box.dataset.id);
        if (layer?.type === 'text') {
            select([layer.id]);
            const area = $('[data-key="text"]', els.props);
            area?.focus();
            area?.select();
        } else if (layer && (layer.type === 'image' || layer.type === 'video')) {
            pickAsset(layer.type === 'video' ? 'video' : 'image', (asset) => { layer.asset = asset; if (layer.type === 'video') layer.poster = ''; commit(); refresh(); });
        }
    });

    els.overlay.addEventListener('contextmenu', (e) => {
        const box = e.target.closest('.ed-box');
        if (!box) return;
        e.preventDefault();
        if (!selected.includes(box.dataset.id)) select(groupIds(box.dataset.id));
        showContext(e.clientX, e.clientY);
    });

    function bbox(layers) {
        if (!layers.length) return { x: 0, y: 0, w: 0, h: 0 };
        const x1 = Math.min(...layers.map((l) => l.x)), y1 = Math.min(...layers.map((l) => l.y));
        const x2 = Math.max(...layers.map((l) => l.x + l.w)), y2 = Math.max(...layers.map((l) => l.y + l.h));
        return { x: x1, y: y1, w: x2 - x1, h: y2 - y1 };
    }

    /** Snap the moving box's edges/centre to the canvas and to other layers. */
    function snapTargets(exclude) {
        const xs = [0, state.width / 2, state.width], ys = [0, state.height / 2, state.height];
        for (const l of state.layers) {
            if (exclude.includes(l) || l.visible === false) continue;
            xs.push(l.x, l.x + l.w / 2, l.x + l.w);
            ys.push(l.y, l.y + l.h / 2, l.y + l.h);
        }
        return { xs, ys };
    }

    function snapMove(bb, dx, dy, moving) {
        const t = snapTargets(moving);
        const limit = 6 / zoom;
        const guides = [];
        const best = (points, targets) => {
            let hit = null;
            for (const p of points) for (const tg of targets) {
                const d = tg - p;
                if (Math.abs(d) <= limit && (!hit || Math.abs(d) < Math.abs(hit.d))) hit = { d, at: tg };
            }
            return hit;
        };
        const hx = best([bb.x + dx, bb.x + dx + bb.w / 2, bb.x + dx + bb.w], t.xs);
        const hy = best([bb.y + dy, bb.y + dy + bb.h / 2, bb.y + dy + bb.h], t.ys);
        if (hx) { dx += Math.round(hx.d); guides.push(['v', hx.at]); }
        if (hy) { dy += Math.round(hy.d); guides.push(['h', hy.at]); }
        return { dx, dy, guides };
    }

    function resizeTo(d, dx, dy, shift, alt) {
        const o = d.origin, l = d.layer, dir = d.dir;
        let x = o.x, y = o.y, w = o.w, hh = o.h;
        if (dir.includes('e')) w = o.w + dx;
        if (dir.includes('s')) hh = o.h + dy;
        if (dir.includes('w')) { w = o.w - dx; x = o.x + dx; }
        if (dir.includes('n')) { hh = o.h - dy; y = o.y + dy; }

        const corner = dir.length === 2;
        const keepRatio = corner && (['image', 'photo', 'video'].includes(l.type) ? !shift : shift);
        if (keepRatio && o.h > 0) {
            const ratio = o.w / o.h;
            if (Math.abs(w / o.w) > Math.abs(hh / o.h)) hh = w / ratio; else w = hh * ratio;
            if (dir.includes('w')) x = o.x + o.w - w;
            if (dir.includes('n')) y = o.y + o.h - hh;
        }

        // Snap moving edges
        const guides = [];
        if (!alt && !keepRatio) {
            const t = snapTargets([l]);
            const limit = 6 / zoom;
            const snap1 = (val, targets, axis) => {
                for (const tg of targets) if (Math.abs(tg - val) <= limit) { guides.push([axis, tg]); return tg; }
                return val;
            };
            if (dir.includes('e')) w = snap1(x + w, t.xs, 'v') - x;
            if (dir.includes('w')) { const nx = snap1(x, t.xs, 'v'); w += x - nx; x = nx; }
            if (dir.includes('s')) hh = snap1(y + hh, t.ys, 'h') - y;
            if (dir.includes('n')) { const ny = snap1(y, t.ys, 'h'); hh += y - ny; y = ny; }
        }
        showGuides(guides);

        l.x = Math.round(x); l.y = Math.round(y);
        l.w = Math.max(1, Math.round(w)); l.h = Math.max(1, Math.round(hh));
    }

    /* Context menu */
    function showContext(x, y) {
        const items = [
            ['Duplicate', 'Ctrl+D', duplicate], ['Copy', 'Ctrl+C', copy], ['Paste', 'Ctrl+V', paste],
            ['Bring to front', 'Ctrl+Shift+]', () => arrange('front')], ['Bring forward', 'Ctrl+]', () => arrange('up')],
            ['Send backward', 'Ctrl+[', () => arrange('down')], ['Send to back', 'Ctrl+Shift+[', () => arrange('back')],
            selected.length > 1 && !isGroup(selected) ? ['Group', 'Ctrl+G', group] : null,
            selLayers().some((l) => l.group) ? ['Ungroup', 'Ctrl+Shift+G', ungroup] : null,
            ['Lock / unlock', '', toggleLock], ['Delete', 'Del', remove],
        ].filter(Boolean);
        els.context.replaceChildren(...items.map(([label, key, fn]) => h('button', { type: 'button', onclick: () => { hideContext(); fn(); } }, label, h('kbd', {}, key))));
        els.context.hidden = false;
        const r = els.context.getBoundingClientRect();
        els.context.style.left = `${Math.min(x, innerWidth - r.width - 8)}px`;
        els.context.style.top = `${Math.min(y, innerHeight - r.height - 8)}px`;
    }
    const hideContext = () => { els.context.hidden = true; };
    document.addEventListener('pointerdown', (e) => { if (!els.context.contains(e.target)) hideContext(); });

    /* 6. Keyboard ------------------------------------------------------------ */
    const typing = (e) => e.target instanceof Element && !!e.target.closest('input, textarea, select, [contenteditable]');
    let nudgeTimer = null;

    document.addEventListener('keydown', (e) => {
        const mod = e.ctrlKey || e.metaKey;
        const key = e.key.toLowerCase();

        if (mod && key === 's') { e.preventDefault(); save(); return; }
        if (typing(e)) return;
        if (document.querySelector('dialog[open]')) return;
        if (tool) {
            if (key === 'escape') { e.preventDefault(); if (tool.kind === 'pen' && tool.points.length) { clearLive(); } else { setTool(null); } return; }
            if (key === 'enter' && tool.kind === 'pen') { e.preventDefault(); finishPen(false); return; }
        }

        if (mod && key === 'z' && !e.shiftKey) { e.preventDefault(); undo(); }
        else if (mod && (key === 'y' || (key === 'z' && e.shiftKey))) { e.preventDefault(); redo(); }
        else if (mod && key === 'd') { e.preventDefault(); duplicate(); }
        else if (mod && key === 'g') { e.preventDefault(); if (e.shiftKey) ungroup(); else group(); }
        else if (mod && key === 'c') { copy(); }
        else if (mod && key === 'a') { e.preventDefault(); select(state.layers.filter((l) => !l.locked && l.visible !== false).map((l) => l.id)); }
        else if (mod && e.key === ']') { e.preventDefault(); arrange(e.shiftKey ? 'front' : 'up'); }
        else if (mod && e.key === '[') { e.preventDefault(); arrange(e.shiftKey ? 'back' : 'down'); }
        else if (key === 'delete' || key === 'backspace') { if (selected.length) { e.preventDefault(); remove(); } }
        else if (key === 'escape') { select([]); hideContext(); }
        else if (['arrowleft', 'arrowright', 'arrowup', 'arrowdown'].includes(key) && selected.length) {
            e.preventDefault();
            const step = e.shiftKey ? 10 : 1;
            const ddx = key === 'arrowleft' ? -step : key === 'arrowright' ? step : 0;
            const ddy = key === 'arrowup' ? -step : key === 'arrowdown' ? step : 0;
            const layers = selLayers().filter((l) => !l.locked);
            layers.forEach((l) => { l.x += ddx; l.y += ddy; });
            updateBoxes(layers);
            syncProps();
            clearTimeout(nudgeTimer);
            nudgeTimer = setTimeout(() => { commit(); requestRender(0); renderLayers(); }, 250);
        }
        else if (!mod && (e.key === '+' || e.key === '=')) setZoom(zoom * 1.25);
        else if (!mod && e.key === '-') setZoom(zoom / 1.25);
        else if (!mod && e.key === '0') fitZoom();
        else if (!mod && e.key === '1') setZoom(1);
    });

    // Paste: images from the clipboard upload and get added; otherwise paste copied layers
    document.addEventListener('paste', (e) => {
        if (typing(e)) return;
        const files = Array.from(e.clipboardData?.files || []).filter((f) => f.type.startsWith('image/'));
        if (files.length) { e.preventDefault(); uploadAndAdd(files); return; }
        paste();
    });

    function copy() {
        if (!selected.length) return;
        localStorage.setItem('ds-editor-clipboard', JSON.stringify(selLayers()));
        toast(`${selected.length} layer(s) copied`);
    }

    /** Copies get new ids; copied groups become new groups (so they don't join the originals) */
    function copiesOf(layers, offset) {
        const groups = {};
        return layers.map((l) => ({
            ...clone(l),
            id: uid(),
            group: l.group ? (groups[l.group] ||= newGroupId()) : '',
            x: l.x + offset,
            y: l.y + offset,
        }));
    }
    const newGroupId = () => 'G' + Math.random().toString(36).slice(2, 9);

    function paste() {
        let layers;
        try { layers = JSON.parse(localStorage.getItem('ds-editor-clipboard') || '[]'); } catch (err) { layers = []; }
        if (!Array.isArray(layers) || !layers.length) return;
        const added = copiesOf(layers, 20);
        addLayers(added);
        localStorage.setItem('ds-editor-clipboard', JSON.stringify(added));
    }

    function duplicate() {
        if (!selected.length) return;
        addLayers(copiesOf(selLayers(), 20));
    }

    function group() {
        if (selected.length < 2) return;
        const id = newGroupId();
        selLayers().forEach((l) => { l.group = id; });
        commit();
        refresh();
        toast('Grouped — click selects the group, Ctrl+click picks one layer');
    }

    function ungroup() {
        const layers = selLayers().filter((l) => l.group);
        if (!layers.length) return;
        layers.forEach((l) => { l.group = ''; });
        commit();
        refresh();
    }

    function remove() {
        if (!selected.length) return;
        state.layers = state.layers.filter((l) => !selected.includes(l.id));
        selected = [];
        commit();
        refresh();
    }

    function toggleLock() {
        const layers = selLayers();
        const lock = !layers.every((l) => l.locked);
        layers.forEach((l) => { l.locked = lock; });
        commit();
        refresh();
    }

    /* Z-index: the layer list order IS the stacking order. Index 0 is drawn first
       (bottom), the last one is on top. "Z-index" in the panel = position + 1. */
    function arrange(where) {
        if (!selected.length) return;
        const isSel = (l) => selected.includes(l.id);
        const list = [...state.layers];
        if (where === 'front') state.layers = [...list.filter((l) => !isSel(l)), ...list.filter(isSel)];
        else if (where === 'back') state.layers = [...list.filter(isSel), ...list.filter((l) => !isSel(l))];
        else if (where === 'up') {
            for (let i = list.length - 2; i >= 0; i--) {
                if (isSel(list[i]) && !isSel(list[i + 1])) [list[i], list[i + 1]] = [list[i + 1], list[i]];
            }
            state.layers = list;
        } else if (where === 'down') {
            for (let i = 1; i < list.length; i++) {
                if (isSel(list[i]) && !isSel(list[i - 1])) [list[i], list[i - 1]] = [list[i - 1], list[i]];
            }
            state.layers = list;
        }
        commit();
        refresh();
    }

    /** Put one layer at an exact z-index (1 = bottom, N = top) */
    function setZ(layer, z) {
        const index = clamp(Math.round(z), 1, state.layers.length) - 1;
        state.layers = state.layers.filter((l) => l !== layer);
        state.layers.splice(index, 0, layer);
        commit();
        refresh();
    }

    function zControls(layer) {
        const total = state.layers.length;
        const z = state.layers.indexOf(layer) + 1;
        const input = h('input', { type: 'number', class: 'ed-input', min: 1, max: total, step: 1, value: z, title: '1 = bottom, higher numbers sit on top' });
        input.addEventListener('change', () => setZ(layer, parseInt(input.value, 10) || 1));
        const btn = (ic, title, where, disabled) => h('button', { type: 'button', title, disabled, onclick: () => arrange(where) }, icon(ic));
        return h('div', { class: 'ed-field ed-wide' },
            h('span', {}, `Z-index (stack order) — ${z} of ${total}`),
            h('div', { class: 'ed-z' },
                h('label', { class: 'ed-field ed-num' }, h('span', { class: 'ed-num-label' }, 'Z'), input),
                btn('toBack', 'Send to back (Ctrl+Shift+[)', 'back', z === 1),
                btn('down', 'Send backward (Ctrl+[)', 'down', z === 1),
                btn('up', 'Bring forward (Ctrl+])', 'up', z === total),
                btn('toFront', 'Bring to front (Ctrl+Shift+])', 'front', z === total)));
    }

    /** New items that land on top of existing ones (not backgrounds) move down until there is room. */
    function avoidStacking(layers) {
        const big = (o) => o.w * o.h > state.width * state.height * 0.4;
        const others = state.layers.filter((o) => o.visible !== false && !big(o));
        if (!others.length || layers.some(big) || layers.length > 3) return; // full-width parts keep their own place
        const step = Math.max(8, Math.round(24 * s()));
        const hits = () => {
            const b = bbox(layers);
            return others.some((o) => o.x < b.x + b.w && o.x + o.w > b.x && o.y < b.y + b.h && o.y + o.h > b.y);
        };
        for (let i = 0; i < 120 && hits(); i++) {
            if (bbox(layers).y + bbox(layers).h + step > state.height) return;
            layers.forEach((l) => { l.y += step; });
        }
    }

    function addLayers(layers, { selectThem = true, place = false, grouped = false } = {}) {
        if (place) avoidStacking(layers);
        if (grouped && layers.length > 1) {
            const id = newGroupId();
            layers.forEach((l) => { l.group = id; });
        }
        state.layers.push(...layers);
        if (selectThem) selected = layers.map((l) => l.id);
        commit();
        refresh();
        if (window.matchMedia('(max-width: 1023px)').matches) showMobile('canvas');
    }

    /* 7. Properties panel ----------------------------------------------------- */
    const get = (obj, path) => path.split('.').reduce((o, k) => (o ? o[k] : undefined), obj);
    const set = (obj, path, value) => {
        const keys = path.split('.');
        let o = obj;
        keys.slice(0, -1).forEach((k) => { o[k] = o[k] || {}; o = o[k]; });
        o[keys[keys.length - 1]] = value;
    };

    /** Apply a property to the selected layers (or to the canvas when key starts with "canvas.") */
    function apply(key, value, { final = false } = {}) {
        if (key === 'canvas.preset') return; // handled by its own listener
        if (key === 'canvas.name') els.name.value = value;
        if (key.startsWith('canvas.')) {
            state[key.slice(7)] = value;
            if (key === 'canvas.width' || key === 'canvas.height' || key === 'canvas.background') layoutStage();
        } else {
            for (const l of selLayers()) set(l, key, value);
            if (['x', 'y', 'w', 'h', 'rotation', 'name'].includes(key)) updateBoxes(selLayers());
            if (key === 'name') renderLayers();
        }
        if (['canvas.name', 'canvas.description', 'canvas.category_id'].includes(key)) {
            setDirty(true);
            return;
        }
        requestRender(final ? 0 : 150);
        if (final) {
            commit();
            if (['bind', 'mask', 'shape', 'gradient', 'visible', 'locked', 'fit'].includes(key)) { renderProps(); drawBoxes(); renderLayers(); }
            if (key === 'text') { drawBoxes(); renderLayers(); renderInputs(); }
        }
    }

    function valueOf(key) {
        if (key.startsWith('canvas.')) return state[key.slice(7)];
        const l = primary();
        return l ? get(l, key) : undefined;
    }

    /** Update visible inputs after the layer changed elsewhere (dragging, nudging) */
    function syncProps() {
        $$('[data-key]', els.props).forEach((input) => {
            if (document.activeElement === input) return;
            const v = valueOf(input.dataset.key);
            if (v === undefined) return;
            if (input.type === 'checkbox') input.checked = JSON.stringify(v) === input.dataset.on;
            else if (input.dataset.colorPart) return;
            else input.value = v;
        });
    }

    const section = (title, ...rows) => h('section', { class: 'ed-section' }, h('h4', {}, title), ...rows);
    const row = (...items) => h('div', { class: 'ed-row' }, ...items);

    function num(label, key, { min = -99999, max = 99999, step = 1, suffix = '' } = {}) {
        const input = h('input', { type: 'number', class: 'ed-input', step, min, max, value: valueOf(key) ?? 0, dataset: { key } });
        const read = () => clamp(parseFloat(input.value) || 0, min, max);
        input.addEventListener('input', () => apply(key, read()));
        input.addEventListener('change', () => { input.value = read(); apply(key, read(), { final: true }); });

        // Drag the label left/right to change the number
        const lab = h('span', { class: 'ed-num-label', title: 'Drag to change' }, label);
        lab.addEventListener('pointerdown', (e) => {
            const startX = e.clientX, startV = read();
            lab.setPointerCapture(e.pointerId);
            const move = (ev) => {
                const factor = ev.shiftKey ? 10 : 1;
                input.value = Math.round(clamp(startV + Math.round((ev.clientX - startX) / 2) * step * factor, min, max) * 100) / 100;
                apply(key, read());
            };
            const up = () => { lab.removeEventListener('pointermove', move); apply(key, read(), { final: true }); };
            lab.addEventListener('pointermove', move);
            lab.addEventListener('pointerup', up, { once: true });
        });
        return h('label', { class: 'ed-field ed-num' }, lab, input, suffix ? h('small', {}, suffix) : null);
    }

    function text(label, key, { area = false, max = 2000, placeholder = '' } = {}) {
        const input = h(area ? 'textarea' : 'input', { class: 'ed-input', maxlength: max, placeholder, dataset: { key }, rows: area ? 3 : null });
        input.value = valueOf(key) ?? '';
        input.addEventListener('input', () => apply(key, input.value));
        input.addEventListener('change', () => apply(key, input.value, { final: true }));
        return h('label', { class: 'ed-field ed-wide' }, h('span', {}, label), input);
    }

    function choose(label, key, options) {
        const select = h('select', { class: 'ed-input', dataset: { key } }, ...options.map(([v, t]) => h('option', { value: v }, t)));
        select.value = valueOf(key) ?? options[0][0];
        select.addEventListener('change', () => {
            const v = key === 'canvas.category_id' ? (select.value ? parseInt(select.value, 10) : null) : select.value;
            apply(key, v, { final: true });
        });
        return h('label', { class: 'ed-field ed-wide' }, h('span', {}, label), select);
    }

    function segment(label, key, options) {
        const wrap = h('div', { class: 'ed-seg', role: 'group', 'aria-label': label });
        const paint = () => $$('button', wrap).forEach((b) => b.classList.toggle('is-on', String(valueOf(key)) === b.dataset.v));
        options.forEach(([v, title, ic]) => wrap.append(h('button', { type: 'button', title, dataset: { v: String(v) }, onclick: () => { apply(key, v, { final: true }); paint(); } }, ic ? icon(ic) : title)));
        paint();
        return h('div', { class: 'ed-field ed-wide' }, h('span', {}, label), wrap);
    }

    /** Checkbox; `on`/`off` let a toggle store other values (e.g. fit: 'shrink' / 'none'). */
    function toggle(label, key, { on = true, off = false } = {}) {
        const input = h('input', { type: 'checkbox', dataset: { key, on: JSON.stringify(on) } });
        input.checked = valueOf(key) === on;
        input.addEventListener('change', () => apply(key, input.checked ? on : off, { final: true }));
        return h('label', { class: 'ed-toggle' }, input, h('span', { class: 'ed-toggle-track' }), label);
    }

    /** Colour with opacity; optional colours can be switched off ("none"). */
    function color(label, key, { optional = false } = {}) {
        const v = valueOf(key) || '';
        const hex = v ? v.slice(0, 7) : '#000000';
        const alpha = v.length === 9 ? Math.round(parseInt(v.slice(7), 16) / 2.55) : 100;
        const picker = h('input', { type: 'color', class: 'ed-swatch', value: hex.length === 7 ? hex : '#000000', dataset: { colorPart: '1' } });
        const code = h('input', { class: 'ed-input ed-hex', value: v ? hex : '', placeholder: 'none', maxlength: 9, dataset: { colorPart: '1' } });
        const op = h('input', { type: 'number', class: 'ed-input ed-alpha', min: 0, max: 100, value: alpha, title: 'Opacity %', dataset: { colorPart: '1' } });
        const wrap = h('div', { class: `ed-color${!v ? ' is-none' : ''}` });

        const value = () => {
            const a = clamp(parseInt(op.value, 10) || 0, 0, 100);
            const base = picker.value.toLowerCase();
            return a >= 100 ? base : base + Math.round(a * 2.55).toString(16).padStart(2, '0');
        };
        const push = (final) => { wrap.classList.remove('is-none'); code.value = picker.value; apply(key, value(), { final }); };
        picker.addEventListener('input', () => push(false));
        picker.addEventListener('change', () => push(true));
        op.addEventListener('change', () => push(true));
        code.addEventListener('change', () => {
            const c = code.value.trim().toLowerCase();
            if (c === '' && optional) { wrap.classList.add('is-none'); apply(key, '', { final: true }); return; }
            const m = c.match(/^#?([0-9a-f]{6})([0-9a-f]{2})?$/);
            if (!m) { code.value = picker.value; return; }
            picker.value = '#' + m[1];
            if (m[2]) op.value = Math.round(parseInt(m[2], 16) / 2.55);
            push(true);
        });
        const drop = h('button', { type: 'button', class: 'ed-clear ed-pipette', title: 'Pick a colour from anywhere on the screen or the design', onclick: async () => { const c = await pickColour(); if (c) setFrom(c.toLowerCase()); } }, icon('pipette', 14));
        wrap.append(picker, code, op, h('small', {}, '%'), drop);
        if (optional) wrap.append(h('button', { type: 'button', class: 'ed-clear', title: 'None', onclick: () => { wrap.classList.add('is-none'); code.value = ''; apply(key, '', { final: true }); } }, '×'));

        // Brand colours: shared by every template; click to use, + to save the current colour
        const swatches = h('div', { class: 'ed-palette' },
            ...palette.map((c) => {
                const b = h('button', { type: 'button', class: 'ed-palette-swatch', title: `${c} (right-click to remove)`, onclick: () => setFrom(c) });
                b.style.background = c;
                b.addEventListener('contextmenu', (e) => { e.preventDefault(); savePalette(palette.filter((x) => x !== c)); });
                return b;
            }),
            h('button', { type: 'button', class: 'ed-palette-add', title: 'Save this colour to brand colours', onclick: () => { if (code.value) savePalette([...palette, value()]); } }, '+'));
        const setFrom = (c) => {
            picker.value = c.slice(0, 7);
            op.value = c.length === 9 ? Math.round(parseInt(c.slice(7), 16) / 2.55) : 100;
            push(true);
        };
        return h('div', { class: 'ed-field ed-wide' }, h('span', {}, label), wrap, swatches);
    }

    /* Brand colour library (saved in site settings, used by all templates) */
    let palette = [...(cfg.palette || [])];
    async function savePalette(colors) {
        const response = await api(cfg.urls.palette, { method: 'POST', headers: { 'Content-Type': 'application/json' }, body: JSON.stringify({ colors: colors.slice(0, 40) }) });
        palette = await response.json();
        renderProps();
        toast('Brand colours updated', 'success');
    }

    /* Brand fonts (saved in site settings): listed first in every font menu, ★ adds or removes */
    let brandFonts = [...(cfg.brandFonts || [])];
    async function saveBrandFonts(keys) {
        const response = await api(cfg.urls.brandFonts, { method: 'POST', headers: { 'Content-Type': 'application/json' }, body: JSON.stringify({ fonts: keys.slice(0, 12) }) });
        brandFonts = await response.json();
        renderProps();
        toast('Brand fonts updated', 'success');
    }

    /* Colour picker: any pixel on the screen (Chrome, Edge), or a click on the design */
    async function pickColour() {
        if (window.EyeDropper) {
            try { return (await new window.EyeDropper().open()).sRGBHex; } catch { return null; }
        }
        toast('Click anywhere on the design to take its colour (Esc to stop)');
        return new Promise((resolve) => {
            const img = els.render;
            const done = (value) => {
                els.stage.classList.remove('is-picking');
                window.removeEventListener('keydown', esc, true);
                els.overlay.removeEventListener('pointerdown', grab, true);
                resolve(value);
            };
            const esc = (e) => { if (e.key === 'Escape') { e.stopPropagation(); done(null); } };
            const grab = (e) => {
                e.preventDefault(); e.stopImmediatePropagation();
                const r = img.getBoundingClientRect();
                const c = document.createElement('canvas');
                c.width = img.naturalWidth || 1; c.height = img.naturalHeight || 1;
                const ctx = c.getContext('2d', { willReadFrequently: true });
                ctx.drawImage(img, 0, 0);
                const x = clamp(Math.floor((e.clientX - r.left) / r.width * c.width), 0, c.width - 1);
                const y = clamp(Math.floor((e.clientY - r.top) / r.height * c.height), 0, c.height - 1);
                const [rr, gg, bb] = ctx.getImageData(x, y, 1, 1).data;
                done('#' + [rr, gg, bb].map((v) => v.toString(16).padStart(2, '0')).join(''));
            };
            els.stage.classList.add('is-picking');
            window.addEventListener('keydown', esc, true);
            els.overlay.addEventListener('pointerdown', grab, true);
        });
    }

    /* Fonts: a family, then its weight (thin … black) and italic. Free Google Fonts are added on demand. */
    const WEIGHT_NAMES = { 100: 'Thin', 200: 'ExtraLight', 300: 'Light', 400: 'Regular', 500: 'Medium', 600: 'SemiBold', 700: 'Bold', 800: 'ExtraBold', 900: 'Black' };
    const CATEGORY_NAMES = { sans: 'Sans serif', serif: 'Serif', display: 'Display', handwriting: 'Handwriting', mono: 'Monospace' };
    let googleList = null;
    let googleLoading = null;
    function loadGoogleFonts() {
        googleLoading ||= api(cfg.urls.googleFonts).then((r) => r.json()).then((d) => { googleList = d.families || []; return googleList; }).catch(() => { googleList = []; return googleList; });
        return googleLoading;
    }
    const googleFamily = (family) => (googleList || []).find((g) => g[0] === family);
    const isGoogle = (family) => cfg.fonts.some((f) => f.family === family && f.google);
    const fontInfo = (key) => cfg.fonts.find((f) => f.key === key) || { key, label: key, family: key, weight: 400, italic: false, google: false };

    async function addGoogleFont(family, weight, italic) {
        try {
            const response = await api(cfg.urls.addFont, { method: 'POST', headers: { 'Content-Type': 'application/json' }, body: JSON.stringify({ family, weight, italic }) });
            const font = await response.json();
            if (!cfg.fonts.some((f) => f.key === font.key)) cfg.fonts.push(font);
            return font;
        } catch { return null; }
    }

    /** Weights a family offers (on the site, and on Google for Google families) */
    function weightsOf(family, italic) {
        const set = new Set(cfg.fonts.filter((f) => f.family === family && f.italic === italic).map((f) => f.weight));
        const g = isGoogle(family) ? googleFamily(family) : null;
        if (g) (italic ? g[3] : g[2]).forEach((w) => set.add(w));
        if (!set.size) cfg.fonts.filter((f) => f.family === family).forEach((f) => set.add(f.weight));
        return [...set].sort((a, b) => a - b);
    }
    const hasItalic = (family) => cfg.fonts.some((f) => f.family === family && f.italic) || (isGoogle(family) && (googleFamily(family)?.[3] || []).length > 0);

    /** The font of a family at a weight / italic: on the site, else fetched from Google, else the nearest one */
    async function styleOf(family, weight, italic) {
        const own = cfg.fonts.filter((f) => f.family === family);
        const exact = own.find((f) => f.weight === weight && f.italic === italic);
        if (exact) return exact;
        if (isGoogle(family)) {
            await loadGoogleFonts();
            const g = googleFamily(family);
            if (g && (italic ? g[3] : g[2]).includes(weight)) {
                toast(`Adding ${family} ${WEIGHT_NAMES[weight] || weight}${italic ? ' Italic' : ''}…`);
                const added = await addGoogleFont(family, weight, italic);
                if (added) return added;
            }
        }
        const pool = own.length ? own : [fontInfo('sans')];
        return [...pool].sort((a, b) => ((a.italic !== italic) - (b.italic !== italic)) || (Math.abs(a.weight - weight) - Math.abs(b.weight - weight)))[0];
    }

    async function setFontStyle(family, weight, italic) {
        const font = await styleOf(family, weight, italic);
        if (!font) return;
        // No italic letters in this family: the letters are leaned instead
        const slant = italic && !font.italic ? (valueOf('slant') || 12) : 0;
        apply('font', font.key, { final: true });
        if ((valueOf('slant') || 0) !== slant) apply('slant', slant, { final: true });
        renderProps();
    }

    let gfDialog = null;
    async function openGoogleFonts() {
        if (!gfDialog) {
            const search = h('input', { class: 'input', type: 'search', placeholder: 'Search free fonts (e.g. Poppins, script, Arabic)', 'aria-label': 'Search fonts' });
            const kind = h('select', { class: 'ed-input', 'aria-label': 'Kind of font' }, h('option', { value: '' }, 'All kinds'), ...Object.entries(CATEGORY_NAMES).map(([v, t]) => h('option', { value: v }, t)));
            const list = h('div', { class: 'ed-gf-list' });
            const pickFamily = async (g) => {
                gfDialog.close();
                const cur = fontInfo(valueOf('font') ?? 'sans');
                const italicOnly = !g[2].length;
                const ws = italicOnly ? g[3] : g[2];
                const w = ws.includes(cur.weight) ? cur.weight : (ws.includes(400) ? 400 : ws[0]);
                toast(`Adding ${g[0]}…`);
                const font = await addGoogleFont(g[0], w, italicOnly);
                if (!font) return;
                apply('font', font.key, { final: true });
                if (valueOf('slant')) apply('slant', 0, { final: true });
                renderProps();
                toast(`${g[0]} added to your fonts`, 'success');
            };
            const paint = () => {
                const q = search.value.trim().toLowerCase();
                const rows = (googleList || []).filter((g) => (!kind.value || g[1] === kind.value) && (!q || g[0].toLowerCase().includes(q))).slice(0, 120);
                list.replaceChildren(...rows.map((g) => h('button', { type: 'button', class: 'ed-gf-item', onclick: () => pickFamily(g) },
                    h('strong', {}, g[0]),
                    h('small', {}, `${CATEGORY_NAMES[g[1]] || g[1]} · ${g[2].length + g[3].length} style${g[2].length + g[3].length > 1 ? 's' : ''}${g[3].length ? ' · italic' : ''}${isGoogle(g[0]) ? ' · on this site' : ''}`))));
                if (!rows.length) list.append(h('p', { class: 'ed-empty' }, googleList?.length ? 'No font with that name.' : 'Loading…'));
            };
            search.addEventListener('input', paint);
            kind.addEventListener('change', paint);
            gfDialog = h('dialog', { class: 'ed-dialog ed-gf' },
                h('form', { method: 'dialog', class: 'ed-dialog-head' }, h('strong', {}, 'Google Fonts — free for any use'), h('button', { class: 'ed-icon-btn', value: 'cancel', 'aria-label': 'Close' }, '×')),
                h('p', { class: 'ed-dialog-note' }, 'Pick a family: it is downloaded to this site once and works in every template. Choose its weight and italic after that.'),
                h('div', { class: 'ed-picker-tools' }, search, kind),
                list);
            gfDialog.paint = paint;
            document.body.append(gfDialog);
        }
        gfDialog.showModal();
        gfDialog.querySelector('input[type="search"]')?.focus();
        gfDialog.paint();
        await loadGoogleFonts();
        gfDialog.paint();
    }

    function fontChooser() {
        const current = fontInfo(valueOf('font') ?? 'sans');
        const italicOn = current.italic || (valueOf('slant') || 0) > 0;
        if (!googleList && isGoogle(current.family)) loadGoogleFonts().then(() => { if (primary()?.type === 'text') renderProps(); });

        const families = [...new Set(cfg.fonts.map((f) => f.family))];
        const brandFamilies = families.filter((fam) => cfg.fonts.some((f) => f.family === fam && brandFonts.includes(f.key)));
        const option = (fam) => h('option', { value: fam }, fam);
        const select = h('select', { class: 'ed-input', title: 'Font family' });
        if (brandFamilies.length) {
            select.append(h('optgroup', { label: 'Brand fonts' }, ...brandFamilies.map(option)), h('optgroup', { label: 'All fonts' }, ...families.filter((f) => !brandFamilies.includes(f)).map(option)));
        } else {
            select.append(...families.map(option));
        }
        if (!families.includes(current.family)) select.append(option(current.family));
        select.value = current.family;
        select.addEventListener('change', () => setFontStyle(select.value, current.weight, italicOn));

        const weights = weightsOf(current.family, current.italic);
        if (!weights.includes(current.weight)) weights.push(current.weight);
        const weight = h('select', { class: 'ed-input', title: 'Weight: how thick the letters are' }, ...weights.sort((a, b) => a - b).map((w) => h('option', { value: w }, `${w} ${WEIGHT_NAMES[w] || ''}`)));
        weight.value = String(current.weight);
        weight.addEventListener('change', () => setFontStyle(current.family, parseInt(weight.value, 10), italicOn));

        const all = [...new Set([...weightsOf(current.family, false), ...weightsOf(current.family, true)])];
        const near = (list, to) => [...list].sort((a, b) => Math.abs(a - to) - Math.abs(b - to))[0];
        const isBold = current.weight >= 600;
        const boldTo = isBold ? (near(all.filter((w) => w < 600), 400) ?? 400) : (near(all.filter((w) => w >= 600), 700) ?? 700);
        const bold = h('button', { type: 'button', class: `ed-style-btn${isBold ? ' is-on' : ''}`, title: 'Bold', 'aria-pressed': String(isBold), onclick: () => setFontStyle(current.family, boldTo, italicOn) }, h('b', {}, 'B'));
        const italic = h('button', {
            type: 'button', class: `ed-style-btn${italicOn ? ' is-on' : ''}`, 'aria-pressed': String(italicOn),
            title: hasItalic(current.family) ? 'Italic' : 'Italic (this font has no italic letters, so they are leaned)',
            onclick: () => setFontStyle(current.family, current.weight, !italicOn),
        }, h('i', {}, 'I'));

        const isBrand = brandFonts.includes(current.key);
        const star = h('button', {
            type: 'button',
            class: `ed-star${isBrand ? ' is-on' : ''}`,
            title: isBrand ? 'Remove from brand fonts' : 'Add to brand fonts (shown first in every template)',
            onclick: () => saveBrandFonts(isBrand ? brandFonts.filter((k) => k !== current.key) : [...brandFonts, current.key]),
        }, isBrand ? '★' : '☆');

        // Upload a TTF / OTF right here; it joins the font list and is used at once
        const fontFile = h('input', { type: 'file', accept: '.ttf,.otf,font/ttf,font/otf', multiple: true, hidden: true });
        fontFile.addEventListener('change', async () => {
            const files = Array.from(fontFile.files || []);
            fontFile.value = '';
            if (!files.length) return;
            const bad = files.find((f) => !/\.(ttf|otf)$/i.test(f.name));
            if (bad) { toast(`“${bad.name}” is not a font. Use TTF or OTF files.`, 'error'); return; }
            let saved = [];
            try { saved = await uploadFiles(files); } catch (e) { return; }
            const fonts = saved.filter((a) => a.kind === 'font');
            if (!fonts.length) { toast('Use TTF or OTF font files.', 'error'); return; }
            fonts.forEach((a) => {
                if (cfg.fonts.some((f) => f.key === `asset:${a.id}`)) return;
                const words = a.name.split(/[\s_-]+/);
                const styleWords = { thin: 100, extralight: 200, light: 300, regular: 400, medium: 500, semibold: 600, bold: 700, extrabold: 800, black: 900, italic: 0 };
                let w = 400, it = false;
                while (words.length > 1 && words[words.length - 1].toLowerCase() in styleWords) { const x = words.pop().toLowerCase(); if (x === 'italic') it = true; else w = styleWords[x]; }
                cfg.fonts.push({ key: `asset:${a.id}`, label: a.name, family: words.join(' '), weight: w, italic: it, google: false });
            });
            apply('font', `asset:${fonts[fonts.length - 1].id}`, { final: true });
            renderProps();
            toast(fonts.length > 1 ? `${fonts.length} fonts added` : `Font “${fonts[0].name}” added`, 'success');
        });
        const addFont = h('button', { type: 'button', class: 'ed-star ed-font-add', title: 'Upload a font (TTF or OTF) — the exact one from your design', 'aria-label': 'Upload a font', onclick: () => fontFile.click() }, '+');
        const more = h('button', { type: 'button', class: 'ed-btn ed-btn-block ed-more-fonts', onclick: openGoogleFonts }, 'More fonts — 1,900+ free Google Fonts');
        return h('div', { class: 'ed-field ed-wide' }, h('span', {}, 'Font'),
            h('div', { class: 'ed-font-row' }, select, star, addFont, fontFile),
            h('div', { class: 'ed-font-style' }, weight, bold, italic),
            more);
    }

    /* Styled parts: part of a text gets its own font, size, colour and position, in the same line */
    function partsSection(layer) {
        const parts = Array.isArray(layer.parts) ? layer.parts : [];
        const tokens = [...new Set([...(layer.text || '').matchAll(/\{\{\s*([a-z][a-z0-9_]{0,23})\s*\}\}/g)].map((m) => m[1]))];
        const targets = [
            ...tokens.map((k) => [`value:${k}`, `What users type in {{${k}}}`]),
            ['currency', 'Currency before an amount (Rs, PKR, $)'],
            ['decimals', 'Decimals of an amount (.25)'],
            ['after', 'Word after an amount (/-, only)'],
            ['text:', 'These words…'],
        ];
        const setParts = (next) => { layer.parts = next; commit(); requestRender(0); renderProps(); };
        const add = (...more) => {
            if (parts.length + more.length > 12) { toast('A text can have up to 12 styled parts', 'error'); return; }
            setParts([...parts, ...more.map((p) => ({ target: 'currency', font: '', size: 0, color: '', dx: 0, dy: 0, ...p }))]);
        };
        const size = layer.size || 32;

        const cards = parts.map((p, i) => {
            const key = (k) => `parts.${i}.${k}`;
            const isWords = String(p.target).startsWith('text:');
            const target = h('select', { class: 'ed-input', title: 'Which letters this part styles' }, ...targets.map(([v, t]) => h('option', { value: v }, t)));
            target.value = isWords ? 'text:' : p.target;
            if (target.value !== (isWords ? 'text:' : p.target)) { target.append(h('option', { value: p.target }, `${p.target} (not in this text)`)); target.value = p.target; }
            target.addEventListener('change', () => { parts[i] = { ...parts[i], target: target.value === 'text:' ? `text:${isWords ? p.target.slice(5) : ''}` : target.value }; setParts([...parts]); });
            let words = null;
            if (isWords) {
                const input = h('input', { class: 'ed-input', maxlength: 40, placeholder: 'e.g. Total' });
                input.value = p.target.slice(5);
                input.addEventListener('change', () => { parts[i] = { ...parts[i], target: `text:${input.value.trim()}` }; setParts([...parts]); });
                words = h('label', { class: 'ed-field ed-wide' }, h('span', {}, 'Words (exactly as in the text)'), input);
            }
            const font = h('select', { class: 'ed-input' }, h('option', { value: '' }, 'Same font as the text'), ...cfg.fonts.map((f) => h('option', { value: f.key }, f.label)));
            font.value = p.font || '';
            font.addEventListener('change', () => apply(key('font'), font.value, { final: true }));
            return h('div', { class: 'ed-part' },
                h('div', { class: 'ed-part-head' }, target, h('button', { type: 'button', class: 'ed-clear', title: 'Remove this part', onclick: () => setParts(parts.filter((_, j) => j !== i)) }, '×')),
                words,
                h('label', { class: 'ed-field ed-wide' }, h('span', {}, 'Font'), font),
                row(num('Size', key('size'), { min: 0, max: 1000, suffix: 'px' }), num('Gap', key('dx'), { min: -2000, max: 2000 })),
                num('Up / down (minus = up)', key('dy'), { min: -2000, max: 2000 }),
                color('Colour', key('color'), { optional: true }),
            );
        });

        const presets = [
            ...tokens.map((k) => h('button', { type: 'button', class: 'ed-chip ed-chip-add', title: 'The typed value smaller, a little apart from the label', onclick: () => add({ target: `value:${k}`, size: Math.round(size * 0.75), dx: Math.round(size * 0.2) }) }, `+ {{${k}}} own style`)),
            h('button', { type: 'button', class: 'ed-chip ed-chip-add', title: 'Rs / PKR / $ and .25 small and raised', onclick: () => add({ target: 'currency', size: Math.round(size * 0.5), dy: -Math.round(size * 0.3), dx: 0 }, { target: 'decimals', size: Math.round(size * 0.5), dy: -Math.round(size * 0.3) }) }, '+ Amount: Rs & .25 small'),
            h('button', { type: 'button', class: 'ed-chip ed-chip-add', onclick: () => add({ target: tokens.length ? `value:${tokens[0]}` : 'text:' }) }, '+ Part'),
        ];

        return section('Styled parts (same line)',
            h('p', { class: 'ed-hint' }, 'Give part of this text its own font, size, colour and position — e.g. “Name:” big and the typed name smaller, or “.25” small and raised. Parts stay in the line: a longer value pushes what follows instead of running over it. Size 0 = same as the text · Up / down: minus moves up.'),
            ...cards,
            h('div', { class: 'ed-chips' }, ...presets),
        );
    }

    function button(label, onclick, cls = '') {
        return h('button', { type: 'button', class: `ed-btn ed-btn-block ${cls}`, onclick }, label);
    }

    function alignButtons() {
        const go = (fn) => () => {
            const layers = selLayers().filter((l) => !l.locked);
            const area = layers.length > 1 ? bbox(layers) : { x: 0, y: 0, w: state.width, h: state.height };
            layers.forEach((l) => fn(l, area));
            commit(); drawBoxes(); syncProps(); requestRender(0);
        };
        const items = [
            ['alignL', 'Align left', (l, a) => { l.x = a.x; }],
            ['alignC', 'Align centre', (l, a) => { l.x = Math.round(a.x + (a.w - l.w) / 2); }],
            ['alignR', 'Align right', (l, a) => { l.x = a.x + a.w - l.w; }],
            ['alignT', 'Align top', (l, a) => { l.y = a.y; }],
            ['alignM', 'Align middle', (l, a) => { l.y = Math.round(a.y + (a.h - l.h) / 2); }],
            ['alignB', 'Align bottom', (l, a) => { l.y = a.y + a.h - l.h; }],
        ];
        return h('div', { class: 'ed-align' }, ...items.map(([ic, title, fn]) => h('button', { type: 'button', title: `${title}${selected.length > 1 ? ' (to selection)' : ' (to canvas)'}`, onclick: go(fn) }, icon(ic))));
    }

    function renderProps() {
        const layer = primary();
        const panel = [];

        if (!selected.length) {
            panel.push(
                section('Template',
                    text('Name', 'canvas.name', { max: 120 }),
                    T.isVariant ? h('p', { class: 'ed-hint' }, 'This is a variant — it uses the main template\'s category.') : choose('Category', 'canvas.category_id', [['', 'No category'], ...cfg.categories.map((c) => [c.id, c.name])]),
                    text('Description (optional)', 'canvas.description', { area: true, max: 255 }),
                ),
                section('Canvas',
                    sizePresets(),
                    row(num('W', 'canvas.width', { min: 16, max: 4000 }), num('H', 'canvas.height', { min: 16, max: 4000 })),
                    color('Background', 'canvas.background'),
                ),
                section('How users fill it',
                    h('p', { class: 'ed-hint' }, `Users only fill the ${state.fields.length} input(s) from the Inputs tab. Put {{key}} in any text, bind photo slots to image inputs. Everything else stays locked.`),
                    button('Open inputs', () => $('[data-tab="inputs"]').click()),
                ),
            );
            els.props.replaceChildren(...panel);
            const preset = $('[data-key="canvas.preset"]', els.props);
            preset.value = cfg.sizes.some((z) => z.w === state.width && z.h === state.height) ? `${state.width}x${state.height}` : '';
            preset.addEventListener('change', () => {
                if (!preset.value) return;
                const [w, hh] = preset.value.split('x').map(Number);
                state.width = w; state.height = hh;
                commit(); refresh(); fitZoom();
            }, { once: false });
            return;
        }

        if (!layer) {
            const grouped = isGroup(selected);
            const b = bbox(selLayers());
            panel.push(section(grouped ? 'Group' : `${selected.length} layers selected`,
                h('p', { class: 'ed-hint' }, `x ${b.x}  y ${b.y}  ·  ${b.w} × ${b.h} px`),
                grouped ? button('Ungroup (Ctrl+Shift+G)', ungroup) : button('Group them (Ctrl+G)', group),
                h('span', { class: 'ed-sub' }, 'Align'),
                alignButtons(),
                selected.length > 2 ? h('span', { class: 'ed-sub' }, 'Distribute (equal gaps)') : null,
                selected.length > 2 ? row(button('↔ Horizontally', () => distribute('x')), button('↕ Vertically', () => distribute('y'))) : null,
                h('span', { class: 'ed-sub' }, 'Z-index'),
                row(button('To front', () => arrange('front')), button('To back', () => arrange('back'))),
                row(button('Duplicate', duplicate), button('Delete', remove, 'is-danger')),
                h('p', { class: 'ed-hint' }, 'Drag or use the arrow keys to move them together. Ctrl+click picks one layer inside a group.'),
            ));
            els.props.replaceChildren(...panel.filter(Boolean));
            return;
        }

        panel.push(section('Layer',
            text('Name', 'name', { max: 60 }),
            row(toggle('Visible', 'visible'), toggle('Locked', 'locked')),
            zControls(layer),
        ));
        panel.push(section('Position & size',
            row(num('X', 'x'), num('Y', 'y')),
            row(num('W', 'w', { min: 1, max: 4000 }), num('H', 'h', { min: 1, max: 4000 })),
            row(num('Rotate', 'rotation', { min: -360, max: 360, suffix: '°' }), num('Opacity', 'opacity', { min: 0, max: 100, suffix: '%' })),
            alignButtons(),
        ));

        if (layer.type === 'text') {
            panel.push(section('Text',
                text('Text', 'text', { area: true }),
                inputChips(),
                fontChooser(),
                color('Colour', 'color'),
                row(num('Size', 'size', { min: 4, max: 1000, step: 1, suffix: 'px' }), num('Line h.', 'lineHeight', { min: 0.5, max: 4, step: 0.05 })),
                num('Letter spacing', 'letterSpacing', { min: -20, max: 200, step: 0.5 }),
                segment('Align', 'align', [['left', 'Left', 'tLeft'], ['center', 'Centre', 'tCenter'], ['right', 'Right', 'tRight']]),
                segment('Vertical', 'valign', [['top', 'Top', 'vTop'], ['middle', 'Middle', 'vMid'], ['bottom', 'Bottom', 'vBot']]),
                row(num('Thicker', 'thicken', { min: 0, max: 20, suffix: 'px' }), num('Slant', 'slant', { min: 0, max: 30, suffix: '°' })),
                row(toggle('Wrap lines', 'wrap'), toggle('UPPERCASE', 'uppercase')),
                choose('Long text', 'fit', [['none', 'Keep the size (may run out of the box)'], ['shrink', 'Shrink everything to fit the box'], ['values', 'Shrink only what users type, then the rest']]),
            ));
            panel.push(partsSection(layer));
            panel.push(section('Outline & shadow',
                color('Outline', 'strokeColor', { optional: true }),
                num('Outline width', 'strokeWidth', { min: 0, max: 40 }),
                color('Shadow', 'shadowColor', { optional: true }),
                row(num('X', 'shadowX', { min: -200, max: 200 }), num('Y', 'shadowY', { min: -200, max: 200 }), num('Blur', 'shadowBlur', { min: 0, max: 30 })),
            ));
            panel.push(section('Label background',
                color('Fill', 'bgColor', { optional: true }),
                row(num('Padding', 'bgPadding', { min: 0, max: 300 }), num('Radius', 'bgRadius', { min: 0, max: 1000 })),
            ));
        }

        if (layer.type === 'path') {
            panel.push(section('Drawing',
                color('Line colour', 'stroke', { optional: true }),
                num('Line width', 'strokeWidth', { min: 0, max: 500 }),
                color('Fill (closed shapes)', 'fill', { optional: true }),
                row(toggle('Closed shape', 'closed'), toggle('Smooth curve', 'smooth')),
                h('p', { class: 'ed-hint' }, 'Resize the box to stretch the drawing. Draw more with Pencil or Pen in the Add tab.'),
            ));
        }

        if (layer.type === 'shape') {
            panel.push(section('Shape',
                segment('Type', 'shape', [['rect', 'Rectangle', 'shape'], ['ellipse', 'Ellipse', 'ellipse']]),
                color('Fill', 'fill', { optional: true }),
                choose('Gradient', 'gradient', [['none', 'No gradient'], ['vertical', 'Top → bottom'], ['horizontal', 'Left → right'], ['diagonal', 'Diagonal']]),
                layer.gradient !== 'none' ? color('Second colour', 'fill2', { optional: true }) : null,
                layer.shape === 'rect' ? num('Corner radius', 'radius', { min: 0, max: 2000 }) : null,
                color('Border', 'stroke', { optional: true }),
                num('Border width', 'strokeWidth', { min: 0, max: 500 }),
            ));
        }

        if (layer.type === 'image') {
            panel.push(section('Image',
                h('div', { class: 'ed-asset-preview' }, h('img', { src: assetUrl(layer.asset), alt: '' })),
                button('Replace image…', () => pickAsset('image', (a) => { layer.asset = a; commit(); refresh(); })),
                row(button('Original size', () => naturalSize(layer)), button('Fill canvas', () => { Object.assign(layer, { x: 0, y: 0, w: state.width, h: state.height }); commit(); refresh(); })),
                color('Tint (recolour icon)', 'tint', { optional: true }),
            ));
            panel.push(section('Can users change it?', ...bindControls(layer)));
            panel.push(pictureSection(layer));
        }

        if (layer.type === 'photo') {
            panel.push(section('User photo slot',
                h('p', { class: 'ed-hint' }, 'Shows the photo the user uploads for the chosen input. The grey person is only a sample.'),
                ...bindControls(layer),
            ));
            panel.push(pictureSection(layer));
        }

        if (layer.type === 'video') {
            panel.push(videoSection(layer));
            panel.push(pictureSection(layer));
        }

        panel.push(section('Actions',
            row(button('Duplicate', duplicate), button('Delete', remove, 'is-danger')),
        ));

        els.props.replaceChildren(...panel.filter(Boolean));
    }

    /** Size presets grouped by device (iPhone, Android, Tablet, Social & print) */
    function sizePresets() {
        const select = h('select', { class: 'ed-input', dataset: { key: 'canvas.preset' } }, h('option', { value: '' }, 'Custom size'));
        const groups = {};
        cfg.sizes.forEach((z) => {
            const g = (groups[z.group] ||= h('optgroup', { label: z.group }));
            g.append(h('option', { value: `${z.w}x${z.h}` }, `${z.label} — ${z.w}×${z.h}`));
        });
        select.append(...Object.values(groups));
        return h('label', { class: 'ed-field ed-wide' }, h('span', {}, 'Device / size preset'), select);
    }

    /** Buttons under a text box that insert {{input}} at the cursor */
    function inputChips() {
        const fields = state.fields.filter((f) => f.type !== 'image');
        if (!fields.length) {
            return h('p', { class: 'ed-hint' }, 'Want users to fill this text? Create an input in the ',
                h('button', { type: 'button', class: 'ed-link', onclick: () => $('[data-tab="inputs"]').click() }, 'Inputs tab'),
                ', then put it here as {{name}}.');
        }
        const insert = (key) => {
            const area = $('[data-key="text"]', els.props);
            const token = `{{${key}}}`;
            const start = area.selectionStart ?? area.value.length;
            const end = area.selectionEnd ?? start;
            area.value = area.value.slice(0, start) + token + area.value.slice(end);
            area.focus();
            area.selectionStart = area.selectionEnd = start + token.length;
            // Users type their own words here: shrink long ones so they never spill out of the box
            const autoFit = selLayers().some((l) => l.type === 'text' && l.fit !== 'shrink');
            if (autoFit) apply('fit', 'shrink');
            apply('text', area.value, { final: true });
            if (autoFit) {
                const fitToggle = $('input[data-key="fit"]', els.props);
                if (fitToggle) fitToggle.checked = true;
                toast('Auto-fit is on: long words shrink to fit the box', 'success');
            }
        };
        return h('div', { class: 'ed-chips' },
            h('span', { class: 'ed-hint' }, 'Insert input:'),
            ...fields.map((f) => h('button', { type: 'button', class: 'ed-chip', title: `${f.label} — users fill this`, onclick: () => insert(f.key) }, `{{${f.key}}}`)));
    }

    /** Photo slot / image: which image input (if any) fills it */
    function bindControls(layer) {
        const images = state.fields.filter((f) => f.type === 'image');
        const none = layer.type === 'photo' ? 'Not linked yet — pick an input' : 'No — fixed image';
        const parts = [choose(layer.type === 'photo' ? 'Filled by input' : 'Users can replace it with', 'bind', [['', none], ...images.map((f) => [f.key, `${f.label}  {{${f.key}}}`])])];
        parts.push(button('+ New photo input', () => {
            const f = addInput('image', layer.type === 'photo' ? 'Photo' : layer.name);
            layer.bind = f.key;
            commit();
            refresh();
            renderInputs();
        }));
        if (layer.type === 'photo' && !layer.bind) parts.push(h('p', { class: 'ed-hint ed-warn' }, 'Users cannot fill this slot until it is linked to an input.'));
        return parts;
    }

    /** Equal gaps between 3+ selected layers */
    function distribute(axis) {
        const layers = selLayers().filter((l) => !l.locked);
        if (layers.length < 3) return;
        const pos = axis, size = axis === 'x' ? 'w' : 'h';
        layers.sort((a, b) => a[pos] - b[pos]);
        const start = layers[0][pos];
        const end = Math.max(...layers.map((l) => l[pos] + l[size]));
        const gap = (end - start - layers.reduce((t, l) => t + l[size], 0)) / (layers.length - 1);
        let at = start;
        layers.forEach((l) => { l[pos] = Math.round(at); at += l[size] + gap; });
        commit();
        drawBoxes();
        requestRender(0);
    }

    /* Inputs ("variables") — what users fill in ------------------------------- */
    const SAMPLE = {
        text: 'Ali Khan', multiline: 'House 12, Street 4\nLahore', number: '100', phone: '+92 300 1234567',
        email: 'name@example.com', date: new Date().toISOString().slice(0, 10), url: 'www.example.com', image: '',
        time: '21:45', select: '', random_number: '', random_name: '', random_pick: '', random_time: '', random_phone: '',
    };
    const PRESETS = [
        ['Name', 'text', 'Name'], ['Phone', 'phone', 'Phone'], ['Address', 'multiline', 'Address'],
        ['Date', 'date', 'Date'], ['Time', 'time', 'Time'], ['Email', 'email', 'Email'], ['Photo', 'image', 'Photo'],
        ['Choice list', 'select', 'Choice'], ['Random number', 'random_number', 'Number'],
        ['Random name', 'random_name', 'Name'], ['Random pick', 'random_pick', 'Pick'],
        ['Random time', 'random_time', 'Time'], ['Random mobile', 'random_phone', 'Mobile'],
    ];
    /** Extra settings a new input of this type starts with */
    const EXTRAS = {
        number: () => ({ decimals: -1, grouping: false, prefix: '', suffix: '', from: 1000, to: 100000 }),
        random_number: () => ({ from: 1000, to: 100000, step: 1, decimals: 0, grouping: true, prefix: '', suffix: '' }),
        select: () => ({ options: ['Option 1', 'Option 2', 'Option 3'] }),
        random_pick: () => ({ options: ['Option 1', 'Option 2', 'Option 3'] }),
        random_name: () => ({ names: 'pk_any', style: 'full' }),
        time: () => ({ format: 'h:i A' }),
        random_time: () => ({ format: 'h:i A', time_from: '09:00', time_to: '18:00' }),
        random_phone: () => ({ networks: Object.keys(cfg.phoneNetworks || {}), codes: [], phone_format: 'plain', mask: false, mask_char: '*', mask_count: 3, mask_keep: 4 }),
    };
    const RANDOM_TYPES = ['random_number', 'random_name', 'random_pick', 'random_time', 'random_phone'];
    const keyFrom = (label) => (label.toLowerCase().replace(/[^a-z0-9]+/g, '_').replace(/^_+|_+$/g, '').replace(/^(\d)/, 'n$1') || 'input').slice(0, 20);
    const usage = (key) => state.layers.filter((l) => (l.type === 'text' && new RegExp(`\\{\\{\\s*${key}\\s*\\}\\}`).test(l.text || '')) || l.bind === key);

    function addInput(type = 'text', label = 'Name') {
        const base = keyFrom(label);
        let key = base;
        for (let i = 2; state.fields.some((f) => f.key === key); i++) key = `${base}_${i}`;
        const field = { key, label, type, placeholder: '', default: SAMPLE[type] ?? '', max: type === 'multiline' ? 200 : 60, required: false, format: 'd M Y', ...(EXTRAS[type] ? EXTRAS[type]() : {}) };
        state.fields.push(field);
        return field;
    }

    /** Put an input on the canvas: a text showing {{key}}, or a photo slot bound to it */
    function placeInput(f) {
        const k = s();
        if (f.type === 'image') {
            addLayers([makeLayer('photo', { name: f.label, bind: f.key, mask: 'circle', ...centre(360 * k, 360 * k) })], { place: true });
        } else {
            const multi = f.type === 'multiline';
            addLayers([makeLayer('text', {
                name: f.label, text: `{{${f.key}}}`, font: multi ? 'sans' : 'sans-bold', size: Math.round((multi ? 40 : 64) * k),
                wrap: multi, fit: 'shrink', valign: multi ? 'top' : 'middle', lineHeight: multi ? 1.35 : 1.2,
                ...centre(state.width * 0.8, (multi ? 220 : 100) * k),
            })], { place: true });
        }
        $('[data-tab="layers"]').click();
    }

    function renameInput(f, newKey) {
        const old = f.key;
        newKey = keyFrom(newKey);
        if (!newKey || newKey === old || state.fields.some((x) => x.key === newKey)) return false;
        const re = new RegExp(`\\{\\{\\s*${old}\\s*\\}\\}`, 'g');
        state.layers.forEach((l) => {
            if (l.type === 'text') l.text = (l.text || '').replace(re, `{{${newKey}}}`);
            if (l.bind === old) l.bind = newKey;
        });
        f.key = newKey;
        return true;
    }

    /* Saved inputs: kept on the site, offered in every template */
    let savedInputs = Array.isArray(cfg.savedInputs) ? cfg.savedInputs : [];
    async function storeSavedInputs(list, message) {
        let response;
        try { response = await api(cfg.urls.savedInputs, { method: 'POST', headers: { 'Content-Type': 'application/json' }, body: JSON.stringify({ inputs: list }) }); } catch { return; }
        savedInputs = await response.json();
        renderInputs();
        toast(message);
    }
    function saveInput(f) {
        const copy = JSON.parse(JSON.stringify(f));
        const list = savedInputs.filter((x) => x.key !== f.key);
        storeSavedInputs([...list, copy].slice(-30), `“${f.label}” saved — it is offered in every template now`);
    }
    function forgetInput(f) {
        if (!confirm(`Remove “${f.label}” from saved inputs? Templates that already use it keep it.`)) return;
        storeSavedInputs(savedInputs.filter((x) => x.key !== f.key), `“${f.label}” removed from saved inputs`);
    }
    function useSavedInput(f, quiet = false) {
        if (state.fields.some((x) => x.key === f.key)) { if (!quiet) toast(`{{${f.key}}} is already in this template`); return; }
        if (state.fields.length >= 30) { toast('A template can have up to 30 inputs', 'error'); return; }
        state.fields.push(JSON.parse(JSON.stringify(f)));
        commit(); renderInputs(); requestRender(0);
        if (!quiet) toast(`Input {{${f.key}}} added — now add it to the design`);
    }

    /** 03012345678 as the input shows it (same rules as the server) */
    function mobileSample(mobile, f) {
        const d = mobile.slice(1).split('');
        if (f.mask) {
            const count = Math.max(1, Math.min(9, f.mask_count ?? 3));
            const keep = Math.max(0, Math.min(9 - count, f.mask_keep ?? 4));
            for (let i = 10 - keep - count; i < 10 - keep; i++) d[i] = f.mask_char || '*';
        }
        const code = d.slice(0, 3).join(''); const rest = d.slice(3).join('');
        return ({
            plain: `0${code}${rest}`, space: `0${code} ${rest}`, space3: `0${code} ${rest.slice(0, 3)} ${rest.slice(3)}`,
            intl: `+92 ${code} ${rest}`, intl_plain: `+92${code}${rest}`, intl_dash: `+92-${code}-${rest}`, intl_zero: `+92 0${code} ${rest}`,
        })[f.phone_format] || `0${code}-${rest}`;
    }

    function renderInputs() {
        const panel = $('[data-tab-panel="inputs"]');
        if (!panel) return;
        const changed = (rerender = false) => { commit(); requestRender(0); renderProps(); drawBoxes(); renderLayers(); if (rerender) renderInputs(); };

        const cards = state.fields.map((f, index) => {
            const used = usage(f.key);
            const field = (label, input) => h('label', { class: 'ed-field ed-wide' }, h('span', {}, label), input);
            const inp = (prop, attrs = {}, area = false) => {
                const el = h(area ? 'textarea' : 'input', { class: 'ed-input', rows: area ? 2 : null, ...attrs });
                el.value = f[prop] ?? '';
                el.addEventListener('change', () => { f[prop] = attrs.type === 'number' ? clamp(parseInt(el.value, 10) || 1, 1, 500) : el.value; changed(); });
                return el;
            };

            const type = h('select', { class: 'ed-input' }, ...Object.entries(cfg.inputTypes).map(([v, t]) => h('option', { value: v }, t)));
            type.value = f.type;
            type.addEventListener('change', () => {
                const wasImage = f.type === 'image';
                f.type = type.value;
                if (f.type === 'image') { f.default = ''; state.layers.forEach((l) => { if (l.type === 'text') l.text = (l.text || '').replace(new RegExp(`\\{\\{\\s*${f.key}\\s*\\}\\}`, 'g'), ''); }); }
                if (wasImage && f.type !== 'image') { state.layers.forEach((l) => { if (l.bind === f.key) l.bind = ''; }); f.default = SAMPLE[f.type] ?? ''; }
                if (f.type === 'date' && !/^\d{4}-\d{2}-\d{2}$/.test(f.default)) f.default = SAMPLE.date;
                if (EXTRAS[f.type]) { const extra = EXTRAS[f.type](); Object.keys(extra).forEach((k) => { if (f[k] === undefined || (k === 'format' && (f.type === 'time' || f.type === 'random_time') && !cfg.timeFormats[f.format])) f[k] = extra[k]; }); }
                if (f.type === 'time' && !/^\d{2}:\d{2}$/.test(f.default)) f.default = SAMPLE.time;
                if (RANDOM_TYPES.includes(f.type) || f.type === 'select') f.default = '';
                changed(true);
            });

            const key = h('input', { class: 'ed-input ed-mono', value: f.key, maxlength: 24, title: 'Used in texts as {{key}}' });
            key.addEventListener('change', () => {
                if (!renameInput(f, key.value)) { key.value = f.key; toast('Key must be unique: letters, numbers and _', 'error'); return; }
                changed(true);
            });

            const rows = [
                field('Label (what users see)', inp('label', { maxlength: 40 })),
                row(field('Type', type), field('Key', key)),
            ];
            const pick = (prop, options, fallback) => {
                const el = h('select', { class: 'ed-input' }, ...Object.entries(options).map(([v, t]) => h('option', { value: v }, t)));
                el.value = String(f[prop] ?? fallback);
                el.addEventListener('change', () => { f[prop] = typeof fallback === 'number' ? parseInt(el.value, 10) : el.value; changed(['format', 'mask_count', 'mask_keep', 'mask_char', 'phone_format'].includes(prop)); });
                return el;
            };
            const numIn = (prop) => {
                const el = h('input', { class: 'ed-input', type: 'number', step: 'any' });
                el.value = f[prop] ?? '';
                el.addEventListener('change', () => { const v = parseFloat(el.value); f[prop] = Number.isFinite(v) ? v : 0; if (prop === 'from' || prop === 'to') { if (f.from > f.to) [f.from, f.to] = [f.to, f.from]; } changed(true); });
                return el;
            };
            const flag = (prop, label) => {
                const box = h('input', { type: 'checkbox' });
                box.checked = !!f[prop];
                box.addEventListener('change', () => { f[prop] = box.checked; changed(prop === 'mask'); });
                return h('label', { class: 'ed-toggle' }, box, h('span', { class: 'ed-toggle-track' }), label);
            };

            if (f.type === 'random_number' || f.type === 'number') {
                if (f.type === 'random_number') {
                    rows.push(h('p', { class: 'ed-hint' }, 'Starting range and step (e.g. 1,000 to 2,000 in steps of 100). Each user can change minimum, maximum and step on the template page, roll again or type their own amount.'));
                    rows.push(row(field('Minimum', numIn('from')), field('Maximum', numIn('to')), field('Step', numIn('step'))));
                }
                const dec = f.type === 'number' ? { '-1': 'As typed', 0: 'None (12,500)', 1: 'One (12,500.5)', 2: 'Two (12,500.50)' } : { 0: 'None (12,500)', 1: 'One (12,500.5)', 2: 'Two (12,500.50)' };
                rows.push(row(field('Decimals', pick('decimals', dec, f.type === 'number' ? -1 : 0)), flag('grouping', 'Thousands commas')));
                rows.push(row(field('Text before (e.g. Rs )', inp('prefix', { maxlength: 12 })), field('Text after (e.g. %)', inp('suffix', { maxlength: 16 }))));
            }
            if (f.type === 'select' || f.type === 'random_pick') {
                const area = h('textarea', { class: 'ed-input', rows: 4, maxlength: 4000 });
                area.value = (f.options || []).join('\n');
                area.addEventListener('change', () => {
                    f.options = [...new Set(area.value.split('\n').map((x) => x.trim()).filter(Boolean))].slice(0, 50).map((x) => x.slice(0, 80));
                    if (f.default && !f.options.includes(f.default)) f.default = '';
                    changed(true);
                });
                if (f.type === 'random_pick') rows.push(h('p', { class: 'ed-hint' }, 'Every user gets one of these at random. They can roll again or choose another from the list.'));
                rows.push(field('Options (one per line, up to 50)', area));
            }
            if (f.type === 'random_phone') {
                rows.push(h('p', { class: 'ed-hint' }, 'Every user gets a random mobile number: a network code (like 0301, 0315, 0333, 0345) and 7 random digits. Users can roll again, choose the network or type their own.'));
                const nets = h('div', { class: 'ed-checks' }, ...Object.entries(cfg.phoneNetworks || {}).map(([key, n]) => {
                    const box = h('input', { type: 'checkbox' });
                    box.checked = (f.networks || []).includes(key);
                    box.addEventListener('change', () => {
                        f.networks = Object.keys(cfg.phoneNetworks).filter((k) => (k === key ? box.checked : (f.networks || []).includes(k)));
                        changed();
                    });
                    return h('label', { class: 'ed-toggle' }, box, h('span', { class: 'ed-toggle-track' }), `${n.label} (${n.range})`);
                }));
                rows.push(h('div', { class: 'ed-field ed-wide' }, h('span', {}, 'Networks'), nets));
                const extra = h('input', { class: 'ed-input', maxlength: 200, placeholder: 'e.g. 0355, 0339' });
                extra.value = (f.codes || []).join(', ');
                extra.addEventListener('change', () => {
                    f.codes = [...new Set(extra.value.match(/03\d\d/g) || [])].slice(0, 30);
                    extra.value = f.codes.join(', ');
                    changed();
                });
                rows.push(field('More codes (optional)', extra));
                rows.push(row(field('Shown as', pick('phone_format', cfg.phoneFormats || {}, 'dash')), flag('mask', 'Hide some digits')));
                if (f.mask) {
                    const count = f.mask_count ?? 3;
                    const counts = Object.fromEntries([1, 2, 3, 4, 5, 6, 7, 8, 9].map((n) => [n, `${n} digit${n > 1 ? 's' : ''}`]));
                    const keeps = Object.fromEntries([...Array(10 - count).keys()].map((n) => [n, String(n)]));
                    const chars = Object.fromEntries((cfg.maskChars || ['*']).map((c) => [c, `${c}${c}${c}`]));
                    rows.push(row(field('Hide', pick('mask_count', counts, 3)), field('Then show last', pick('mask_keep', keeps, 4))));
                    rows.push(field('Hidden digits look like', pick('mask_char', chars, '*')));
                }
                rows.push(h('p', { class: 'ed-hint' }, `Looks like: ${mobileSample('03012345678', f)}`));
            }
            if (f.type === 'random_time') {
                const timeIn = (prop) => {
                    const el = h('input', { class: 'ed-input', type: 'time' });
                    el.value = f[prop] || '';
                    el.addEventListener('change', () => {
                        if (!/^\d{2}:\d{2}$/.test(el.value)) { el.value = f[prop]; return; }
                        f[prop] = el.value;
                        changed(true);
                    });
                    return el;
                };
                rows.push(h('p', { class: 'ed-hint' }, 'Starting range (for example 9:10 to 9:50). Each user can change From and To on the template page and gets a random time inside their range. From later than To runs past midnight.'));
                rows.push(row(field('Starts from', timeIn('time_from')), field('To', timeIn('time_to'))));
            }
            if (f.type === 'random_name') {
                rows.push(h('p', { class: 'ed-hint' }, 'Every user gets a random name. They can roll again or type their own.'));
                rows.push(row(field('Names from', pick('names', cfg.nameLists, 'pk_any')), field('Show', pick('style', cfg.nameStyles, 'full'))));
            }

            if (f.type !== 'image') {
                const def = f.type === 'date' ? inp('default', { type: 'date' })
                    : (f.type === 'time' || f.type === 'random_time') ? inp('default', { type: 'time' })
                    : inp('default', { maxlength: f.type === 'multiline' ? 500 : 200 }, f.type === 'multiline');
                rows.push(field(RANDOM_TYPES.includes(f.type) ? 'Sample for the admin preview (users get random ones)' : 'Sample / pre-filled value', def));
                if (!['select', 'random_pick', 'time', 'random_time', 'date'].includes(f.type)) rows.push(field('Placeholder (hint in the empty box)', inp('placeholder', { maxlength: 80 })));
                if (['text', 'multiline', 'select', 'random_name', 'random_pick'].includes(f.type)) rows.push(field('Letters', pick('case', cfg.letterCases || { '': 'As written' }, '')));
                const isDate = f.type === 'date';
                if (isDate || f.type === 'time' || f.type === 'random_time') {
                    rows.push(row(field('Shown as', pick('format', isDate ? cfg.dateFormats : cfg.timeFormats, isDate ? 'd M Y' : 'h:i A')), field('Letters', pick('case', cfg.letterCases || { '': 'As written' }, ''))));
                    if (f.format === 'custom') {
                        rows.push(field('Your own format', inp('pattern', { maxlength: 40, placeholder: isDate ? 'DD MMM, YYYY' : 'hh:mm A' })));
                        rows.push(h('p', { class: 'ed-hint' }, isDate
                            ? 'D = 4 · DD = 04 · Do = 4th · DDD = Fri · DDDD = Friday · M = 12 · MM = 12 · MMM = Dec · MMMM = December · YY = 26 · YYYY = 2026. Other signs stay as typed; put words in [brackets].'
                            : 'h = 9 · hh = 09 (12-hour) · H = 21 · HH = 21 (24-hour) · mm = minutes · A = PM · a = pm. Leave out A for 12-hour time without AM/PM. Words go in [brackets].'));
                    }
                }
            }
            const req = h('input', { type: 'checkbox' });
            req.checked = !!f.required;
            req.addEventListener('change', () => { f.required = req.checked; changed(); });
            rows.push(row(
                !['image', 'date', 'time', 'random_time', 'select', 'random_pick'].includes(f.type) ? field('Max letters', inp('max', { type: 'number', min: 1, max: 500 })) : null,
                h('label', { class: 'ed-toggle' }, req, h('span', { class: 'ed-toggle-track' }), 'Required'),
            ));

            const move = (dir) => { const j = index + dir; if (j < 0 || j >= state.fields.length) return; [state.fields[index], state.fields[j]] = [state.fields[j], state.fields[index]]; changed(true); };
            const del = () => {
                if (used.length && !confirm(`“${f.label}” is used in ${used.length} layer(s). Delete it? Those places will be empty.`)) return;
                state.fields = state.fields.filter((x) => x !== f);
                state.layers.forEach((l) => { if (l.bind === f.key) l.bind = ''; });
                changed(true);
            };

            return h('article', { class: 'ed-input-card' },
                h('header', {},
                    h('code', { class: 'ed-token', title: f.type === 'image' ? 'Image input (bind photo slots to it)' : 'Put this in any text' }, f.type === 'image' ? `▣ ${f.key}` : `{{${f.key}}}`),
                    h('small', { class: used.length ? 'ed-used' : 'ed-unused' }, used.length ? `used in ${used.length}` : 'not used yet'),
                    h('span', { class: 'ed-spacer' }),
                    h('button', { type: 'button', title: 'Move up (form order)', disabled: index === 0, onclick: () => move(-1) }, icon('up', 14)),
                    h('button', { type: 'button', title: 'Move down', disabled: index === state.fields.length - 1, onclick: () => move(1) }, icon('down', 14)),
                    h('button', { type: 'button', title: 'Delete input', class: 'is-danger', onclick: del }, icon('trash', 14))),
                ...rows,
                h('div', { class: 'ed-row' },
                    button(f.type === 'image' ? '+ Add photo slot' : '+ Add text using it', () => placeInput(f)),
                    used.length ? button('Select where used', () => { select(used.map((l) => l.id)); }) : null),
                button(savedInputs.some((x) => x.key === f.key) ? '★ Update the saved copy' : '☆ Save for all templates', () => saveInput(f)),
            );
        });

        const saved = savedInputs.length ? h('div', { class: 'ed-chips' }, ...savedInputs.map((f) => h('span', { class: 'ed-chip ed-saved-input', title: `${cfg.inputTypes[f.type] || f.type} · {{${f.key}}}` },
            h('button', { type: 'button', class: 'ed-chip-add', onclick: () => useSavedInput(f) }, `+ ${f.label}`),
            h('button', { type: 'button', class: 'ed-chip-x', title: 'Remove from saved inputs', onclick: () => forgetInput(f) }, '×'))),
            savedInputs.length > 1 ? h('button', { type: 'button', class: 'ed-chip ed-chip-add', onclick: () => savedInputs.forEach((f) => useSavedInput(f, true)) }, '+ Add all') : null)
            : h('p', { class: 'ed-hint' }, 'Save an input once (☆ under it) and it appears here in every template, ready to add with one click.');

        panel.replaceChildren(
            h('p', { class: 'ed-hint ed-intro' }, 'Inputs are the form users fill in — e.g. Name, Phone, Address, Photo. Use them in texts as {{key}} (one input can appear in many places). Everything else in the design stays locked.'),
            h('h4', { class: 'ed-add-title' }, 'Quick add'),
            h('div', { class: 'ed-chips' }, ...PRESETS.map(([label, type, name]) => h('button', {
                type: 'button', class: 'ed-chip ed-chip-add',
                onclick: () => { const f = addInput(type, name); commit(); renderInputs(); requestRender(0); toast(`Input {{${f.key}}} added — now add it to the design`); },
            }, `+ ${label}`)),
            h('button', { type: 'button', class: 'ed-chip ed-chip-add', onclick: () => { addInput('text', 'Input'); commit(); renderInputs(); } }, '+ Custom')),
            h('h4', { class: 'ed-add-title' }, 'Saved inputs (every template)'),
            saved,
            h('h4', { class: 'ed-add-title' }, `Inputs (${state.fields.length}) — form order`),
            ...(cards.length ? cards : [h('p', { class: 'ed-empty' }, 'No inputs yet. Users will get this design as it is.')]),
        );
    }

    function pictureSection(layer) {
        return section('Picture',
            segment('Fit', 'fit', [['cover', 'Fill (crop)'], ['contain', 'Fit inside'], ['stretch', 'Stretch']]),
            layer.fit === 'cover' ? row(num('Focus X', 'focusX', { min: 0, max: 100, suffix: '%' }), num('Focus Y', 'focusY', { min: 0, max: 100, suffix: '%' })) : null,
            segment('Mask', 'mask', [['none', 'None'], ['circle', 'Circle']]),
            layer.mask !== 'circle' ? num('Corner radius', 'radius', { min: 0, max: 2000 }) : null,
            row(toggle('Flip ↔', 'flipX'), toggle('Flip ↕', 'flipY')),
            row(num('Bright', 'brightness', { min: -100, max: 100 }), num('Contrast', 'contrast', { min: -100, max: 100 })),
            row(num('Blur', 'blur', { min: 0, max: 20 }), toggle('Black & white', 'grayscale')),
        );
    }

    /* 8. Layers panel ---------------------------------------------------------- */
    let dragRow = null;

    const TYPE_LABEL = { text: 'Text', shape: 'Shape', image: 'Image', photo: 'Photo slot', video: 'Video frame', path: 'Drawing' };

    /** Layers panel: top layer first. Each row shows z-index, type, name, position and size. */
    function renderLayers() {
        const groupColors = {};
        const rows = [...state.layers].reverse().map((layer) => {
            const kind = layer.type === 'shape' && layer.shape === 'ellipse' ? 'ellipse' : layer.type;
            if (layer.group && !groupColors[layer.group]) groupColors[layer.group] = `hsl(${(Object.keys(groupColors).length * 67 + 200) % 360} 70% 55%)`;
            const li = h('li', {
                class: `ed-layer${selected.includes(layer.id) ? ' is-selected' : ''}${layer.visible === false ? ' is-hidden' : ''}${layer.group ? ' is-grouped' : ''}`,
                draggable: 'true', dataset: { id: layer.id },
                title: `${TYPE_LABEL[layer.type]} · x ${layer.x}, y ${layer.y} · ${layer.w}×${layer.h}${layer.rotation ? ` · ${layer.rotation}°` : ''}${layer.opacity < 100 ? ` · ${layer.opacity}%` : ''}`,
            },
            h('span', { class: 'ed-layer-z', title: 'Z-index (1 = bottom)' }, String(state.layers.indexOf(layer) + 1)),
            h('span', { class: `ed-layer-icon${usesInput(layer) ? ' is-input' : ''}`, title: usesInput(layer) ? 'Filled by a user input' : TYPE_LABEL[layer.type] }, icon(kind)),
            h('span', { class: 'ed-layer-name' },
                h('span', { class: 'ed-layer-title' }, layer.name),
                h('small', { class: 'ed-layer-meta' }, `${TYPE_LABEL[layer.type]} · ${layer.x}, ${layer.y} · ${layer.w}×${layer.h}`)),
            h('button', { type: 'button', title: layer.visible === false ? 'Show' : 'Hide', onclick: (e) => { e.stopPropagation(); layer.visible = layer.visible === false; commit(); refresh(); } }, icon(layer.visible === false ? 'eyeOff' : 'eye')),
            h('button', { type: 'button', title: layer.locked ? 'Unlock' : 'Lock', class: layer.locked ? 'is-on' : '', onclick: (e) => { e.stopPropagation(); layer.locked = !layer.locked; commit(); refresh(); } }, icon(layer.locked ? 'lock' : 'unlock')));
            if (layer.group) li.style.setProperty('--group', groupColors[layer.group]);

            // Click picks exactly this layer (even inside a group); hover shows it on the canvas
            li.addEventListener('click', (e) => select([layer.id], { add: e.shiftKey }));
            li.addEventListener('mouseenter', () => els.overlay.querySelector(`[data-id="${layer.id}"]`)?.classList.add('is-hover'));
            li.addEventListener('mouseleave', () => els.overlay.querySelector(`[data-id="${layer.id}"]`)?.classList.remove('is-hover'));
            li.addEventListener('dragstart', (e) => { dragRow = layer.id; e.dataTransfer.effectAllowed = 'move'; li.classList.add('is-dragging'); });
            li.addEventListener('dragend', () => { dragRow = null; li.classList.remove('is-dragging'); });
            li.addEventListener('dragover', (e) => { if (dragRow) { e.preventDefault(); li.classList.add('is-drop'); } });
            li.addEventListener('dragleave', () => li.classList.remove('is-drop'));
            li.addEventListener('drop', (e) => {
                e.preventDefault();
                li.classList.remove('is-drop');
                if (!dragRow || dragRow === layer.id) return;
                const moving = byId(dragRow);
                state.layers = state.layers.filter((l) => l !== moving);
                // The list is shown top-first, so dropping on a row puts the layer just above it
                state.layers.splice(state.layers.indexOf(layer) + 1, 0, moving);
                commit();
                refresh();
            });
            return li;
        });
        els.layers.replaceChildren(...(rows.length ? rows : [h('li', { class: 'ed-empty' }, 'No layers yet. Add something from the Add tab.')]));
        els.layers.querySelector('.is-selected')?.scrollIntoView({ block: 'nearest' });
    }

    $$('[data-tab]').forEach((tab) => tab.addEventListener('click', () => {
        $$('[data-tab]').forEach((t) => t.classList.toggle('is-active', t === tab));
        $$('[data-tab-panel]').forEach((p) => { p.hidden = p.dataset.tabPanel !== tab.dataset.tab; });
    }));

    /* 9. Add panel & components -------------------------------------------------- */
    const centre = (w, hh) => ({ x: Math.round((state.width - w) / 2), y: Math.round((state.height - hh) / 2), w: Math.round(w), h: Math.round(hh) });
    const kit = (name, x, y, size, tint, extra = {}) => makeLayer('image', { name: extra.name || name, asset: `kit:${name}`, x: Math.round(x), y: Math.round(y), w: Math.round(size), h: Math.round(size), tint, fit: 'contain', ...extra });

    const BASIC = [
        ['Heading', 'text', () => makeLayer('text', { name: 'Heading', text: 'Big heading', size: Math.round(96 * s()), ...centre(state.width * 0.8, 130 * s()) })],
        ['Text', 'text', () => makeLayer('text', { name: 'Text', text: 'Your text here', font: 'sans', size: Math.round(52 * s()), ...centre(state.width * 0.7, 80 * s()) })],
        ['Paragraph', 'text', () => makeLayer('text', { name: 'Paragraph', text: 'Write a few lines here. Long text wraps inside the box automatically.', font: 'sans', size: Math.round(40 * s()), align: 'left', valign: 'top', wrap: true, lineHeight: 1.4, ...centre(state.width * 0.8, 220 * s()) })],
        ['User input text', 'text', () => {
            const f = addInput('text', 'Name');
            renderInputs();
            return makeLayer('text', { name: f.label, text: `{{${f.key}}}`, fit: 'shrink', size: Math.round(72 * s()), ...centre(state.width * 0.8, 110 * s()) });
        }],
        ['Rectangle', 'shape', () => makeLayer('shape', { name: 'Rectangle', radius: Math.round(24 * s()), ...centre(400 * s(), 260 * s()) })],
        ['Circle', 'ellipse', () => makeLayer('shape', { name: 'Circle', shape: 'ellipse', fill: '#f43f5e', ...centre(300 * s(), 300 * s()) })],
        ['Line', 'shape', () => makeLayer('shape', { name: 'Line', fill: '#d4d4dc', ...centre(state.width * 0.8, Math.max(2, Math.round(3 * s()))) })],
        ['Image', 'image', () => pickAsset('image', (asset, meta) => addImage(asset, meta))],
        ['User photo', 'photo', () => {
            const f = addInput('image', 'Photo');
            renderInputs();
            return makeLayer('photo', { name: f.label, bind: f.key, mask: 'circle', ...centre(360 * s(), 360 * s()) });
        }],
        ['Video frame', 'video', () => pickAsset('video', (asset) => addLayers([makeLayer('video', { name: 'Video', asset, ...centre(state.width * 0.8, state.width * 0.45) })]))],
    ];

    const COMPONENTS = [
        ['Status bar', () => {
            const k = s(), c = '#111111';
            return [
                makeLayer('text', { name: 'Status · time', text: '9:41', font: 'sans-bold', size: Math.round(40 * k), color: c, align: 'left', x: Math.round(64 * k), y: Math.round(34 * k), w: Math.round(200 * k), h: Math.round(64 * k) }),
                kit('signal', state.width - 268 * k, 44 * k, 44 * k, c, { name: 'Status · signal' }),
                kit('wifi', state.width - 212 * k, 44 * k, 44 * k, c, { name: 'Status · wifi' }),
                kit('battery', state.width - 156 * k, 40 * k, 92 * k, c, { name: 'Status · battery', h: Math.round(52 * k) }),
            ];
        }],
        ['App bar', () => {
            const k = s(), y = 130 * k;
            return [
                kit('back', 48 * k, y + 24 * k, 64 * k, '#111111', { name: 'App bar · back' }),
                makeLayer('text', { name: 'App bar · title', text: 'Title', size: Math.round(50 * k), x: Math.round(160 * k), y: Math.round(y), w: Math.round(state.width - 320 * k), h: Math.round(112 * k) }),
                kit('more-vertical', state.width - 112 * k, y + 24 * k, 64 * k, '#111111', { name: 'App bar · menu' }),
            ];
        }],
        ['Bottom nav', () => {
            const k = s(), bh = 200 * k, top = state.height - bh;
            const items = [['home', 'Home'], ['search', 'Search'], ['heart', 'Saved'], ['user', 'Profile']];
            const slot = state.width / items.length;
            return [
                makeLayer('shape', { name: 'Nav · background', fill: '#ffffff', x: 0, y: Math.round(top), w: state.width, h: Math.round(bh) }),
                makeLayer('shape', { name: 'Nav · top line', fill: '#e5e5ea', x: 0, y: Math.round(top), w: state.width, h: Math.max(1, Math.round(2 * k)) }),
                ...items.flatMap(([ic, label], i) => [
                    kit(ic, slot * i + (slot - 60 * k) / 2, top + 36 * k, 60 * k, i === 0 ? '#4f46e5' : '#8e8ea0', { name: `Nav · ${label} icon` }),
                    makeLayer('text', { name: `Nav · ${label}`, text: label, font: i === 0 ? 'sans-bold' : 'sans', size: Math.round(28 * k), color: i === 0 ? '#4f46e5' : '#8e8ea0', x: Math.round(slot * i), y: Math.round(top + 104 * k), w: Math.round(slot), h: Math.round(44 * k) }),
                ]),
            ];
        }],
        ['Button', () => {
            const k = s(), b = centre(state.width * 0.78, 140 * k);
            return [
                makeLayer('shape', { name: 'Button', fill: '#7c3aed', fill2: '#4f46e5', gradient: 'horizontal', radius: Math.round(70 * k), ...b }),
                makeLayer('text', { name: 'Button · label', text: 'Continue', color: '#ffffff', size: Math.round(46 * k), ...b }),
            ];
        }],
        ['Input field', () => {
            const k = s(), b = centre(state.width * 0.78, 140 * k);
            return [
                makeLayer('shape', { name: 'Input', fill: '#f4f4f7', stroke: '#d4d4dc', strokeWidth: Math.max(1, Math.round(3 * k)), radius: Math.round(28 * k), ...b }),
                kit('mail', b.x + 40 * k, b.y + 40 * k, 60 * k, '#6b6b80', { name: 'Input · icon' }),
                makeLayer('text', { name: 'Input · text', text: 'name@example.com', font: 'sans', size: Math.round(42 * k), color: '#8e8ea0', align: 'left', x: Math.round(b.x + 130 * k), y: b.y, w: Math.round(b.w - 170 * k), h: b.h }),
            ];
        }],
        ['Search bar', () => {
            const k = s(), b = centre(state.width * 0.86, 120 * k);
            return [
                makeLayer('shape', { name: 'Search', fill: '#f0f0f5', radius: Math.round(60 * k), ...b }),
                kit('search', b.x + 40 * k, b.y + 30 * k, 60 * k, '#6b6b80', { name: 'Search · icon' }),
                makeLayer('text', { name: 'Search · text', text: 'Search', font: 'sans', size: Math.round(42 * k), color: '#8e8ea0', align: 'left', x: Math.round(b.x + 124 * k), y: b.y, w: Math.round(b.w - 160 * k), h: b.h }),
            ];
        }],
        ['Card', () => {
            const k = s(), b = centre(state.width * 0.86, 420 * k);
            return [
                makeLayer('shape', { name: 'Card', fill: '#ffffff', stroke: '#ececf2', strokeWidth: Math.max(1, Math.round(2 * k)), radius: Math.round(40 * k), ...b }),
                makeLayer('text', { name: 'Card · title', text: 'Card title', size: Math.round(54 * k), align: 'left', valign: 'top', x: Math.round(b.x + 56 * k), y: Math.round(b.y + 56 * k), w: Math.round(b.w - 112 * k), h: Math.round(80 * k) }),
                makeLayer('text', { name: 'Card · text', text: 'A short description goes here. It wraps across lines.', font: 'sans', size: Math.round(38 * k), color: '#6b6b80', align: 'left', valign: 'top', wrap: true, lineHeight: 1.4, x: Math.round(b.x + 56 * k), y: Math.round(b.y + 160 * k), w: Math.round(b.w - 112 * k), h: Math.round(200 * k) }),
            ];
        }],
        ['Toggle row', () => {
            const k = s(), y = state.height / 2 - 60 * k;
            return [
                makeLayer('text', { name: 'Toggle · label', text: 'Notifications', font: 'sans', size: Math.round(44 * k), align: 'left', x: Math.round(80 * k), y: Math.round(y), w: Math.round(state.width - 400 * k), h: Math.round(120 * k) }),
                kit('toggle-on', state.width - 220 * k, y, 140 * k, '#4f46e5', { name: 'Toggle · switch', h: Math.round(120 * k) }),
            ];
        }],
        ['Badge', () => [makeLayer('text', { name: 'Badge', text: 'NEW', size: Math.round(32 * s()), color: '#4f46e5', bgColor: '#ede9fe', bgPadding: Math.round(18 * s()), bgRadius: Math.round(40 * s()), letterSpacing: 2, ...centre(240 * s(), 60 * s()) })]],
        ['Avatar (user photo)', () => {
            const f = addInput('image', 'Profile photo');
            renderInputs();
            return [makeLayer('photo', { name: 'Avatar', bind: f.key, mask: 'circle', ...centre(220 * s(), 220 * s()) })];
        }],
        ['iPhone home indicator', () => [makeLayer('shape', { name: 'Home indicator', fill: '#111111', radius: Math.round(8 * s()), x: Math.round((state.width - 300 * s()) / 2), y: Math.round(state.height - 40 * s()), w: Math.round(300 * s()), h: Math.max(4, Math.round(12 * s())) })]],
        ['iPhone Dynamic Island', () => {
            const k = s();
            return [makeLayer('shape', { name: 'Dynamic Island', fill: '#000000', radius: Math.round(60 * k), x: Math.round((state.width - 370 * k) / 2), y: Math.round(32 * k), w: Math.round(370 * k), h: Math.round(108 * k) })];
        }],
        ['Android nav buttons', () => {
            const k = s(), bh = 132 * k, top = state.height - bh, c = '#3c3c43', slot = state.width / 3;
            const at = (i, size) => Math.round(slot * i + (slot - size) / 2);
            return [
                makeLayer('shape', { name: 'Android nav · bar', fill: '#ffffff', x: 0, y: Math.round(top), w: state.width, h: Math.round(bh) }),
                kit('chevron-left', at(0, 64 * k), top + 34 * k, 64 * k, c, { name: 'Android nav · back' }),
                makeLayer('shape', { name: 'Android nav · home', shape: 'ellipse', fill: '', stroke: c, strokeWidth: Math.max(2, Math.round(5 * k)), x: at(1, 56 * k), y: Math.round(top + 38 * k), w: Math.round(56 * k), h: Math.round(56 * k) }),
                makeLayer('shape', { name: 'Android nav · recents', fill: '', stroke: c, strokeWidth: Math.max(2, Math.round(5 * k)), radius: Math.round(6 * k), x: at(2, 50 * k), y: Math.round(top + 41 * k), w: Math.round(50 * k), h: Math.round(50 * k) }),
            ];
        }],
        ['Full background', () => [makeLayer('shape', { name: 'Background', fill: '#7c3aed', fill2: '#2563eb', gradient: 'diagonal', x: 0, y: 0, w: state.width, h: state.height, locked: true })]],
    ];

    /* Drawing & retouch: pencil (freehand), pen (click points), cover (hide part of the picture) */
    let tool = null;
    const drawStyle = { stroke: '#e11d48', width: 6, fill: false };
    const TOOL_HINTS = {
        pencil: 'Pencil: drag on the design to draw. Esc to stop.',
        pen: 'Pen: click to add points · double-click or Enter to finish · click the first point to close the shape · Esc to stop.',
        cover: 'Cover: drag a box over what to hide (a mark, a sticker, old text). It is painted with the colours around it.',
    };
    function setTool(kind) {
        clearLive();
        tool = kind ? { kind, points: [] } : null;
        els.stage.classList.toggle('is-drawing', !!kind);
        $$('[data-tool]', els.add).forEach((b) => b.classList.toggle('is-on', b.dataset.tool === kind));
        if (kind) { select([]); toast(TOOL_HINTS[kind]); }
    }
    const svgNS = 'http://www.w3.org/2000/svg';
    function liveLine(points) {
        if (!tool.svg || !tool.svg.isConnected) {
            tool.svg = document.createElementNS(svgNS, 'svg');
            tool.svg.setAttribute('class', 'ed-draw-live');
            tool.line = document.createElementNS(svgNS, 'polyline');
            tool.svg.append(tool.line);
            els.overlay.append(tool.svg);
        }
        tool.line.setAttribute('points', points.map((p) => `${p.x * zoom},${p.y * zoom}`).join(' '));
        tool.line.setAttribute('stroke', drawStyle.stroke);
        tool.line.setAttribute('stroke-width', Math.max(1, drawStyle.width * zoom));
    }
    function clearLive() {
        if (!tool) return;
        tool.svg?.remove();
        tool.svg = null;
        tool.points = [];
        tool.box?.remove();
        tool.box = null;
    }
    /** A drawing layer from points on the canvas (stored 0…1000 across its box) */
    function pathLayer(points, closed, smooth) {
        const pts = points.filter((p, i) => i === 0 || Math.hypot(p.x - points[i - 1].x, p.y - points[i - 1].y) > 0.5);
        if (pts.length < 2) return null;
        const step = Math.ceil(pts.length / 1500);
        const use = step > 1 ? pts.filter((_, i) => i % step === 0 || i === pts.length - 1) : pts;
        const xs = use.map((p) => p.x), ys = use.map((p) => p.y);
        const x0 = Math.min(...xs), y0 = Math.min(...ys);
        const w = Math.max(1, Math.round(Math.max(...xs) - x0)), hh = Math.max(1, Math.round(Math.max(...ys) - y0));
        return makeLayer('path', {
            name: closed ? 'Drawn shape' : 'Drawing', x: Math.round(x0), y: Math.round(y0), w, h: hh,
            points: use.flatMap((p) => [clamp(Math.round((p.x - x0) / w * 1000), 0, 1000), clamp(Math.round((p.y - y0) / hh * 1000), 0, 1000)]),
            stroke: drawStyle.stroke, strokeWidth: drawStyle.width, fill: closed && drawStyle.fill ? drawStyle.stroke : '', closed, smooth,
        });
    }
    function finishPen(closed) {
        if (!tool || tool.kind !== 'pen') return;
        const layer = pathLayer(tool.points, closed, false);
        clearLive();
        if (layer) { addLayers([layer], { selectThem: false }); toast('Drawn — keep drawing, or Esc to stop'); }
    }
    async function coverArea(r) {
        const x = Math.round(r.x), y = Math.round(r.y), w = Math.round(r.w), hh = Math.round(r.h);
        // The cover goes just above the top picture under the box (texts stay above it)
        let below = 0;
        state.layers.forEach((l, i) => { if (l.visible !== false && !['text', 'path'].includes(l.type) && l.x < x + w && l.x + l.w > x && l.y < y + hh && l.y + l.h > y) below = i + 1; });
        toast('Covering…');
        try {
            const response = await api(cfg.urls.cover, { method: 'POST', headers: { 'Content-Type': 'application/json' }, body: JSON.stringify({ design: design(), x, y, w, h: hh, below }) });
            const c = await response.json();
            state.layers.splice(below, 0, makeLayer('image', { name: 'Cover', asset: c.asset, fit: 'stretch', x: c.x, y: c.y, w: c.w, h: c.h }));
            commit(); refresh();
            toast('Covered. Move or resize the cover, or delete it to bring the picture back.', 'success');
        } catch { /* the error was shown */ }
    }
    els.overlay.addEventListener('pointerdown', (e) => {
        if (!tool || e.button !== 0) return;
        e.preventDefault(); e.stopImmediatePropagation();
        const p = stagePoint(e);
        if (tool.kind === 'pen') {
            const first = tool.points[0];
            if (first && tool.points.length > 2 && Math.hypot((p.x - first.x) * zoom, (p.y - first.y) * zoom) < 10) { finishPen(true); return; }
            tool.points.push(p);
            liveLine(tool.points);
            return;
        }
        tool.down = true;
        tool.points = [p];
        els.overlay.setPointerCapture(e.pointerId);
        if (tool.kind === 'cover') { tool.box = h('div', { class: 'ed-marquee ed-cover-box' }); els.overlay.append(tool.box); }
    }, true);
    els.overlay.addEventListener('pointermove', (e) => {
        if (!tool) return;
        const p = stagePoint(e);
        if (tool.kind === 'pen') { if (tool.points.length) liveLine([...tool.points, p]); return; }
        if (!tool.down) return;
        e.stopImmediatePropagation();
        if (tool.kind === 'pencil') {
            const last = tool.points[tool.points.length - 1];
            if (Math.hypot((p.x - last.x) * zoom, (p.y - last.y) * zoom) >= 2) { tool.points.push(p); liveLine(tool.points); }
        } else if (tool.box) {
            const s0 = tool.points[0];
            tool.rect = { x: Math.min(p.x, s0.x), y: Math.min(p.y, s0.y), w: Math.abs(p.x - s0.x), h: Math.abs(p.y - s0.y) };
            Object.assign(tool.box.style, { left: `${tool.rect.x * zoom}px`, top: `${tool.rect.y * zoom}px`, width: `${tool.rect.w * zoom}px`, height: `${tool.rect.h * zoom}px` });
        }
    }, true);
    els.overlay.addEventListener('pointerup', (e) => {
        if (!tool || !tool.down) return;
        e.stopImmediatePropagation();
        tool.down = false;
        if (tool.kind === 'pencil') {
            const layer = pathLayer(tool.points, false, true);
            clearLive();
            if (layer) addLayers([layer], { selectThem: false });
        } else if (tool.kind === 'cover') {
            const r = tool.rect;
            tool.rect = null;
            clearLive();
            if (r && r.w * zoom > 4 && r.h * zoom > 4) coverArea(r);
        }
    }, true);
    els.overlay.addEventListener('dblclick', (e) => { if (tool?.kind === 'pen') { e.preventDefault(); e.stopImmediatePropagation(); finishPen(false); } }, true);

    function drawTools() {
        const items = [['Pencil', 'pencil', 'pencil'], ['Pen', 'pen', 'pen'], ['Cover', 'cover', 'eraser']].map(([label, kind, ic]) => h('button', {
            type: 'button', class: `ed-add-item${tool?.kind === kind ? ' is-on' : ''}`, title: TOOL_HINTS[kind], dataset: { tool: kind },
            onclick: () => setTool(tool?.kind === kind ? null : kind),
        }, icon(ic, 22), h('span', {}, label)));
        const stroke = h('input', { type: 'color', class: 'ed-swatch', value: drawStyle.stroke, title: 'Pencil and pen colour' });
        stroke.addEventListener('input', () => { drawStyle.stroke = stroke.value; });
        const pick = h('button', { type: 'button', class: 'ed-star', title: 'Pick the colour from the design or the screen', onclick: async () => { const c = await pickColour(); if (c) { drawStyle.stroke = c; stroke.value = c; } } }, icon('pipette', 14));
        const width = h('input', { type: 'number', class: 'ed-input', min: 1, max: 200, value: drawStyle.width, title: 'Line width (px)' });
        width.addEventListener('change', () => { drawStyle.width = clamp(parseInt(width.value, 10) || 6, 1, 200); width.value = drawStyle.width; });
        const fill = h('input', { type: 'checkbox' });
        fill.checked = drawStyle.fill;
        fill.addEventListener('change', () => { drawStyle.fill = fill.checked; });
        return [
            h('div', { class: 'ed-add-grid' }, ...items),
            h('div', { class: 'ed-draw-opts' }, stroke, pick, h('label', { class: 'ed-field ed-num' }, h('span', {}, 'Width'), width),
                h('label', { class: 'ed-toggle' }, fill, h('span', { class: 'ed-toggle-track' }), 'Fill pen shapes')),
            h('p', { class: 'ed-hint' }, 'Draw on your own designs and pictures. Cover hides a part of a picture by painting it with the colours around it — use it on pictures you have the rights to.'),
        ];
    }

    function renderAddPanel() {
        const basic = h('div', { class: 'ed-add-grid' }, ...BASIC.map(([label, ic, make]) => h('button', {
            type: 'button', class: 'ed-add-item',
            onclick: () => { const made = make(); if (made) addLayers([made], { place: true }); },
        }, icon(ic, 22), h('span', {}, label))));

        const comps = h('div', { class: 'ed-comp-list' }, ...COMPONENTS.map(([label, make]) => h('button', {
            type: 'button', class: 'ed-comp', onclick: () => addLayers(make(), { place: true, grouped: true }),
        }, label, h('small', {}, '+'))));

        const search = h('input', { class: 'ed-input', type: 'search', placeholder: 'Search icons' });
        const grid = h('div', { class: 'ed-icon-grid' });
        const paint = () => {
            const q = search.value.trim().toLowerCase();
            grid.replaceChildren(...cfg.kit.filter((n) => !q || n.includes(q)).map((name) => h('button', {
                type: 'button', title: name,
                onclick: () => { const k = s(); addLayers([kit(name, (state.width - 96 * k) / 2, (state.height - 96 * k) / 2, 96 * k, '#111111')], { place: true }); },
            }, h('img', { src: kitThumb(name), alt: name }))));
        };
        search.addEventListener('input', paint);
        loadKitThumbs().then(paint);

        els.add.replaceChildren(
            h('h4', { class: 'ed-add-title' }, 'Basics'), basic,
            h('h4', { class: 'ed-add-title' }, 'Draw & retouch'), ...drawTools(),
            h('h4', { class: 'ed-add-title' }, 'App UI parts'), comps,
            h('h4', { class: 'ed-add-title' }, `Icons (${cfg.kit.length}) — tint any colour`), search, grid,
        );
    }

    /* 10. Asset picker & uploads ------------------------------------------------ */
    const assetCache = {};
    let kitThumbs = {};
    // One request for every icon thumbnail (the dev server handles one request at a time)
    const loadKitThumbs = async () => {
        if (!Object.keys(kitThumbs).length) kitThumbs = await (await api(cfg.urls.kitThumbs)).json();
        return kitThumbs;
    };
    const kitThumb = (name) => kitThumbs[name] || `${cfg.urls.kit}/${name}.png`;
    const assetUrl = (key) => (String(key).startsWith('kit:') ? kitThumb(String(key).slice(4)) : `${cfg.urls.assets.replace(/\/list$/, '')}/${key}/file`);

    async function loadAssets(kind, force = false) {
        if (!assetCache[kind] || force) {
            const response = await api(`${cfg.urls.assets}?kind=${kind}`);
            assetCache[kind] = await response.json();
        }
        return assetCache[kind];
    }

    function pickAsset(kind, done) {
        const dialog = els.picker;
        const grid = $('[data-picker-grid]', dialog);
        const search = $('[data-picker-search]', dialog);
        const upload = $('[data-picker-upload]', dialog);
        const tabs = $('[data-picker-tabs]', dialog);
        let tab = kind === 'video' ? 'video' : 'image';

        $('[data-picker-title]', dialog).textContent = kind === 'video' ? 'Choose a video' : 'Choose an image';
        upload.accept = kind === 'video' ? 'video/mp4,video/webm,video/quicktime' : 'image/png,image/jpeg,image/webp,image/gif';

        const tabList = kind === 'video' ? [['video', 'Videos']] : [['image', 'Uploaded images'], ['kit', 'UI icons']];
        const paintTabs = () => tabs.replaceChildren(...tabList.map(([key, label]) => h('button', { type: 'button', class: tab === key ? 'is-active' : '', onclick: () => { tab = key; paintTabs(); paint(); } }, label)));

        const choose = (value, meta) => { dialog.close(); done(value, meta); };
        const paint = async () => {
            const q = search.value.trim().toLowerCase();
            if (tab === 'kit') {
                await loadKitThumbs();
                grid.replaceChildren(...cfg.kit.filter((n) => !q || n.includes(q)).map((name) => h('button', { type: 'button', class: 'ed-pick is-icon', title: name, onclick: () => choose(`kit:${name}`, { width: 192, height: 192 }) },
                    h('img', { src: kitThumb(name), alt: '' }), h('span', {}, name))));
                return;
            }
            grid.replaceChildren(h('p', { class: 'ed-hint' }, 'Loading…'));
            const items = (await loadAssets(tab)).filter((a) => !q || a.name.toLowerCase().includes(q));
            grid.replaceChildren(...(items.length ? items.map((a) => h('button', { type: 'button', class: 'ed-pick', title: a.name, onclick: () => choose(String(a.id), a) },
                tab === 'video' ? h('video', { src: a.url, muted: true, preload: 'metadata' }) : h('img', { src: a.url, alt: '', loading: 'lazy' }),
                h('span', {}, a.name))) : [h('p', { class: 'ed-hint' }, 'Nothing here yet — upload a file.')]));
        };

        search.value = '';
        search.oninput = paint;
        upload.value = '';
        upload.onchange = async () => {
            if (!upload.files.length) return;
            const saved = await uploadFiles(Array.from(upload.files));
            await loadAssets(tab === 'kit' ? 'image' : tab, true);
            if (saved.length === 1) choose(String(saved[0].id), saved[0]); else paint();
        };
        paintTabs();
        paint();
        dialog.showModal();
    }

    async function uploadFiles(files) {
        const form = new FormData();
        files.forEach((f) => form.append('files[]', f));
        toast('Uploading…');
        const response = await api(cfg.urls.upload, { method: 'POST', body: form });
        const saved = await response.json();
        toast(`${saved.length} file(s) uploaded`, 'success');
        delete assetCache.image;
        delete assetCache.video;
        return saved;
    }

    function addImage(asset, meta = {}, at = null) {
        const mw = meta.width || 400, mh = meta.height || 400;
        const scale = Math.min(1, (state.width * 0.6) / mw, (state.height * 0.6) / mh);
        const w = Math.max(1, Math.round(mw * scale)), hh = Math.max(1, Math.round(mh * scale));
        const pos = at ? { x: Math.round(at.x - w / 2), y: Math.round(at.y - hh / 2), w, h: hh } : centre(w, hh);
        addLayers([makeLayer('image', { name: meta.name || 'Image', asset, ...pos })]);
    }

    function naturalSize(layer) {
        const img = new Image();
        img.onload = () => {
            layer.w = img.naturalWidth;
            layer.h = img.naturalHeight;
            commit();
            refresh();
        };
        const key = String(layer.asset);
        img.src = key.startsWith('kit:') ? `${cfg.urls.kit}/${key.slice(4)}.png` : assetUrl(key);
    }

    async function uploadAndAdd(files, at = null) {
        const images = files.filter((f) => f.type.startsWith('image/'));
        if (!images.length) return;
        const saved = await uploadFiles(images);
        saved.forEach((a) => addImage(String(a.id), a, at));
    }

    els.wrap.addEventListener('dragover', (e) => { if (e.dataTransfer?.types.includes('Files')) { e.preventDefault(); els.wrap.classList.add('is-drop'); } });
    els.wrap.addEventListener('dragleave', (e) => { if (e.target === els.wrap) els.wrap.classList.remove('is-drop'); });
    els.wrap.addEventListener('drop', (e) => {
        els.wrap.classList.remove('is-drop');
        if (!e.dataTransfer?.files.length) return;
        e.preventDefault();
        uploadAndAdd(Array.from(e.dataTransfer.files), stagePoint(e));
    });

    /* 11. Video frames ------------------------------------------------------------ */
    function videoSection(layer) {
        const wrap = section('Video');
        if (!layer.asset) {
            wrap.append(button('Choose video…', () => pickAsset('video', (a) => { layer.asset = a; layer.poster = ''; commit(); refresh(); })));
            return wrap;
        }
        const video = h('video', { class: 'ed-video', src: assetUrl(layer.asset), muted: true, playsInline: true, preload: 'auto' });
        const slider = h('input', { type: 'range', min: 0, max: 1, step: 0.01, value: layer.frameTime || 0, class: 'ed-range' });
        const time = h('span', { class: 'ed-hint' }, `${(layer.frameTime || 0).toFixed(2)} s`);

        video.addEventListener('loadedmetadata', () => {
            slider.max = video.duration.toFixed(2);
            video.currentTime = Math.min(layer.frameTime || 0.05, video.duration);
        });
        video.addEventListener('seeked', () => {
            if (!layer.poster && !capture.busy) capture();
        });
        slider.addEventListener('input', () => { video.currentTime = parseFloat(slider.value); time.textContent = `${parseFloat(slider.value).toFixed(2)} s`; });

        async function capture() {
            if (!video.videoWidth) return;
            capture.busy = true;
            const canvas = document.createElement('canvas');
            canvas.width = video.videoWidth; canvas.height = video.videoHeight;
            canvas.getContext('2d').drawImage(video, 0, 0);
            const blob = await new Promise((r) => canvas.toBlob(r, 'image/png'));
            try {
                const [saved] = await uploadFiles([new File([blob], `video-frame-${video.currentTime.toFixed(2)}s.png`, { type: 'image/png' })]);
                layer.poster = String(saved.id);
                layer.frameTime = Math.round(video.currentTime * 100) / 100;
                commit();
                requestRender(0);
                toast('Frame set — this is what users will get', 'success');
            } finally { capture.busy = false; }
        }

        wrap.append(
            video, slider, time,
            button('Use this frame', capture, 'ed-btn-primary'),
            h('p', { class: 'ed-hint' }, 'Downloads are PNG/JPG images, so the chosen frame is what appears in the final image.'),
            button('Change video…', () => pickAsset('video', (a) => { layer.asset = a; layer.poster = ''; commit(); refresh(); })),
        );
        return wrap;
    }

    /* 12. Save, publish, variants ---------------------------------------------- */
    async function save() {
        els.save.disabled = true;
        els.saveLabel.textContent = 'Saving…';
        try {
            const response = await api(cfg.urls.save, {
                method: 'PUT',
                headers: { 'Content-Type': 'application/json' },
                body: JSON.stringify({ name: state.name, description: state.description, category_id: state.category_id, design: design() }),
            });
            const data = await response.json();
            state.layers = data.layers;
            state.fields = data.fields;
            renderInputs();
            selected = selected.filter((id) => byId(id));
            history.stack[history.index] = snapshot();
            setDirty(false);
            drawBoxes();
            renderLayers();
            renderProps();
            toast(`Saved at ${data.savedAt}${status === 'published' ? ' — live for users' : ''}`, 'success');
            return true;
        } catch (e) {
            setDirty(true);
            return false;
        } finally {
            els.save.disabled = false;
        }
    }
    els.save.addEventListener('click', save);

    function paintStatus() {
        const live = status === 'published';
        els.status.textContent = live ? 'Live' : 'Draft';
        els.status.dataset.live = live ? '1' : '0';
        els.publish.textContent = live ? 'Unpublish' : 'Publish';
        els.publish.classList.toggle('ed-btn-success', !live);
    }

    els.publish.addEventListener('click', async () => {
        if (dirty && !(await save())) return;
        const response = await api(cfg.urls.publish, {
            method: 'POST',
            headers: { 'Content-Type': 'application/json' },
            body: JSON.stringify({ live: status !== 'published' }),
        });
        const data = await response.json();
        status = data.status;
        paintStatus();
        toast(data.message, 'success');
    });

    $('[data-new-variant]').addEventListener('click', async () => {
        if (dirty && !(await save())) return;
        const response = await api(cfg.urls.variant, { method: 'POST' });
        const data = await response.json();
        location.href = data.url;
    });

    $('[data-details]').href = cfg.urls.details + (T.isVariant ? `#variant-${T.id}` : '');
    $('[data-delete-variant]')?.addEventListener('click', async () => {
        if (!confirm(`Delete the variant “${state.name}”? This cannot be undone.`)) return;
        dirty = false;
        const response = await api(cfg.urls.destroy, { method: 'DELETE' });
        const data = await response.json();
        location.href = data.url;
    });

    els.family.replaceChildren(...cfg.family.map((t, i) => h('option', { value: t.url, selected: t.current }, `${i === 0 ? 'Main' : `Variant ${i}`}: ${t.name}${t.status === 'published' ? ' ●' : ''}`)));
    els.family.addEventListener('change', () => { location.href = els.family.value; });

    els.name.value = state.name;
    els.name.addEventListener('input', () => { state.name = els.name.value; setDirty(true); const f = $('[data-key="canvas.name"]', els.props); if (f) f.value = state.name; });

    els.userView.href = cfg.urls.userView + (T.isVariant ? `?v=${encodeURIComponent(T.slug)}` : '');

    window.addEventListener('beforeunload', (e) => { if (dirty) { e.preventDefault(); e.returnValue = ''; } });

    els.undo.addEventListener('click', undo);
    els.redo.addEventListener('click', redo);
    $('[data-help]').addEventListener('click', () => $('[data-help-dialog]').showModal());
    $('[data-export]').href = cfg.urls.export;

    /* Version history: every save is kept; restoring loads it here (undoable) */
    $('[data-history]').addEventListener('click', async () => {
        const dialog = $('[data-history-dialog]');
        const list = $('[data-history-list]', dialog);
        list.replaceChildren(h('p', { class: 'ed-hint' }, 'Loading…'));
        dialog.showModal();
        const versions = await (await api(cfg.urls.versions)).json();
        if (!versions.length) {
            list.replaceChildren(h('p', { class: 'ed-empty' }, 'No saved versions yet. Each time you press Save, a version is kept here.'));
            return;
        }
        list.replaceChildren(...versions.map((v, i) => h('div', { class: 'ed-version' },
            h('div', {},
                h('strong', {}, i === 0 ? `${v.at} · latest save` : v.at),
                h('small', {}, `${v.ago}${v.by ? ` · ${v.by}` : ''} · ${v.layers} layers · ${v.inputs} inputs · ${v.size}`)),
            i === 0 && !dirty ? h('span', { class: 'ed-hint' }, 'Current') : h('button', {
                type: 'button', class: 'ed-btn',
                onclick: async () => {
                    const d = await (await api(v.design)).json();
                    Object.assign(state, { width: d.width, height: d.height, background: d.background, fields: d.fields, layers: d.layers });
                    selected = [];
                    commit();
                    refresh();
                    renderInputs();
                    fitZoom();
                    dialog.close();
                    toast('Version restored — press Save to keep it (or Undo)', 'success');
                },
            }, 'Restore'))));
    });

    /* 13. Zoom & mobile ---------------------------------------------------------- */
    function setZoom(z) {
        zoom = clamp(Math.round(z * 1000) / 1000, 0.05, 4);
        layoutStage();
        requestRender(120);
    }

    function fitZoom() {
        const r = els.wrap.getBoundingClientRect();
        setZoom(Math.min((r.width - 64) / state.width, (r.height - 96) / state.height, 1));
    }

    $$('[data-zoom]').forEach((b) => b.addEventListener('click', () => {
        if (b.dataset.zoom === 'in') setZoom(zoom * 1.25);
        else if (b.dataset.zoom === 'out') setZoom(zoom / 1.25);
        else fitZoom();
    }));

    els.wrap.addEventListener('wheel', (e) => {
        if (!e.ctrlKey && !e.metaKey) return;
        e.preventDefault();
        setZoom(zoom * (e.deltaY < 0 ? 1.1 : 1 / 1.1));
    }, { passive: false });

    function showMobile(which) {
        document.body.dataset.mobile = which;
        $$('[data-mobile]').forEach((b) => b.classList.toggle('is-active', b.dataset.mobile === which));
    }
    $$('[data-mobile]').forEach((b) => b.addEventListener('click', () => showMobile(b.dataset.mobile)));

    let resizeTimer = null;
    window.addEventListener('resize', () => { clearTimeout(resizeTimer); resizeTimer = setTimeout(fitZoom, 200); });

    /* 14. Start ------------------------------------------------------------------- */
    paintStatus();
    renderAddPanel();
    history.stack = [snapshot()];
    history.index = 0;
    updateUndo();
    setDirty(false);
    showMobile('canvas');
    layoutStage();
    renderLayers();
    renderInputs();
    renderProps();
    fitZoom();
})();
