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
        text: { text: 'Your text', font: 'sans-bold', size: 64, color: '#111111', align: 'center', valign: 'middle', lineHeight: 1.2, letterSpacing: 0, uppercase: false, wrap: false, fit: 'none', strokeColor: '', strokeWidth: 0, shadowColor: '', shadowX: 0, shadowY: 0, shadowBlur: 0, bgColor: '', bgPadding: 0, bgRadius: 0 },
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
        wrap.append(picker, code, op, h('small', {}, '%'));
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

    function fontChooser() {
        const option = (f) => h('option', { value: f.key }, f.label);
        const brand = cfg.fonts.filter((f) => brandFonts.includes(f.key));
        const select = h('select', { class: 'ed-input', dataset: { key: 'font' } });
        if (brand.length) {
            const mine = h('optgroup', { label: 'Brand fonts' }, ...brand.map(option));
            const all = h('optgroup', { label: 'All fonts' }, ...cfg.fonts.filter((f) => !brandFonts.includes(f.key)).map(option));
            select.append(mine, all);
        } else {
            select.append(...cfg.fonts.map(option));
        }
        select.value = valueOf('font') ?? 'sans';
        select.addEventListener('change', () => apply('font', select.value, { final: true }));

        const current = () => select.value;
        const isBrand = brandFonts.includes(current());
        const star = h('button', {
            type: 'button',
            class: `ed-star${isBrand ? ' is-on' : ''}`,
            title: isBrand ? 'Remove from brand fonts' : 'Add to brand fonts (shown first in every template)',
            onclick: () => saveBrandFonts(brandFonts.includes(current()) ? brandFonts.filter((k) => k !== current()) : [...brandFonts, current()]),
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
            fonts.forEach((a) => { if (!cfg.fonts.some((f) => f.key === `asset:${a.id}`)) cfg.fonts.push({ key: `asset:${a.id}`, label: a.name }); });
            apply('font', `asset:${fonts[fonts.length - 1].id}`, { final: true });
            renderProps();
            toast(fonts.length > 1 ? `${fonts.length} fonts added` : `Font “${fonts[0].name}” added`, 'success');
        });
        const addFont = h('button', { type: 'button', class: 'ed-star ed-font-add', title: 'Upload a font (TTF or OTF)', 'aria-label': 'Upload a font', onclick: () => fontFile.click() }, '+');
        return h('div', { class: 'ed-field ed-wide' }, h('span', {}, 'Font'), h('div', { class: 'ed-font-row' }, select, star, addFont, fontFile));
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
                row(toggle('Wrap lines', 'wrap'), toggle('UPPERCASE', 'uppercase')),
                toggle('Shrink long text to fit the box', 'fit', { on: 'shrink', off: 'none' }),
            ));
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
        random_phone: () => ({ networks: Object.keys(cfg.phoneNetworks || {}), codes: [], phone_format: 'dash', mask: true }),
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
                el.addEventListener('change', () => { f[prop] = typeof fallback === 'number' ? parseInt(el.value, 10) : el.value; changed(); });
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
                box.addEventListener('change', () => { f[prop] = box.checked; changed(); });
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
                rows.push(row(field('Shown as', pick('phone_format', cfg.phoneFormats || {}, 'dash')), flag('mask', 'Hide middle digits (0301-***5678)')));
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
                if (f.type === 'date') rows.push(field('Shown as', pick('format', cfg.dateFormats, 'd M Y')));
                if (f.type === 'time' || f.type === 'random_time') rows.push(field('Shown as', pick('format', cfg.timeFormats, 'h:i A')));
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
            );
        });

        panel.replaceChildren(
            h('p', { class: 'ed-hint ed-intro' }, 'Inputs are the form users fill in — e.g. Name, Phone, Address, Photo. Use them in texts as {{key}} (one input can appear in many places). Everything else in the design stays locked.'),
            h('h4', { class: 'ed-add-title' }, 'Quick add'),
            h('div', { class: 'ed-chips' }, ...PRESETS.map(([label, type, name]) => h('button', {
                type: 'button', class: 'ed-chip ed-chip-add',
                onclick: () => { const f = addInput(type, name); commit(); renderInputs(); requestRender(0); toast(`Input {{${f.key}}} added — now add it to the design`); },
            }, `+ ${label}`)),
            h('button', { type: 'button', class: 'ed-chip ed-chip-add', onclick: () => { addInput('text', 'Input'); commit(); renderInputs(); } }, '+ Custom')),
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

    const TYPE_LABEL = { text: 'Text', shape: 'Shape', image: 'Image', photo: 'Photo slot', video: 'Video frame' };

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
