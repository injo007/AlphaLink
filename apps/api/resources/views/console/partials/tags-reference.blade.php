@php
    $tagGroups = [
        [
            'key' => 'smtp',
            'title' => 'SMTP & Workspace Account Tags',
            'icon' => 'fa-at',
            'items' => [
                ['tag' => '[smtp]', 'desc' => 'Selected SMTP / Workspace email or username', 'example' => 'albertin.jinno@gmail.com'],
                ['tag' => '[smtp_name]', 'desc' => 'Full display name from Google Workspace profile or formatted alias', 'example' => 'Nolberto Cubillos / albertin jinno'],
                ['tag' => '[user]', 'desc' => 'Local part / alias before @ in selected SMTP', 'example' => 'albertin.jinno'],
                ['tag' => '[api_main_domain]', 'desc' => 'Root domain after @ in selected SMTP', 'example' => 'gmail.com'],
                ['tag' => '[brand_api]', 'desc' => 'Full domain (with subdomains) after @ in selected SMTP', 'example' => 'mail.gmail.com'],
            ],
        ],
        [
            'key' => 'server',
            'title' => 'Server, IP & DNS Tags',
            'icon' => 'fa-server',
            'items' => [
                ['tag' => '[ip]', 'desc' => 'Selected outbound IPv4 address', 'example' => '164.92.149.59'],
                ['tag' => '[server]', 'desc' => 'Selected server name', 'example' => 'DIGI_AK MED_'],
                ['tag' => '[main_domain]', 'desc' => 'Server primary domain', 'example' => 'binarypro.space'],
                ['tag' => '[domain]', 'desc' => 'Selected IP domain with TLD', 'example' => 'binarypro.space'],
                ['tag' => '[domain_sld]', 'desc' => 'Selected IP domain without TLD', 'example' => 'binarypro'],
                ['tag' => '[rdns]', 'desc' => 'Reverse DNS (PTR) hostname', 'example' => 'mail.binarypro.space'],
                ['tag' => '[ids]', 'desc' => 'Server ID', 'example' => '2f5a46f3-...'],
                ['tag' => '[idd]', 'desc' => 'Domain ID', 'example' => '45075e7e-...'],
                ['tag' => '[idi]', 'desc' => 'IP ID', 'example' => '104'],
                ['tag' => '[ide]', 'desc' => 'Recipient Email ID', 'example' => '8821'],
            ],
        ],
        [
            'key' => 'recipient',
            'title' => 'Recipient, Header & Tracking Tags',
            'icon' => 'fa-envelope',
            'items' => [
                ['tag' => '[to]', 'desc' => 'Destination recipient email address', 'example' => 'john.doe@yahoo.com'],
                ['tag' => '[name]', 'desc' => 'Recipient username before @', 'example' => 'john.doe'],
                ['tag' => '__Fname__', 'desc' => 'Recipient first name (falls back to alias)', 'example' => 'John'],
                ['tag' => '__Lname__', 'desc' => 'Recipient last name (falls back to alias)', 'example' => 'Doe'],
                ['tag' => '[from]', 'desc' => 'Random From header value', 'example' => 'Support <info@domain.com>'],
                ['tag' => '[subject]', 'desc' => 'Random Subject line', 'example' => 'Your weekly update'],
                ['tag' => '[date]', 'desc' => 'Current RFC 2822 timestamp', 'example' => 'Sat, 05 Dec 2026 16:50:00 +0000'],
                ['tag' => '[negative]', 'desc' => 'Negative token file content', 'example' => '(negative block)'],
                ['tag' => '[tag]', 'desc' => 'Reply-tag extractor (live campaigns)', 'example' => 'tag-49182'],
                ['tag' => '#[token]', 'desc' => 'Tracking token for click/open/unsub links', 'example' => 'a8f3d9c1...'],
                ['tag' => '[click_url]', 'desc' => 'Tracked offer click URL', 'example' => 'https://domain.com/c/...'],
                ['tag' => '[open_url]', 'desc' => 'Tracked open pixel URL', 'example' => 'https://domain.com/o/...'],
                ['tag' => '[unsub]', 'desc' => 'Unsubscribe link (also [unsubscribe], [optout])', 'example' => 'https://domain.com/u/...'],
            ],
        ],
        [
            'key' => 'random',
            'title' => 'Random, Boundary, Spin & Placeholders',
            'icon' => 'fa-random',
            'items' => [
                ['tag' => '[rnd]', 'desc' => '18 random alphanumeric characters', 'example' => 'k9P2mX7qL4vR8wN1zB'],
                ['template' => '[rndn_{N}]', 'default' => 5, 'min' => 1, 'max' => 10000, 'desc' => 'Random digits (0–9) of length N', 'example' => '49281'],
                ['template' => '[rnda_{N}]', 'default' => 10, 'min' => 1, 'max' => 10000, 'desc' => 'Random letters & digits of length N', 'example' => 'a7K9mP2xQ4'],
                ['template' => '[rndl_{N}]', 'default' => 8, 'min' => 1, 'max' => 10000, 'desc' => 'Random lowercase letters of length N', 'example' => 'qwertasd'],
                ['template' => '[rndu_{N}]', 'default' => 8, 'min' => 1, 'max' => 10000, 'desc' => 'Random uppercase letters of length N', 'example' => 'QWERTASD'],
                ['template' => '[rndlu_{N}]', 'default' => 8, 'min' => 1, 'max' => 10000, 'desc' => 'Random mixed-case letters of length N', 'example' => 'aBcDeFgH'],
                ['template' => '[rndln_{N}]', 'default' => 8, 'min' => 1, 'max' => 10000, 'desc' => 'Random lowercase + digits of length N', 'example' => 'a9b2c7d4'],
                ['template' => '[rndun_{N}]', 'default' => 8, 'min' => 1, 'max' => 10000, 'desc' => 'Random uppercase + digits of length N', 'example' => 'A9B2C7D4'],
                ['template' => '[rnds_{N}]', 'default' => 5, 'min' => 1, 'max' => 10000, 'desc' => 'Random symbols of length N', 'example' => '!@#%&'],
                ['tag' => '[boundary]', 'desc' => 'Static 30-char boundary (or [bnd])', 'example' => 'm9K2pQ8xL4vR1nZ...'],
                ['template' => '[bnda_{N}]', 'default' => 16, 'min' => 1, 'max' => 10000, 'desc' => 'Fixed-length alphanumeric boundary (also bndn, bndl, bndu)', 'example' => 'a7K9mP2xQ4vR8wN1'],
                ['template' => '[placeholder{N}]', 'default' => 1, 'min' => 1, 'max' => 100, 'desc' => 'Rotates through Placeholders row N', 'example' => 'Row value'],
                ['template' => '[Ingreek_{N}]', 'default' => 5, 'min' => 1, 'max' => 1000, 'desc' => 'Random Greek chars (also Ingarabic, Inglatin, Ingchinese, Ingemojicons)', 'example' => 'αβγδε'],
                ['tag' => '[text:a|b|c]', 'desc' => 'Spintax — picks one option at random', 'example' => 'b'],
                ['tag' => '[base64:text]', 'desc' => 'Base64 encodes inner text', 'example' => 'dGV4dA=='],
                ['tag' => '[printable:text]', 'desc' => 'Quoted-printable encodes inner text', 'example' => 'hello=20world'],
            ],
        ],
    ];
@endphp

<style>
    .al-tags-ref { font-size: 0.82rem; width: 100%; }
    .al-tags-toolbar { display: flex; flex-wrap: wrap; align-items: center; justify-content: space-between; gap: 10px; margin-bottom: 12px; }
    .al-tags-scroll { max-height: 70vh; overflow-y: auto; padding-right: 4px; }
    .al-tags-grid { display: grid; grid-template-columns: repeat(auto-fit, minmax(min(100%, 440px), 1fr)); gap: 14px; }
    .al-tag-cat-btn { border: 1px solid #cbd5e1; background: #fff; color: #334155; border-radius: 999px; padding: 4px 12px; font-size: 0.74rem; font-weight: 700; cursor: pointer; }
    .al-tag-cat-btn.active { background: #672de8; border-color: #672de8; color: #fff; }
    .al-tag-copy-btn { font-family: ui-monospace, SFMono-Regular, Menlo, Monaco, Consolas, monospace; font-size: 0.75rem; font-weight: 700; padding: 4px 10px; border-radius: 6px; border: 1px solid #8b5cf6; background: rgba(139, 92, 246, 0.08); color: #5b21b6; cursor: pointer; display: inline-flex; align-items: center; gap: 5px; white-space: nowrap; transition: all 0.12s ease; }
    .al-tag-copy-btn:hover { background: #672de8; color: #fff; border-color: #672de8; }
    .al-tag-copy-btn.copied { background: #16a34a !important; color: #fff !important; border-color: #16a34a !important; }
    .al-tag-num-input { width: 60px; height: 28px; padding: 2px 5px; font-size: 0.75rem; font-weight: 700; text-align: center; border: 1px solid #cbd5e1; border-radius: 5px; }
    html[data-command-theme='dark'] .al-tag-cat-btn { background: #1e293b; border-color: #334155; color: #cbd5e1; }
    html[data-command-theme='dark'] .al-tag-copy-btn { background: rgba(139, 92, 246, 0.18); color: #ddd6fe; border-color: #7c3aed; }
    html[data-command-theme='dark'] .al-tag-num-input { background: #0f172a; border-color: #334155; color: #f8fafc; }
</style>

<div class="al-tags-ref" data-tags-ref>
    <div class="al-tags-toolbar">
        <div class="input-group input-group-sm" style="flex: 1 1 240px; max-width: 360px;">
            <div class="input-group-prepend"><span class="input-group-text"><i class="fas fa-search"></i></span></div>
            <input type="text" class="form-control" data-tags-search placeholder="Search tag, description, example...">
        </div>
        <div style="display: flex; flex-wrap: wrap; align-items: center; gap: 5px;" data-tags-cats>
            <button type="button" class="al-tag-cat-btn active" data-cat="all">All</button>
            @foreach ($tagGroups as $group)
                <button type="button" class="al-tag-cat-btn" data-cat="{{ $group['key'] }}">{{ explode(',', $group['title'])[0] }}</button>
            @endforeach
        </div>
        <span class="badge badge-success d-none px-2 py-1" data-tags-toast>Copied!</span>
    </div>

    <div class="al-tags-scroll">
        <div class="al-tags-grid">
            @foreach ($tagGroups as $group)
                <div data-tag-group="{{ $group['key'] }}">
                    <div class="border rounded overflow-hidden h-100" style="border-color: #cbd5e1 !important;">
                        <div class="px-3 py-2 font-w700 small text-uppercase d-flex align-items-center" style="background: #1e293b; color: #f8fafc; gap: 8px;">
                            <i class="fas {{ $group['icon'] }} text-info"></i>
                            <span>{{ $group['title'] }}</span>
                        </div>
                        <div class="table-responsive">
                            <table class="table table-sm table-hover mb-0" style="font-size: 0.77rem;">
                                <thead>
                                    <tr style="background: rgba(148,163,184,0.12);">
                                        <th>Ready Tag (Click to Copy)</th>
                                        <th>Length / #</th>
                                        <th>Description &amp; Example</th>
                                    </tr>
                                </thead>
                                <tbody>
                                    @foreach ($group['items'] as $item)
                                        @php
                                            $isParam = isset($item['template']);
                                            $initialTag = $isParam
                                                ? str_replace('{N}', (string) $item['default'], $item['template'])
                                                : $item['tag'];
                                            $searchText = strtolower($initialTag.' '.($item['template'] ?? '').' '.$item['desc'].' '.$item['example']);
                                        @endphp
                                        <tr data-tag-row="{{ $searchText }}">
                                            <td style="white-space: nowrap;">
                                                <button type="button"
                                                        class="al-tag-copy-btn"
                                                        data-copy-tag="{{ $initialTag }}"
                                                        @if ($isParam) data-tag-template="{{ $item['template'] }}" @endif
                                                        title="Click to copy {{ $initialTag }}">
                                                    <i class="far fa-copy"></i>
                                                    <span data-tag-label>{{ $initialTag }}</span>
                                                </button>
                                            </td>
                                            <td style="white-space: nowrap;">
                                                @if ($isParam)
                                                    <input type="number"
                                                           class="al-tag-num-input"
                                                           data-tag-num
                                                           value="{{ $item['default'] }}"
                                                           min="{{ $item['min'] }}"
                                                           max="{{ $item['max'] }}"
                                                           aria-label="Set number for {{ $item['template'] }}">
                                                @else
                                                    <span class="text-muted">—</span>
                                                @endif
                                            </td>
                                            <td>
                                                <div>{{ $item['desc'] }}</div>
                                                <code class="text-success small">{{ $item['example'] }}</code>
                                            </td>
                                        </tr>
                                    @endforeach
                                </tbody>
                            </table>
                        </div>
                    </div>
                </div>
            @endforeach
        </div>
    </div>
</div>

<script>
(() => {
    function copyText(text) {
        if (navigator.clipboard?.writeText) {
            return navigator.clipboard.writeText(text).catch(() => fallbackCopy(text));
        }
        return Promise.resolve(fallbackCopy(text));
    }
    function fallbackCopy(text) {
        const ta = document.createElement('textarea');
        ta.value = text;
        ta.style.position = 'fixed';
        ta.style.opacity = '0';
        document.body.appendChild(ta);
        ta.select();
        try { document.execCommand('copy'); } catch (_) {}
        ta.remove();
    }

    document.querySelectorAll('[data-tags-ref]').forEach((root) => {
        if (root.dataset.bound === '1') return;
        root.dataset.bound = '1';
        const search = root.querySelector('[data-tags-search]');
        const toastEl = root.querySelector('[data-tags-toast]');
        let activeCat = 'all';

        function applyFilter() {
            const q = (search?.value ?? '').trim().toLowerCase();
            root.querySelectorAll('[data-tag-group]').forEach((grp) => {
                const catMatch = activeCat === 'all' || grp.dataset.tagGroup === activeCat;
                let visible = 0;
                grp.querySelectorAll('[data-tag-row]').forEach((row) => {
                    const match = catMatch && (!q || row.dataset.tagRow.includes(q));
                    row.classList.toggle('d-none', !match);
                    if (match) visible++;
                });
                grp.classList.toggle('d-none', visible === 0);
            });
        }

        search?.addEventListener('input', applyFilter);

        root.querySelectorAll('[data-cat]').forEach((btn) => {
            btn.addEventListener('click', () => {
                activeCat = btn.dataset.cat;
                root.querySelectorAll('[data-cat]').forEach((b) => b.classList.toggle('active', b === btn));
                applyFilter();
            });
        });

        root.addEventListener('input', (ev) => {
            const numInput = ev.target.closest('[data-tag-num]');
            if (!numInput) return;
            const row = numInput.closest('tr');
            const copyBtn = row?.querySelector('[data-tag-template]');
            if (!copyBtn) return;
            const n = Math.max(Number(numInput.min || 1), Math.min(Number(numInput.max || 10000), Number(numInput.value || 1)));
            const resolved = copyBtn.dataset.tagTemplate.replace('{N}', String(n));
            copyBtn.dataset.copyTag = resolved;
            copyBtn.title = `Click to copy ${resolved}`;
            const labelEl = copyBtn.querySelector('[data-tag-label]');
            if (labelEl) labelEl.textContent = resolved;
        });

        root.addEventListener('click', async (ev) => {
            const btn = ev.target.closest('[data-copy-tag]');
            if (!btn) return;
            const val = btn.dataset.copyTag;
            await copyText(val);
            btn.classList.add('copied');
            const labelEl = btn.querySelector('[data-tag-label]');
            const orig = labelEl ? labelEl.textContent : btn.textContent;
            if (labelEl) labelEl.textContent = 'Copied!';
            if (toastEl) {
                toastEl.textContent = `Copied ${val}`;
                toastEl.classList.remove('d-none');
            }
            setTimeout(() => {
                btn.classList.remove('copied');
                if (labelEl) labelEl.textContent = orig;
            }, 900);
        });
    });
})();
</script>
