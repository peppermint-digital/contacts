<?php

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Peppermint\Contacts\ContactsServiceProvider;
use Peppermint\Contacts\Halter\Vorgaenge;
use Peppermint\Contacts\Models\Contact;
use Peppermint\Contacts\Tests\Support\AttrappenBruecke;

/**
 * Der Halter meldet `contact.changed` — F2, #10098.
 *
 * Gemessen wird, was an der Bruecke ankommt: Art, Inhalt und Bezug muessen
 * GENAU dem entsprechen, was AI Brain bisher selbst schickte
 * (`KontaktEreignis::melden`, Stand 7a93930b), sonst muesste jeder Abonnent
 * nachziehen.
 */
beforeEach(function (): void {
    $this->vorher = ContactsServiceProvider::$bruecke;
    ContactsServiceProvider::$bruecke = AttrappenBruecke::class;
    AttrappenBruecke::$gemeldet = [];
    AttrappenBruecke::$meldeWurf = null;
});

afterEach(function (): void {
    ContactsServiceProvider::$bruecke = $this->vorher;
});

/** Einstellen und den Provider neu starten — wie ein Produkt beim Hochfahren. */
function halterMeldet(bool $melden = true, string $store = 'local'): void
{
    config(['contacts.store' => $store, 'contacts.halter.melden' => $melden]);
    app()->getProvider(ContactsServiceProvider::class)->boot();
}

it('meldet nichts, solange es nicht eingeschaltet ist', function (): void {
    halterMeldet(false);

    (new Vorgaenge)->schreiben(['formatted_name' => 'Still']);

    expect(AttrappenBruecke::$gemeldet)->toBe([]);
});

it('meldet eine Aenderung mit Art, Inhalt und Bezug wie bisher AI Brain', function (): void {
    halterMeldet();

    $k = (new Vorgaenge)->schreiben(['formatted_name' => 'Neu', 'uid' => 'urn:test:neu'])['data'];

    expect(AttrappenBruecke::$gemeldet)->toBe([
        ['contact.changed', ['id' => $k['id'], 'uid' => 'urn:test:neu'], 'contact:'.$k['id']],
    ]);
});

it('meldet erst nach dem Festschreiben — und gar nicht, wenn zurueckgenommen wird', function (): void {
    halterMeldet();

    DB::beginTransaction();
    Contact::create(['formatted_name' => 'In der Klammer']);

    // Noch offen: Ein Produkt, das jetzt zurueckfragte, saehe den alten Stand.
    expect(AttrappenBruecke::$gemeldet)->toBe([]);

    DB::rollBack();

    expect(AttrappenBruecke::$gemeldet)->toBe([]);

    DB::transaction(fn () => Contact::create(['formatted_name' => 'Festgeschrieben']));

    expect(AttrappenBruecke::$gemeldet)->toHaveCount(1);
});

it('meldet beim Loeschen und beim Zusammenfuehren beide Seiten', function (): void {
    halterMeldet();
    $v = new Vorgaenge;

    $bleibt = $v->schreiben(['formatted_name' => 'Bleibt'])['data'];
    $geht = $v->schreiben(['formatted_name' => 'Geht'])['data'];
    AttrappenBruecke::$gemeldet = [];

    $v->zusammenfuehren(['into' => $bleibt['id'], 'from' => $geht['id']]);

    expect(array_column(AttrappenBruecke::$gemeldet, 2))
        ->toContain('contact:'.$bleibt['id'])
        ->toContain('contact:'.$geht['id']);
});

it('meldet auch, wenn das Produkt eine eigene Unterklasse speichert', function (): void {
    halterMeldet();

    $unterklasse = new class extends Contact {};
    $k = $unterklasse::create(['formatted_name' => 'Aus der Maske des Halters']);

    expect(AttrappenBruecke::$gemeldet)->toBe([
        ['contact.changed', ['id' => $k->id, 'uid' => $k->uid], 'contact:'.$k->id],
    ]);
});

it('meldet nicht, wenn dieses System den Stamm gar nicht haelt — und sagt es', function (): void {
    Log::spy();

    halterMeldet(store: 'remote');

    Log::shouldHaveReceived('warning')->withArgs(fn (string $m): bool => str_contains($m, 'haelt den Stamm nicht'));
    expect(AttrappenBruecke::$gemeldet)->toBe([]);
});

it('laesst das Speichern gelten, wenn die Meldung scheitert', function (): void {
    Log::spy();
    halterMeldet();
    AttrappenBruecke::$meldeWurf = 'AI Brain nicht erreichbar';

    $k = Contact::create(['formatted_name' => 'Trotzdem gespeichert']);

    expect(Contact::query()->find($k->id))->not->toBeNull();
    Log::shouldHaveReceived('warning')->withArgs(fn (string $m): bool => str_contains($m, 'nicht gemeldet'));
});
