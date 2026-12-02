(() => {
    if (window.__alphaLinkEditorFindReplaceInit) return;
    window.__alphaLinkEditorFindReplaceInit = true;

    const style = document.createElement('style');
    style.textContent = `
        .al-find-bar {
            display: none;
            flex-wrap: wrap;
            align-items: center;
            gap: 6px;
            padding: 7px 10px;
            margin: 6px 0;
            border-radius: 10px;
            border: 1px solid #d4ccfb;
            background: #f7f5ff;
            color: #1c1b3a;
            font-size: 12px;
            box-shadow: 0 4px 14px rgba(34, 28, 74, 0.08);
            z-index: 25;
        }
        .al-find-bar.is-open { display: flex; }
        html[data-command-theme='dark'] .al-find-bar {
            background: #131f3f;
            border-color: #364778;
            color: #eef2ff;
            box-shadow: 0 6px 18px rgba(0, 0, 0, 0.35);
        }
        .al-find-badge {
            font-size: 10px;
            font-weight: 800;
            letter-spacing: .04em;
            text-transform: uppercase;
            padding: 2px 6px;
            border-radius: 6px;
            background: #6f42c1;
            color: #fff;
            user-select: none;
        }
        .al-find-group {
            display: inline-flex;
            align-items: center;
            gap: 4px;
            flex: 1 1 200px;
            min-width: 170px;
        }
        .al-find-bar input[type="text"] {
            flex: 1 1 auto;
            min-width: 110px;
            height: 28px;
            padding: 2px 8px;
            border-radius: 7px;
            border: 1px solid #cfc7f4;
            background: #fff;
            color: #101746;
            font-size: 12px;
        }
        html[data-command-theme='dark'] .al-find-bar input[type="text"] {
            background: #0d1630;
            border-color: #394a7e;
            color: #f3f6ff;
        }
        .al-find-count {
            font-size: 11px;
            font-weight: 600;
            color: #63678a;
            min-width: 56px;
            text-align: center;
            white-space: nowrap;
        }
        html[data-command-theme='dark'] .al-find-count { color: #a7b4d9; }
        .al-find-btn {
            height: 28px;
            padding: 0 8px;
            border-radius: 7px;
            border: 1px solid #d4ccfb;
            background: #fff;
            color: #2f2a5b;
            font-size: 11px;
            font-weight: 700;
            cursor: pointer;
            display: inline-flex;
            align-items: center;
            justify-content: center;
            white-space: nowrap;
        }
        .al-find-btn:hover { background: #ebe5ff; }
        .al-find-btn.is-active { background: #6f42c1; border-color: #6f42c1; color: #fff; }
        html[data-command-theme='dark'] .al-find-btn {
            background: #1a284e;
            border-color: #3d4f84;
            color: #e6ecff;
        }
        html[data-command-theme='dark'] .al-find-btn:hover { background: #26386b; }
        html[data-command-theme='dark'] .al-find-btn.is-active { background: #7b4ce2; border-color: #7b4ce2; color: #fff; }
        .al-find-replace-row { display: none; align-items: center; gap: 4px; flex: 1 1 240px; }
        .al-find-bar.is-replace .al-find-replace-row { display: inline-flex; }
    `;
    document.head.appendChild(style);

    const resolveTarget = (el) => {
        if (!el || !(el instanceof Element)) return null;
        const aceRoot = el.closest('.ace_editor');
        if (aceRoot && window.ace) {
            const id = aceRoot.id || '';
            if (/header|body/i.test(id)) {
                try {
                    const editor = window.ace.edit(aceRoot);
                    return {
                        type: 'ace',
                        key: id,
                        label: /header/i.test(id) ? 'Header' : 'Body',
                        node: aceRoot,
                        editor,
                    };
                } catch {}
            }
        }
        const textarea = el.closest('textarea');
        if (textarea) {
            const ident = `${textarea.id || ''} ${textarea.name || ''}`;
            if (/header|body/i.test(ident)) {
                return {
                    type: 'textarea',
                    key: textarea.id || textarea.name || 'textarea',
                    label: /header/i.test(ident) ? 'Header' : 'Body',
                    node: textarea,
                    textarea,
                };
            }
        }
        return null;
    };

    const bars = new WeakMap();

    const getMatches = (text, query, caseSensitive) => {
        if (!query) return [];
        const hay = caseSensitive ? text : text.toLowerCase();
        const needle = caseSensitive ? query : query.toLowerCase();
        const indices = [];
        let pos = 0;
        while (pos <= hay.length - needle.length) {
            const idx = hay.indexOf(needle, pos);
            if (idx === -1) break;
            indices.push(idx);
            pos = idx + Math.max(1, needle.length);
        }
        return indices;
    };

    const getOrCreateBar = (target) => {
        const keyNode = target.node;
        if (bars.has(keyNode)) return bars.get(keyNode);

        const bar = document.createElement('div');
        bar.className = 'al-find-bar';
        bar.setAttribute('role', 'region');
        bar.setAttribute('aria-label', `${target.label} Find and Replace`);
        bar.innerHTML = `
            <span class="al-find-badge">${target.label}</span>
            <div class="al-find-group">
                <input type="text" class="al-find-input" placeholder="Find in ${target.label}…" aria-label="Find in ${target.label}">
                <span class="al-find-count">0 / 0</span>
                <button type="button" class="al-find-btn al-find-prev" title="Previous match (Shift+Enter)" aria-label="Previous match">&uarr;</button>
                <button type="button" class="al-find-btn al-find-next" title="Next match (Enter)" aria-label="Next match">&darr;</button>
                <button type="button" class="al-find-btn al-find-case" title="Match case" aria-pressed="false">Aa</button>
            </div>
            <div class="al-find-replace-row">
                <input type="text" class="al-replace-input" placeholder="Replace with…" aria-label="Replace in ${target.label}">
                <button type="button" class="al-find-btn al-replace-one">Replace</button>
                <button type="button" class="al-find-btn al-replace-all">All</button>
            </div>
            <button type="button" class="al-find-btn al-toggle-replace" title="Toggle Replace (Ctrl+H)">Replace</button>
            <button type="button" class="al-find-btn al-find-close" title="Close (Esc)" aria-label="Close">&times;</button>
        `;

        target.node.parentNode.insertBefore(bar, target.node);

        const findInput = bar.querySelector('.al-find-input');
        const replaceInput = bar.querySelector('.al-replace-input');
        const countEl = bar.querySelector('.al-find-count');
        const caseBtn = bar.querySelector('.al-find-case');
        const toggleReplaceBtn = bar.querySelector('.al-toggle-replace');

        const state = { caseSensitive: false, currentIndex: -1, matches: [] };

        const readText = () => (target.type === 'ace' ? target.editor.getValue() : target.textarea.value);

        const selectRange = (start, end) => {
            if (target.type === 'ace') {
                const doc = target.editor.session.getDocument();
                const startPos = doc.indexToPosition(start, 0);
                const endPos = doc.indexToPosition(end, 0);
                const Range = window.ace.require('ace/range').Range;
                target.editor.selection.setRange(new Range(startPos.row, startPos.column, endPos.row, endPos.column));
                target.editor.scrollToLine(startPos.row, true, false, () => {});
            } else {
                const ta = target.textarea;
                ta.focus();
                ta.setSelectionRange(start, end);
                const linesBefore = ta.value.slice(0, start).split('\n').length;
                const lineHeight = parseFloat(getComputedStyle(ta).lineHeight) || 18;
                ta.scrollTop = Math.max(0, (linesBefore - 3) * lineHeight);
            }
        };

        const refreshMatches = (jumpToIndex = null) => {
            const q = findInput.value;
            state.matches = getMatches(readText(), q, state.caseSensitive);
            if (state.matches.length === 0) {
                state.currentIndex = -1;
                countEl.textContent = q ? '0 / 0' : '0 / 0';
                return;
            }
            if (jumpToIndex !== null) {
                state.currentIndex = ((jumpToIndex % state.matches.length) + state.matches.length) % state.matches.length;
            } else if (state.currentIndex < 0 || state.currentIndex >= state.matches.length) {
                state.currentIndex = 0;
            }
            countEl.textContent = `${state.currentIndex + 1} / ${state.matches.length}`;
            const start = state.matches[state.currentIndex];
            selectRange(start, start + q.length);
            findInput.focus();
        };

        const step = (delta) => {
            if (!findInput.value) return;
            if (state.matches.length === 0) {
                refreshMatches(0);
                return;
            }
            refreshMatches(state.currentIndex + delta);
        };

        const replaceOne = () => {
            const q = findInput.value;
            if (!q) return;
            if (state.matches.length === 0) {
                refreshMatches(0);
                return;
            }
            const idx = state.currentIndex >= 0 ? state.currentIndex : 0;
            const start = state.matches[idx];
            const rep = replaceInput.value;
            if (target.type === 'ace') {
                const doc = target.editor.session.getDocument();
                const Range = window.ace.require('ace/range').Range;
                const s = doc.indexToPosition(start, 0);
                const e = doc.indexToPosition(start + q.length, 0);
                target.editor.session.replace(new Range(s.row, s.column, e.row, e.column), rep);
            } else {
                const ta = target.textarea;
                ta.setRangeText(rep, start, start + q.length, 'end');
                ta.dispatchEvent(new Event('input', { bubbles: true }));
            }
            refreshMatches(idx);
        };

        const replaceAll = () => {
            const q = findInput.value;
            if (!q) return;
            const text = readText();
            const matches = getMatches(text, q, state.caseSensitive);
            if (matches.length === 0) return;
            const rep = replaceInput.value;
            const escaped = q.replace(/[.*+?^${}()|[\]\\]/g, '\\$&');
            const regex = new RegExp(escaped, state.caseSensitive ? 'g' : 'gi');
            const nextText = text.replace(regex, () => rep);
            if (target.type === 'ace') {
                target.editor.session.setValue(nextText, -1);
            } else {
                target.textarea.value = nextText;
                target.textarea.dispatchEvent(new Event('input', { bubbles: true }));
            }
            refreshMatches(0);
        };

        const closeBar = () => {
            bar.classList.remove('is-open');
            if (target.type === 'ace') {
                target.editor.focus();
            } else {
                target.textarea.focus();
            }
        };

        findInput.addEventListener('input', () => refreshMatches(0));
        findInput.addEventListener('keydown', (e) => {
            if (e.key === 'Enter') {
                e.preventDefault();
                step(e.shiftKey ? -1 : 1);
            } else if (e.key === 'Escape') {
                e.preventDefault();
                closeBar();
            }
        });
        replaceInput.addEventListener('keydown', (e) => {
            if (e.key === 'Enter') {
                e.preventDefault();
                replaceOne();
            } else if (e.key === 'Escape') {
                e.preventDefault();
                closeBar();
            }
        });
        bar.querySelector('.al-find-prev').addEventListener('click', () => step(-1));
        bar.querySelector('.al-find-next').addEventListener('click', () => step(1));
        caseBtn.addEventListener('click', () => {
            state.caseSensitive = !state.caseSensitive;
            caseBtn.classList.toggle('is-active', state.caseSensitive);
            caseBtn.setAttribute('aria-pressed', String(state.caseSensitive));
            refreshMatches(0);
        });
        toggleReplaceBtn.addEventListener('click', () => {
            const isRep = bar.classList.toggle('is-replace');
            if (isRep) replaceInput.focus();
        });
        bar.querySelector('.al-replace-one').addEventListener('click', replaceOne);
        bar.querySelector('.al-replace-all').addEventListener('click', replaceAll);
        bar.querySelector('.al-find-close').addEventListener('click', closeBar);

        const api = {
            open(replaceMode) {
                bar.classList.add('is-open');
                bar.classList.toggle('is-replace', Boolean(replaceMode));
                let selected = '';
                if (target.type === 'ace') {
                    selected = target.editor.getSelectedText() || '';
                } else {
                    const ta = target.textarea;
                    selected = ta.value.slice(ta.selectionStart, ta.selectionEnd);
                }
                if (selected && !selected.includes('\n')) {
                    findInput.value = selected;
                }
                if (findInput.value) {
                    refreshMatches(0);
                }
                if (replaceMode && findInput.value) {
                    replaceInput.focus();
                    replaceInput.select();
                } else {
                    findInput.focus();
                    findInput.select();
                }
            },
            close: closeBar,
        };

        bars.set(keyNode, api);
        return api;
    };

    document.addEventListener('keydown', (event) => {
        if (!(event.ctrlKey || event.metaKey) || event.altKey) return;
        const key = String(event.key || '').toLowerCase();
        if (key !== 'f' && key !== 'h') return;

        const active = document.activeElement;
        const barHost = active?.closest?.('.al-find-bar');
        let target = resolveTarget(active);
        if (!target && barHost?.nextElementSibling) {
            target = resolveTarget(barHost.nextElementSibling);
        }
        if (!target) return;

        event.preventDefault();
        event.stopPropagation();
        getOrCreateBar(target).open(key === 'h');
    }, true);
})();
