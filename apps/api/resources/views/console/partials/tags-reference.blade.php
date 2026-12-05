@php
    $tagGroups = [
        [
            'title' => 'SMTP & Workspace Account Tags',
            'icon' => 'fa-at',
            'items' => [
                ['tag' => '[smtp]', 'desc' => 'Selected SMTP / Workspace account email or username', 'example' => 'albertin.jinno@gmail.com'],
                ['tag' => '[smtp_name]', 'desc' => 'Full display name from the SMTP username (dots/underscores/hyphens become spaces)', 'example' => 'albertin jinno'],
                ['tag' => '[user]', 'desc' => 'Local part / alias before @ in the selected SMTP username', 'example' => 'albertin.jinno'],
                ['tag' => '[api_main_domain]', 'desc' => 'Root domain after @ in the selected SMTP username', 'example' => 'gmail.com'],
                ['tag' => '[brand_api]', 'desc' => 'Full domain (including subdomains) after @ in the selected SMTP username', 'example' => 'mail.gmail.com'],
            ],
        ],
        [
            'title' => 'Server, IP & DNS Tags',
            'icon' => 'fa-server',
            'items' => [
                ['tag' => '[ip]', 'desc' => 'Selected outbound IPv4 address', 'example' => '164.92.149.59'],
                ['tag' => '[server]', 'desc' => 'Selected server name', 'example' => 'DIGI_AK MED_'],
                ['tag' => '[main_domain]', 'desc' => 'Server primary domain', 'example' => 'binarypro.space'],
                ['tag' => '[domain]', 'desc' => 'Selected IP domain with TLD', 'example' => 'binarypro.space'],
                ['tag' => '[domain_sld]', 'desc' => 'Selected IP domain without TLD', 'example' => 'binarypro'],
                ['tag' => '[rdns]', 'desc' => 'Reverse DNS (PTR) hostname for the selected IP', 'example' => 'mail.binarypro.space'],
                ['tag' => '[ids]', 'desc' => 'Server ID', 'example' => '2f5a46f3-...'],
                ['tag' => '[idd]', 'desc' => 'Domain ID', 'example' => '45075e7e-...'],
                ['tag' => '[idi]', 'desc' => 'IP ID', 'example' => '104'],
                ['tag' => '[ide]', 'desc' => 'Recipient Email ID', 'example' => '8821'],
            ],
        ],
        [
            'title' => 'Recipient, Header & Tracking Tags',
            'icon' => 'fa-envelope',
            'items' => [
                ['tag' => '[to]', 'desc' => 'Destination recipient email address', 'example' => 'john.doe@yahoo.com'],
                ['tag' => '[name]', 'desc' => 'Recipient username before @', 'example' => 'john.doe'],
                ['tag' => '__Fname__', 'desc' => 'Recipient first name (falls back to email alias if missing)', 'example' => 'John'],
                ['tag' => '__Lname__', 'desc' => 'Recipient last name (falls back to email alias if missing)', 'example' => 'Doe'],
                ['tag' => '[from]', 'desc' => 'Random From header value', 'example' => 'Support <info@domain.com>'],
                ['tag' => '[subject]', 'desc' => 'Random Subject line', 'example' => 'Your weekly update'],
                ['tag' => '[date]', 'desc' => 'Current RFC 2822 timestamp', 'example' => 'Sat, 05 Dec 2026 16:50:00 +0000'],
                ['tag' => '[negative]', 'desc' => 'Negative token file content', 'example' => '(negative block)'],
                ['tag' => '[tag]', 'desc' => 'Reply-tag extractor (live campaign sends)', 'example' => 'tag-49182'],
                ['tag' => '#[token]', 'desc' => 'Tracking token for click, open & unsubscribe short links', 'example' => 'a8f3d9c1...'],
                ['tag' => '[click_url]', 'desc' => 'Tracked offer click URL', 'example' => 'https://domain.com/c/...'],
                ['tag' => '[open_url]', 'desc' => 'Tracked open pixel URL', 'example' => 'https://domain.com/o/...'],
                ['tag' => '[unsub]', 'desc' => 'Unsubscribe / opt-out link (also [unsubscribe], [optout])', 'example' => 'https://domain.com/u/...'],
            ],
        ],
        [
            'title' => 'Random, Spin, Encoding & Placeholders',
            'icon' => 'fa-random',
            'items' => [
                ['tag' => '[rnd]', 'desc' => '18 random alphanumeric characters', 'example' => 'k9P2mX7qL4vR8wN1zB'],
                ['tag' => '[rnda_N]', 'desc' => 'Random alphanumeric of length N (e.g. [rnda_10])', 'example' => 'a7K9mP2xQ4'],
                ['tag' => '[rndn_N]', 'desc' => 'Random digits 0–9 of length N (e.g. [rndn_6])', 'example' => '492817'],
                ['tag' => '[rndl_N] / [rndu_N]', 'desc' => 'Lowercase [rndl_N] or uppercase [rndu_N] letters', 'example' => 'qwert / QWERT'],
                ['tag' => '[rndlu_N] / [rndln_N] / [rndun_N]', 'desc' => 'Mixed-case letters, lower+digits, or upper+digits', 'example' => 'aB9xK2'],
                ['tag' => '[rnds_N]', 'desc' => 'Random symbol characters of length N', 'example' => '!@#%&*'],
                ['tag' => '[boundary] / [bnd]', 'desc' => 'Static 30-char boundary or [bndl_N]/[bnda_N] fixed-length boundary', 'example' => 'm9K2pQ8...'],
                ['tag' => '[text:a|b|c]', 'desc' => 'Spintax — picks one option at random', 'example' => 'b'],
                ['tag' => '[base64:text]', 'desc' => 'Base64 encodes the inner text', 'example' => 'dGV4dA=='],
                ['tag' => '[printable:text]', 'desc' => 'Quoted-printable encodes the inner text', 'example' => 'hello=20world'],
                ['tag' => '[placeholder1] / [placeholder2]', 'desc' => 'Rotates through configured Placeholders rows', 'example' => 'Row 1 value'],
                ['tag' => '[Ingreek_N] / [Ingarabic_N] / [Inglatin_N]', 'desc' => 'Random Unicode script characters (also devanagari, thai, chinese, hiragana, cyrrilic, emojicons)', 'example' => 'αβγδε'],
            ],
        ],
    ];
@endphp

<div class="al-tags-ref" data-tags-ref>
    <div class="d-flex align-items-center justify-content-between flex-wrap mb-3" style="gap: 10px;">
        <div class="input-group input-group-sm" style="max-width: 380px;">
            <div class="input-group-prepend"><span class="input-group-text"><i class="fas fa-search"></i></span></div>
            <input type="text" class="form-control" data-tags-search placeholder="Search tag, description, or example (e.g. smtp_name, rnd, unsub)...">
        </div>
        <span class="small text-muted">Click any tag pill to copy it to your clipboard.</span>
    </div>

    <div class="row">
        @foreach ($tagGroups as $group)
            <div class="col-lg-6 mb-3" data-tag-group>
                <div class="border rounded overflow-hidden h-100" style="border-color: #dce4ee !important;">
                    <div class="px-3 py-2 font-w700 small text-uppercase d-flex align-items-center" style="background: #1e293b; color: #f8fafc; gap: 8px;">
                        <i class="fas {{ $group['icon'] }} text-info"></i>
                        <span>{{ $group['title'] }}</span>
                    </div>
                    <div class="table-responsive">
                        <table class="table table-sm table-hover mb-0" style="font-size: 0.78rem;">
                            <thead>
                                <tr style="background: #f8fafc;">
                                    <th>Tag (click to copy)</th>
                                    <th>What it does</th>
                                    <th>Example</th>
                                </tr>
                            </thead>
                            <tbody>
                                @foreach ($group['items'] as $item)
                                    <tr data-tag-row="{{ strtolower($item['tag'].' '.$item['desc'].' '.$item['example']) }}">
                                        <td style="white-space: nowrap;">
                                            <button type="button" class="btn btn-xs btn-outline-primary py-0 px-2 font-w700" data-copy-tag="{{ $item['tag'] }}" title="Copy {{ $item['tag'] }}" style="font-family: monospace; font-size: 0.75rem;">
                                                {{ $item['tag'] }}
                                            </button>
                                        </td>
                                        <td>{{ $item['desc'] }}</td>
                                        <td><code class="text-success">{{ $item['example'] }}</code></td>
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

<script>
(() => {
    document.querySelectorAll('[data-tags-ref]').forEach((root) => {
        if (root.dataset.bound === '1') return;
        root.dataset.bound = '1';
        const search = root.querySelector('[data-tags-search]');
        search?.addEventListener('input', () => {
            const q = search.value.trim().toLowerCase();
            root.querySelectorAll('[data-tag-group]').forEach((grp) => {
                let visible = 0;
                grp.querySelectorAll('[data-tag-row]').forEach((row) => {
                    const match = !q || row.dataset.tagRow.includes(q);
                    row.classList.toggle('d-none', !match);
                    if (match) visible++;
                });
                grp.classList.toggle('d-none', visible === 0);
            });
        });
        root.addEventListener('click', async (ev) => {
            const btn = ev.target.closest('[data-copy-tag]');
            if (!btn) return;
            const val = btn.dataset.copyTag;
            try { await navigator.clipboard.writeText(val); } catch (_) {}
            const orig = btn.textContent;
            btn.textContent = 'Copied!';
            btn.classList.remove('btn-outline-primary');
            btn.classList.add('btn-success');
            setTimeout(() => {
                btn.textContent = orig;
                btn.classList.remove('btn-success');
                btn.classList.add('btn-outline-primary');
            }, 900);
        });
    });
})();
</script>
