# Aggiornamento economico delle commesse

Base verificata su main al merge della PR #86 (641c160). La sincronizzazione dei momenti conserva le spese perché le nuove tabelle dipendono dalla commessa. L'eliminazione della commessa elimina anche le sue spese. Il compenso del promotore viene letto ogni volta dall'offerta. La percentuale si applica al totale scontato arrotondato ai centesimi. Il riepilogo non aggiorna i documenti contabili.

## Aggiornamento con phpMyAdmin

1. Eseguire prima una prova su una copia. Salvare database, codice e allegati. Sospendere le scritture e verificare che lo schema sia aggiornato alla PR #86. Servono PHP 8 a 64 bit con PDO MySQL e mbstring, InnoDB e supporto alle colonne generate STORED. Verificare che commesse.id sia INT UNSIGNED e che ragione_sociale sia un VARCHAR ordinario. In presenza di personalizzazioni dello schema confrontare il DDL prima dell'importazione.
2. In phpMyAdmin selezionare il database corretto, aprire **Importa**, scegliere **scripts/economia_commesse.sql** in UTF-8 ed eseguire. Il DDL può comportare commit impliciti. Controllare che la ragione sociale accetti almeno 60 caratteri e che le due nuove tabelle siano presenti. L'importazione può essere ripetuta. Le colonne con attributi speciali EXTRA richiedono verifica manuale.
3. Copiare l'intero contenuto dello ZIP dalla radice dell'applicazione mantenendo le directory. Lasciare lo script SQL leggibile da PHP, che lo usa per inizializzare le tabelle nelle nuove installazioni. Bloccare l'accesso HTTP diretto alla directory scripts. Preservare config e uploads.
4. Aggiornare OPcache e cache degli asset. Ricaricare i moduli aperti prima dell'aggiornamento per ottenere i token CSRF. Verificare i collegamenti di una commessa esistente, il compenso, i totali e il confronto con una fattura già pagata. Riabilitare le scritture. Per tornare indietro ripristinare il codice precedente mantenendo le tabelle aggiuntive e la colonna ampliata. Evitare di troncare nomi nuovi. Valutare il ripristino del backup solo a scritture sospese.

## File

Nell'archivio di produzione sono inclusi i file seguenti.

- Modificati — aziende.php, offerte.php, commesse.php, includes/company.php, includes/consuntivo_form.php, assets/css/app.css
- Nuovi — includes/economia.php, includes/economia_form.php, includes/spese.php, assets/js/economia.js, scripts/economia_commesse.sql

Solo nel repository vengono aggiornati tests/company_roles_smoke.py e aggiunto docs/economia_commesse.md.

## Prove

Ambiente locale isolato con PHP 8.3, MariaDB 11.4 e Chromium. Avviare i container simplex3-db e simplex3-web su una base di sviluppo usa e getta con utenti vuota. Eseguire python3 tests/company_roles_smoke.py. Non eseguire la suite in produzione.

| Casi | Riscontro |
|---|---|
| 1–2 | 100 × 0,45 = 45,00 € e 125 × 0,4567 = 57,09 €. Il totale inviato dal client viene ignorato. |
| 3–5 | Due trasferte per 225 km e 102,09 €. Dopo modifica 84,09 €, dopo eliminazione 57,09 €. |
| 6–9, 12–13 | Commessa già creata e inizialmente senza promotore. Con 120 € manuali, il fisso di 300 € porta a 420 €. Su 6.250 € scontati del 20%, il 10% vale 500 €. Unica voce automatica, poi rimossa, restano 120 €. |
| 10–11 | Inserimento manuale 120 €, modifica a 350 €, eliminazione a zero. |
| 14–16 | Chromium con preventivo 5.000 €. Consuntivo 5.200 € e Delta −200 € producono 4.700 € con commissione di 500 €. Con consuntivo 4.200 €, Delta 800 €, ulteriori spese 970 € e trasferte 108 € il risultato è 3.338 €. Il consuntivo non salvato resta nel modulo. |
| 17–19 | Nome di 60 caratteri con accenti conservato in entrambi i percorsi. A 61 caratteri entrambe le richieste vengono rifiutate. |
| 20–21 | Verificati i link e le risposte HTTP delle schede azienda e offerta. |
| 22 | Ore di studio 03:30 e data prevista 04/01/2027 conservate al salvataggio senza i campi rimossi. |
| 23 | Trasferta e voce manuale presenti dopo risincronizzazioni dell'offerta. |
| 24 | Modifica su altra commessa respinta con HTTP 422. Token errato respinto con 403. |
| 25 | Confronto delle righe di fattura pagata e pagamento prima e dopo le operazioni. |
| 26 | Due importazioni SQL anche su base popolata con indice, collation utf8mb4_bin, commento e default. Verificate conservazione dei dati e singola trasferta di 57,09 €. |
| 27 | 41 test precedenti superati prima delle modifiche. Suite finale di 43 test superata senza esclusioni, inclusi i due nuovi test di integrazione. |

Tutti gli otto file PHP di produzione modificati o aggiunti hanno superato php -l. Verificato anche lo script con node --check. La verifica interattiva tramite Playwright e la doppia importazione con il client MariaDB sono prove aggiuntive rispetto ai 43 test. Non sono stati usati MySQL Oracle, l'interfaccia di phpMyAdmin o il database di produzione.
