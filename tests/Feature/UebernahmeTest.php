<?php

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Peppermint\Contacts\Models\Contact;

/**
 * Die Uebernahme eines Bestands aus einer anderen Datenbank (#10098).
 *
 * Der Anlass ist der Umzug des gemeinsamen Adressbuchs aus AI Brain in den
 * Manager. Bastian: „es dürfen keine daten verloren gehen". Jeder Test hier
 * prueft deshalb nicht „lief durch", sondern liest das Ziel zurueck.
 *
 * Die Gegenproben arbeiten mit SQLite-Triggern IM ZIEL: Sie verfaelschen die
 * Daten, ohne dass der Befehl davon weiss — genau so, wie es eine Spaltenregel
 * oder ein fremder Schreiber in der echten Datenbank taete. Ein Haken im Code
 * des Befehls haette dagegen nur bewiesen, dass der Befehl seinem eigenen
 * Haken glaubt.
 */
beforeEach(function (): void {
    config([
        'contacts.store' => 'local',
        'database.connections.quelle' => [
            'driver' => 'sqlite',
            'database' => ':memory:',
            'prefix' => '',
            'foreign_key_constraints' => true,
        ],
    ]);

    $this->artisan('migrate', [
        '--database' => 'quelle',
        '--path' => realpath(__DIR__.'/../../database/migrations'),
        '--realpath' => true,
    ])->assertSuccessful();

    bestandAnlegen();
});

/**
 * Ein kleiner, aber unbequemer Bestand — mit allem, woran ein Umzug scheitert.
 */
function bestandAnlegen(): void
{
    $q = DB::connection('quelle');
    $zeit = fn (int $tag): string => sprintf('2026-0%d-%02d 08:%02d:00', 1 + $tag % 9, 1 + $tag % 27, $tag % 60);

    // Luecken in den Nummern: 1–30, aber 7 und 30 fehlen (7 zusammengefuehrt,
    // 30 geloescht). Die hoechste je vergebene Nummer ist 34 (ebenfalls
    // zusammengefuehrt) — die darf das Ziel NIE neu vergeben.
    foreach (range(1, 29) as $id) {
        if ($id === 7) {
            continue;
        }

        $org = $id % 3 === 0;

        $q->table('contacts')->insert([
            'id' => $id,
            'kind' => $org ? 'org' : 'individual',
            'uid' => "urn:test:{$id}",
            'formatted_name' => $org ? "Firma Nr. {$id} GmbH & Co. KG" : "Person {$id} Müller-Lüdenscheidt",
            'given_name' => $org ? null : "Vorname{$id}",
            'family_name' => $org ? null : 'Müller',
            'organization' => $org ? "Firma {$id}" : null,
            'birthday' => $org ? null : '1980-02-'.sprintf('%02d', 1 + $id % 27),
            'note' => $id === 5 ? "Zeile eins\nZeile zwei — mit Umlaut äöü und 'Anführung'" : null,
            'version' => 1 + $id % 4,
            'created_at' => $zeit($id),
            'updated_at' => $zeit($id + 1),
        ]);
    }

    // Mehrfach-Mails: dieselbe Adresse an Firma UND Ansprechpartnerin.
    $mailId = 100;
    foreach ([[3, 'info@firma3.test'], [4, 'info@firma3.test'], [6, 'info@firma6.test'], [8, 'info@firma6.test'], [8, 'privat@acht.test'], [12, 'a@b.test']] as [$kontakt, $adresse]) {
        $q->table('contact_emails')->insert([
            'id' => $mailId++, 'contact_id' => $kontakt, 'value' => $adresse,
            'type' => 'work', 'is_primary' => $mailId % 2, 'created_at' => $zeit($mailId), 'updated_at' => $zeit($mailId),
        ]);
    }

    $q->table('contact_phones')->insert([
        ['id' => 1, 'contact_id' => 1, 'value' => '+49 40 123', 'type' => 'work', 'is_primary' => 1, 'created_at' => null, 'updated_at' => null],
        ['id' => 3, 'contact_id' => 9, 'value' => '0171 999', 'type' => null, 'is_primary' => 0, 'created_at' => $zeit(3), 'updated_at' => $zeit(4)],
    ]);

    $q->table('contact_addresses')->insert([
        ['id' => 1, 'contact_id' => 3, 'type' => 'billing', 'label' => null, 'street' => 'Hauptstraße 1', 'zip' => '20095', 'city' => 'Hamburg', 'country' => 'Deutschland', 'is_default' => 1, 'created_at' => $zeit(1), 'updated_at' => $zeit(2)],
        ['id' => 2, 'contact_id' => 3, 'type' => 'shipping', 'label' => 'Lager', 'street' => 'Am Kai 7', 'zip' => '20457', 'city' => 'Hamburg', 'country' => 'DE', 'is_default' => 0, 'created_at' => $zeit(1), 'updated_at' => $zeit(2)],
    ]);

    $q->table('contact_relations')->insert([
        ['id' => 1, 'contact_id' => 4, 'related_contact_id' => 3, 'type' => 'works_for', 'is_primary' => 1, 'created_at' => $zeit(5), 'updated_at' => $zeit(5)],
        ['id' => 2, 'contact_id' => 8, 'related_contact_id' => 6, 'type' => 'works_for', 'is_primary' => 0, 'created_at' => $zeit(6), 'updated_at' => $zeit(6)],
        ['id' => 5, 'contact_id' => 8, 'related_contact_id' => 3, 'type' => 'works_for', 'is_primary' => 0, 'created_at' => $zeit(7), 'updated_at' => $zeit(7)],
    ]);

    $q->table('contact_merges')->insert([
        ['id' => 1, 'from_id' => 7, 'from_uid' => 'urn:test:7', 'into_id' => 8, 'merged_at' => $zeit(9)],
        ['id' => 2, 'from_id' => 34, 'from_uid' => 'urn:test:34', 'into_id' => 4, 'merged_at' => $zeit(10)],
    ]);
}

/**
 * Jede Zeile jeder Tabelle, sortiert — um Quelle und Ziel direkt zu vergleichen,
 * unabhaengig von der Pruefsumme des Befehls.
 *
 * @return array<string, array<int, array<string, mixed>>>
 */
function alleZeilen(string $verbindung): array
{
    $ergebnis = [];

    foreach (['contacts', 'contact_emails', 'contact_phones', 'contact_addresses', 'contact_relations', 'contact_merges'] as $tabelle) {
        $spalten = Schema::connection('quelle')->getColumnListing($tabelle);

        $ergebnis[$tabelle] = DB::connection($verbindung)->table($tabelle)->select($spalten)->orderBy('id')->get()
            ->map(fn ($z) => array_map(fn ($w) => $w === null ? null : (string) $w, (array) $z))
            ->all();
    }

    return $ergebnis;
}

function zielZeilen(): int
{
    return collect(['contacts', 'contact_emails', 'contact_phones', 'contact_addresses', 'contact_relations', 'contact_merges'])
        ->sum(fn (string $t): int => DB::table($t)->count());
}

it('ist ohne Schalter ein Probelauf und schreibt nichts', function (): void {
    $this->artisan('contacts:uebernehmen', ['--von' => 'quelle'])
        ->expectsOutputToContain('PROBELAUF')
        ->assertSuccessful();

    expect(zielZeilen())->toBe(0);
});

it('uebernimmt alle sechs Tabellen mit gleichen Nummern, Kennungen, Versionen und Zeitstempeln', function (): void {
    $this->artisan('contacts:uebernehmen', ['--von' => 'quelle', '--ausfuehren' => true])
        ->expectsOutputToContain('UEBERNOMMEN')
        ->assertSuccessful();

    // Unabhaengig vom Befehl nachgezaehlt und verglichen — Zeile fuer Zeile.
    $quelle = alleZeilen('quelle');
    $ziel = alleZeilen('testing');

    expect($ziel)->toBe($quelle)
        ->and(count($ziel['contacts']))->toBe(28)
        ->and(DB::table('contacts')->where('kind', 'org')->count())->toBe(9)
        ->and(DB::table('contacts')->where('kind', 'individual')->count())->toBe(19)
        ->and(DB::table('contact_emails')->where('value', 'info@firma3.test')->count())->toBe(2)
        ->and(DB::table('contact_merges')->count())->toBe(2)
        ->and(DB::table('contacts')->where('id', 5)->value('note'))->toContain('äöü');
});

it('setzt den Zaehler hinter die hoechste je vergebene Nummer — auch hinter eine zusammengefuehrte', function (): void {
    $this->artisan('contacts:uebernehmen', ['--von' => 'quelle', '--ausfuehren' => true])->assertSuccessful();

    // 29 ist die hoechste vorhandene Zeile, 34 die hoechste zusammengefuehrte.
    // Ein alter Verweis auf 34 loest ueber die Spur auf Nummer 4 auf — vergaebe
    // das Ziel 34 neu, zeigte er auf einen Fremden.
    $neu = Contact::create(['formatted_name' => 'Nach dem Umzug']);

    expect($neu->getKey())->toBe(35)
        ->and(DB::table('contact_emails')->insertGetId(['contact_id' => 35, 'value' => 'x@y.test']))->toBe(106)
        ->and(DB::table('contact_relations')->insertGetId(['contact_id' => 35, 'related_contact_id' => 3]))->toBe(6);
});

it('uebernimmt einen hoeheren Zaehler der Quelle, wenn dort Zeilen am Ende geloescht wurden', function (): void {
    // In der Quelle wurde schon bis 50 vergeben; 30–50 sind geloescht.
    DB::connection('quelle')->update("update sqlite_sequence set seq = 50 where name = 'contacts'");

    $this->artisan('contacts:uebernehmen', ['--von' => 'quelle', '--ausfuehren' => true])->assertSuccessful();

    expect(Contact::create(['formatted_name' => 'Neu'])->getKey())->toBe(51);
});

it('bricht ab, wenn das Ziel nicht leer ist — und laesst es unangetastet', function (): void {
    DB::table('contacts')->insert(['id' => 500, 'kind' => 'org', 'formatted_name' => 'Schon da', 'version' => 1]);

    $this->artisan('contacts:uebernehmen', ['--von' => 'quelle', '--ausfuehren' => true])
        ->expectsOutputToContain('nicht leer')
        ->assertFailed();

    expect(DB::table('contacts')->pluck('id')->all())->toBe([500])
        ->and(zielZeilen())->toBe(1);
});

it('bricht auch im Probelauf ab, wenn das Ziel nicht leer ist', function (): void {
    DB::table('contacts')->insert(['id' => 500, 'kind' => 'org', 'formatted_name' => 'Schon da', 'version' => 1]);

    $this->artisan('contacts:uebernehmen', ['--von' => 'quelle'])
        ->expectsOutputToContain('nicht leer')
        ->assertFailed();
});

it('schreibt beim zweiten Lauf nichts, wenn das Ziel schon genau diesen Bestand traegt', function (): void {
    $this->artisan('contacts:uebernehmen', ['--von' => 'quelle', '--ausfuehren' => true])->assertSuccessful();

    $this->artisan('contacts:uebernehmen', ['--von' => 'quelle', '--ausfuehren' => true])
        ->expectsOutputToContain('BEREITS UEBERNOMMEN')
        ->assertSuccessful();

    expect(alleZeilen('testing'))->toBe(alleZeilen('quelle'));
});

it('bricht den zweiten Lauf ab, wenn das Ziel inzwischen abweicht', function (): void {
    $this->artisan('contacts:uebernehmen', ['--von' => 'quelle', '--ausfuehren' => true])->assertSuccessful();

    DB::table('contacts')->where('id', 1)->update(['version' => 99]);

    $this->artisan('contacts:uebernehmen', ['--von' => 'quelle', '--ausfuehren' => true])
        ->expectsOutputToContain('nicht leer')
        ->assertFailed();

    expect(DB::table('contacts')->where('id', 1)->value('version'))->toBe(99);
});

it('GEGENPROBE: verschwindet im Ziel eine Zeile, wird alles zurueckgenommen', function (): void {
    // Das Ziel „verliert" eine Mailadresse — so, wie es eine fremde Regel tun
    // koennte. Der Befehl weiss davon nichts.
    DB::statement('CREATE TRIGGER verlust AFTER INSERT ON contact_emails WHEN NEW.id = 103 BEGIN DELETE FROM contact_emails WHERE id = 103; END');

    $this->artisan('contacts:uebernehmen', ['--von' => 'quelle', '--ausfuehren' => true])
        ->expectsOutputToContain('emails: 6 Zeilen gegen 5')
        ->assertFailed();

    expect(zielZeilen())->toBe(0);
});

it('GEGENPROBE: weicht nur ein Inhalt ab und die Zahl stimmt, greift die Pruefsumme', function (): void {
    // Gleiche Zeilenzahl, gleiche Arten — nur eine Version ist anders. Eine
    // reine Zaehlung saehe das nicht; genau dafuer gibt es die Pruefsumme.
    DB::statement('CREATE TRIGGER verfaelscht AFTER INSERT ON contacts WHEN NEW.id = 12 BEGIN UPDATE contacts SET version = 77 WHERE id = 12; END');

    $this->artisan('contacts:uebernehmen', ['--von' => 'quelle', '--ausfuehren' => true])
        ->expectsOutputToContain('Pruefsumme id|uid|version weicht ab')
        ->doesntExpectOutputToContain('Zeilen gegen')
        ->assertFailed();

    expect(zielZeilen())->toBe(0);
});

it('GEGENPROBE: eine veraenderte Mailadresse faellt in der Zeilen-Pruefsumme auf', function (): void {
    // id|uid|version bleiben gleich — nur die Pruefsumme ueber die ganze Zeile
    // kann das sehen.
    DB::statement("CREATE TRIGGER umgeschrieben AFTER INSERT ON contact_emails WHEN NEW.id = 101 BEGIN UPDATE contact_emails SET value = 'falsch@x.test' WHERE id = 101; END");

    $this->artisan('contacts:uebernehmen', ['--von' => 'quelle', '--ausfuehren' => true])
        ->expectsOutputToContain('emails: Zeileninhalt weicht ab')
        ->assertFailed();

    expect(zielZeilen())->toBe(0);
});

it('verweigert die Uebernahme, wenn der Speicher nicht lokal ist', function (): void {
    config(['contacts.store' => 'brain']);

    $this->artisan('contacts:uebernehmen', ['--von' => 'quelle', '--ausfuehren' => true])
        ->expectsOutputToContain('LOKALEN Speicher')
        ->assertFailed();

    expect(zielZeilen())->toBe(0);
});

it('verweigert die Uebernahme, wenn dem Ziel eine Spalte der Quelle fehlt', function (): void {
    Schema::connection('quelle')->table('contacts', fn ($t) => $t->string('nur_in_der_quelle')->nullable());

    $this->artisan('contacts:uebernehmen', ['--von' => 'quelle', '--ausfuehren' => true])
        ->expectsOutputToContain('nur_in_der_quelle')
        ->assertFailed();

    expect(zielZeilen())->toBe(0);
});

it('verlangt die Quellverbindung und kennt keinen Widerspruch der Schalter', function (): void {
    $this->artisan('contacts:uebernehmen')->assertFailed();
    $this->artisan('contacts:uebernehmen', ['--von' => 'quelle', '--ausfuehren' => true, '--dry-run' => true])->assertFailed();
    $this->artisan('contacts:uebernehmen', ['--von' => 'gibt-es-nicht'])->assertFailed();

    expect(zielZeilen())->toBe(0);
});
