# Aziende, offerte e commesse

## Comportamento

- **Aziende**. In creazione e modifica si possono spuntare più tipologie. La modifica di una sede aggiorna la riga del modulo. Per renderla definitiva occorre salvare l'azienda. I documenti ammettono una sola etichetta facoltativa, indipendente dal tipo MIME. Il filtro rimane sulla stessa azienda anche dopo il caricamento.
- **Offerte**. La voce storica «rimessa diretta» appare come «Rimessa Diretta» e viene normalizzata al salvataggio. La regola per generare una commessa è quella del ramo di partenza. Ogni salvataggio usa la commessa collegata, creandola solo se manca. La sua assegnazione resta invariata.
- **Bacheca e commessa**. Amministratore e Responsabile di Area possono assegnare una commessa ancora libera su un'offerta aggiudicata. La nota facoltativa è separata dalle note dell'offerta e visibile in scheda agli incaricati autorizzati. Un nominativo storico valido blocca la riassegnazione anche senza ID. Se manca l'ID e il nome corrisponde a più account, le note restano visibili solo a chi può assegnare.
- **Momenti**. La modifica aggiorna il preventivo nella stessa transazione dell'offerta. La rimozione conserva la riga della commessa nello storico in sola lettura, con i consuntivi e i documenti collegati. I totali e i nuovi documenti includono solo i momenti attivi. Una modifica del preventivo non riapre una commessa completata e non cambia i documenti emessi.

## Pubblicazione su installazione esistente

1. Provare la procedura su una copia del database. Verificare PHP 8 con PDO MySQL e mbstring, tabelle InnoDB, spazio per gli indici e permessi CREATE, ALTER, INDEX, SELECT, INSERT, UPDATE e DELETE. Conservare il riferimento alla versione precedente. Sospendere le scritture e creare una copia ripristinabile del database, della configurazione e degli allegati.
2. Preparare l'intera versione della PR, compresi gli include, il CSS e lo script CLI. Preservare la configurazione locale di connessione. Eseguire i comandi dalla radice della nuova versione con PHP CLI configurato per lo stesso database dell'applicazione. Evitare accessi contemporanei con il vecchio codice.
3. Eseguire `php scripts/aggiorna_simplex3.php`. **Questo comando applica il DDL** e poi esamina le commesse senza scrivere i collegamenti. L'uscita 2 segnala anomalie per cui occorre una verifica manuale. Un altro errore richiede di verificare i prerequisiti e i messaggi prima di proseguire. Il DDL MySQL può produrre commit impliciti ed è separato dalle transazioni sui dati.
4. Risolti i casi segnalati, ripetere il controllo. Eseguire `php scripts/aggiorna_simplex3.php --collega` per registrare i collegamenti certi. Se viene rilevata un'anomalia, il comando annulla tutte le associazioni di questa esecuzione. Ripetere il controllo e verificare zero anomalie e zero nuovi collegamenti. Il comando non modifica gli importi. Eventuali righe presenti solo nell'offerta vengono riportate nella commessa al successivo salvataggio dell'offerta.
5. Attivare la nuova versione completa, aggiornare OPcache se in uso e fare ricaricare i moduli aperti prima del cambio. Verificare in lettura un documento senza etichetta, un'assegnazione storica, un preventivo, il relativo consuntivo e un documento contabile. Riabilitare gli accessi dopo i controlli. Tenere la suite automatica confinata al database temporaneo di sviluppo.

Su installazioni nuove aprire Utenti e creare il primo amministratore, inizializzare Aziende, quindi Offerte e Commesse. Lo schema comune è creato da entrambe le pagine. La Bacheca può essere aperta anche prima che esistano commesse. Le pagine applicano gli stessi aggiornamenti di schema mancanti. Il normale salvataggio dell'offerta verifica e collega anche le righe storiche della singola commessa prima di modificare i momenti.

## SQL e compatibilità

Le istruzioni SQL idempotenti sono nei componenti PHP richiamati dal comando CLI. L'esistenza di colonne e indici viene controllata prima degli ALTER.

| Ordine | Componente | Intervento |
| --- | --- | --- |
| 1 | `includes/company.php` | `aziende_file.etichetta VARCHAR(32) NULL`. I documenti precedenti hanno valore NULL. Se la tabella manca, viene creata da Aziende. |
| 2 | `includes/assegnazione.php` | `commesse.note_assegnazione TEXT NULL`, ID consulente e ID azienda cliente dove assenti. L'ID del consulente fa riferimento a Utenti. |
| 3 | `includes/momenti.php` | Compatibilità di costo e tipologia. In `commessa_momenti_lavorazione` aggiunge `offerta_momento_id INT UNSIGNED NULL`, `attivo TINYINT(1) NOT NULL DEFAULT 1` e indice univoco `uq_commessa_origine (commessa_id, offerta_momento_id)`. |
| 4 | `includes/consuntivo.php` | Crea la tabella dei consuntivi se manca. Inserisce solo i consuntivi assenti al salvataggio. |
| 5 | `scripts/aggiorna_simplex3.php --collega` | Scrive esclusivamente gli ID di origine mancanti con corrispondenza certa, in una transazione. |

Il riferimento all'origine resta memorizzato anche dopo la rimozione della riga dell'offerta. Non aggiungere una chiave esterna con cancellazione a cascata da quel riferimento. I vincoli da consuntivi e fatture al momento di commessa e da pagamenti a fatture rendono pericolosa la cancellazione fisica. La sincronizzazione non cancella mai righe della commessa. L'eliminazione dell'intera offerta è un'operazione distinta e può attivare i vincoli a cascata già previsti.

## Verifiche storiche e ripristino

Il controllo abbina le righe ancora senza riferimento solo se tutti i valori preventivi coincidono esattamente e la corrispondenza è unica in entrambe le direzioni. Righe identiche già collegate rimangono distinte. Per duplicati storici, versioni discordanti, riferimenti mancanti o righe orfane, usare gli ID nel resoconto per confrontare preventivi, date, consuntivi e documenti originali. Non dedurre la corrispondenza dalla posizione o dall'importo. Una volta accertata l'origine, il responsabile dei dati può registrare l'ID corretto su ciascuna riga oppure marcare come inattive le sole versioni superate comprovate. Conservare un registro delle correzioni. In assenza di riscontri mantenere i dati e sospendere la modifica del preventivo interessato.

Per il ripristino mantenere sospese le scritture. Se il nuovo codice ha già salvato dati, esportare prima le modifiche intervenute, ripristinare insieme versione e backup coerenti e riconciliare le modifiche successive prima della riapertura. Il codice precedente ignora `attivo` e potrebbe conteggiare le righe storiche. Evitare un ripristino del solo codice o la rimozione delle colonne con dati. Se la verifica si interrompe prima delle scritture applicative, le migrazioni additive sono ripetibili dopo la correzione del problema.

## Verifica in sviluppo

Eseguire `php -l` sui file PHP modificati e `python3 tests/company_roles_smoke.py` con i container locali `simplex3-web` e `simplex3-db`, applicazione sulla porta 8000, database sacrificabile e tabella utenti già creata e vuota. Non svuotare un database per eseguire i test. Servono Node.js e, per il test interattivo delle sedi, Python Playwright e Chromium. Il test di rollback crea un trigger temporaneo limitato alla propria riga e lo rimuove a fine prova.
