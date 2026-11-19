<?php

namespace Peppermint\Contacts\Uebernahme;

use Illuminate\Database\Connection;
use Illuminate\Support\Facades\DB;
use Peppermint\Contacts\Models\Contact;

/**
 * Einen Kontaktbestand aus einer anderen Datenbank in den lokalen Speicher
 * holen — verlustfrei und beweisbar.
 *
 * ## Wofuer es das gibt
 *
 * Das gemeinsame Adressbuch zieht aus AI Brain in den Manager (#10097). Der
 * Bestand dort ist der einzige: Die Verwaltung hat keine eigenen Kundennamen
 * mehr, sie lebt vom Speicher. Eine verlorene Zeile ist also kein Schoenheits-
 * fehler, sondern ein Kunde ohne Namen auf der naechsten Rechnung.
 *
 * ## Was „beweisbar" hier heisst
 *
 * Nicht „es kam keine Fehlermeldung". Nach dem Kopieren wird das Ziel GELESEN
 * und mit der Quelle verglichen — Zeilen je Tabelle, Kontakte je Art, eine
 * Pruefsumme ueber `id|uid|version` und eine ueber jede Zeile jeder Tabelle.
 * Die zweite ist noetig, weil die erste eine verlorene Mailadresse nicht
 * saehe. Weicht irgendetwas ab, wirft der Lauf INNERHALB der Transaktion, und
 * die Datenbank nimmt alles zurueck.
 *
 * ## Was der Lauf bewusst NICHT tut
 *
 * - **Mischen.** Ist das Ziel nicht leer, bricht er ab. Einzige Ausnahme: Das
 *   Ziel ist bereits Zeile fuer Zeile gleich (ein wiederholter Aufruf nach
 *   erfolgtem Umzug). Dann schreibt er nichts und sagt es. Eine Freigabe zum
 *   Ueberschreiben gibt es nicht — wer sie braucht, leert das Ziel bewusst
 *   selbst und sieht dabei, was er wegwirft.
 * - **Profiltabellen** (`contacts.profiles`) anfassen. Sie liegen schon im
 *   Produkt und zeigen auf dieselben Nummern; gerade deshalb muessen die
 *   Nummern unveraendert ankommen.
 * - **Abgebildete Spalten** (`contacts.columns`) bedienen. Eine Uebernahme in
 *   eine adoptierte Alttabelle waere eine Umbenennung waehrend des Kopierens,
 *   und deren Fehler saehe die Pruefsumme nicht mehr. Lieber gar nicht als halb.
 */
class Uebernahme
{
    /**
     * Die sechs Kerntabellen, in der Reihenfolge der Fremdschluessel.
     *
     * Die QUELLE fuehrt sie unter den Paketnamen — so liegen sie in AI Brain,
     * das die Tabellen nie abgebildet hat. Das ZIEL nimmt die Namen aus
     * `contacts.tables`, damit ein Produkt mit eigenen Namen trotzdem geht.
     */
    public const TABELLEN = [
        'contacts' => 'contacts',
        'emails' => 'contact_emails',
        'phones' => 'contact_phones',
        'addresses' => 'contact_addresses',
        'relations' => 'contact_relations',
        'merges' => 'contact_merges',
    ];

    private const STUECK = 500;

    private Connection $quelle;

    private Connection $ziel;

    /** @var array<string, string> Schluessel => Name im Ziel */
    private array $zielNamen = [];

    /** @var list<string> */
    private array $protokoll = [];

    public function __construct(string $quellVerbindung, ?string $zielVerbindung = null)
    {
        $this->quelle = DB::connection($quellVerbindung);
        $this->ziel = DB::connection($zielVerbindung ?? (new Contact)->getConnectionName());

        foreach (self::TABELLEN as $schluessel => $vorgabe) {
            $this->zielNamen[$schluessel] = (string) config("contacts.tables.{$schluessel}", $vorgabe);
        }
    }

    /**
     * Den Lauf ausfuehren. Ohne `$schreiben` ist es ein Probelauf — aber kein
     * geschaetzter: Er kopiert wirklich, prueft wirklich und nimmt dann alles
     * zurueck. Ein Probelauf, der weniger prueft als der Echtlauf, waere eine
     * Schaetzung mit Zahlen (Wiki-Vertrag, Fall 6). So faengt er auch, was nur
     * die Zieldatenbank weiss: eine Spaltenlaenge in MySQL, eine Eindeutigkeit,
     * die dort ohne Gross-/Kleinschreibung gilt.
     *
     * @throws UebernahmeAbgebrochen
     */
    public function ausfuehren(bool $schreiben): Bericht
    {
        $this->vorbedingungen();

        $quellStand = $this->stand($this->quelle, self::TABELLEN);
        $zielVorher = $this->stand($this->ziel, $this->zielNamen);

        $zaehler = $this->gewuenschteZaehler();

        if (! $zielVorher->leer()) {
            // Die eine sichere Ausnahme: dasselbe noch einmal. Alles andere
            // waere Mischen, und Mischen heisst, dass hinterher niemand sagen
            // kann, welche Zeile woher kam.
            if ($zielVorher->gleich($quellStand)) {
                $this->protokoll[] = 'Das Ziel traegt bereits genau diesen Bestand — es wurde nichts geschrieben.';

                return new Bericht(Bericht::BEREITS, $quellStand, $zielVorher, $zielVorher, [], $this->protokoll);
            }

            throw UebernahmeAbgebrochen::zielNichtLeer($zielVorher);
        }

        $treiber = $this->ziel->getDriverName();

        // MySQL beendet bei ALTER TABLE jede offene Transaktion stillschweigend.
        // Der Zaehler wird deshalb VOR der Transaktion gesetzt — auf leeren
        // Tabellen ist das folgenlos, und das Einfuegen mit festen Nummern
        // kann ihn danach nur noch erhoehen, nie senken.
        if ($schreiben && in_array($treiber, ['mysql', 'mariadb'], true)) {
            $this->zaehlerSetzen($zaehler);
        }

        $this->ziel->beginTransaction();

        try {
            $this->kopieren();

            $zielNachher = $this->stand($this->ziel, $this->zielNamen);

            if (! $zielNachher->gleich($quellStand)) {
                throw UebernahmeAbgebrochen::abweichung($quellStand, $zielNachher);
            }

            if ($schreiben && ! in_array($treiber, ['mysql', 'mariadb'], true)) {
                $this->zaehlerSetzen($zaehler);
            }

            if (! $schreiben) {
                $this->ziel->rollBack();
                $this->protokoll[] = 'Probelauf: kopiert, gegengezaehlt, alles zurueckgenommen. Im Ziel steht nichts.';

                if (in_array($treiber, ['mysql', 'mariadb'], true)) {
                    // Ehrlich bleiben: InnoDB nimmt einen Zaehler beim
                    // Zuruecknehmen nicht mit zurueck. Es steht keine Zeile im
                    // Ziel, aber der Zaehler kann hoeher stehen als vorher.
                    $this->protokoll[] = 'Hinweis MySQL: Der Auto-Increment-Zaehler wird beim Zuruecknehmen nicht zurueckgesetzt — er kann jetzt hoeher stehen. Die Zeilen sind weg.';
                }

                return new Bericht(Bericht::PROBE, $quellStand, $zielVorher, $zielNachher, $zaehler, $this->protokoll);
            }

            $this->ziel->commit();
        } catch (\Throwable $e) {
            if ($this->ziel->transactionLevel() > 0) {
                $this->ziel->rollBack();
            }

            throw $e instanceof UebernahmeAbgebrochen ? $e : UebernahmeAbgebrochen::fehler($e);
        }

        $this->zaehlerPruefen($zaehler);

        return new Bericht(Bericht::UEBERNOMMEN, $quellStand, $zielVorher, $zielNachher, $zaehler, $this->protokoll);
    }

    // -----------------------------------------------------------------

    private function vorbedingungen(): void
    {
        if (config('contacts.store') !== 'local') {
            throw new UebernahmeAbgebrochen(
                'Uebernommen wird nur in den LOKALEN Speicher. Hier steht contacts.store auf "'
                .config('contacts.store').'" — die Zeilen landeten in Tabellen, die dieses Produkt nicht liest.'
            );
        }

        if ($this->quelle->getName() === $this->ziel->getName()) {
            throw new UebernahmeAbgebrochen('Quelle und Ziel sind dieselbe Verbindung ('.$this->ziel->getName().').');
        }

        if (array_filter((array) config('contacts.columns', [])) !== []) {
            throw new UebernahmeAbgebrochen(
                'contacts.columns bildet Spalten um. Eine Uebernahme in umbenannte Spalten unterstuetzt der Befehl '
                .'bewusst nicht — die Pruefsumme koennte eine falsche Zuordnung nicht mehr sehen.'
            );
        }

        foreach (self::TABELLEN as $schluessel => $quellName) {
            $zielName = $this->zielNamen[$schluessel];

            if (! $this->quelle->getSchemaBuilder()->hasTable($quellName)) {
                throw new UebernahmeAbgebrochen("In der Quelle fehlt die Tabelle {$quellName}.");
            }

            if (! $this->ziel->getSchemaBuilder()->hasTable($zielName)) {
                throw new UebernahmeAbgebrochen("Im Ziel fehlt die Tabelle {$zielName} — erst migrieren.");
            }

            // Jede Spalte der Quelle muss im Ziel eine Heimat haben. Was
            // keine hat, wuerde beim Einfuegen weggelassen — der klassische
            // stille Verlust. Zusaetzliche Spalten im Ziel sind dagegen
            // harmlos: Sie bekommen ihre Vorgabe.
            $fehlend = array_diff($this->spalten($this->quelle, $quellName), $this->spalten($this->ziel, $zielName));

            if ($fehlend !== []) {
                throw new UebernahmeAbgebrochen(
                    "Im Ziel fehlen Spalten aus {$quellName}: ".implode(', ', $fehlend).'. Sie wuerden beim Kopieren verloren gehen.'
                );
            }
        }
    }

    /**
     * @param  array<string, string>  $namen
     */
    private function stand(Connection $verbindung, array $namen): Stand
    {
        $zeilen = [];
        $pruefsummen = [];

        foreach ($namen as $schluessel => $tabelle) {
            $zeilen[$schluessel] = (int) $verbindung->table($tabelle)->count();
            $pruefsummen[$schluessel] = $this->pruefsumme(
                $verbindung,
                $tabelle,
                // Immer die Spalten der QUELLE vergleichen: Hat das Ziel eine
                // zusaetzliche Spalte, ist das keine Abweichung im Bestand.
                $this->spalten($this->quelle, self::TABELLEN[$schluessel]),
            );
        }

        $arten = $verbindung->table($namen['contacts'])
            ->selectRaw('kind, count(*) as anzahl')
            ->groupBy('kind')
            ->orderBy('kind')
            ->pluck('anzahl', 'kind')
            ->map(fn ($n): int => (int) $n)
            ->all();

        $kennungen = hash_init('sha256');

        foreach ($verbindung->table($namen['contacts'])->select(['id', 'uid', 'version'])->orderBy('id')->lazy(1000) as $zeile) {
            hash_update($kennungen, $zeile->id.'|'.($zeile->uid ?? "\0").'|'.$zeile->version."\n");
        }

        return new Stand($zeilen, $arten, hash_final($kennungen), $pruefsummen);
    }

    /**
     * Eine Pruefsumme ueber jede Zeile — unabhaengig vom Treiber.
     *
     * SQLite liefert `1` als Zahl, MySQL als Zeichenkette; eine Pruefsumme
     * ueber die rohen Werte wuerde deshalb zwischen zwei richtigen Bestaenden
     * abweichen. Normiert wird nur die DARSTELLUNG (alles zu Text, null
     * bleibt unterscheidbar), nie der Inhalt: „2026-01-01 10:00:00" und
     * „2026-01-01T10:00:00" bleiben verschieden, und das ist gewollt.
     *
     * @param  list<string>  $spalten
     */
    private function pruefsumme(Connection $verbindung, string $tabelle, array $spalten): string
    {
        sort($spalten);

        $summe = hash_init('sha256');

        foreach ($verbindung->table($tabelle)->select($spalten)->orderBy('id')->lazy(1000) as $zeile) {
            $werte = [];

            foreach ($spalten as $spalte) {
                $wert = $zeile->{$spalte};
                $werte[] = match (true) {
                    $wert === null => null,
                    is_bool($wert) => $wert ? '1' : '0',
                    default => (string) $wert,
                };
            }

            hash_update($summe, json_encode($werte, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR)."\n");
        }

        return hash_final($summe);
    }

    private function kopieren(): void
    {
        foreach (self::TABELLEN as $schluessel => $quellName) {
            $zielName = $this->zielNamen[$schluessel];
            $spalten = $this->spalten($this->quelle, $quellName);

            $this->quelle->table($quellName)->select($spalten)->orderBy('id')->chunk(
                self::STUECK,
                function ($stueck) use ($zielName): void {
                    // Der Abfragebauer, nicht das Modell: Kein Ereignis, kein
                    // Riegel, kein Zeitstempel, der beim Speichern neu gesetzt
                    // wuerde. Die Zeile kommt an, wie sie war.
                    $this->ziel->table($zielName)->insert(
                        $stueck->map(fn (object $zeile): array => (array) $zeile)->all()
                    );
                },
            );
        }
    }

    /**
     * Wo der Zaehler je Tabelle hinterher mindestens stehen muss.
     *
     * Nicht einfach „hoechste Nummer plus eins". Zwei Faelle liegen dahinter:
     *
     * 1. **Zusammengefuehrte Nummern.** Wurde Nummer 834 in einen anderen
     *    Kontakt aufgeloest, gibt es die Zeile nicht mehr — die Spur in
     *    `contact_merges` zeigt aber weiter darauf, und ein alter Auftrag
     *    auch. Vergaebe das Ziel 834 neu, loeste jeder alte Verweis auf den
     *    FALSCHEN Menschen auf. Deshalb zaehlt `from_id` mit.
     * 2. **Geloeschte Zeilen am Ende.** Der Zaehler der Quelle kann hoeher
     *    stehen als jede vorhandene Nummer. Wo er lesbar ist, gilt er mit.
     *
     * @return array<string, int>
     */
    private function gewuenschteZaehler(): array
    {
        $zaehler = [];

        foreach (self::TABELLEN as $schluessel => $quellName) {
            $hoechste = (int) $this->quelle->table($quellName)->max('id');

            if ($schluessel === 'contacts') {
                $hoechste = max($hoechste, (int) $this->quelle->table(self::TABELLEN['merges'])->max('from_id'));
            }

            $zaehler[$schluessel] = max($hoechste + 1, $this->naechsteNummer($this->quelle, $quellName) ?? 0, 1);
        }

        return $zaehler;
    }

    /**
     * Die Nummer, die die Datenbank als naechste vergaebe — oder null, wenn
     * sie sich nicht lesen laesst.
     */
    private function naechsteNummer(Connection $verbindung, string $tabelle): ?int
    {
        return match ($verbindung->getDriverName()) {
            'sqlite' => $this->sqliteSequenz($verbindung, $tabelle),
            'mysql', 'mariadb' => $this->mysqlZaehler($verbindung, $tabelle),
            default => null,
        };
    }

    private function sqliteSequenz(Connection $verbindung, string $tabelle): ?int
    {
        if (! $this->sqliteHatSequenzen($verbindung)) {
            return null;
        }

        // Roh und nicht ueber den Abfragebauer: Der setzte den Tabellenpraefix
        // vor `sqlite_sequence` und fragte eine Tabelle, die es nicht gibt.
        $seq = $verbindung->selectOne('select seq from sqlite_sequence where name = ?', [$verbindung->getTablePrefix().$tabelle])?->seq;

        return $seq === null ? null : (int) $seq + 1;
    }

    private function sqliteHatSequenzen(Connection $verbindung): bool
    {
        return $verbindung->selectOne("select count(*) as n from sqlite_master where type = 'table' and name = 'sqlite_sequence'")->n > 0;
    }

    private function mysqlZaehler(Connection $verbindung, string $tabelle): ?int
    {
        // MySQL 8 haelt information_schema bis zu einem Tag im Zwischenspeicher.
        // Ohne das liest man den Zaehler von gestern. MariaDB kennt die
        // Variable nicht und braucht sie nicht.
        try {
            $verbindung->statement('SET SESSION information_schema_stats_expiry = 0');
        } catch (\Throwable) {
        }

        $wert = $verbindung->selectOne(
            'select AUTO_INCREMENT as n from information_schema.TABLES where TABLE_SCHEMA = database() and TABLE_NAME = ?',
            [$verbindung->getTablePrefix().$tabelle],
        )?->n;

        return $wert === null ? null : (int) $wert;
    }

    /**
     * @param  array<string, int>  $zaehler
     */
    private function zaehlerSetzen(array $zaehler): void
    {
        $treiber = $this->ziel->getDriverName();

        foreach ($zaehler as $schluessel => $naechste) {
            $tabelle = $this->ziel->getTablePrefix().$this->zielNamen[$schluessel];

            match ($treiber) {
                'sqlite' => $this->sqliteZaehlerSetzen($tabelle, $naechste),
                'mysql', 'mariadb' => $this->ziel->statement(
                    'ALTER TABLE '.$this->ziel->getQueryGrammar()->wrapTable($this->zielNamen[$schluessel])
                    .' AUTO_INCREMENT = '.(int) $naechste
                ),
                'pgsql' => $this->ziel->select(
                    "select setval(pg_get_serial_sequence(?, 'id'), ?, false)",
                    [$tabelle, $naechste],
                ),
                default => throw new UebernahmeAbgebrochen("Den Zaehler fuer den Treiber {$treiber} kann der Befehl nicht setzen."),
            };
        }
    }

    private function sqliteZaehlerSetzen(string $tabelle, int $naechste): void
    {
        // Ohne AUTOINCREMENT-Tabellen gibt es keine Sequenz; dann vergibt
        // SQLite max(rowid)+1 — und eine zusammengefuehrte Nummer am Ende
        // koennte wiederkommen. Das soll laut sein, nicht still.
        if (! $this->sqliteHatSequenzen($this->ziel)) {
            throw new UebernahmeAbgebrochen("Die SQLite-Zieldatenbank fuehrt keine Sequenzen — der Zaehler fuer {$tabelle} laesst sich nicht hinter die hoechste Nummer setzen.");
        }

        $gesetzt = $this->ziel->update('update sqlite_sequence set seq = ? where name = ?', [$naechste - 1, $tabelle]);

        if ($gesetzt === 0) {
            $this->ziel->insert('insert into sqlite_sequence (name, seq) values (?, ?)', [$tabelle, $naechste - 1]);
        }
    }

    /**
     * Nachsehen, nicht annehmen: Steht der Zaehler wirklich dort?
     *
     * @param  array<string, int>  $zaehler
     */
    private function zaehlerPruefen(array $zaehler): void
    {
        foreach ($zaehler as $schluessel => $naechste) {
            $ist = $this->naechsteNummer($this->ziel, $this->zielNamen[$schluessel]);

            if ($ist === null) {
                $this->protokoll[] = "Zaehler {$this->zielNamen[$schluessel]}: nicht lesbar (Treiber {$this->ziel->getDriverName()}) — gesetzt auf {$naechste}, aber NICHT nachgeprueft.";

                continue;
            }

            if ($ist < $naechste) {
                // Nach dem Festschreiben laesst sich nichts mehr zuruecknehmen.
                // Der Bestand ist vollstaendig und geprueft; nur die naechste
                // neue Nummer stimmt nicht. Das muss vor dem ersten Anlegen
                // behoben werden, und genau das sagt die Meldung.
                throw new UebernahmeAbgebrochen(
                    "Der Bestand ist vollstaendig uebernommen und geprueft, aber der Zaehler von {$this->zielNamen[$schluessel]} "
                    ."steht auf {$ist} statt mindestens {$naechste}. VOR dem ersten neuen Kontakt beheben — sonst bekaeme "
                    .'ein neuer Kontakt eine Nummer, auf die noch alte Verweise zeigen.'
                );
            }

            $this->protokoll[] = "Zaehler {$this->zielNamen[$schluessel]}: naechste Nummer {$ist} (verlangt mindestens {$naechste}).";
        }
    }

    /**
     * @return list<string>
     */
    private function spalten(Connection $verbindung, string $tabelle): array
    {
        return array_values($verbindung->getSchemaBuilder()->getColumnListing($tabelle));
    }
}
