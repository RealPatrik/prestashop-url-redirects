(() => {
    const form = document.getElementById('psur-rule-form');
    if (!form) {
        return;
    }

    const type = form.elements.target_type;
    const manual = document.getElementById('psur-manual-target');
    const catalog = document.getElementById('psur-catalog-target');
    const query = document.getElementById('psur-catalog-search');
    const button = document.getElementById('psur-catalog-find');
    const results = document.getElementById('psur-catalog-results');
    const message = document.getElementById('psur-catalog-message');
    const selection = document.getElementById('psur-catalog-selection');
    let pendingSearch;

    function clearResults() {
        pendingSearch?.abort();
        results.replaceChildren();
        results.hidden = true;
        message.textContent = '';
        button.disabled = false;
    }

    function showTargetFields() {
        const isManual = type.value === 'url';
        manual.hidden = !isManual;
        catalog.hidden = isManual;
        form.elements.target.disabled = !isManual;
        form.elements.target.required = isManual;
        form.elements.catalog_suffix.disabled = isManual;
        query.placeholder = type.value === 'product' ? 'Názov alebo SKU produktu' : 'Názov';
    }

    type.addEventListener('change', () => {
        clearResults();
        form.elements.target_id.value = '';
        selection.hidden = true;
        query.value = '';
        showTargetFields();
    });

    button.addEventListener('click', async () => {
        clearResults();
        const search = new AbortController();
        pendingSearch = search;
        button.disabled = true;
        message.textContent = 'Vyhľadáva sa…';

        try {
            const response = await fetch(form.action, {
                method: 'POST',
                headers: {Accept: 'application/json'},
                body: new URLSearchParams({
                    psur_action: 'catalog_search',
                    psur_token: form.elements.psur_token.value,
                    target_type: type.value,
                    catalog_search: query.value,
                }),
                signal: search.signal,
            });
            if (!response.ok) {
                throw new Error('Catalog search failed');
            }
            const items = await response.json();
            if (search.signal.aborted) {
                return;
            }

            for (const item of items) {
                const option = document.createElement('button');
                option.type = 'button';
                option.className = 'list-group-item list-group-item-action';
                option.textContent = [item.name, item.reference, '#' + item.id].filter(Boolean).join(' · ');
                option.addEventListener('click', () => {
                    form.elements.target_id.value = item.id;
                    selection.querySelector('strong').textContent = option.textContent;
                    selection.hidden = false;
                    clearResults();
                    message.textContent = 'Položka bola vybraná.';
                    query.focus();
                });
                results.append(option);
            }
            results.hidden = items.length === 0;
            message.textContent = items.length === 0 ? 'Žiadna dostupná položka.' : 'Vyberte položku zo zoznamu.';
        } catch (error) {
            if (!search.signal.aborted) {
                message.textContent = 'Vyhľadávanie zlyhalo. Obnovte stránku alebo skúste znova.';
            }
        } finally {
            if (pendingSearch === search && !search.signal.aborted) {
                button.disabled = false;
            }
        }
    });

    query.addEventListener('keydown', (event) => {
        if (event.key === 'Enter') {
            event.preventDefault();
            button.click();
        }
    });

    form.addEventListener('submit', (event) => {
        if (type.value !== 'url' && !form.elements.target_id.value) {
            event.preventDefault();
            message.textContent = 'Vyhľadajte a vyberte položku z katalógu.';
            query.focus();
        }
    });

    showTargetFields();
})();
