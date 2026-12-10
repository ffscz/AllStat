(() => {
    // Odesílání (admin/delivery.php) a Moje upozornění (admin/notifications.php).
    // Překlady (i18n.js) se načítají až za obsahem stránky, proto se volají až při použití.
    const T = (text, vars) => (window.allstatT ? window.allstatT(text, vars) : Object.keys(vars || {}).reduce((out, key) => out.split('{' + key + '}').join(String(vars[key])), text));

    // Formulář profilu: pole podle typu (SMTP, PHP mail(), webhooky) a výchozí port podle šifrování.
    function bindProfileForm() {
        const form = document.querySelector('[data-delivery-form]');
        const kind = form?.querySelector('[data-delivery-kind]');
        if (!form || !kind) {
            return;
        }
        const groups = Array.from(form.querySelectorAll('[data-kinds]'));
        const update = () => {
            groups.forEach((group) => {
                group.hidden = !group.dataset.kinds.split(' ').includes(kind.value);
            });
        };
        kind.addEventListener('change', update);
        update();

        const security = form.querySelector('[data-smtp-security]');
        const port = form.querySelector('[data-smtp-port]');
        const ports = { ssl: '465', starttls: '587', none: '25' };
        security?.addEventListener('change', () => {
            if (port && (port.value === '' || Object.values(ports).includes(port.value))) {
                port.value = ports[security.value] || '';
            }
            if (port) { port.placeholder = ports[security.value] || ''; }
        });
    }

    // Seznam webů se zaškrtávátky: hledání, hromadný výběr (jen viditelné řádky), počítadlo a sloupce typů zpráv.
    function bindBulk() {
        document.querySelectorAll('[data-bulk]').forEach((box) => {
            const items = Array.from(box.querySelectorAll('[data-bulk-item]'));
            const checks = () => items.flatMap((item) => Array.from(item.querySelectorAll('input[type="checkbox"]')));
            const count = box.querySelector('[data-bulk-count]');
            const filter = box.querySelector('[data-bulk-filter]');
            const empty = box.querySelector('[data-bulk-empty]');
            const updateCount = () => {
                if (count) {
                    const rows = items.map((item) => item.querySelector('input[type="checkbox"]')).filter(Boolean);
                    count.textContent = T('vybráno {i} z {n}', { i: rows.filter((c) => c.checked).length, n: rows.length });
                }
            };
            box.addEventListener('change', updateCount);
            box.querySelectorAll('[data-bulk-check]').forEach((btn) => {
                btn.addEventListener('click', () => {
                    items.forEach((item) => {
                        if (!item.hidden) {
                            item.querySelectorAll('input[type="checkbox"]').forEach((c) => { c.checked = btn.dataset.bulkCheck === 'all'; });
                        }
                    });
                    updateCount();
                });
            });
            box.querySelectorAll('[data-col-toggle]').forEach((btn) => {
                btn.addEventListener('click', () => {
                    items.forEach((item) => {
                        if (!item.hidden) {
                            item.querySelectorAll('input[data-col="' + btn.dataset.colToggle + '"]').forEach((c) => { c.checked = true; });
                        }
                    });
                });
            });
            filter?.addEventListener('input', () => {
                const q = filter.value.trim().toLowerCase();
                let visible = 0;
                items.forEach((item) => {
                    item.hidden = q !== '' && !item.dataset.search.includes(q);
                    if (!item.hidden) { visible += 1; }
                });
                if (empty) { empty.hidden = visible > 0; }
            });
            filter?.addEventListener('keydown', (event) => { if (event.key === 'Enter') { event.preventDefault(); } });
            if (checks().length) { updateCount(); }
        });
    }

    const init = () => {
        bindProfileForm();
        bindBulk();
    };
    if (document.readyState === 'loading') {
        document.addEventListener('DOMContentLoaded', init);
    } else {
        init();
    }
})();
