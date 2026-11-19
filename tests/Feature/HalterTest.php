<?php

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Laravel\Mcp\Request;
use Peppermint\Contacts\Halter\Vorgaenge;
use Peppermint\Contacts\Mcp\ContactsStoreGetTool;
use Peppermint\Contacts\Mcp\ContactsStoreUpsertTool;
use Peppermint\Contacts\Mcp\Werkzeuge;
use Peppermint\Contacts\Tests\Support\HalterImProzess;

/**
 * Die Halter-Seite: was ein Produkt anbietet, das den Stamm haelt (#10098).
 *
 * Die Regeln selbst (Versionsabgleich, Listen ersetzen, uid-Adoption, …) sind
 * aus AI Brain gehoben und laufen in RemoteStoreTest Ende zu Ende durch. Hier
 * steht, was NEU ist oder bewusst anders.
 */
beforeEach(function (): void {
    config(['contacts.store' => 'local']);
});

/** @return array<string, mixed> */
function werkzeug(string $klasse, array $argumente): array
{
    $antwort = app()->call([app($klasse), 'handle'], ['request' => new Request($argumente)]);

    return ['fehler' => $antwort->isError(), 'json' => json_decode((string) $antwort->content(), true), 'text' => (string) $antwort->content()];
}

it('beantwortet nichts, wenn dieses System den Stamm gar nicht haelt', function (): void {
    config(['contacts.store' => 'remote']);

    $v = new Vorgaenge;

    foreach ([
        $v->holen(['id' => 1]), $v->liste(['ids' => [1]]), $v->suche(['query' => 'x']),
        $v->schreiben(['formatted_name' => 'X']), $v->zusammenfuehren(['into' => 1, 'from' => 2]),
        $v->loesen(['contact_id' => 1, 'organisation_id' => 2]),
    ] as $antwort) {
        expect($antwort['ok'])->toBeFalse()
            ->and($antwort['error'])->toContain('haelt den Kundenstamm nicht');
    }

    expect(DB::table('contacts')->count())->toBe(0);
});

it('schreibt einen Kontakt ganz oder gar nicht', function (): void {
    // GEGENPROBE fuer die Transaktion: Die Anschrift scheitert an der
    // Datenbank, NACHDEM Name und Mailliste schon geschrieben waren. Im
    // Brain-Werkzeug blieb dann ein halber Kontakt stehen.
    $v = new Vorgaenge;
    $k = $v->schreiben(['formatted_name' => 'Vorher', 'emails' => [['value' => 'alt@x.test']]])['data'];

    DB::statement("CREATE TRIGGER kaputt BEFORE INSERT ON contact_addresses BEGIN SELECT RAISE(ABORT, 'Anschrift abgelehnt'); END");

    expect(fn () => $v->schreiben([
        'id' => $k['id'],
        'formatted_name' => 'Nachher',
        'emails' => [['value' => 'neu@x.test']],
        'addresses' => [['street' => 'X']],
    ]))->toThrow(Exception::class, 'Anschrift abgelehnt');

    expect(DB::table('contacts')->where('id', $k['id'])->value('formatted_name'))->toBe('Vorher')
        ->and(DB::table('contact_emails')->where('contact_id', $k['id'])->pluck('value')->all())->toBe(['alt@x.test']);
});

it('macht aus einem Fehler im Werkzeug eine Fehlerantwort, keine Ausnahme im Server', function (): void {
    DB::statement("CREATE TRIGGER kaputt BEFORE INSERT ON contacts BEGIN SELECT RAISE(ABORT, 'Datenbank sagt nein'); END");

    $antwort = werkzeug(ContactsStoreUpsertTool::class, ['formatted_name' => 'X']);

    expect($antwort['fehler'])->toBeTrue()
        ->and($antwort['text'])->toContain('Datenbank sagt nein');
});

it('weist zu viele Nummern ab, statt still abzuschneiden', function (): void {
    $antwort = (new Vorgaenge)->liste(['ids' => range(1, 501)]);

    expect($antwort['ok'])->toBeFalse()->and($antwort['error'])->toContain('höchstens 500');
});

it('fragt den eingestellten Gate-Namen mit dem Vorgang ab', function (): void {
    $gefragt = [];
    // `?object $user`: Ohne Anmeldung fragt Laravel nur Regeln, die Gaeste
    // ausdruecklich zulassen. Ein Produkt, das das Gate setzt, entscheidet
    // damit auch, ob Aufrufe ohne Person durchkommen.
    Gate::before(function (?object $user, string $faehigkeit, array $argumente) use (&$gefragt) {
        $gefragt[] = [$faehigkeit, $argumente];

        return $argumente === ['get'];
    });

    config(['contacts.halter.gate' => 'kundenstamm']);

    $erlaubt = werkzeug(ContactsStoreGetTool::class, ['id' => 1]);
    $verboten = werkzeug(ContactsStoreUpsertTool::class, ['formatted_name' => 'X']);

    expect($gefragt)->toBe([['kundenstamm', ['get']], ['kundenstamm', ['upsert']]])
        ->and($erlaubt['json'])->toBe(['ok' => true, 'data' => null])
        ->and($verboten['json']['error'])->toContain('Keine Berechtigung')
        ->and(DB::table('contacts')->count())->toBe(0);
});

it('fragt ohne Gate-Namen kein Gate', function (): void {
    Gate::before(fn () => throw new RuntimeException('Gate darf nicht gefragt werden'));

    expect(werkzeug(ContactsStoreGetTool::class, ['id' => 1])['json'])->toBe(['ok' => true, 'data' => null]);
});

it('traegt feste Werkzeugnamen — und keinen, den das Register schon vergeben hat', function (): void {
    $namen = collect(Werkzeuge::HALTER)->map(fn (string $k): string => app($k)->name())->all();

    expect($namen)->toBe(array_values(HalterImProzess::KARTE))
        // `search-contacts-tool` ist im Register die alte CRM-Suche (#5400).
        ->and($namen)->not->toContain('search-contacts-tool')
        ->and($namen)->not->toContain('get-contact-tool');
});

it('kennzeichnet lesende Werkzeuge als lesend und Zusammenfuehren/Loesen als zerstoerend', function (): void {
    $kennzeichen = collect(Werkzeuge::HALTER)
        ->mapWithKeys(fn (string $k): array => [app($k)->name() => (array) (app($k)->toArray()['annotations'] ?? [])])
        ->all();

    expect($kennzeichen['contacts-store-get-tool']['readOnlyHint'] ?? null)->toBeTrue()
        ->and($kennzeichen['contacts-store-list-tool']['readOnlyHint'] ?? null)->toBeTrue()
        ->and($kennzeichen['contacts-store-search-tool']['readOnlyHint'] ?? null)->toBeTrue()
        ->and($kennzeichen['contacts-store-upsert-tool']['readOnlyHint'] ?? null)->toBeNull()
        ->and($kennzeichen['contacts-store-merge-tool']['destructiveHint'] ?? null)->toBeTrue()
        ->and($kennzeichen['contacts-store-unlink-tool']['destructiveHint'] ?? null)->toBeTrue();
});

it('liefert dieselbe Nutzlast wie bisher das Brain — Feld fuer Feld', function (): void {
    $v = new Vorgaenge;
    $firma = $v->schreiben(['kind' => 'org', 'formatted_name' => 'Firma'])['data'];
    $person = $v->schreiben([
        'formatted_name' => 'Person', 'given_name' => 'P', 'birthday' => '1990-05-04',
        'emails' => [['value' => 'p@x.test', 'type' => 'work', 'is_primary' => true]],
        'phones' => [['value' => '040 1', 'type' => 'work']],
        'works_for' => $firma['id'], 'is_primary_contact' => true,
    ])['data'];

    // Die Schluessel sind der Vertrag mit BrainContactStore::hydrate(). Ein
    // umbenannter Schluessel liesse dort ein Feld STILL leer.
    expect(array_keys($person))->toBe([
        'id', 'uid', 'kind', 'version', 'formatted_name', 'given_name', 'family_name', 'organization',
        'title', 'url', 'birthday', 'note', 'emails', 'phones', 'addresses', 'relations',
    ])
        ->and($person['birthday'])->toBe('1990-05-04')
        ->and($person['emails'])->toBe([['value' => 'p@x.test', 'type' => 'work', 'is_primary' => true]])
        ->and($person['relations']['works_for'])->toBe([['id' => $firma['id'], 'name' => 'Firma', 'is_primary' => true]])
        ->and(array_keys($v->suche(['query' => 'Person'])['data'][0]))->toBe(['id', 'uid', 'kind', 'formatted_name', 'organization', 'emails', 'relations']);
});
