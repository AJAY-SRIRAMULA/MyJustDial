(() => {
    const page = document.querySelector('.ml-page');
    if (!page) return;
    const filter = page.querySelector('#ml-filter');
    const match = page.querySelector('#ml-match');
    const editor = page.querySelector('#ml-editor');
    editor.querySelectorAll('input[type=file][required]').forEach(field => field.setAttribute('data-ml-required',''));
    const rule = page.querySelector('#ml-rule');
    let openPopover;
    let matchRequest;
    let matchTimer;
    let searchTimer;

    function position(popover) {
        const box = popover.querySelector('.ml-flyout');
        const anchor = popover.querySelector('summary').getBoundingClientRect();
        const horizontal = Math.min(anchor.left, innerWidth - box.offsetWidth - 12);
        box.style.left = Math.max(12, horizontal) + 'px';
        box.style.top = (anchor.bottom + box.offsetHeight + 12 > innerHeight
            ? Math.max(12, anchor.top - box.offsetHeight) : anchor.bottom) + 'px';
    }

    page.querySelectorAll('.ml-pop').forEach(popover => {
        popover.addEventListener('toggle', () => {
            if (!popover.open) {
                if (openPopover === popover) openPopover = null;
                return;
            }
            if (openPopover && openPopover !== popover) openPopover.open = false;
            openPopover = popover;
            position(popover);
        });
        if (!popover.hasAttribute('data-ml-hover')) return;
        popover.addEventListener('pointerenter', event => {
            if (event.pointerType === 'mouse' && !popover.open) {
                popover.dataset.mlHoverOpened = '1';
                popover.open = true;
            }
        });
        popover.addEventListener('pointerleave', () => {
            if (!popover.dataset.mlHoverOpened) return;
            delete popover.dataset.mlHoverOpened;
            popover.open = false;
        });
        popover.querySelector('summary').addEventListener('click', event => {
            if (!popover.dataset.mlHoverOpened) return;
            event.preventDefault();
            delete popover.dataset.mlHoverOpened;
        });
    });
    document.addEventListener('click', event => {
        if (openPopover && !openPopover.contains(event.target) && !event.target.closest('[data-ml-status]')) openPopover.open = false;
    });
    document.addEventListener('keydown', event => {
        if (event.key === 'Escape' && openPopover) {
            openPopover.querySelector('summary').focus();
            openPopover.open = false;
        }
    });
    const reposition = () => { if (openPopover) position(openPopover); };
    window.addEventListener('resize', reposition);
    window.addEventListener('scroll', reposition, true);

    async function findMembers() {
        if (matchRequest) matchRequest.abort();
        const request = new AbortController();
        matchRequest = request;
        const select = match.querySelector('[name=member_id]');
        const status = match.querySelector('[data-ml-match-result]');
        const url = new URL(location.pathname,location.origin);
        url.searchParams.set('match_for',match.querySelector('[name=lead_id]').value);
        url.searchParams.set('member_q',match.querySelector('[data-ml-find]').value.trim());
        select.replaceChildren(new Option('Choose a member',''));
        status.textContent = 'Finding members…';
        try {
            const response = await fetch(url, {signal:request.signal});
            if (!response.ok) throw new Error('Search failed');
            const members = await response.json();
            members.forEach(member => select.add(new Option(
                [member.name,'#' + member.id,member.city].filter(Boolean).join(' · '), member.id
            )));
            status.textContent = members.length ? '' : 'No available members. Try searching by name or ID.';
        } catch (error) {
            if (error.name !== 'AbortError') status.textContent = 'The member search could not be completed.';
        }
    }
    match.querySelector('[data-ml-find]').addEventListener('input', () => {
        clearTimeout(matchTimer);
        matchTimer = setTimeout(findMembers, 240);
    });
    match.addEventListener('close', () => {
        clearTimeout(matchTimer);
        if (matchRequest) matchRequest.abort();
    });

    page.addEventListener('click', event => {
        const button = event.target.closest('button');
        if (!button) return;
        if (button.hasAttribute('data-ml-close')) button.closest('dialog').close();
        if (button.dataset.mlStatus) {
            if (openPopover) openPopover.open = false;
            const status = document.getElementById('ml-status-' + button.dataset.mlStatus);
            status.open = true;
            status.querySelector('summary').focus();
        }
        if (button.dataset.mlOpen) {
            clearTimeout(searchTimer);
            const dialog = document.getElementById(button.dataset.mlOpen);
            if (openPopover) openPopover.open = false;
            if (dialog === editor) {
                const form = editor.querySelector('form');
                const id = button.dataset.mlEdit || '';
                form.reset();
                form.elements.lead_id.value = id;
                form.elements.action.value = id ? 'edit' : 'new';
                editor.querySelector('h2').textContent = id ? 'Edit Lead' : 'New Lead';
                editor.querySelector('[data-ml-new-note]').hidden = Boolean(id);
                const data = JSON.parse(button.dataset.mlValues || '{}');
                form.querySelectorAll('[data-ml-legacy]').forEach(option => option.remove());
                Array.from(form.elements).forEach(field => {
                    const match = /^fields\[([^\]]+)\](?:\[\])?$/.exec(field.name);
                    if (!match) return;
                    const value = data[match[1]] ?? '';
                    if (field.type === 'file') {
                        field.required = field.hasAttribute('data-ml-required') && (!id || !value);
                        return;
                    }
                    if (!id) return;
                    if (field.type === 'radio' || field.type === 'checkbox') {
                        field.checked = (Array.isArray(value) ? value : [value]).map(String).includes(field.value);
                        return;
                    }
                    if (field instanceof HTMLSelectElement && value && !Array.from(field.options).some(option => option.value === String(value))) {
                        const legacy = new Option(value,value);
                        legacy.dataset.mlLegacy = '1';
                        field.add(legacy);
                    }
                    field.value = value;
                });
            }
            if (button.dataset.mlMatch) {
                match.querySelector('[name=lead_id]').value = button.dataset.mlMatch;
                match.querySelector('[data-ml-find]').value = '';
                findMembers();
            }
            if (button.dataset.mlDelete) dialog.querySelector('[name=lead_id]').value = button.dataset.mlDelete;
            if (dialog.id === 'ml-smart') {
                const form = dialog.querySelector('form');
                for (const [key,value] of new FormData(filter)) {
                    const name = 'filters[' + key + ']';
                    let field = form.elements.namedItem(name);
                    if (!field) {
                        field = document.createElement('input');
                        field.type = 'hidden';
                        field.name = name;
                        form.append(field);
                    }
                    field.value = value;
                }
            }
            dialog.showModal();
        }
        if (button.dataset.mlCopy) {
            if (!navigator.clipboard) window.prompt('Copy to clipboard',button.dataset.mlCopy);
            else navigator.clipboard.writeText(button.dataset.mlCopy)
                .then(() => button.title = 'Copied')
                .catch(() => window.prompt('Copy to clipboard',button.dataset.mlCopy));
        }
        if (button.dataset.mlTab) {
            const tab = button.dataset.mlTab;
            page.querySelectorAll('[data-ml-tab]').forEach(item => item.setAttribute('aria-selected', String(item === button)));
            page.querySelectorAll('[data-ml-tab-panel]').forEach(panel => panel.hidden = panel.dataset.mlTabPanel !== tab);
            page.querySelector('[data-ml-general-save]').hidden = tab !== 'general';
        }
        if (button.hasAttribute('data-ml-rule')) {
            const data = JSON.parse(button.dataset.mlRule || '{}');
            const form = rule.querySelector('form');
            form.reset();
            form.elements.rule_id.value = data.id || '';
            form.elements.rule_name.value = data.name || '';
            form.elements.by.value = data.by || 'either';
            form.elements.enabled.checked = data.enabled ?? true;
            if (data.plan > 0) form.elements.plan.value = data.plan;
            form.querySelector('[data-ml-rule-plan]').hidden = data.id === 'main';
            rule.querySelector('h2').textContent = data.id ? 'Edit Rule' : 'New Rule';
            rule.showModal();
        }
        if (button.hasAttribute('data-ml-density')) {
            button.setAttribute('aria-pressed', String(page.classList.toggle('ml-compact')));
        }
    });

    page.querySelectorAll('[data-ml-change]').forEach(select => select.addEventListener('change', () => filter.requestSubmit()));
    const query = filter.elements.q;
    query.addEventListener('input', () => {
        clearTimeout(searchTimer);
        searchTimer = setTimeout(() => filter.requestSubmit(), 650);
    });
    page.querySelector('[data-ml-smart-list]')?.addEventListener('change', event => {
        if (event.target.value) location.search = new URLSearchParams({smart_list:event.target.value});
    });
    page.querySelectorAll('[data-ml-column]').forEach(toggle => toggle.addEventListener('change', () => {
        page.querySelectorAll('[data-ml-col="' + toggle.dataset.mlColumn + '"]').forEach(cell => cell.hidden = !toggle.checked);
    }));
    const all = page.querySelector('[data-ml-select-all]');
    const checks = Array.from(page.querySelectorAll('[data-ml-row-check]'));
    const exportLink = page.querySelector('[data-ml-export]');
    exportLink.addEventListener('click', () => {
        const url = new URL(exportLink.href);
        const selected = checks.filter(item => item.checked).map(item => item.value);
        if (selected.length) url.searchParams.set('selected',selected.join(','));
        else url.searchParams.delete('selected');
        exportLink.href = url.href;
    });
    all.addEventListener('change', () => checks.forEach(check => check.checked = all.checked));
    checks.forEach(check => check.addEventListener('change', () => {
        const count = checks.filter(item => item.checked).length;
        all.checked = count === checks.length;
        all.indeterminate = count > 0 && count < checks.length;
    }));

    const ruleSearch = page.querySelector('[data-ml-rule-search]');
    const ruleStatus = page.querySelector('[data-ml-rule-status]');
    function filterRules() {
        const text = ruleSearch.value.trim().toLowerCase();
        page.querySelectorAll('[data-ml-rule-name]').forEach(row => {
            row.hidden = !row.dataset.mlRuleName.includes(text) ||
                Boolean(ruleStatus.value && ruleStatus.value !== row.dataset.mlRuleEnabled);
        });
    }
    ruleSearch.addEventListener('input', filterRules);
    ruleStatus.addEventListener('change', filterRules);
})();
