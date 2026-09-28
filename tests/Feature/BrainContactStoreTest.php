<?php

use Peppermint\Contacts\Exceptions\BrainRejected;
use Peppermint\Contacts\Exceptions\StaleContact;
use Peppermint\Contacts\Exceptions\StoreUnavailable;
use Peppermint\Contacts\Models\Contact;
use Peppermint\Contacts\Models\ContactAddress;
use Peppermint\Contacts\Models\ContactEmail;
use Peppermint\Contacts\Tests\Support\FakeBrain;

/**
 * Der zentrale Speicher — und was passiert, wenn das Zentrum weg ist.
 *
 * Der Anlass ist gemessen, nicht gedacht: Am 15.09.2026 war die
 * Brain-Verbindung ueber zwei Stunden tot. Die Frage „kann die Verwaltung in
 * dieser Lage eine Rechnung schreiben?" beantworten diese Tests.
 */
function kontaktAusDemBrain(array $overrides = []): array
{
    return array_merge([
        'id' => 77,
        'uid' => 'urn:uuid:abc-123',
        'kind' => 'org',
        'formatted_name' => 'Beispiel GmbH',
        'organization' => 'Beispiel GmbH',
        'version' => 3,
        'emails' => [['value' => 'buchhaltung@beispiel.de', 'type' => 'work', 'is_primary' => true]],
        'addresses' => [['type' => 'billing', 'street' => 'Rechnungsweg 1', 'city' => 'Hamburg']],
    ], $overrides);
}

it('baut einen gelesenen Kontakt auf, ohne eine Zeile anzulegen', function (): void {
    $brain = (new FakeBrain)->answers('get', ['data' => kontaktAusDemBrain()]);

    $contact = $brain->store()->find(77);

    expect($contact)->not->toBeNull()
        // Der Primaerschluessel des Brains wird uebernommen, sonst haette
        // derselbe Kontakt zwei Nummern.
        ->and($contact->id)->toBe(77)
        ->and($contact->emails)->toHaveCount(1)
        ->and($contact->addresses)->toHaveCount(1)
        // DIE entscheidende Zeile dieses Pakets: In der Datenbank des
        // Produkts steht danach nichts. Kein Name, keine Anschrift, keine
        // Kopie, die auseinanderlaufen koennte.
        ->and($contact->exists)->toBeFalse()
        ->and(Contact::query()->count())->toBe(0);
});

it('sagt bei Ausfall ab, statt einen alten Stand auszugeben', function (): void {
    $brain = (new FakeBrain)->answers('get', ['data' => kontaktAusDemBrain()]);

    // Einmal im guten Zustand lesen — frueher lag danach eine Kopie bereit.
    $brain->store()->find(77);

    $brain->goesDown();

    // Ein veralteter Stand, den niemand als veraltet erkennt, ist
    // schlimmer als eine Absage. Und die Lage ist ohnehin kaum
    // erreichbar: Die Anmeldung laeuft selbst ueber AI Brain.
    expect(fn () => $brain->store()->find(77))->toThrow(StoreUnavailable::class);
});

it('lehnt das Schreiben bei Ausfall ab — mit Grund, nicht stumm', function (): void {
    $brain = (new FakeBrain)->goesDown();
    $store = $brain->store();

    expect(fn () => $store->upsert(['formatted_name' => 'Neu GmbH']))
        ->toThrow(StoreUnavailable::class)
        // Der Mensch davor muss erfahren, dass seine Eingabe NICHT
        // uebernommen ist — sonst tippt er sie kein zweites Mal ein.
        ->and(fn () => $store->upsert(['formatted_name' => 'Neu GmbH']))
        ->toThrow(fn (StoreUnavailable $e) => expect($e->getMessage())->toContain('NICHT uebernommen'));
});

it('nennt den Grund, warum gerade nichts geht', function (): void {
    $brain = (new FakeBrain)->answers('get', ['data' => kontaktAusDemBrain()]);
    $store = $brain->store();

    $store->find(77);
    expect($store->writeBlockedReason())->toBeNull();

    $brain->goesDown('MCP tools/call failed: HTTP 403');
    rescue(fn () => $store->find(77));

    // Bis zum 28.09.2026 stand hier `toContain('nicht erreichbar')`. Die
    // Erwartung ist umgedreht, nicht geloescht: Genau diese Behauptung war
    // der Fehler. Gemessen ist, dass keine Antwort kam — ob der Dienst weg
    // war oder abgewiesen hat, steht jetzt daneben statt darin.
    expect($store->isWritable())->toBeTrue()
        ->and($store->writeBlockedReason())->toContain('nicht beantwortet')
        ->and($store->writeBlockedReason())->not->toContain('nicht erreichbar')
        ->and($store->writeBlockedReason())->toContain('HTTP 403')
        // Der Satz muss auch sagen, dass es keinen zweiten Weg gibt —
        // sonst sucht jemand nach der Kopie, die es nicht mehr gibt.
        ->and($store->writeBlockedReason())->toContain('keine lokale Kopie');
});

it('legt auch nach vielen Zugriffen keine einzige Zeile an', function (): void {
    $brain = (new FakeBrain)
        ->answers('get', ['data' => kontaktAusDemBrain()])
        ->answers('search', ['data' => [kontaktAusDemBrain()]])
        ->answers('list', ['data' => [kontaktAusDemBrain()]]);

    $brain->store()->find(77);
    $brain->store()->search('Beispiel');
    $brain->store()->findMany([77]);
    $brain->store()->find(77);

    // Die Zusage in einer Zeile: Lesen hinterlaesst nichts.
    expect(Contact::query()->count())->toBe(0)
        ->and(ContactEmail::query()->count())->toBe(0)
        ->and(ContactAddress::query()->count())->toBe(0);
});

it('sagt Absage bei gleichzeitiger Aenderung — und haengt den fremden Stand an', function (): void {
    $brain = (new FakeBrain)->answers('upsert', [
        'conflict' => true,
        'current' => kontaktAusDemBrain(['formatted_name' => 'Beispiel GmbH & Co. KG', 'version' => 4]),
    ]);

    $store = $brain->store();

    try {
        $store->upsert(['id' => 77, 'formatted_name' => 'Mein Stand', 'version' => 3]);
        $this->fail('Die Absage ist ausgeblieben.');
    } catch (StaleContact $e) {
        // Der fremde Stand haengt an der Ausnahme, damit der Aufrufer beide
        // Fassungen nebeneinanderlegen kann, statt nur „hat nicht geklappt"
        // zu melden.
        expect($e->current['formatted_name'])->toBe('Beispiel GmbH & Co. KG')
            ->and($e->current['version'])->toBe(4);
    }

    // Und nichts davon ist in den Spiegel gelaufen: Die Absage darf den
    // eigenen Stand nicht als Tatsache hinterlassen.
    expect(Contact::query()->count())->toBe(0);
});

it('gibt den neuen Stand zurueck, ohne ihn zu speichern', function (): void {
    $brain = (new FakeBrain)->answers(
        'upsert',
        fn (array $args): array => ['data' => kontaktAusDemBrain([
            'formatted_name' => $args['formatted_name'],
            'version' => 4,
        ])],
    );

    $contact = $brain->store()->upsert(['id' => 77, 'formatted_name' => 'Beispiel AG', 'version' => 3]);

    expect($contact->formatted_name)->toBe('Beispiel AG')
        ->and($contact->version)->toBe(4)
        // Der neue Stand kommt zurueck — gespeichert wird er beim Brain,
        // nicht hier.
        ->and($contact->exists)->toBeFalse()
        ->and(Contact::query()->count())->toBe(0);
});

it('baut die Anhaengsel aus der Antwort, statt sie anzusammeln', function (): void {
    $brain = (new FakeBrain)->answers('get', ['data' => kontaktAusDemBrain()]);
    $brain->store()->find(77);

    // Zentral wird eine Adresse entfernt und eine andere gesetzt.
    $brain->answers('get', ['data' => kontaktAusDemBrain([
        'emails' => [['value' => 'neu@beispiel.de']],
        'addresses' => [],
    ])]);

    $contact = $brain->store()->find(77);

    // Wer nur ergaenzt, sammelt in der Kopie genau die Karteileichen an, die
    // zentral schon aufgeraeumt sind.
    expect($contact->emails)->toHaveCount(1)
        ->and($contact->emails->first()->value)->toBe('neu@beispiel.de')
        ->and($contact->addresses)->toHaveCount(0);
});

it('gibt einen zentral geloeschten Kontakt nicht zurueck', function (): void {
    $brain = (new FakeBrain)->answers('get', ['data' => kontaktAusDemBrain()]);
    $brain->store()->find(77);

    // Zentral gibt es ihn nicht mehr. Das ist eine Antwort, kein Ausfall.
    $brain->answers('get', ['data' => null]);

    expect($brain->store()->find(77))->toBeNull();
});

it('baut auch einen Kontakt auf, der nur eine Adresse hat', function (): void {
    // Der Fall aus dem Postfach. Die Ring-1-Pruefung laeuft beim Speichern,
    // die Adressen entstehen erst danach — ohne Vormerken scheitert
    // ausgerechnet der Fall, fuer den die Regel „Name ODER E-Mail" gemacht ist.
    $brain = (new FakeBrain)->answers('get', ['data' => [
        'id' => 91,
        'kind' => 'individual',
        'formatted_name' => null,
        'emails' => [['value' => 'unbekannt@beispiel.de']],
    ]]);

    $contact = $brain->store()->find(91);

    expect($contact)->not->toBeNull()
        ->and($contact->formatted_name)->toBeNull()
        ->and($contact->emails->first()->value)->toBe('unbekannt@beispiel.de');
});

it('liefert die Kurzform als Kurzform — ohne Nebenwirkung anderswo', function (): void {
    $brain = (new FakeBrain)->answers('get', ['data' => kontaktAusDemBrain()]);

    $voll = $brain->store()->find(77);

    // Eine Trefferliste liefert die Kurzform: Name, Organisation, sonst
    // nichts. Frueher war das gefaehrlich — der Spiegel haette daraus
    // „keine Adressen" abgeleitet und die Anschriften ueberschrieben.
    // Ohne Spiegel ist es schlicht das, was es ist: eine kuerzere Antwort
    // auf eine andere Frage.
    $brain->answers('search', ['data' => [[
        'id' => 77,
        'kind' => 'org',
        'formatted_name' => 'Beispiel GmbH',
    ]]]);

    $kurz = $brain->store()->search('Beispiel')->first();

    expect($kurz->addresses)->toHaveCount(0)
        // Das zuvor gelesene Modell bleibt unberuehrt: Es gibt keinen
        // gemeinsamen Ablageort mehr, ueber den sich zwei Antworten
        // gegenseitig ueberschreiben koennten.
        ->and($voll->addresses)->toHaveCount(1)
        ->and(Contact::query()->count())->toBe(0);
});

it('reicht eine fachliche Absage des Brains durch, statt sie in „nicht erreichbar" zu verwandeln', function (): void {
    // Die beiden Faelle fuehlen sich gleich an, verlangen aber das Gegenteil
    // voneinander: Bei Ausfall wartet man, bei Ablehnung aendert man die Daten.
    $brain = (new FakeBrain)->answers('upsert', [
        'ok' => false,
        'error' => 'Ein Kontakt braucht mindestens eine Kennung.',
    ]);

    expect(fn () => $brain->store()->upsert(['kind' => 'org']))
        ->toThrow(BrainRejected::class)
        ->and(fn () => $brain->store()->upsert(['kind' => 'org']))
        ->toThrow(fn (BrainRejected $e) => expect($e->getMessage())
            ->toContain('mindestens eine Kennung'));
});

it('holt die Ansprechpartner zentral', function (): void {
    $brain = (new FakeBrain)->answers('get', fn (array $a): array => match ((int) ($a['id'] ?? 0)) {
        77 => ['data' => kontaktAusDemBrain(['relations' => ['contact_persons' => [['id' => 91, 'name' => 'Anke Berg']]]])],
        91 => ['data' => ['id' => 91, 'kind' => 'individual', 'formatted_name' => 'Anke Berg']],
        default => ['data' => null],
    });

    expect($brain->store()->contactPersonsOf(77)->pluck('formatted_name')->all())->toBe(['Anke Berg']);
});

it('sagt auch bei den Ansprechpartnern ab, statt eine Kopie zu befragen', function (): void {
    $brain = (new FakeBrain)->answers('get', ['data' => kontaktAusDemBrain()]);

    $brain->store()->find(77);
    $brain->goesDown();

    expect(fn () => $brain->store()->contactPersonsOf(77))->toThrow(StoreUnavailable::class);
});

it('liefert die Ansprechpartner mit, wenn sie in der Antwort stehen', function (): void {
    // Der Ersatz fuer die weggefallene Kopie: Eine Liste braucht je Zeile
    // den Ansprechpartner, und er kommt in derselben Antwort mit — statt
    // je Zeile noch einmal zu fragen.
    $brain = (new FakeBrain)->answers('list', ['data' => [kontaktAusDemBrain([
        'relations' => ['contact_persons' => [['id' => 91, 'name' => 'Anke Berg']]],
    ])]]);

    expect($brain->store()->findMany([77])->first()->contactPersons()->pluck('formatted_name')->all())
        ->toBe(['Anke Berg']);
});

it('kommt mit einer Beziehung auf einen unbekannten Kontakt zurecht', function (): void {
    // Sonst zeigt die Zeile auf nichts — oder der Fremdschluessel wirft
    // mitten im Spiegeln.
    $brain = (new FakeBrain)->answers('get', ['data' => [
        'id' => 91, 'kind' => 'individual', 'formatted_name' => 'Anke Berg',
        'relations' => ['works_for' => [['id' => 999999, 'name' => 'Nie gespiegelt GmbH']]],
    ]]);

    $person = $brain->store()->find(91);

    expect($person)->not->toBeNull()
        ->and($person->relations()->count())->toBe(0);
});

it('versteht auch die Kurzfassung, in der Adressen blosse Zeichenketten sind', function (): void {
    // So antwortete `search-contacts-tool` bis v0.18.0 — und so antwortet ein
    // Brain, das waehrend eines Rollouts noch nicht nachgezogen ist.
    $brain = (new FakeBrain)->answers('search', ['data' => [[
        'id' => 7,
        'kind' => 'individual',
        'formatted_name' => 'Anke Berg',
        'emails' => ['anke@bergbau.test'],
    ]]]);

    $treffer = $brain->store()->search('Berg')->first();

    expect($treffer->emails->first()->value)->toBe('anke@bergbau.test');
});

/*
|--------------------------------------------------------------------------
| Sammelabruf (v0.24.0)
|--------------------------------------------------------------------------
|
| Ohne ihn braeuchte eine Liste von 40 Kunden 40 Netzaufrufe, um 40 Namen
| anzuzeigen. Er ist die Voraussetzung dafuer, den lokalen Spiegel ueberhaupt
| entfernen zu koennen.
*/

it('holt viele Kontakte in EINEM Aufruf', function (): void {
    $brain = (new FakeBrain)->answers('list', ['data' => [
        kontaktAusDemBrain(['id' => 77, 'formatted_name' => 'Erste GmbH']),
        kontaktAusDemBrain(['id' => 78, 'uid' => 'urn:uuid:def-456', 'formatted_name' => 'Zweite GmbH']),
    ]]);

    $treffer = $brain->store()->findMany([77, 78]);

    expect($treffer)->toHaveCount(2)
        ->and($treffer->pluck('formatted_name')->all())->toBe(['Erste GmbH', 'Zweite GmbH'])
        ->and(collect($brain->calls)->where(0, 'list'))->toHaveCount(1);
});

it('fragt gar nicht erst, wenn die Liste leer ist', function (): void {
    $brain = (new FakeBrain)->answers('list', ['data' => []]);

    expect($brain->store()->findMany([]))->toHaveCount(0)
        ->and($brain->askedFor('list'))->toBeFalse();
});

it('laedt Adressen und Telefone mit, statt sie einzeln nachzuholen', function (): void {
    $brain = (new FakeBrain)->answers('list', ['data' => [kontaktAusDemBrain()]]);

    $treffer = $brain->store()->findMany([77]);

    expect($treffer->first()->relationLoaded('addresses'))->toBeTrue()
        ->and($treffer->first()->addresses->first()->street)->toBe('Rechnungsweg 1');
});

it('sagt beim Sammelabruf ab, statt eine Kopie zu liefern', function (): void {
    $brain = (new FakeBrain)->goesDown();

    expect(fn () => $brain->store()->findMany([77]))->toThrow(StoreUnavailable::class);
});

it('laesst Unbekanntes einfach weg, statt eine Luecke zu melden', function (): void {
    $brain = (new FakeBrain)->answers('list', ['data' => [kontaktAusDemBrain(['id' => 77])]]);

    expect($brain->store()->findMany([77, 999]))->toHaveCount(1);
});

it('reicht die Organisation eines gefundenen Menschen mit durch', function (): void {
    // Ohne diese Richtung findet eine Kundensuche nach dem Ansprechpartner
    // die Firma nicht — der Mensch waere ein Treffer ohne Anschluss.
    $brain = (new FakeBrain)->answers('list', ['data' => [[
        'id' => 91,
        'kind' => 'individual',
        'formatted_name' => 'Anke Berg',
        'relations' => ['works_for' => [['id' => 77, 'name' => 'Beispiel GmbH']]],
    ]]]);

    $person = $brain->store()->findMany([91])->first();

    expect($person->organizations()->pluck('id')->all())->toBe([77])
        ->and($person->organizations()->first()->formatted_name)->toBe('Beispiel GmbH');
});

/**
 * Die Meldung nennt, was gemessen wurde — nicht, was man vermutet.
 *
 * Bis zum 28.09.2026 stand in jeder dieser Ausnahmen „AI Brain ist gerade
 * nicht erreichbar", egal was tatsaechlich passiert war. Das Kundenportal der
 * Verwaltung lief tagelang auf 500, weil seine Aufrufe ohne handelnde Person
 * ankamen und mit HTTP 403 ABGEWIESEN wurden — das Brain lief die ganze Zeit.
 * Die Meldung schickte die Suche erst zu Ausfallzeiten, dann zum Mailserver.
 */
it('nennt beim Lesen den gemessenen Grund statt einen Ausfall zu behaupten', function (): void {
    $brain = (new FakeBrain)->goesDown('MCP tools/call failed: HTTP 403');

    expect(fn () => $brain->store()->find(77))
        ->toThrow(fn (StoreUnavailable $e) => expect($e->getMessage())
            ->toContain('HTTP 403')
            ->not->toContain('ist gerade nicht erreichbar'));
});

it('sagt bei einer Abweisung dazu, dass es keine Abwesenheit ist', function (): void {
    $brain = (new FakeBrain)->goesDown('MCP tools/call failed: HTTP 403');

    expect(fn () => $brain->store()->find(77))
        ->toThrow(fn (StoreUnavailable $e) => expect($e->getMessage())
            ->toContain('Abweisung, kein Ausfall')
            ->toContain('handelnde Person'));
});

it('bleibt ohne Grund verstaendlich — ein Netzabbruch nennt keinen', function (): void {
    $brain = (new FakeBrain)->goesDown();

    expect(fn () => $brain->store()->find(77))
        ->toThrow(fn (StoreUnavailable $e) => expect($e->getMessage())
            ->toContain('nicht beantwortet')
            // Keine leere Klammer, kein "()" im Text.
            ->not->toContain('()'));
});

it('nennt den Grund auch beim Schreiben — die Aenderung ist ja nicht uebernommen', function (): void {
    $brain = (new FakeBrain)->goesDown('MCP tools/call failed: HTTP 403');

    expect(fn () => $brain->store()->upsert(['formatted_name' => 'Neu GmbH']))
        ->toThrow(fn (StoreUnavailable $e) => expect($e->getMessage())
            ->toContain('HTTP 403')
            ->toContain('NICHT uebernommen'));
});

/**
 * Ein stehengebliebener Grund waere schlimmer als gar keiner: Er benennt
 * beim naechsten Fehlschlag eine Ursache, die gar nicht mehr gilt.
 */
it('vergisst den Grund, sobald wieder etwas durchkommt', function (): void {
    $brain = (new FakeBrain)->goesDown('MCP tools/call failed: HTTP 403');
    $store = $brain->store();

    expect(fn () => $store->find(77))->toThrow(StoreUnavailable::class);

    $brain->comesBack()->answers('get', ['data' => kontaktAusDemBrain()]);
    $store->find(77);

    $brain->goesDown();

    expect(fn () => $store->find(77))
        ->toThrow(fn (StoreUnavailable $e) => expect($e->getMessage())->not->toContain('403'));
});
