(() => {
    const root = document.getElementById('economia');
    const list = root.querySelector('#elenco-spese');
    const dialog = root.querySelector('.modal');
    const form = dialog.querySelector('form');
    const fields = form.elements;
    const euro = new Intl.NumberFormat('it-IT', {style: 'currency', currency: 'EUR', useGrouping: 'always'});
    const sum = type => Number(list.querySelector('[data-type="' + type + '"] [data-sum]').dataset.sum);
    const planned = Number(root.dataset.planned);
    let actual = Number(root.dataset.actual);

    function summary() {
        const delta = planned - actual;
        const other = sum('spesa');
        const travel = sum('trasferta');
        const total = planned - delta - other + travel;
        const amounts = {preventivo: planned, delta: -delta, spesa: -other, trasferta: travel, totale: total};
        for (const [key, cents] of Object.entries(amounts)) {
            const output = root.querySelector('[data-result="' + key + '"]');
            const plus = cents > 0 && ['delta', 'trasferta'].includes(key);
            output.textContent = (plus ? '+' : '') + euro.format((cents || 0) / 100);
            if (key === 'totale') {
                output.classList.toggle('text-success', total > 0);
                output.classList.toggle('text-danger', total < 0);
            }
        }
    }
    root.addEventListener('consuntivo', event => {
        actual = event.detail;
        summary();
    });
    summary();

    function units(input, scale) {
        if (!input.value || !input.validity.valid) return 0n;
        const [whole, fraction = ''] = input.value.split(/[.,]/);
        return BigInt(whole + fraction.padEnd(scale, '0'));
    }
    function preview() {
        const product = units(fields.km_totali, 2) * units(fields.costo_km, 4);
        dialog.querySelector('#costo-trasferta').value = euro.format(Number((product + 5000n) / 10000n) / 100);
    }
    form.addEventListener('input', preview);

    let busy = false;
    async function save(data) {
        if (busy) return;
        busy = true;
        try {
            const response = await fetch(form.action, {method: 'POST', body: data});
            const html = await response.text();
            if (response.status === 422) return alert(html);
            if (!response.ok || response.redirected || !html.includes('data-sum=')) {
                throw new Error();
            }
            list.innerHTML = html;
            summary();
            bootstrap.Modal.getInstance(dialog)?.hide();
        } catch {
            alert('Operazione non confermata. Verifica la sessione e le spese prima di riprovare.');
        } finally {
            busy = false;
        }
    }
    list.addEventListener('click', event => {
        const button = event.target.closest('button');
        if (!button || busy) return;
        const type = button.closest('[data-type]').dataset.type;
        const item = JSON.parse(button.dataset.edit || '{}');
        form.reset();
        fields.tipo.value = type;
        fields.voce.value = button.dataset.delete || item.id || 0;
        for (const group of form.querySelectorAll('fieldset')) {
            group.disabled = group.dataset.kind !== type;
            group.classList.toggle('d-none', group.disabled);
        }
        if (button.dataset.delete) {
            if (!confirm('Eliminare questa voce?')) return;
            const data = new FormData(form);
            data.set('elimina', '1');
            save(data);
            return;
        }
        for (const input of form.querySelectorAll('fieldset input[name], textarea')) {
            input.value = item[input.name] ?? '';
        }
        dialog.querySelector('h3').textContent = (item.id ? 'Modifica ' : 'Aggiungi ') + type;
        preview();
        bootstrap.Modal.getOrCreateInstance(dialog).show();
    });
    form.addEventListener('submit', event => {
        event.preventDefault();
        save(new FormData(form));
    });
})();
