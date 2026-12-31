"""Integration checks against the local, disposable onboarding database.

Run: python3 tests/company_roles_smoke.py
Requires simplex3-web/simplex3-db running and an empty utenti table.
The offline address editor check uses Python Playwright and system Chromium.
Creates temporary users/companies and deletes only those fixtures at the end.
"""
import http.cookiejar
import importlib.util
import json
import re
import secrets
import shutil
import subprocess
import unittest
import urllib.parse
import urllib.request
from html.parser import HTMLParser


class Form(HTMLParser):
    def __init__(self, body):
        super().__init__()
        self.selects = {}
        self.checkboxes = {}
        self.current = None
        self.feed(body)

    def handle_starttag(self, tag, attrs):
        attrs = dict(attrs)
        if tag == 'select':
            self.current = attrs.get('name')
            self.selects[self.current] = {}
        elif tag == 'option' and self.current:
            self.selects[self.current][attrs.get('value', '')] = 'selected' in attrs
        elif tag == 'input' and attrs.get('type') == 'checkbox':
            group = self.checkboxes.setdefault(attrs.get('name'), {})
            group[attrs.get('value')] = 'checked' in attrs

    def handle_endtag(self, tag):
        if tag == 'select':
            self.current = None


class CompanyRolesSmoke(unittest.TestCase):
    @classmethod
    def sql(cls, query):
        return subprocess.check_output(
            ['docker', 'exec', 'simplex3-db', 'mariadb', '-uroot', '-N', '-B', '--raw', 'simplex', '-e', query],
            text=True,
        ).strip()

    @classmethod
    def request(cls, page, data=None):
        if data and page.split('?')[0] in ('aziende.php', 'offerte.php') and 'csrf_company' not in data:
            data = dict(data, csrf_company=cls.company_token)
        encoded = None if data is None else urllib.parse.urlencode(data, doseq=True).encode()
        with cls.client.open('http://127.0.0.1:8000/' + page, encoded, timeout=20) as response:
            body = response.read().decode()
            if response.status != 200 or any(error in body for error in (
                'Fatal error', 'Warning:', 'SQLSTATE[', 'Errore connessione database',
            )):
                raise AssertionError('HTTP/PHP failure: ' + page)
            token = re.search(r'name="csrf_company" value="([^"]+)"', body)
            if token:
                cls.company_token = token.group(1)
            return body

    @classmethod
    def create_user(cls, suffix, roles):
        name = cls.prefix + suffix
        cls.request('utenti.php', {
            'azione': 'crea', 'nome_utente': name, 'nome': suffix, 'cognome': cls.prefix,
            'email': name + '@example.test', 'password': cls.password,
            'ruoli[]': roles, 'attivo': '1',
        })
        user_id = cls.sql(f"SELECT id FROM utenti WHERE nome_utente='{name}'")
        assert user_id, 'User creation failed: ' + suffix
        cls.users[suffix] = user_id

    @classmethod
    def setUpClass(cls):
        cls.client = urllib.request.build_opener(
            urllib.request.ProxyHandler({}),
            urllib.request.HTTPCookieProcessor(http.cookiejar.CookieJar()),
        )
        if cls.sql('SELECT COUNT(*) FROM utenti') != '0':
            raise unittest.SkipTest('Use an empty local development database; existing users are preserved.')
        cls.prefix = 'test_' + secrets.token_hex(5) + '_'
        cls.password = secrets.token_urlsafe(24)
        cls.users = {}
        cls.addClassCleanup(cls.cleanup)
        cls.create_user('admin', ['Amministratore'])
        cls.request('login.php', {'identifier': cls.prefix + 'admin', 'password': cls.password})
        for suffix, roles in [
            ('area', ['Responsabile di Area']), ('consulente', ['Consulente']),
            ('promotore', ['Promotore']), ('tecnico', ['Tecnico Esperto']),
            ('misto', ['Tecnico Esperto', 'Promotore', 'Consulente']),
        ]:
            cls.create_user(suffix, roles)
        cls.request('aziende.php?action=new')

    @classmethod
    def cleanup(cls):
        company_ids = f"SELECT id FROM aziende WHERE ragione_sociale LIKE '{cls.prefix}%'"
        offer_ids = f"SELECT id FROM offerte WHERE azienda_id IN ({company_ids})"
        # Older installations may lack the cascading foreign keys.
        job_ids = f"SELECT id FROM commesse WHERE offerta_id IN ({offer_ids})"
        cls.sql(f"DELETE FROM pagamenti WHERE fattura_id IN (SELECT id FROM fatture WHERE commessa_id IN ({job_ids}))")
        cls.sql(f"DELETE FROM fatture WHERE commessa_id IN ({job_ids})")
        cls.sql(f"DELETE FROM commessa_momenti_lavorazione WHERE commessa_id IN ({job_ids})")
        cls.sql(f"DELETE FROM commesse WHERE offerta_id IN ({offer_ids})")
        cls.sql(f"DELETE FROM offerte WHERE azienda_id IN ({company_ids})")
        cls.sql(f"DELETE FROM aziende WHERE ragione_sociale LIKE '{cls.prefix}%'")
        cls.sql(f"DELETE FROM utenti WHERE nome_utente LIKE '{cls.prefix}%'")

    def company_data(self):
        return {
            'azione': 'save', 'id': '0', 'partita_iva': str(secrets.randbelow(10**11)).zfill(11),
            'ragione_sociale': self.prefix + secrets.token_hex(3), 'tipologia_azienda[]': ['Cliente'],
            'organico_medio': '11-25', 'fatturato': '<500K', 'categoria': 'Servizi',
            'rco_utente_id': self.users['consulente'], 'promotore_utente_id': self.users['promotore'],
            'sede_tipo[]': ['Legale'], 'sede_via[]': ['Via Roma'], 'sede_numero_civico[]': ['1'],
            'sede_cap[]': ['00100'], 'sede_regione[]': ['Lazio'], 'sede_provincia[]': ['RM'],
            'sede_comune[]': ['Roma'],
        }

    def save_company(self, data, page='aziende.php?action=new'):
        body = self.request(page, data)
        self.assertIn('correttamente.', body)
        row = self.sql("SELECT JSON_OBJECT('id',id,'organico_medio',organico_medio,'fatturato',fatturato,"
                       "'categoria',categoria,'rco',rco_utente_id,'promotore',promotore_utente_id) "
                       f"FROM aziende WHERE partita_iva='{data['partita_iva']}'")
        self.assertTrue(row, 'Company was not saved')
        return json.loads(row)

    def test_company_sixty_characters(self):
        import urllib.error
        data = self.company_data()
        name = self.prefix.ljust(60, 'è')
        data['ragione_sociale'] = name
        company = self.save_company(data)
        self.assertEqual(self.sql(f"SELECT ragione_sociale FROM aziende WHERE id={company['id']}"), name)
        data = self.company_data()
        data['ragione_sociale'] = name + 'à'
        self.assertIn('massimo 60 caratteri', self.request('aziende.php?action=new', data))
        with self.assertRaises(urllib.error.HTTPError) as error:
            self.request('aziende.php?action=new', dict(data, csrf_company=''))
        self.assertEqual(error.exception.code, 403)
        _, quick = self.quick_company(ragione_sociale=name)
        self.assertTrue(quick['ok'])
        self.assertEqual(self.sql(f"SELECT ragione_sociale FROM aziende WHERE id={quick['id']}"), name)
        self.assertFalse(self.quick_company(ragione_sociale=name+'a')[1]['ok'])

    def test_job_expenses(self):
        import urllib.error
        offer, job, (moment,) = self.create_sync_offer()
        detail = 'commesse.php?edit=' + job
        body = self.request(detail)
        self.assertNotIn('Compenso Promotore/Segnalatore', body)
        self.assertNotIn('cons-studio-', body)
        for link in ['aziende.php?view=' + offer['azienda_id'], 'offerte.php?view=' + offer['id']]:
            self.assertIn('href="' + link + '"', body)
            self.assertIn(self.prefix, self.request(link))
        token = re.search(r'name="csrf_token" value="([^"]+)"', body).group(1)
        payload = dict(azione='spesa', id=job, csrf_token=token, voce='0')
        self.sql("INSERT INTO fatture (commessa_id,momento_id,numero,anno_riferimento,importo,pagata) "
                 f"VALUES ({job},{moment},'spese-{job}',2026,250,1);"
                 "INSERT INTO pagamenti (fattura_id,data_pagamento,modalita_pagamento) VALUES (LAST_INSERT_ID(),'2026-11-05','Bonifico')")
        accounting = f"SELECT f.*, p.* FROM fatture f JOIN pagamenti p ON p.fattura_id=f.id WHERE f.commessa_id={job}"
        before = self.sql(accounting)
        self.assertTrue(before)
        trip = dict(payload, tipo='trasferta', luogo_partenza='Ricadi', luogo_arrivo='Vibo Valentia',
                    km_totali='100', costo_km='0,45', data_trasferta='2027-01-10', costo_totale='1')
        manual = dict(payload, tipo='spesa', data_spesa='2027-01-12', descrizione='Materiale', importo='120,00')
        for change, code in [({'csrf_token':'bad'},403), ({'km_totali':'-2'},422), ({'costo_km':'1.12345'},422)]:
            with self.assertRaises(urllib.error.HTTPError) as e:
                self.request(detail, dict(trip, **change))
            self.assertEqual(e.exception.code, code)
        self.assertIn('data-sum="4500"', self.request(detail, trip))
        trip['voce'] = self.sql(f'SELECT id FROM commessa_spese_trasferta WHERE commessa_id={job}')
        two = self.request(detail, dict(trip, voce=0, km_totali='125', costo_km='0.4567', data_trasferta='2027-01-15'))
        for value in ('57,09 €', '225,00', 'data-sum="10209"'):
            self.assertIn(value, two)
        self.assertIn('data-sum="8409"', self.request(detail, dict(trip, km_totali=60)))
        self.assertIn('data-sum="5709"', self.request(detail, dict(trip, elimina=1)))
        self.assertIn('data-sum="12000"', self.request(detail, manual))
        manual['voce'] = self.sql(f'SELECT id FROM commessa_ulteriori_spese WHERE commessa_id={job}')
        self.assertIn('data-sum="35000"', self.request(detail, dict(manual, importo='350')))
        _, other, _ = self.create_sync_offer()
        with self.assertRaises(urllib.error.HTTPError) as e:
            self.request('commesse.php?edit='+other, dict(manual, id=other, importo=1))
        self.assertEqual(e.exception.code, 422)
        self.assertIn('data-sum="0"', self.request(detail, dict(manual, elimina=1)))
        self.request(detail, dict(manual, voce=0))
        _, promoter = self.quick_company(**{'tipologia_azienda[]':['Promotore']})
        edit = 'offerte.php?edit=' + offer['id']
        offer.update(promotore_azienda_id=promoter['id'], commissione_tipo='euro', commissione_valore=300,
                     sconto_percentuale=20)
        offer['momento_costo_totale[]'] = ['6250']
        for mode, value, total in [('euro',300,42000), ('percentuale',10,62000), ('','',12000)]:
            offer.update(commissione_tipo=mode, commissione_valore=value)
            self.assertIn('Offerta aggiornata correttamente', self.request(edit, offer))
            body = self.request(detail)
            self.assertEqual(body.count('Compenso Promotore/Segnalatore'), int(bool(mode)))
            self.assertIn(f'data-sum="{total}"', body)
            self.assertIn('data-sum="5709"', body)
        self.sql("UPDATE commessa_momenti_consuntivo SET ore_studio='03:30',data_prevista='2027-01-04' "
                 f"WHERE momento_id={moment}")
        actual = dict(id=moment, data_momento='2026-11-03', tipologia='Verifica',
                      valore_giornaliero_uomo=100, costo_totale=4200, giorni=1, ore=6, numero_incontri=3)
        self.assertIn('salvati correttamente', self.request(detail, self.consuntivo_payload(job, token, [actual])))
        self.assertEqual(self.sql(f"SELECT ore_studio,data_prevista FROM commessa_momenti_consuntivo WHERE momento_id={moment}"),
                         '03:30\t2027-01-04')

        self.assertEqual(self.sql(accounting), before)

    def test_new_form(self):
        body = self.request('aziende.php?action=new')
        form = Form(body).selects
        for label in ('Numero di Dipendenti', 'Fatturato', 'Settore di Attività', 'RCO', 'Promotore'):
            self.assertIn(label, body)
        self.assertEqual(set(form['organico_medio']), {'', '0-10', '11-25', '26-50', '51-250', '>250', 'Sconosciuto'})
        self.assertEqual(set(form['fatturato']), {'', '<500K', '500-1000K', '1000-5000', '>5000'})
        self.assertEqual(set(form['categoria']), {'', 'Agroalimentare', 'Commercio', 'Servizi', 'Edilizia',
                                                'Formazione', 'Manifatturiero', 'Sanità', 'Trasporti', 'Turismo', 'P.A'})
        self.assertNotIn('Filtri Aziende', body)
        self.assertNotIn('Elenco Aziende', body)
        listing = self.request('aziende.php')
        self.assertIn('Filtri Aziende', listing)
        self.assertIn('Elenco Aziende', listing)

    def test_company_types(self):
        create = 'aziende.php?action=new'
        name = 'tipologia_azienda[]'
        body = self.request(create)
        self.assertIn('Puoi scegliere più tipologie', body)
        self.assertEqual(set(Form(body).checkboxes[name]), {'Promotore', 'Fornitore', 'Partner', 'Cliente'})
        data = self.company_data()
        data[name] = ['Cliente', 'Fornitore']
        self.assertIn('Seleziona almeno una Tipologia', self.request(create, {**data, name: []}))
        self.assertIn('tipologie selezionate non sono valide', self.request(create, {**data, name: ['Altro']}))
        invalid = self.request(create, dict(data, categoria='Altro'))
        company_id = self.save_company(data)['id']
        for page in [invalid, self.request(f'aziende.php?edit={company_id}')]:
            states = Form(page).checkboxes[name]
            self.assertEqual({value for value in states if states[value]}, set(data[name]))
        for value in ('Cliente', 'Fornitore', 'Partner'):
            listing = self.request('aziende.php?' + urllib.parse.urlencode({
                'f_tipologia_azienda': value, 'f_partita_iva': data['partita_iva'],
            }))
            self.assertEqual(data['ragione_sociale'] in listing, value in data[name])

    @unittest.skipUnless(importlib.util.find_spec('playwright') and shutil.which('chromium'),
                         'The address editor test requires Playwright and Chromium')
    def test_company_address_editor(self):
        from playwright.sync_api import sync_playwright

        with sync_playwright() as runtime:
            browser = runtime.chromium.launch(executable_path=shutil.which('chromium'))
            page = browser.new_page(viewport={'width': 390, 'height': 850})
            page.set_default_timeout(10000)
            errors = []
            page.on('pageerror', lambda error: errors.append(str(error)))
            # Use the actual authenticated HTML and inline JS, with offline fixtures
            # for the two external dependencies (Bootstrap events and municipalities).
            page.route('**/*', lambda route: route.fulfill(content_type='text/html', body=body)
                       if route.request.resource_type == 'document' else route.abort())
            page.add_init_script("""
                window.fetch = async () => ({ok:true, json:async () => [
                    {regione:'Lazio', sigla:'RM', nome:'Roma'},
                    {regione:'Lombardia', sigla:'MI', nome:'Milano'}
                ]});
                const hide = () => document.querySelector('#modalSede').dispatchEvent(new Event('hidden.bs.modal'));
                window.bootstrap = {Modal:{getInstance: () => ({hide})}};
                document.addEventListener('click', e => {
                    if (e.target.matches('[data-bs-target="#modalSede"]')) {
                        document.querySelector('#modalSede').dispatchEvent(
                            Object.assign(new Event('show.bs.modal'), {relatedTarget:e.target}));
                    }
                    if (e.target.matches('#modalSede [data-bs-dismiss]')) hide();
                });
            """)
            body = self.request('aziende.php?action=new')
            page.goto('http://simplex.test/new')
            self.assertEqual(page.locator('#tipologia_azienda input:invalid').count(), 1)
            page.locator('#tipologia_azienda label').filter(has_text='Cliente').click()
            self.assertEqual(page.locator('#tipologia_azienda input:invalid').count(), 0)
            page.locator('input[value="Fornitore"]').press('Space')
            add = page.locator('[data-bs-target="#modalSede"]:not([data-index])')
            edit = page.locator('#sedi-table-body button').filter(has_text='Modifica')
            save = page.locator('#salva-sede')
            for kind, city, cap, region, province in [
                ('Legale', 'Roma', '00100', 'Lazio', 'RM'),
                ('Operativa', 'Milano', '20100', 'Lombardia', 'MI'),
            ]:
                add.click()
                self.assertEqual(page.input_value('#sede_via'), '')
                page.select_option('#sede_tipo', kind)
                page.fill('#sede_via', 'Via ' + city)
                page.fill('#sede_numero_civico', '1')
                page.fill('#sede_cap', cap)
                page.select_option('#sede_regione', region)
                page.select_option('#sede_provincia', province)
                page.select_option('#sede_comune', city)
                save.click()
            edit.nth(1).click()
            self.assertEqual(page.inner_text('#modalSedeLabel'), 'Modifica sede')
            self.assertEqual(save.inner_text(), 'Salva modifiche')
            page.fill('#sede_via', 'Via Nuova')
            save.click()
            edit.first.click()
            page.fill('#sede_via', 'Da annullare')
            page.locator('#modalSede button').filter(has_text='Annulla').click()
            add.click()
            self.assertEqual(page.input_value('#sede_via'), '')
            page.locator('#modalSede button.btn-close').click()
            data = self.company_data()
            form = page.locator('#tipologia_azienda')
            for key in data:
                if key.startswith('sede_') or key == 'tipologia_azienda[]':
                    data[key] = form.evaluate('(group, key) => new FormData(group.form).getAll(key)', key)
            self.assertEqual(data['sede_via[]'], ['Via Roma', 'Via Nuova'])
            self.assertEqual(set(data['tipologia_azienda[]']), {'Cliente', 'Fornitore'})
            row = self.save_company(data)
            body = self.request(f"aziende.php?edit={row['id']}")
            page.goto('http://simplex.test/edit')
            self.assertEqual(edit.count(), 2)
            self.assertEqual(page.locator('#tipologia_azienda input:checked').count(), 2)
            edit.nth(1).click()
            for field in ('tipo', 'via', 'numero_civico', 'cap', 'regione', 'provincia', 'comune'):
                self.assertEqual(page.input_value('#sede_' + field), data[f'sede_{field}[]'][1])
            page.fill('#sede_numero_civico', '2')
            save.click()
            numbers = page.locator('[name="sede_numero_civico[]"]')
            self.assertEqual(numbers.count(), 2)
            self.assertEqual(numbers.last.input_value(), '2')
            self.assertFalse(errors)
            browser.close()

    def test_company_documents(self):
        company_id = self.save_company(self.company_data())['id']
        view = f'aziende.php?view={company_id}'
        other = self.save_company(self.company_data())['id']
        labels = ['Amministrazione', 'Commerciale', 'Produzione']
        form = Form(self.request(view)).selects
        self.assertEqual(set(form['etichetta']), {'', *labels})
        self.assertEqual(set(form['etichetta_file']), {'', 'senza', *labels})

        # The web container owns the uploads. Remove only files containing this test's nonce.
        self.addCleanup(subprocess.run, [
            'docker', 'exec', 'simplex3-web', 'php', '-r',
            '$dir = "/app/uploads/aziende/" . (int)$argv[1]; '
            'foreach (glob("$dir/file_*.txt") as $file) { '
            'if (file_get_contents($file) === $argv[2]) unlink($file); } '
            'if (is_dir($dir) && count(scandir($dir)) === 2) rmdir($dir);',
            str(company_id), self.prefix,
        ], check=True)

        def upload(label):
            boundary = secrets.token_hex(18)
            fields = {'csrf_company': self.company_token, 'azione': 'upload_file', 'id': company_id, 'etichetta': label}
            parts = [f'--{boundary}\r\nContent-Disposition: form-data; name="{k}"\r\n\r\n{v}\r\n'
                     for k, v in fields.items()]
            parts.append(f'--{boundary}\r\nContent-Disposition: form-data; name="allegato"; '
                         f'filename="{label or "storico"}.txt"\r\nContent-Type: text/plain\r\n\r\n'
                         f'{self.prefix}\r\n--{boundary}--\r\n')
            req = urllib.request.Request('http://127.0.0.1:8000/' + view + '&etichetta_file=Commerciale',
                                         ''.join(parts).encode(), {'Content-Type': 'multipart/form-data; boundary=' + boundary})
            with self.client.open(req, timeout=20) as response:
                return response.read().decode()

        self.assertIn('Etichetta non valida', upload('Sconosciuta'))
        for label in ['', *labels]:
            result = upload(label)
            self.assertIn('File caricato correttamente', result)
            self.assertNotIn('Amministrazione.txt', result)
        self.assertIn('Commerciale.txt', result)
        self.assertNotIn('Produzione.txt', result)
        counts = self.sql(f'SELECT COUNT(*), SUM(etichetta IS NULL) FROM aziende_file WHERE azienda_id={company_id}')
        self.assertEqual(counts, '4\t1')
        listing = self.request(view)
        for label in ['senza', *labels]:
            filename = ('storico' if label == 'senza' else label) + '.txt'
            self.assertIn(filename, listing)
            body = self.request(view + '&etichetta_file=' + label)
            self.assertIn(filename, body)
            self.assertEqual(body.count('>Scarica</a>'), 1)
            self.assertIn('>Visualizza</a>', body)
            self.assertIn('>' + ('Senza etichetta' if label == 'senza' else label) + '</span>', body)
            if label == 'senza':
                for mode in ('view', 'download'):
                    link = re.search(r'download_azienda_file\.php\?id=\d+&mode=' + mode, body)
                    self.assertIsNotNone(link)
                    self.assertEqual(self.request(link.group()), self.prefix)
        empty = self.request(f'aziende.php?view={other}&etichetta_file=Commerciale')
        self.assertIn('Nessun documento per questa etichetta', empty)
        self.assertNotIn('Commerciale.txt', empty)

    def test_role_selection(self):
        form = Form(self.request('aziende.php?action=new')).selects
        self.assertEqual(set(form['rco_utente_id']), {''} | {self.users[k] for k in ('admin', 'area', 'consulente', 'misto')})
        self.assertEqual(set(form['promotore_utente_id']), {'', self.users['promotore'], self.users['misto']})
        roles = self.sql(f"SELECT ruolo FROM utenti_ruoli WHERE utente_id={self.users['misto']}")
        self.assertEqual(set(roles.splitlines()), {'Tecnico Esperto', 'Promotore', 'Consulente'})

    def test_create_edit_and_filter(self):
        employees = ['0-10', '11-25', '26-50', '51-250', '>250', 'Sconosciuto']
        revenue = ['<500K', '500-1000K', '1000-5000', '>5000']
        sectors = ['Agroalimentare', 'Commercio', 'Servizi', 'Edilizia', 'Formazione',
                   'Manifatturiero', 'Sanità', 'Trasporti', 'Turismo', 'P.A']
        for i, sector in enumerate(sectors):
            with self.subTest(sector=sector):
                data = self.company_data()
                data.update(organico_medio=employees[i % len(employees)], fatturato=revenue[i % len(revenue)], categoria=sector)
                row = self.save_company(data)
                for field in ('organico_medio', 'fatturato', 'categoria'):
                    self.assertEqual(row[field], data[field])
                self.assertEqual(str(row['rco']), self.users['consulente'])
                self.assertEqual(str(row['promotore']), self.users['promotore'])
                edit = Form(self.request('aziende.php?edit=' + str(row['id']))).selects
                for field in ('organico_medio', 'fatturato', 'categoria', 'rco_utente_id', 'promotore_utente_id'):
                    self.assertTrue(edit[field][data[field]], field)
                data.update(id=str(row['id']), rco_utente_id=self.users['misto'], promotore_utente_id=self.users['misto'])
                row = self.save_company(data, 'aziende.php?edit=' + str(row['id']))
                self.assertEqual(str(row['rco']), self.users['misto'])
                self.assertEqual(str(row['promotore']), self.users['misto'])
                listing = self.request('aziende.php?' + urllib.parse.urlencode({
                    'f_promotore_utente_id': self.users['misto'], 'f_partita_iva': data['partita_iva'],
                }))
                self.assertIn(data['ragione_sociale'], listing)

    def test_reject_invalid_values(self):
        for field, value, message in [
            ('rco_utente_id', self.users['promotore'], 'RCO non valido'),
            ('promotore_utente_id', self.users['admin'], 'Promotore non valido'),
            ('rco_utente_id', self.users['tecnico'], 'RCO non valido'),
            ('promotore_utente_id', self.users['tecnico'], 'Promotore non valido'),
            ('organico_medio', '10-50', 'Numero di Dipendenti non valido'),
            ('fatturato', '< 2 Mln', 'Fatturato non valido'),
            ('categoria', 'Inventato', 'Settore di Attività non valido'),
        ]:
            with self.subTest(field=field, value=value):
                data = self.company_data()
                data[field] = value
                body = self.request('aziende.php?action=new', data)
                self.assertIn(message, body)
                self.assertNotIn('Filtri Aziende', body)
                self.assertNotIn('Elenco Aziende', body)
                self.assertEqual(self.sql(f"SELECT COUNT(*) FROM aziende WHERE partita_iva='{data['partita_iva']}'"), '0')

    def test_legacy_values_are_preserved(self):
        data = self.company_data()
        row = self.save_company(data)
        company_id = row['id']
        self.sql(f"UPDATE aziende SET organico_medio='10-50',fatturato='< 2 Mln',categoria='Edile',"
                 f"promotore_azienda_id={company_id} WHERE id={company_id}")
        data.update(id=str(company_id), organico_medio='10-50', fatturato='< 2 Mln', categoria='Edile')
        form = Form(self.request('aziende.php?edit=' + str(company_id))).selects
        for field in ('organico_medio', 'fatturato', 'categoria'):
            self.assertTrue(form[field][data[field]])
        updated = self.save_company(data, 'aziende.php?edit=' + str(company_id))
        for field in ('organico_medio', 'fatturato', 'categoria'):
            self.assertEqual(updated[field], data[field])
        self.assertEqual(self.sql(f'SELECT promotore_azienda_id FROM aziende WHERE id={company_id}'), str(company_id))

    def test_menu_icons(self):
        for page in ('utenti.php', 'aziende.php', 'bacheca.php', 'offerte.php', 'commesse.php',
                     'enti_certificazione.php', 'fatture.php', 'pagamenti.php', 'amministrazione_produzione.php'):
            with self.subTest(page=page):
                body = self.request(page)
                nav = re.search(r'<nav\b.*?</nav>', body, re.S).group()
                links = re.findall(r'<a\b.*?</a>', nav, re.S)
                self.assertEqual(len(links), 14)
                for link in links:
                    self.assertIn('<svg class="menu-icon"', link)
                    self.assertIn('aria-hidden="true"', link)


    def quick_company(self, **overrides):
        data = self.company_data()
        data.update(azione='ajax_create_azienda')
        data.update(overrides)
        result = json.loads(self.request('offerte.php?action=new', data))
        return data, result

    def offer_data(self, company_id):
        return {
            'azione': 'save', 'id': '0', 'azienda_id': str(company_id),
            'servizio': 'SICUREZZA', 'dettaglio_servizio': 'DVR (D. Lgs. 81/2008)',
            'stato': 'In Elaborazione', 'rco_utente_id': self.users['admin'],
            'data_offerta': '2026-10-23', 'validita_giorni': '30', 'data_scadenza': '',
            'modalita_pagamento': 'Bonifico Bancario f.m.v.f', 'sconto_percentuale': '0',
            'momenti_presenti': '1', 'momento_id[]': [''],
            'momento_data_momento[]': ['2026-11-01'],
            'momento_tipologia[]': ['Verifica personalizzata'],
            'momento_valore_giornaliero_uomo[]': ['100'], 'momento_costo_totale[]': ['200'],
        }

    def test_offer_company_popup(self):
        body = self.request('offerte.php?action=new')
        popup = body[body.index('id="modalNuovaAzienda"'):]
        form = Form(popup).selects
        self.assertIn('Settore di Attività', popup)
        self.assertIn('RCO', popup)
        self.assertIn('Edilizia', form['categoria'])
        self.assertEqual(set(form['rco_utente_id']), {''} | {self.users[k] for k in ('admin', 'area', 'consulente', 'misto')})
        data, result = self.quick_company()
        self.assertTrue(result['ok'], result)
        stored = json.loads(self.sql("SELECT JSON_OBJECT('rco',rco_utente_id,'categoria',categoria) "
                                     f"FROM aziende WHERE id={result['id']}"))
        self.assertEqual(str(stored['rco']), data['rco_utente_id'])
        self.assertEqual(stored['categoria'], 'Servizi')
        _, invalid = self.quick_company(rco_utente_id=self.users['tecnico'])
        self.assertFalse(invalid['ok'])
        self.assertIn('RCO non valido.', invalid['errors'])

    def test_duplicate_identifiers_between_flows(self):
        fiscal = str(secrets.randbelow(10**11)).zfill(11)
        data = self.company_data()
        data.update(partita_iva='', codice_fiscale=fiscal)
        body = self.request('aziende.php?action=new', data)
        self.assertIn('Azienda creata correttamente.', body)
        _, duplicate = self.quick_company(partita_iva='', codice_fiscale=fiscal)
        self.assertFalse(duplicate['ok'])
        self.assertIn('già censita a sistema', duplicate['errors'][0])
        fiscal2 = 'ABCDEF' + secrets.token_hex(5).upper()
        quick, created = self.quick_company(partita_iva='', codice_fiscale=fiscal2.lower())
        self.assertTrue(created['ok'], created)
        self.assertEqual(self.sql(f"SELECT codice_fiscale FROM aziende WHERE id={created['id']}"), fiscal2)
        other = self.company_data()
        other.update(partita_iva='', codice_fiscale=fiscal2)
        self.assertIn('già censita a sistema', self.request('aziende.php?action=new', other))
        quick, created = self.quick_company()
        self.assertTrue(created['ok'], created)
        other = self.company_data()
        other['partita_iva'] = quick['partita_iva']
        self.assertIn('già censita a sistema', self.request('aziende.php?action=new', other))
        _, duplicate = self.quick_company(partita_iva=quick['partita_iva'])
        self.assertFalse(duplicate['ok'])
        self.assertIn('già censita a sistema', duplicate['errors'][0])
        _, missing = self.quick_company(partita_iva='', codice_fiscale='')
        self.assertFalse(missing['ok'])
        self.assertIn('Codice Fiscale', missing['errors'][0])

    def test_offer_dates_typology_and_actions(self):
        body = self.request('offerte.php?action=new')
        self.assertNotIn('Filtri Offerte', body)
        self.assertNotIn('Elenco Offerte', body)
        self.assertNotIn('name="segnalato_da_utente_id"', body)
        self.assertIn('Promotore/Segnalatore', body)
        for name in ('data_offerta', 'data_scadenza', 'momento_data_momento[]'):
            tag = re.search(r'<input[^>]*name="' + re.escape(name) + r'"[^>]*>', body).group()
            self.assertIn('type="text"', tag)
            self.assertIn('js-offer-date', tag)
        self.assertIn('list="tipologie-momento"', body)
        # Check JS syntax, dynamically added row markup, and expiry calculation across DST.
        script = re.findall(r'<script>(.*?)</script>', body, re.S)[-1]
        subprocess.run(['node', '-e', 'new Function(' + json.dumps(script) + ')'], check=True)
        dates = script[script.index('function parseDate('):script.index('if(dataOff&&valIn&&scadIn)')]
        subprocess.run(['node', '-e', dates + "const assert=require('node:assert/strict');"
                        "assert.equal(addDays('23/10/2026',30),'22/11/2026');"
                        "assert.equal(daysBetween('2026-10-23','2026-11-22'),30);"
                        "assert.equal(addDays('28/02/2028',1),'29/02/2028');"], check=True)
        row_literal = re.search(r"tr.innerHTML=('.*?');", script).group(1)
        dynamic = subprocess.check_output(['node', '-e', 'console.log(' + row_literal + ')'], text=True)
        self.assertIn('type="text"', dynamic)
        self.assertIn('js-offer-date', dynamic)
        self.assertIn('list="tipologie-momento"', dynamic)
        data, company = self.quick_company()
        self.assertTrue(company['ok'], company)
        offer = self.offer_data(company['id'])
        response = self.request('offerte.php?action=new', offer)
        self.assertIn('Offerta creata correttamente', response)
        row = json.loads(self.sql("SELECT JSON_OBJECT('id',id,'date',data_offerta,'expiry',data_scadenza) "
                                  f"FROM offerte WHERE azienda_id={company['id']}"))
        self.assertEqual(row['date'], '2026-10-23')
        self.assertEqual(row['expiry'], '2026-11-22')
        self.assertEqual(self.sql(f"SELECT tipologia FROM offerta_momenti_lavorazione WHERE offerta_id={row['id']}"),
                         'Verifica personalizzata')
        edit = self.request('offerte.php?edit=' + str(row['id']))
        self.assertIn('value="23/10/2026"', edit)
        self.assertIn('value="Verifica personalizzata"', edit)
        listing = self.request('offerte.php')
        self.assertIn('Filtri Offerte', listing)
        for label in ('Modifica', 'Lavorazioni', 'Elimina'):
            self.assertRegex(listing, 'aria-label="' + label + '"><svg')
        # Awarding an existing offer must keep the same activity in its job.
        offer.update(id=str(row['id']), stato='Aggiudicata')
        offer['momento_id[]'] = [self.sql(f"SELECT id FROM offerta_momenti_lavorazione WHERE offerta_id={row['id']}")]
        self.assertIn('Offerta aggiornata correttamente', self.request('offerte.php?edit=' + str(row['id']), offer))
        self.assertEqual(self.sql("SELECT m.tipologia FROM commessa_momenti_lavorazione m "
                                  "JOIN commesse c ON c.id=m.commessa_id "
                                  f"WHERE c.offerta_id={row['id']}"), 'Verifica personalizzata')

    def test_offer_rejects_invalid_date_or_typology(self):
        _, company = self.quick_company()
        for field, value, message in [
            ('data_offerta', '2026-02-30', 'Data Offerta obbligatoria e non valida'),
            ('momento_data_momento[]', ['2026-02-30'], 'Data del momento di lavorazione non valida'),
            ('momento_tipologia[]', ['x' * 121], 'Tipologia obbligatoria e massimo 120 caratteri'),
        ]:
            with self.subTest(field=field):
                data = self.offer_data(company['id'])
                data[field] = value
                body = self.request('offerte.php?action=new', data)
                self.assertIn(message, body)
                self.assertNotIn('Elenco Offerte', body)
                self.assertEqual(self.sql(f"SELECT COUNT(*) FROM offerte WHERE azienda_id={company['id']}"), '0')

    def login_as(self, suffix):
        self.request('logout.php')
        self.request('login.php', {'identifier': self.prefix + suffix, 'password': self.password})
        self.request('aziende.php?action=new')

    def test_offer_status_and_award_without_area(self):
        form = self.request('offerte.php?action=new')
        self.assertIn('value="Approvata e Inviata"', form)
        self.assertNotIn('value="Inviata"', form)
        self.assertNotIn('name="responsabile_area_utente_id"', form)
        self.assertNotIn('toggleResponsabileArea', form)
        _, company = self.quick_company()
        offer = self.offer_data(company['id'])
        offer['stato'] = 'Approvata e Inviata'
        self.assertIn('Offerta creata correttamente', self.request('offerte.php?action=new', offer))
        offer_id = self.sql(f"SELECT id FROM offerte WHERE azienda_id={company['id']}")
        self.assertEqual(self.sql(f'SELECT stato FROM offerte WHERE id={offer_id}'), 'Approvata e Inviata')
        self.sql(f"UPDATE offerte SET stato='Inviata' WHERE id={offer_id}")
        edit = self.request('offerte.php?edit=' + offer_id)
        self.assertIn('value="Approvata e Inviata" selected', edit)
        self.assertEqual(self.sql(f'SELECT stato FROM offerte WHERE id={offer_id}'), 'Approvata e Inviata')
        offer.update(id=offer_id, stato='Aggiudicata')
        offer['momento_id[]'] = [self.sql(f"SELECT id FROM offerta_momenti_lavorazione WHERE offerta_id={offer_id}")]
        self.assertIn('Offerta aggiornata correttamente', self.request('offerte.php?edit=' + offer_id, offer))
        self.assertEqual(self.sql(f'SELECT responsabile_area_utente_id IS NULL FROM offerte WHERE id={offer_id}'), '1')
        self.assertNotIn('name="responsabile_area_utente_id"', self.request('offerte.php?edit=' + offer_id))

    def create_sync_offer(self, count=1):
        _, company = self.quick_company()
        data = self.offer_data(company['id'])
        data['momento_costo_totale[]'] = ['250']
        for field in data:
            if field.startswith('momento_'):
                data[field] *= count
        self.assertIn('Offerta creata correttamente', self.request('offerte.php?action=new', data))
        # Check links and initial actuals before ever opening the job.
        rows = self.sql("SELECT c.offerta_id,c.id,o.id,m.id FROM commesse c "
                        "JOIN offerte f ON f.id=c.offerta_id "
                        "JOIN offerta_momenti_lavorazione o ON o.offerta_id=f.id "
                        "JOIN commessa_momenti_lavorazione m ON m.commessa_id=c.id AND m.offerta_momento_id=o.id "
                        "JOIN commessa_momenti_consuntivo a ON a.momento_id=m.id "
                        f"WHERE f.azienda_id={company['id']} AND m.attivo=1 AND a.costo_totale=250 ORDER BY o.id")
        pairs = [row.split('\t') for row in rows.splitlines()]
        self.assertEqual(len(pairs), count)
        data['id'] = pairs[0][0]
        data['momento_id[]'] = [row[2] for row in pairs]
        return data, pairs[0][1], [row[3] for row in pairs]

    def test_offer_legacy_payment_and_unambiguous_link(self):
        data, job, [moment] = self.create_sync_offer()
        offer = data['id']
        self.sql(f"UPDATE offerte SET modalita_pagamento='rimessa diretta' WHERE id={offer};"
                 f"UPDATE commessa_momenti_lavorazione SET offerta_momento_id=NULL WHERE id={moment}")
        edit = 'offerte.php?edit=' + offer
        for page in ('offerte.php?action=new', edit):
            body = self.request(page)
            self.assertEqual(body.count('value="Rimessa Diretta"'), 1)
            self.assertNotIn('value="rimessa diretta"', body)
        self.assertTrue(Form(body).selects['modalita_pagamento']['Rimessa Diretta'])
        data['momenti_versione'] = re.search(r'name="momenti_versione" value="([^"]+)"', body).group(1)
        data['modalita_pagamento'] = 'rimessa diretta'
        data['momento_costo_totale[]'] = ['320']
        self.assertIn('Offerta aggiornata correttamente', self.request(edit, data))
        data['momento_costo_totale[]'] = ['360']
        self.assertIn('Preventivo modificato da un altro utente', self.request(edit, data))
        self.assertEqual(self.sql(f"SELECT modalita_pagamento FROM offerte WHERE id={offer}"), 'Rimessa Diretta')
        self.assertEqual(self.sql("SELECT offerta_momento_id FROM commessa_momenti_lavorazione "
                                  f"WHERE commessa_id={job} AND id={moment} AND costo_totale=320"),
                         data['momento_id[]'][0])

    def test_offer_sync_identical_rows_actuals_and_completion(self):
        data, job, (first, second) = self.create_sync_offer(2)
        edit = 'offerte.php?edit=' + data['id']
        detail = 'commesse.php?edit=' + job
        token = re.search(r'name="csrf_token" value="([^"]+)"', self.request(detail)).group(1)
        actual = dict(id=first, data_momento='2026-11-03', tipologia='Consuntivo conservato',
                      valore_giornaliero_uomo=100, costo_totale=180, giorni=1, ore=6, numero_incontri=3)
        self.assertIn('Momenti a consuntivo salvati correttamente.',
                      self.request(detail, self.consuntivo_payload(job, token, [actual])))
        actuals = f"SELECT * FROM commessa_momenti_consuntivo WHERE momento_id IN ({first},{second}) ORDER BY momento_id"
        baseline = self.sql(actuals)
        first_source, removed_source = data['momento_id[]']
        data['momento_id[]'] = [first_source, '']
        data['momento_data_momento[]'] = ['2026-12-01', '2026-12-02']
        data['momento_tipologia[]'] = ['Rettifica', 'Nuova']
        data['momento_costo_totale[]'] = ['300', '150']
        data['momento_valore_giornaliero_uomo[]'] = ['200', '100']
        self.assertIn('Offerta aggiornata correttamente', self.request(edit, data))
        active = ("SELECT m.id,m.offerta_momento_id,m.tipologia,m.data_momento,m.costo_totale,"
                  "m.valore_giornaliero_uomo,m.giorni,m.ore,a.costo_totale FROM commessa_momenti_lavorazione m "
                  "LEFT JOIN commessa_momenti_consuntivo a ON a.momento_id=m.id "
                  f"WHERE m.commessa_id={job} AND m.attivo=1 ORDER BY m.id")
        saved = self.sql(active)
        original, added = [row.split('\t') for row in saved.splitlines()]
        self.assertEqual(original, [first, first_source, 'Rettifica', '2026-12-01', '300.00', '200.00', '1.00', '4.00', '180.00'])
        self.assertNotEqual(added[0], second)
        self.assertNotIn(added[1], (first_source, removed_source, 'NULL'))
        self.assertEqual(added[2:], ['Nuova', '2026-12-02', '150.00', '100.00', '1.00', '4.00', '150.00'])
        self.assertEqual(self.sql(actuals), baseline)
        data['momento_id[]'][1] = added[1]
        self.assertIn('Offerta aggiornata correttamente', self.request(edit, data))
        for _ in range(2):
            body = self.request(detail)
            self.assertIn('€ 450,00', body)
            self.assertIn(f'data-storico-id="{second}"', body)
            self.assertNotIn(f'name="consuntivi[{second}]', body)
        self.assertEqual(self.sql(active), saved)
        self.assertEqual(self.sql(actuals), baseline)
        self.assertEqual(self.sql(f"SELECT COUNT(*) FROM commessa_momenti_lavorazione WHERE commessa_id={job}"), '3')
        stale = self.consuntivo_payload(job, token, [dict(actual, id=second)])
        self.assertIn('non appartiene a questa commessa', self.request(detail, stale))
        self.assertEqual(self.sql(actuals), baseline)
        self.request(detail, dict(azione='complete_momento', id=job, csrf_token=token, momento_id=second))
        self.request(detail, dict(azione='complete_commessa', id=job, csrf_token=token))
        self.assertEqual(self.sql(f"SELECT attivo,completato FROM commessa_momenti_lavorazione WHERE id={second}"), '0\t0')
        documents = f"SELECT righe_json FROM proforme WHERE commessa_id={job} AND importo=450"
        issued = self.sql(documents)
        self.assertEqual([str(line['id']) for line in json.loads(issued)], [first, added[0]])
        data['momento_costo_totale[]'][0] = '310'
        self.assertIn('Offerta aggiornata correttamente', self.request(edit, data))
        self.assertEqual(self.sql(f"SELECT stato FROM commesse WHERE id={job}"), 'Completato')
        self.assertEqual(self.sql(documents), issued)

    def test_offer_remove_last_moment_with_paid_invoice(self):
        data, job, [moment] = self.create_sync_offer()
        self.request('commesse.php?edit=' + job)
        self.sql(f"UPDATE commessa_momenti_lavorazione SET completato=1,completato_il=NOW() WHERE id={moment};"
                 "INSERT INTO fatture (commessa_id,momento_id,numero,anno_riferimento,importo,pagata) "
                 f"VALUES ({job},{moment},'paid-{job}',2026,250,1);"
                 "INSERT INTO pagamenti (fattura_id,data_pagamento,modalita_pagamento) VALUES (LAST_INSERT_ID(),'2026-11-05','Bonifico')")
        history = ("SELECT m.completato,m.completato_il,a.*,f.*,p.* FROM commessa_momenti_lavorazione m "
                   "JOIN commessa_momenti_consuntivo a ON a.momento_id=m.id "
                   "JOIN fatture f ON f.momento_id=m.id JOIN pagamenti p ON p.fattura_id=f.id "
                   f"WHERE m.id={moment}")
        snapshot = self.sql(history)
        self.assertTrue(snapshot)
        empty = {k: v for k, v in data.items() if not k.startswith('momento_')}
        edit = 'offerte.php?edit=' + data['id']
        empty.pop('momenti_presenti')
        self.assertNotIn('Offerta aggiornata correttamente', self.request(edit, empty))
        self.assertEqual(self.sql(f"SELECT attivo FROM commessa_momenti_lavorazione WHERE id={moment}"), '1')
        empty['momenti_presenti'] = '1'
        self.assertIn('Offerta aggiornata correttamente', self.request(edit, empty))
        history_page = self.request('commesse.php?edit=' + job)
        self.assertIn(f'data-storico-id="{moment}"', history_page)
        self.assertIn(f'Fattura paid-{job}', history_page)
        self.assertEqual(self.sql(f"SELECT COUNT(*) FROM offerta_momenti_lavorazione WHERE offerta_id={data['id']}"), '0')
        self.assertEqual(self.sql(f"SELECT SUM(attivo) FROM commessa_momenti_lavorazione WHERE commessa_id={job}"), '0')
        self.assertEqual(self.sql(history), snapshot)

    def test_offer_sync_invalid_ids_and_ambiguous_history(self):
        data, job, moments = self.create_sync_offer(2)
        other, _, _ = self.create_sync_offer()
        edit = 'offerte.php?edit=' + data['id']
        data.update(note='Do not save')
        ids = data['momento_id[]']
        invalid = self.request(edit, dict(data, data_offerta='2026-02-30'))
        self.assertEqual(re.findall(r'name="momento_id\[\]" value="(\d+)"', invalid), ids)
        for forged in ([ids[0], ids[0]], [ids[0], other['momento_id[]'][0]]):
            body = self.request(edit, {**data, 'momento_id[]': forged})
            self.assertIn('Identificativo momento non valido', body)
        self.assertNotIn('Offerta aggiornata correttamente', self.request(edit, {**data, 'momento_id[]': ids[:1]}))
        self.sql(f"UPDATE commessa_momenti_lavorazione SET offerta_momento_id=NULL WHERE commessa_id={job}")
        data['momento_costo_totale[]'][0] = '300'
        page = self.request(edit, data)
        self.assertIn('Collegamento momenti ambiguo', page)
        self.assertIn(f"offerta #{data['id']}, commessa #{job}", page)
        self.assertIn('momenti commessa ' + ', '.join(moments), page)
        self.assertIn('momenti offerta ' + ', '.join(ids), page)
        self.assertEqual(self.sql(f"SELECT note IS NULL FROM offerte WHERE id={data['id']}"), '1')
        self.assertEqual(self.sql(f"SELECT id FROM offerta_momenti_lavorazione WHERE offerta_id={data['id']} "
                                  "AND costo_totale=250 ORDER BY id").splitlines(), ids)
        self.assertEqual(self.sql(f"SELECT id FROM commessa_momenti_lavorazione WHERE commessa_id={job} "
                                  "AND offerta_momento_id IS NULL ORDER BY id").splitlines(), moments)

    def test_offer_sync_rollback_on_database_error(self):
        data, job, [moment] = self.create_sync_offer()
        offer = data['id']
        snapshot = (f"SELECT * FROM offerte WHERE id={offer};"
                    f"SELECT * FROM offerta_momenti_lavorazione WHERE offerta_id={offer};"
                    f"SELECT * FROM commessa_momenti_lavorazione WHERE commessa_id={job}")
        before = self.sql(snapshot)
        data['momento_costo_totale[]'] = ['330']
        data['note'] = 'Roll back this change'
        # Fail late, after writing the offer, only on the dedicated test row.
        trigger = self.prefix + 'sync_failure'
        try:
            self.sql(f"DELIMITER //\nCREATE TRIGGER {trigger} BEFORE UPDATE ON commessa_momenti_lavorazione "
                     f"FOR EACH ROW BEGIN IF OLD.id={moment} THEN SIGNAL SQLSTATE '45000' "
                     "SET MESSAGE_TEXT='sync test'; END IF; END//\nDELIMITER ;")
            self.assertIn('Salvataggio annullato', self.request('offerte.php?edit=' + offer, data))
            self.assertEqual(self.sql(snapshot), before)
        finally:
            self.sql(f"DROP TRIGGER IF EXISTS {trigger}")

    def test_dashboard_assignment_total_and_notes(self):
        _, company = self.quick_company()
        offer = self.offer_data(company['id'])
        offer.update(stato='Aggiudicata', sconto_percentuale='10', note='Nota <b>riservata</b> & dettagli')
        offer['momento_id[]'] = ['', '']
        offer['momento_data_momento[]'] = ['2026-11-01', '2026-11-02']
        offer['momento_tipologia[]'] = ['Apertura', 'Verifica']
        offer['momento_valore_giornaliero_uomo[]'] = ['100', '50']
        offer['momento_costo_totale[]'] = ['200', '50']
        self.assertIn('Offerta creata correttamente', self.request('offerte.php?action=new', offer))
        offer_id = self.sql(f"SELECT id FROM offerte WHERE azienda_id={company['id']}")
        job_id = self.sql(f'SELECT id FROM commesse WHERE offerta_id={offer_id}')
        try:
            for role in ('admin', 'area'):
                self.login_as(role)
                body = self.request('bacheca.php')
                self.assertNotIn('Tutte le commesse', body)
                self.assertIn('id="modalAssegnaConsulente"', body)
                self.assertIn('data-commessa-id="' + job_id + '"', body)
            table = body.split('<div class="card-header">Commesse da Assegnare</div>', 1)[1].split('</table>', 1)[0]
            self.assertIn('Importo', table)
            self.assertIn('€ 225,00', table)
            self.assertIn('data-note="Nota &lt;b&gt;riservata&lt;/b&gt; &amp; dettagli"', table)
            self.assertIn('aria-label="Visualizza note offerta"', table)
            # Bootstrap's modal event must populate the hidden job ID and render notes as text.
            script = '\n'.join(part for part in re.findall(r'<script>(.*?)</script>', body, re.S)
                               if 'modalAssegnaConsulente' in part or 'modalNoteOfferta' in part)
            node_test = r"""
const assert=require('node:assert/strict');
const elements={};
const document={getElementById(id){return elements[id] ||= {events:{},value:'',textContent:'',addEventListener(name,fn){this.events[name]=fn;}};}};
new Function('document', SCRIPT)(document);
elements.modalAssegnaConsulente.events['show.bs.modal']({relatedTarget:{dataset:{commessaId:'123',commessaProtocollo:'42/2026'}}});
assert.equal(elements.commessaIdModal.value,'123');
assert.equal(elements.protocolloCommessaModal.textContent,'42/2026');
assert.equal(elements.consulenteIncaricatoModal.value,'');
elements.noteAssegnazioneModal.value='Nota per la prima commessa';
elements.modalAssegnaConsulente.events['show.bs.modal']({relatedTarget:{dataset:{commessaId:'456',commessaProtocollo:'43/2026'}}});
assert.equal(elements.commessaIdModal.value,'456');
assert.equal(elements.noteAssegnazioneModal.value,'');
elements.modalNoteOfferta.events['show.bs.modal']({relatedTarget:{dataset:{note:'<b>Nota</b>'}}});
assert.equal(elements.testoNoteOfferta.textContent,'<b>Nota</b>');
""".replace('SCRIPT', json.dumps(script))
            subprocess.run(['node', '-e', node_test], check=True)
            token = self.assignment_token(body)
            instructions = 'Sopralluogo <b>riservato</b>\nContattare il cliente'
            payload = {'azione': 'assegna_consulente', 'commessa_id': job_id,
                       'note_assegnazione': instructions,
                       'consulente_utente_id': self.users['consulente'], 'csrf_token': token}
            invalid = dict(payload, consulente_utente_id=self.users['tecnico'])
            self.assertIn('Seleziona un consulente valido.', self.request('bacheca.php', invalid))
            import urllib.error
            with self.assertRaises(urllib.error.HTTPError) as error:
                self.request('bacheca.php', dict(payload, csrf_token='invalid'))
            self.assertEqual(error.exception.code, 403)
            self.sql(f"UPDATE utenti SET attivo=0 WHERE id={self.users['misto']}")
            try:
                choices = Form(self.request('bacheca.php')).selects['consulente_utente_id']
                self.assertNotIn(self.users['misto'], choices)
                self.assertIn('Seleziona un consulente valido.', self.request('bacheca.php', dict(payload, consulente_utente_id=self.users['misto'])))
            finally:
                self.sql(f"UPDATE utenti SET attivo=1 WHERE id={self.users['misto']}")
            assigned = self.request('bacheca.php', payload)
            self.assertIn('Consulente incaricato aggiornato correttamente.', assigned)
            self.assertNotIn('data-commessa-id="' + job_id + '"', assigned)
            self.assert_assignment(job_id, 'consulente', instructions, offer['note'])
            # Repeated submissions cannot overwrite an existing assignment.
            duplicate = dict(payload, consulente_utente_id=self.users['misto'], note_assegnazione='Sovrascrivi')
            self.assertIn('Commessa aggiudicata non trovata.', self.request('bacheca.php', duplicate))
            self.assert_assignment(job_id, 'consulente', instructions, offer['note'])
            detail = 'commesse.php?edit=' + job_id
            escaped = 'Sopralluogo &lt;b&gt;riservato&lt;/b&gt;\nContattare il cliente'
            self.assertIn(escaped, self.request(detail))
            offer['id'] = offer_id
            offer['momento_id[]'] = self.sql(
                f'SELECT id FROM offerta_momenti_lavorazione WHERE offerta_id={offer_id} ORDER BY id'
            ).splitlines()
            self.assertIn('Offerta aggiornata correttamente', self.request('offerte.php?edit=' + offer_id, offer))
            self.assert_assignment(job_id, 'consulente', instructions, offer['note'])
            self.login_as('consulente')
            own_dashboard = self.request('bacheca.php')
            self.assertIn('Commesse assegnate al tuo account', own_dashboard)
            self.assertIn(company['ragione_sociale'], own_dashboard)
            self.assertNotIn('Commesse da Assegnare', own_dashboard)
            page = self.request(detail)
            self.assertIn(escaped, page)
            self.assertNotIn(instructions, page)
            self.login_as('misto')
            self.assertNotIn('Sopralluogo', self.request(detail))
            with self.assertRaises(urllib.error.HTTPError) as error:
                self.request('bacheca.php', payload)
            self.assertEqual(error.exception.code, 403)
        finally:
            self.login_as('admin')

    def test_dashboard_no_note_icon_for_empty_notes(self):
        _, company = self.quick_company()
        offer = self.offer_data(company['id'])
        offer['stato'] = 'Aggiudicata'
        self.request('offerte.php?action=new', offer)
        offer_id = self.sql(f"SELECT id FROM offerte WHERE azienda_id={company['id']}")
        job_id = self.sql(f'SELECT id FROM commesse WHERE offerta_id={offer_id}')
        body = self.request('bacheca.php')
        table = body.split('<div class="card-header">Commesse da Assegnare</div>', 1)[1].split('</table>', 1)[0]
        row = next(row for row in re.findall(r'<tr>.*?</tr>', table, re.S) if 'data-commessa-id="' + job_id + '"' in row)
        self.assertNotIn('js-note-offerta', row)
        self.assertIn('€ 200,00', row)

    def create_consuntivo_job(self):
        _, company = self.quick_company()
        offer = self.offer_data(company['id'])
        offer['momento_id[]'] = ['', '']
        offer['momento_data_momento[]'] = ['2026-11-01', '2026-11-02']
        offer['momento_tipologia[]'] = ['Apertura', 'Verifica personalizzata']
        offer['momento_valore_giornaliero_uomo[]'] = ['100', '50']
        offer['momento_costo_totale[]'] = ['200', '50']
        self.assertIn('Offerta creata correttamente', self.request('offerte.php?action=new', offer))
        offer_id = self.sql(f"SELECT id FROM offerte WHERE azienda_id={company['id']}")
        job_id = self.sql(f'SELECT id FROM commesse WHERE offerta_id={offer_id}')
        page = self.request('commesse.php?edit=' + job_id)
        rows = json.loads(self.sql("SELECT JSON_ARRAYAGG(JSON_OBJECT('id',id,'data_momento',data_momento,"
                                   "'tipologia',tipologia,'valore_giornaliero_uomo',valore_giornaliero_uomo,"
                                   "'costo_totale',costo_totale,'ore',ore,'giorni',giorni,"
                                   "'numero_incontri',numero_incontri,'ore_studio',ore_studio,'data_prevista',data_prevista)) "
                                   f'FROM commessa_momenti_lavorazione WHERE commessa_id={job_id}'))
        rows.sort(key=lambda row: row['id'])
        token = re.search(r'name="csrf_token" value="([^"]+)"', page).group(1)
        return job_id, offer_id, rows, token, page

    def consuntivo_payload(self, job_id, token, rows):
        data = {'azione': 'save_consuntivi', 'id': job_id, 'csrf_token': token}
        for row in rows:
            for field, value in row.items():
                if field != 'id':
                    data[f"consuntivi[{row['id']}][{field}]"] = '' if value is None else str(value)
        return data

    def test_consuntivo_inheritance_and_idempotency(self):
        job_id, _, rows, _, page = self.create_consuntivo_job()
        self.assertIn('Momenti a Consuntivo', page)
        self.assertIn('preventivo − consuntivo', page)
        self.assertIn('id="consuntivo-differenza" class="text-body-secondary">€ 0,00', page)
        for row in rows:
            match = self.sql("SELECT COUNT(*) FROM commessa_momenti_consuntivo a "
                             "JOIN commessa_momenti_lavorazione p ON p.id=a.momento_id "
                             f"WHERE p.id={row['id']} AND a.costo_totale=p.costo_totale "
                             "AND a.valore_giornaliero_uomo=p.valore_giornaliero_uomo AND a.giorni=p.giorni AND a.ore=p.ore")
            self.assertEqual(match, '1')
        self.request('commesse.php?edit=' + job_id)
        self.request('commesse.php?edit=' + job_id)
        self.assertEqual(self.sql('SELECT COUNT(*) FROM commessa_momenti_consuntivo a '
                                  'JOIN commessa_momenti_lavorazione p ON p.id=a.momento_id '
                                  f'WHERE p.commessa_id={job_id}'), '2')
        self.assertNotIn('Offerte ordinate per data di scadenza crescente', self.request('bacheca.php'))

    def test_consuntivo_save_differences_and_preserve_forecast(self):
        job_id, offer_id, rows, token, _ = self.create_consuntivo_job()
        forecast = self.sql(f'SELECT * FROM commessa_momenti_lavorazione WHERE commessa_id={job_id} ORDER BY id')
        offer_forecast = self.sql(f'SELECT * FROM offerta_momenti_lavorazione WHERE offerta_id={offer_id} ORDER BY id')
        data = self.consuntivo_payload(job_id, token, rows)
        first, second = rows[0]['id'], rows[1]['id']
        data.update({f'consuntivi[{first}][costo_totale]': '150',
                     f'consuntivi[{second}][costo_totale]': '80',
                     f'consuntivi[{first}][valore_giornaliero_uomo]': '12,50',
                     f'consuntivi[{first}][ore]': '1.25', f'consuntivi[{first}][giorni]': '3.5',
                     f'consuntivi[{first}][numero_incontri]': '4', f'consuntivi[{first}][ore_studio]': '02:30',
                     f'consuntivi[{first}][data_prevista]': '2026-12-01', f'consuntivi[{first}][tipologia]': 'Attività effettiva'})
        page = self.request('commesse.php?edit=' + job_id, data)
        self.assertIn('Momenti a consuntivo salvati correttamente.', page)
        self.assertIn('id="consuntivo-totale">€ 230,00', page)
        self.assertIn('id="consuntivo-differenza" class="text-success">€ +20,00', page)
        self.assertRegex(page, r'data-delta="costo_totale" data-planned="200.00" class="text-success">\+50,00')
        self.assertRegex(page, r'data-delta="costo_totale" data-planned="50.00" class="text-danger">-30,00')
        saved = json.loads(self.sql("SELECT JSON_OBJECT('valore',valore_giornaliero_uomo,'ore',ore,'giorni',giorni,"
                                    "'incontri',numero_incontri,'studio',ore_studio,'data',data_prevista) "
                                    f'FROM commessa_momenti_consuntivo WHERE momento_id={first}'))
        self.assertEqual(float(saved['valore']), 12.5)
        self.assertEqual(float(saved['ore']), 1.25)
        self.assertEqual(float(saved['giorni']), 3.5)
        self.assertEqual(saved['incontri'], 4)
        self.assertEqual(saved['studio'], '02:30')
        self.assertEqual(saved['data'], '2026-12-01')
        reload = self.request('commesse.php?edit=' + job_id)
        self.assertIn('value="Attività effettiva"', reload)
        self.assertIn('id="consuntivo-totale">€ 230,00', reload)
        data[f'consuntivi[{first}][costo_totale]'] = '240.01'
        page = self.request('commesse.php?edit=' + job_id, data)
        self.assertIn('id="consuntivo-differenza" class="text-danger">€ -70,01', page)
        data[f'consuntivi[{first}][costo_totale]'] = '0'
        data[f'consuntivi[{second}][costo_totale]'] = '0'
        page = self.request('commesse.php?edit=' + job_id, data)
        self.assertIn('id="consuntivo-totale">€ 0,00', page)
        self.assertIn('id="consuntivo-differenza" class="text-success">€ +250,00', page)
        self.assertEqual(self.sql(f'SELECT * FROM commessa_momenti_lavorazione WHERE commessa_id={job_id} ORDER BY id'), forecast)
        self.assertEqual(self.sql(f'SELECT * FROM offerta_momenti_lavorazione WHERE offerta_id={offer_id} ORDER BY id'), offer_forecast)

    def test_consuntivo_validation_and_ownership(self):
        import urllib.error
        job_id, _, rows, token, _ = self.create_consuntivo_job()
        first = rows[0]['id']
        baseline = self.sql(f'SELECT costo_totale FROM commessa_momenti_consuntivo WHERE momento_id={first}')
        for field, value in [('costo_totale', '-1'), ('ore', '1.234'), ('giorni', '1000000'),
                             ('numero_incontri', '1.5'), ('data_momento', '2026-02-30'), ('ore_studio', '02:99')]:
            with self.subTest(field=field):
                data = self.consuntivo_payload(job_id, token, rows)
                data[f'consuntivi[{first}][{field}]'] = value
                # A valid change in the other row must not be saved if any row is invalid.
                data[f"consuntivi[{rows[1]['id']}][costo_totale]"] = '999'
                page = self.request('commesse.php?edit=' + job_id, data)
                self.assertNotIn('Momenti a consuntivo salvati correttamente.', page)
                self.assertIn('alert alert-danger', page)
                self.assertEqual(self.sql(f'SELECT costo_totale FROM commessa_momenti_consuntivo WHERE momento_id={first}'), baseline)
                self.assertEqual(float(self.sql(f"SELECT costo_totale FROM commessa_momenti_consuntivo WHERE momento_id={rows[1]['id']}")), 50)
        other_id, _, other_rows, _, _ = self.create_consuntivo_job()
        data = self.consuntivo_payload(job_id, token, other_rows)
        self.assertIn('non appartiene a questa commessa', self.request('commesse.php?edit=' + job_id, data))
        data = self.consuntivo_payload(job_id, token, rows)
        with self.assertRaises(urllib.error.HTTPError) as error:
            self.request('commesse.php?edit=' + job_id, dict(data, csrf_token='bad'))
        self.assertEqual(error.exception.code, 403)

    def test_consuntivo_live_calculation(self):
        _, _, _, _, page = self.create_consuntivo_job()
        script = next(code for code in re.findall(r'<script>(.*?)</script>', page, re.S) if "document.getElementById('form-consuntivi')" in code)
        node_test = r"""
const assert=require('node:assert/strict');
const fields={valore_giornaliero_uomo:{value:'20'},costo_totale:{value:'40'},ore:{value:'4'},giorni:{value:'2'},numero_incontri:{value:'0'}};
const outputs=Object.keys(fields).map(field=>({dataset:{delta:field,planned:field==='costo_totale'?'100':'0'}}));
const row={querySelectorAll(){return outputs;},querySelector(selector){return fields[/data-field="(.*?)"/.exec(selector)[1]];}};
const form={events:{},querySelectorAll(){return [row];},addEventListener(name,fn){this.events[name]=fn;}};
const elements={'form-consuntivi':form,'consuntivo-preventivo':{dataset:{cents:'10000'}},'consuntivo-totale':{},'consuntivo-differenza':{}};
new Function('document', SCRIPT)({getElementById(id){return elements[id];}});
assert.equal(elements['consuntivo-differenza'].className,'text-success');
assert.equal(elements['consuntivo-differenza'].textContent,'€ +60,00');
form.events.click({target:{closest(){return {closest(){return row;}};}}});
assert.equal(fields.costo_totale.value,'50.00');
assert.equal(elements['consuntivo-differenza'].textContent,'€ +50,00');
fields.costo_totale.value='120.01';form.events.input();
assert.equal(elements['consuntivo-differenza'].className,'text-danger');
assert.equal(elements['consuntivo-differenza'].textContent,'€ -20,01');
fields.costo_totale.value='100';form.events.input();
assert.equal(elements['consuntivo-differenza'].className,'text-body-secondary');
""".replace('SCRIPT', json.dumps(script))
        subprocess.run(['node', '-e', node_test], check=True)

    def complete_proforma(self):
        job_id, _, rows, token, page = self.create_consuntivo_job()
        self.assertNotIn('Filtro ricerca commesse', page)
        self.assertNotIn('Elenco commesse generate', page)
        data = {'azione': 'complete_commessa', 'id': job_id, 'csrf_token': token}
        response = self.request('commesse.php?edit=' + job_id, data)
        self.assertIn('Commessa completata. Pro-Forma disponibile.', response)
        row = json.loads(self.sql("SELECT JSON_OBJECT('id',id,'data',data_emissione,'importo',importo,"
                                  "'azienda',azienda_json,'righe',righe_json) FROM proforme "
                                  f'WHERE commessa_id={job_id}'))
        return job_id, rows, token, row

    def credit_payload(self, pf_id, amount, date=None):
        page = self.request('proforme.php?view=' + str(pf_id))
        token = re.search(r'name="csrf_token" value="([^"]+)"', page).group(1)
        key = re.search(r'name="request_key" value="([^"]+)"', page)
        return {'azione': 'accredito', 'proforma_id': pf_id, 'csrf_token': token,
                'data_accredito': date or '2026-10-23', 'importo': amount,
                'request_key': key.group(1) if key else secrets.token_hex(16)}

    def test_proforma_completion_and_document_snapshot(self):
        job_id, rows, token, pf = self.complete_proforma()
        self.assertEqual(self.sql(f'SELECT stato FROM commesse WHERE id={job_id}'), 'Completato')
        self.assertEqual(self.sql(f'SELECT COUNT(*) FROM fatture WHERE commessa_id={job_id}'), '0')
        self.assertEqual(len(json.loads(pf['righe'])), 2)
        self.assertEqual(float(pf['importo']), 250)
        company = json.loads(pf['azienda'])
        page = self.request('proforme.php?view=' + str(pf['id']))
        self.assertIn(company['ragione_sociale'], page)
        self.assertIn(company['partita_iva'], page)
        self.assertIn('Verifica personalizzata', page)
        self.assertIn('type="date"', page)
        self.assertIn('href="proforme.php"', page)
        self.request('commesse.php?edit=' + job_id, {'azione': 'complete_commessa', 'id': job_id, 'csrf_token': token})
        self.assertEqual(self.sql(f'SELECT COUNT(*) FROM proforme WHERE commessa_id={job_id}'), '1')
        self.assertIn('Filtro ricerca commesse', self.request('commesse.php'))
        # Completing individual moments emits the same one-document job flow.
        other_id, _, other_rows, other_token, _ = self.create_consuntivo_job()
        for i, moment in enumerate(other_rows):
            self.request('commesse.php?edit=' + other_id, {'azione': 'complete_momento', 'id': other_id,
                         'momento_id': moment['id'], 'csrf_token': other_token})
            self.assertEqual(self.sql(f'SELECT COUNT(*) FROM proforme WHERE commessa_id={other_id}'), str(i))
        self.assertEqual(self.sql(f'SELECT COUNT(*) FROM fatture WHERE commessa_id={other_id}'), '0')

    def test_proforma_credits_and_colors(self):
        _, _, _, pf = self.complete_proforma()
        pf_id = pf['id']
        first = self.credit_payload(pf_id, '100.10', pf['data'])
        self.assertIn('Accredito registrato correttamente.', self.request('proforme.php?view=' + str(pf_id), first))
        page = self.request('proforme.php?view=' + str(pf_id))
        self.assertRegex(page, f'data-proforma-id="{pf_id}" class="table-warning"')
        self.assertIn('Acconto', page)
        self.request('proforme.php?view=' + str(pf_id), first)
        self.assertEqual(self.sql(f'SELECT COUNT(*) FROM proforma_accrediti WHERE proforma_id={pf_id}'), '1')
        second = self.credit_payload(pf_id, '149.90', pf['data'])
        self.request('proforme.php?view=' + str(pf_id), second)
        page = self.request('proforme.php?view=' + str(pf_id))
        self.assertRegex(page, f'data-proforma-id="{pf_id}" class="table-success"')
        self.assertIn('Saldo', page)
        self.assertIn('Residuo: € 0,00', page)
        self.assertEqual(float(self.sql(f'SELECT SUM(importo) FROM proforma_accrediti WHERE proforma_id={pf_id}')), 250)
        # A fresh crafted submission cannot overpay a settled document.
        extra = dict(second, importo='0.01', request_key=secrets.token_hex(16))
        self.assertIn('supera il residuo', self.request('proforme.php?view=' + str(pf_id), extra))
        self.assertEqual(self.sql(f'SELECT COUNT(*) FROM proforma_accrediti WHERE proforma_id={pf_id}'), '2')

    def test_proforma_overdue_conversion_and_immutable_invoice(self):
        import datetime
        _, _, _, pf = self.complete_proforma()
        pf_id = pf['id']
        page = self.request('proforme.php?view=' + str(pf_id))
        token = re.search(r'name="csrf_token" value="([^"]+)"', page).group(1)
        payload = {'azione': 'genera_fattura', 'proforma_id': pf_id, 'csrf_token': token}
        self.assertIn('solo dopo 30 giorni senza accrediti', self.request('proforme.php', payload))
        base_date = datetime.date.fromisoformat(pf['data'])
        for age, allowed in [(29, False), (30, True)]:
            issued = (base_date - datetime.timedelta(days=age)).isoformat()
            self.sql(f"UPDATE proforme SET data_emissione='{issued}' WHERE id={pf_id}")
            page = self.request('proforme.php?view=' + str(pf_id))
            pf_row = re.search(f'<tr data-proforma-id="{pf_id}".*?</tr>', page, re.S).group()
            self.assertEqual('table-danger' in pf_row, allowed)
            self.assertEqual('aria-label="Genera Fattura"' in pf_row, allowed)
        # Source changes must not alter the already issued customer/line snapshots.
        company = json.loads(pf['azienda'])
        self.sql(f"UPDATE aziende SET ragione_sociale=CONCAT(ragione_sociale,'_alt') WHERE id={company['id']}")
        response = self.request('proforme.php', payload)
        self.assertIn('Fattura generata', response)
        invoice_id = self.sql(f'SELECT fattura_id FROM proforme WHERE id={pf_id}')
        self.assertTrue(invoice_id and invoice_id != 'NULL')
        invoice = json.loads(self.sql("SELECT JSON_OBJECT('azienda',azienda_json,'righe',righe_json,'importo',importo) "
                                      f'FROM fatture WHERE id={invoice_id}'))
        self.assertEqual(invoice['azienda'], pf['azienda'])
        self.assertEqual(invoice['righe'], pf['righe'])
        self.assertEqual(float(invoice['importo']), float(pf['importo']))
        self.assertIn(company['ragione_sociale'], self.request('fatture.php?view=' + invoice_id))
        self.request('proforme.php', payload)
        self.assertEqual(self.sql(f'SELECT COUNT(*) FROM fatture WHERE proforma_id={pf_id}'), '1')
        credit = self.credit_payload(pf_id, '250', pf['data'])
        self.request('proforme.php', credit)
        self.assertEqual(self.sql(f'SELECT pagata FROM fatture WHERE id={invoice_id}'), '1')

    def test_proforma_validation_and_partial_payment_after_deadline(self):
        import datetime
        import urllib.error
        _, _, _, pf = self.complete_proforma()
        pf_id = pf['id']
        data = self.credit_payload(pf_id, '1', pf['data'])
        for changes in [{'importo': '-1'}, {'importo': '0'}, {'importo': '1.001'},
                        {'importo': '251'}, {'data_accredito': '2026-02-30'}]:
            self.assertIn('alert alert-danger', self.request('proforme.php', dict(data, **changes)))
        self.assertEqual(self.sql(f'SELECT COUNT(*) FROM proforma_accrediti WHERE proforma_id={pf_id}'), '0')
        with self.assertRaises(urllib.error.HTTPError) as error:
            self.request('proforme.php', dict(data, csrf_token='invalid'))
        self.assertEqual(error.exception.code, 403)
        old_date = (datetime.date.fromisoformat(pf['data']) - datetime.timedelta(days=31)).isoformat()
        self.sql(f"UPDATE proforme SET data_emissione='{old_date}' WHERE id={pf_id}")
        self.request('proforme.php', data)
        page = self.request('proforme.php?view=' + str(pf_id))
        row = re.search(f'<tr data-proforma-id="{pf_id}".*?</tr>', page, re.S).group()
        self.assertIn('table-warning', row)
        self.assertNotIn('Genera Fattura', row)
        payload = {'azione': 'genera_fattura', 'proforma_id': pf_id, 'csrf_token': data['csrf_token']}
        self.assertIn('solo dopo 30 giorni senza accrediti', self.request('proforme.php', payload))
        self.assertEqual(self.sql(f'SELECT COUNT(*) FROM fatture WHERE proforma_id={pf_id}'), '0')

    def test_company_vat_suggestions(self):
        import urllib.error
        data, company = self.quick_company()
        prefix = data['partita_iva'][:4]
        matches = json.loads(self.request('aziende_suggerimenti.php?q=' + prefix))
        self.assertTrue(any(int(row['id']) == company['id'] for row in matches))
        self.assertTrue(all(row['partita_iva'].startswith(prefix) for row in matches))
        self.assertLessEqual(len(matches), 10)
        for invalid in ['1', 'abc', "x' OR 1=1"]:
            self.assertEqual(json.loads(self.request('aziende_suggerimenti.php?q=' + urllib.parse.quote(invalid))), [])
        for page in ('aziende.php?action=new', 'offerte.php?action=new'):
            self.assertIn('assets/js/company-autocomplete.js', self.request(page))
        anonymous = urllib.request.build_opener(urllib.request.ProxyHandler({}))
        with self.assertRaises(urllib.error.HTTPError) as error:
            anonymous.open('http://127.0.0.1:8000/aziende_suggerimenti.php?q=' + prefix)
        self.assertEqual(error.exception.code, 401)

    def test_completion_preserves_legacy_invoices_and_requires_csrf(self):
        import urllib.error
        job_id, _, rows, token, _ = self.create_consuntivo_job()
        payload = {'azione': 'complete_commessa', 'id': job_id, 'csrf_token': token}
        with self.assertRaises(urllib.error.HTTPError) as error:
            self.request('commesse.php?edit=' + job_id, dict(payload, csrf_token='bad'))
        self.assertEqual(error.exception.code, 403)
        self.sql(f"INSERT INTO fatture (commessa_id,momento_id,numero,anno_riferimento,importo) VALUES ({job_id},{rows[0]['id']},'legacy-{job_id}',2026,200)")
        response = self.request('commesse.php?edit=' + job_id, payload)
        self.assertIn('ha già fatture emesse', response)
        self.assertEqual(self.sql(f'SELECT COUNT(*) FROM proforme WHERE commessa_id={job_id}'), '0')
        self.assertEqual(self.sql(f'SELECT COUNT(*) FROM fatture WHERE commessa_id={job_id}'), '1')
        self.assertEqual(self.sql(f'SELECT stato FROM commesse WHERE id={job_id}'), 'In corso')

    def test_company_autocomplete_interaction(self):
        from pathlib import Path
        script = (Path(__file__).resolve().parent.parent / 'assets/js/company-autocomplete.js').read_text()
        node_test = r"""
const assert=require('node:assert/strict');
const create=()=>({children:[],events:{},setAttribute(){},replaceChildren(){this.children=[];},appendChild(child){this.children.push(child);},addEventListener(name,fn){this.events[name]=fn;},focus(){this.focused=true;},querySelector(){return this.children[0];}});
const modal={};
const input=create();input.value='123';input.insertAdjacentElement=(where,box)=>input.box=box;input.closest=()=>modal;
const plain=create();plain.value='123';plain.insertAdjacentElement=(where,box)=>plain.box=box;plain.closest=()=>null;
const select={options:[{value:'42'}],value:'',dispatchEvent(){this.changed=true;}};
const document={querySelectorAll(){return [input,plain];},createElement(){return create();},getElementById(){return select;}};
globalThis.fetch=async()=>({ok:true,json:async()=>[{id:42,partita_iva:'12345678901',ragione_sociale:'Azienda <test>'}]});
globalThis.setTimeout=fn=>{fn();return 1;};globalThis.clearTimeout=()=>{};
globalThis.window={location:{href:''}};
let hidden=false;globalThis.bootstrap={Modal:{getInstance(){return {hide(){hidden=true;}};}}};
new Function('document', SCRIPT)(document);
(async()=>{
 input.events.input();plain.events.input();
 await new Promise(resolve=>setImmediate(resolve));
 assert.equal(input.box.children.length,1);
 assert.equal(input.box.children[0].textContent,'12345678901 — Azienda <test> (già censita)');
 input.box.children[0].events.click();
 assert.equal(select.value,'42');assert.equal(select.changed,true);assert.equal(hidden,true);
 plain.box.children[0].events.click();assert.equal(window.location.href,'aziende.php?view=42');
 input.value='1';input.events.input();assert.equal(input.box.children.length,0);
})().catch(error=>{console.error(error);process.exitCode=1;});
""".replace('SCRIPT', json.dumps(script))
        subprocess.run(['node', '-e', node_test], check=True)

    def test_company_edit_hides_filters_and_list(self):
        _, company = self.quick_company()
        page = self.request('aziende.php?edit=' + str(company['id']))
        self.assertIn('Modifica Azienda', page)
        self.assertNotIn('Filtri Aziende', page)
        self.assertNotIn('Elenco Aziende', page)
        listing = self.request('aziende.php')
        self.assertIn('Filtri Aziende', listing)
        self.assertIn('Elenco Aziende', listing)

    def test_commesse_open_closed_filter_and_protocol_title(self):
        opened, _, _, _, _ = self.create_consuntivo_job()
        closed, _, _, _ = self.complete_proforma()
        open_page = self.request('commesse.php?f_stato=Aperta')
        closed_page = self.request('commesse.php?f_stato=Chiusa')
        self.assertIn('commesse.php?edit=' + opened + '"', open_page)
        self.assertNotIn('commesse.php?edit=' + closed + '"', open_page)
        self.assertIn('commesse.php?edit=' + closed + '"', closed_page)
        self.assertNotIn('commesse.php?edit=' + opened + '"', closed_page)
        self.assertTrue(Form(open_page).selects['f_stato']['Aperta'])
        self.assertTrue(Form(closed_page).selects['f_stato']['Chiusa'])
        all_page = self.request('commesse.php')
        for job in (opened, closed):
            self.assertIn('commesse.php?edit=' + job + '"', all_page)
        company_id = self.sql(f'SELECT azienda_id FROM offerte WHERE id=(SELECT offerta_id FROM commesse WHERE id={opened})')
        combined = self.request('commesse.php?f_stato=Aperta&f_azienda_id=' + company_id)
        self.assertIn('commesse.php?edit=' + opened + '"', combined)
        self.assertNotIn('commesse.php?edit=' + closed + '"', combined)
        protocol = self.sql(f'SELECT protocollo FROM commesse WHERE id={opened}')
        detail = self.request('commesse.php?edit=' + opened)
        self.assertIn('<h2 class="mb-0">Commessa n° prot ' + protocol + '</h2>', detail)
        self.assertIn('<title>Simplex - Commessa n° prot ' + protocol + '</title>', detail)

    def test_active_menu_and_expanded_groups(self):
        job_id, offer_id, _, _, _ = self.create_consuntivo_job()
        company_id = self.sql(f'SELECT azienda_id FROM offerte WHERE id={offer_id}')
        cases = [(page, page, group) for page, group in [
            ('bacheca.php', None), ('offerte.php', None), ('commesse.php', None),
            ('utenti.php', 'Anagrafiche'), ('aziende.php', 'Anagrafiche'),
            ('enti_certificazione.php', 'Anagrafiche'), ('amministrazione_produzione.php', 'Amministrazione'),
            ('proforme.php', 'Amministrazione'), ('fatture.php', 'Amministrazione'), ('pagamenti.php', 'Amministrazione'),
        ]]
        cases.extend([
            ('aziende.php?edit=' + company_id, 'aziende.php', 'Anagrafiche'),
            ('commesse.php?edit=' + job_id, 'commesse.php', None),
            ('offerte.php?action=new', 'offerte.php', None),
            ('lavorazioni.php?offerta_id=' + offer_id, 'offerte.php', None),
        ])
        for page, target, group in cases:
            with self.subTest(page=page):
                body = self.request(page)
                nav = re.search(r'<nav\b.*?</nav>', body, re.S).group()
                self.assertEqual(nav.count('aria-current="page"'), 1)
                self.assertIn('class="nav-link active" aria-current="page" href="' + target + '"', nav)
                if group:
                    self.assertIn('class="nav flex-column ms-3 collapse show" id="menu' + group + '"', nav)
                    self.assertRegex(nav, 'href="#menu' + group + '"[^>]*aria-expanded="true"')

    def test_offer_italian_datepicker_roundtrip(self):
        from pathlib import Path
        body = self.request('offerte.php?action=new')
        self.assertIn("dateFormat: 'd/m/Y'", body)
        self.assertIn("locale: 'it'", body)
        self.assertIn('disableMobile: true', body)
        self.assertIn('initOfferDatepickers(tr);', body)
        for resource in ('flatpickr.min.js', 'flatpickr.min.css', 'it.js'):
            self.assertTrue(self.request('assets/vendor/flatpickr/' + resource))
        library = str(Path(__file__).resolve().parent.parent / 'assets/vendor/flatpickr/flatpickr.min.js')
        code = "const assert=require('node:assert/strict');const fp=require(" + json.dumps(library) + ");" +                "const date=fp.parseDate('23/10/2026','d/m/Y');assert.equal(fp.formatDate(date,'d/m/Y'),'23/10/2026');"
        subprocess.run(['node', '-e', code], check=True)
        _, company = self.quick_company()
        data = self.offer_data(company['id'])
        data.update(data_offerta='23/10/2026', data_scadenza='22/11/2026')
        data['momento_data_momento[]'] = ['01/11/2026']
        self.assertIn('Offerta creata correttamente', self.request('offerte.php?action=new', data))
        offer_id = self.sql(f"SELECT id FROM offerte WHERE azienda_id={company['id']}")
        self.assertEqual(self.sql(f'SELECT data_offerta FROM offerte WHERE id={offer_id}'), '2026-10-23')
        self.assertEqual(self.sql(f'SELECT data_scadenza FROM offerte WHERE id={offer_id}'), '2026-11-22')
        self.assertEqual(self.sql(f'SELECT data_momento FROM offerta_momenti_lavorazione WHERE offerta_id={offer_id}'), '2026-11-01')
        edit = self.request('offerte.php?edit=' + offer_id)
        for date in ('23/10/2026', '22/11/2026', '01/11/2026'):
            self.assertIn('value="' + date + '"', edit)

    def production_fixture(self, specific, user='consulente', closed=False, discount='0', service='SICUREZZA'):
        _, company = self.quick_company()
        data = self.offer_data(company['id'])
        data['sconto_percentuale'] = discount
        self.request('offerte.php?action=new', data)
        offer_id = self.sql(f"SELECT id FROM offerte WHERE azienda_id={company['id']}")
        job_id = self.sql(f'SELECT id FROM commesse WHERE offerta_id={offer_id}')
        self.sql(f"UPDATE offerte SET dettaglio_servizio='{specific}',servizio='{service}' WHERE id={offer_id}")
        if user:
            self.sql(f"UPDATE commesse SET consulente_utente_id={self.users[user]},consulente_nome='{user} {self.prefix}',stato='{'Completato' if closed else 'In corso'}' WHERE id={job_id}")
        return job_id, offer_id

    def production_metrics(self, query, user='consulente'):
        page = self.request('amministrazione_produzione.php?' + urllib.parse.urlencode(query))
        row = re.search(r'<tr data-utente-id="' + self.users[user] + r'">.*?</tr>', page, re.S).group()
        values = dict(re.findall(r'data-metric="([^"]+)">([^<]+)</td>', row))
        return values, page

    def test_production_workload_amounts_and_service_filters(self):
        specific = self.prefix + 'report'
        a, offer_a = self.production_fixture(specific, discount='10')
        b, _ = self.production_fixture(specific, closed=True)
        c, offer_c = self.production_fixture(specific, user='misto')
        legacy, _ = self.production_fixture(specific, user='misto')
        unassigned, _ = self.production_fixture(specific, user=None)
        self.sql(f"UPDATE commesse SET consulente_utente_id=NULL WHERE id={legacy}")
        self.sql(f"UPDATE offerta_momenti_lavorazione SET costo_totale=40 WHERE offerta_id={offer_c}")
        # Multiple moments must not multiply the job count.
        self.sql("INSERT INTO offerta_momenti_lavorazione (offerta_id,data_momento,tipologia,valore_giornaliero_uomo,costo_totale) "
                 f"VALUES ({offer_a},'2026-11-02','Verifica',100,50)")
        query = {'f_periodo':'tutto', 'f_servizio':'SICUREZZA', 'f_servizio_specifico':specific}
        values, page = self.production_metrics(query)
        self.assertEqual(values, {'carico':'1','gestite':'2','importo':'€ 425,00'})
        values, _ = self.production_metrics(query, user='misto')
        self.assertEqual(values, {'carico':'2','gestite':'2','importo':'€ 240,00'})
        values, _ = self.production_metrics(query, user='tecnico')
        self.assertEqual(values, {'carico':'0','gestite':'0','importo':'€ 0,00'})
        self.assertIn('Commesse senza utente identificabile: 1', page)
        self.assertIn('€ 665,00', page)
        self.assertIn('data di creazione della commessa', page)
        other = self.prefix + 'specifico-altro'
        self.production_fixture(other, service='ALTRE CONSULENZE')
        values, page = self.production_metrics({'f_servizio':'ALTRE CONSULENZE','f_servizio_specifico':other})
        self.assertEqual(values['gestite'], '1')
        self.assertIn(other, Form(page).selects['f_servizio_specifico'])
        self.assertNotIn(specific, Form(page).selects['f_servizio_specifico'])
        values, _ = self.production_metrics({'f_servizio':'ALTRE CONSULENZE','f_servizio_specifico':specific})
        self.assertEqual(values['gestite'], '0')
        # Name-only historical records must not count against both homonyms.
        try:
            self.sql(f"UPDATE utenti SET nome='misto',cognome='{self.prefix}' WHERE id={self.users['tecnico']}")
            values, page = self.production_metrics(query, user='misto')
            self.assertEqual(values['gestite'], '1')
            self.assertIn('Commesse senza utente identificabile: 2', page)
        finally:
            self.sql(f"UPDATE utenti SET nome='tecnico',cognome='{self.prefix}' WHERE id={self.users['tecnico']}")

    def test_production_excludes_deleted_jobs(self):
        job_id, offer_id = self.production_fixture(self.prefix + 'orphan')
        try:
            before, _ = self.production_metrics({'f_periodo':'tutto'})
            self.sql(f'DELETE FROM offerte WHERE id={offer_id}')
            after, _ = self.production_metrics({'f_periodo':'tutto'})
            self.assertEqual(self.sql(f'SELECT COUNT(*) FROM commesse WHERE id={job_id}'), '0')
            self.assertEqual(int(after['carico']), int(before['carico']) - 1)
            self.assertEqual(int(after['gestite']), int(before['gestite']) - 1)
        finally:
            self.sql(f"DELETE FROM commessa_momenti_lavorazione WHERE commessa_id={job_id}")
            self.sql(f'DELETE FROM commesse WHERE id={job_id}')

    def assert_assignment(self, job_id, suffix, instructions, offer_notes):
        name = suffix + ' ' + self.prefix
        row = self.sql('SELECT JSON_ARRAY(c.consulente_utente_id,c.consulente_nome,c.consulente_codice,'
                       'c.note_assegnazione,o.consulente_incaricato,o.note) FROM commesse c '
                       f'JOIN offerte o ON c.offerta_id=o.id WHERE c.id={job_id}')
        self.assertEqual(json.loads(row), [int(self.users[suffix]), name, name[:2], instructions, name, offer_notes])

    def assignment_token(self, body):
        # A job can also have distinct CSRF tokens for completion and actual costs.
        self.assertIn('id="modalAssegnaConsulente"', body)
        modal = body.split('id="modalAssegnaConsulente"', 1)[1].split('</form>', 1)[0]
        self.assertEqual(set(Form(modal).selects['consulente_utente_id']),
                         {'', self.users['consulente'], self.users['misto']})
        self.assertIn('name="note_assegnazione"', modal)
        self.assertIn('Inserisci eventuali indicazioni per il consulente', modal)
        return re.search(r'name="csrf_token" value="([^"]+)"', modal).group(1)

    def test_assignment_from_job_detail(self):
        import urllib.error
        _, company = self.quick_company()
        offer = self.offer_data(company['id'])
        offer.update(stato='Aggiudicata', note='Solo offerta')
        self.assertIn('Offerta creata correttamente', self.request('offerte.php?action=new', offer))
        offer_id = self.sql(f"SELECT id FROM offerte WHERE azienda_id={company['id']}")
        job_id = self.sql(f'SELECT id FROM commesse WHERE offerta_id={offer_id}')
        detail = 'commesse.php?edit=' + job_id
        # Enter directly, before opening the dashboard in this session.
        self.login_as('admin')
        body = self.request(detail)
        self.assertIn('Non assegnato', body)
        self.assertIn('data-bs-target="#modalAssegnaConsulente"', body)
        token = self.assignment_token(body)
        payload = {'azione': 'assegna_consulente', 'commessa_id': job_id, 'csrf_token': token,
                   'consulente_utente_id': self.users['misto'], 'note_assegnazione': ''}
        with self.assertRaises(urllib.error.HTTPError) as error:
            self.request(detail, dict(payload, csrf_token='invalid'))
        self.assertEqual(error.exception.code, 403)
        self.assertIn('Commessa non valida.', self.request(detail, dict(payload, commessa_id=int(job_id) + 1)))
        self.assertIn('Seleziona un consulente valido.', self.request(
            detail, dict(payload, consulente_utente_id=self.users['tecnico'])))
        assigned = self.request(detail, payload)
        expected_name = 'misto ' + self.prefix
        self.assertIn('Consulente incaricato aggiornato correttamente.', assigned)
        self.assertIn('Stato commessa', assigned)
        self.assertIn(expected_name, assigned)
        self.assertNotIn('data-bs-target="#modalAssegnaConsulente"', assigned)
        self.assertNotIn('data-commessa-id="' + job_id + '"', self.request('bacheca.php'))
        duplicate = dict(payload, consulente_utente_id=self.users['consulente'], note_assegnazione='Ignorata')
        self.assertIn('Commessa aggiudicata non trovata.', self.request(detail, duplicate))
        self.assert_assignment(job_id, 'misto', None, 'Solo offerta')
        try:
            self.login_as('misto')
            self.assertIn(company['ragione_sociale'], self.request('bacheca.php'))
        finally:
            self.login_as('admin')

    def test_assignment_checks_award_legacy_name_and_role(self):
        import urllib.error
        job_id, offer_id = self.production_fixture(self.prefix + 'assegnazione', user=None)
        detail = 'commesse.php?edit=' + job_id
        body = self.request(detail)
        self.assertIn('Non assegnato', body)
        self.assertIn('Assegnazione disponibile solo per offerte aggiudicate.', body)
        self.assertNotIn('data-bs-target="#modalAssegnaConsulente"', body)
        token = self.assignment_token(self.request('bacheca.php'))
        payload = {'azione': 'assegna_consulente', 'commessa_id': job_id, 'csrf_token': token,
                   'consulente_utente_id': self.users['consulente']}
        self.assertIn('Commessa aggiudicata non trovata.', self.request('bacheca.php', payload))
        self.sql(f"UPDATE offerte SET stato='Aggiudicata' WHERE id={offer_id}")
        self.sql(f"UPDATE commesse SET consulente_nome='Nome Storico' WHERE id={job_id}")
        body = self.request(detail)
        self.assertIn('Nome Storico', body)
        self.assertNotIn('data-bs-target="#modalAssegnaConsulente"', body)
        self.assertNotIn('data-commessa-id="' + job_id + '"', self.request('bacheca.php'))
        self.assertIn('Commessa aggiudicata non trovata.', self.request('bacheca.php', payload))
        self.assertEqual(self.sql(f'SELECT consulente_nome FROM commesse WHERE id={job_id}'), 'Nome Storico')
        self.sql(f"UPDATE commesse SET consulente_nome='N/D' WHERE id={job_id}")
        # The secondary role enables assignment. Revoking it must invalidate the action
        # even with the still-valid CSRF token from the same session.
        tech = self.users['tecnico']
        self.sql(f"INSERT INTO utenti_ruoli (utente_id, ruolo) VALUES ({tech}, 'Responsabile di Area')")
        try:
            self.login_as('tecnico')
            payload['csrf_token'] = self.assignment_token(self.request(detail))
            self.sql(f"DELETE FROM utenti_ruoli WHERE utente_id={tech} AND ruolo='Responsabile di Area'")
            self.assertNotIn('data-bs-target="#modalAssegnaConsulente"', self.request(detail))
            with self.assertRaises(urllib.error.HTTPError) as error:
                self.request(detail, payload)
            self.assertEqual(error.exception.code, 403)
            self.assertEqual(self.sql(f'SELECT consulente_utente_id IS NULL FROM commesse WHERE id={job_id}'), '1')
        finally:
            self.sql(f"DELETE FROM utenti_ruoli WHERE utente_id={tech} AND ruolo='Responsabile di Area'")
            self.login_as('admin')

    def test_production_period_filters_and_italian_calendar(self):
        import datetime
        from zoneinfo import ZoneInfo
        today = datetime.datetime.now(ZoneInfo('Europe/Rome')).date()
        utc = datetime.timezone.utc
        dates = [today, today-datetime.timedelta(days=1), today-datetime.timedelta(days=6),
                 today-datetime.timedelta(days=7), today.replace(day=1), today.replace(month=1,day=1),
                 today.replace(month=1,day=1)-datetime.timedelta(days=1)]
        specific = self.prefix + 'periodo'
        for day in dates:
            job_id, _ = self.production_fixture(specific)
            instant = datetime.datetime.combine(day, datetime.time(12), ZoneInfo('Europe/Rome')).astimezone(utc)
            self.sql(f"UPDATE commesse SET creata_il='{instant.strftime('%Y-%m-%d %H:%M:%S')}' WHERE id={job_id}")
        expected = {
            'oggi': sum(day==today for day in dates),
            'ieri': sum(day==today-datetime.timedelta(days=1) for day in dates),
            '7_giorni': sum(today-datetime.timedelta(days=6)<=day<=today for day in dates),
            'mese': sum(day.year==today.year and day.month==today.month for day in dates),
            'anno': sum(day.year==today.year for day in dates), 'tutto':len(dates),
        }
        for period, count in expected.items():
            with self.subTest(period=period):
                values, page = self.production_metrics({'f_periodo':period,'f_servizio_specifico':specific})
                self.assertEqual(int(values['carico']),count)
                self.assertEqual(int(values['gestite']),count)
                self.assertTrue(Form(page).selects['f_periodo'][period])
        # Explicit boundary checks include the 23-hour DST transition day and year rollover.
        code = r"""
require '/app/includes/production.php';
$cases = [
 ['oggi','2026-03-29 12:00:00',['2026-03-28 23:00:00','2026-03-29 22:00:00']],
 ['ieri','2026-03-30 12:00:00',['2026-03-28 23:00:00','2026-03-29 22:00:00']],
 ['7_giorni','2026-01-01 12:00:00',['2025-12-25 23:00:00','2026-01-01 23:00:00']],
 ['mese','2026-03-29 12:00:00',['2026-02-28 23:00:00','2026-03-31 22:00:00']],
 ['anno','2026-01-01 12:00:00',['2025-12-31 23:00:00','2026-12-31 23:00:00']],
 ['tutto','2026-01-01 12:00:00',[null,null]],
];
foreach ($cases as [$period,$now,$expected]) {
 if (productionPeriodBounds($period,new DateTimeImmutable($now,new DateTimeZone('Europe/Rome'))) !== $expected) {
  fwrite(STDERR,'Wrong boundaries: '.$period); exit(1);
 }
}
"""
        subprocess.run(['docker','exec','simplex3-web','php','-r',code],check=True)


if __name__ == '__main__':
    unittest.main(verbosity=2)
