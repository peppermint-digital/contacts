<?php

use Peppermint\Contacts\Contracts\ContactStore;
use Peppermint\Contacts\ContactsServiceProvider;
use Peppermint\Contacts\Exceptions\StoreUnavailable;
use Peppermint\Contacts\Stores\BrainContactStore;
use Peppermint\Contacts\Tests\Support\AttrappenBruecke;

/**
 * Der brain-Pfad, wie ihn der ServiceProvider baut — mit einer Attrappe an
 * der Stelle der Bruecke.
 *
 * Anlass (F1, #10098): Der Grund eines Fehlschlags kam in der Meldung nie an.
 * Der Grundgeber war `fn (): ?string => $letzterGrund` — eine Pfeilfunktion
 * faengt die Variable beim ERZEUGEN als Wert ein, also `null`. Was 41adf71
 * („sagen, was gemessen wurde") durchreichen sollte, verschwand auf dem Weg.
 * Bemerkt hat es kein Test, weil keiner diesen Pfad betrat: Die Paket-Suite
 * hat keine Bruecke, und der FakeBrain baut den Speicher an ihm vorbei.
 */
beforeEach(function (): void {
    $this->vorher = ContactsServiceProvider::$bruecke;
    ContactsServiceProvider::$bruecke = AttrappenBruecke::class;
    AttrappenBruecke::$wurf = null;
    AttrappenBruecke::$antwort = null;
    AttrappenBruecke::$aufrufe = [];

    config(['contacts.store' => 'brain']);
    app()->forgetInstance(ContactStore::class);
});

afterEach(function (): void {
    ContactsServiceProvider::$bruecke = $this->vorher;
    app()->forgetInstance(ContactStore::class);
});

it('baut im brain-Pfad den zentralen Speicher und ruft das Brain-Werkzeug', function (): void {
    AttrappenBruecke::$antwort = ['data' => null];

    $store = app(ContactStore::class);

    expect($store)->toBeInstanceOf(BrainContactStore::class)
        ->and($store->find(7))->toBeNull()
        ->and(AttrappenBruecke::$aufrufe)->toBe([['get-contact-tool', ['id' => 7]]]);
});

it('nennt beim Lesen den gemessenen Grund in der Meldung', function (): void {
    AttrappenBruecke::$wurf = 'MCP tools/call failed: HTTP 403';

    expect(fn () => app(ContactStore::class)->find(7))->toThrow(
        StoreUnavailable::class,
        'AI Brain hat die Anfrage nicht beantwortet (MCP tools/call failed: HTTP 403)',
    );
});

it('nennt beim Schreiben den gemessenen Grund in der Meldung', function (): void {
    AttrappenBruecke::$wurf = 'cURL error 28: Operation timed out';

    expect(fn () => app(ContactStore::class)->upsert(['formatted_name' => 'X']))->toThrow(
        StoreUnavailable::class,
        'AI Brain hat die Anfrage nicht beantwortet (cURL error 28: Operation timed out)',
    );
});

it('nennt den Grund auch in writeBlockedReason', function (): void {
    AttrappenBruecke::$wurf = 'HTTP 502';
    $store = app(ContactStore::class);

    try {
        $store->find(1);
    } catch (StoreUnavailable) {
    }

    expect($store->writeBlockedReason())->toContain('(HTTP 502)');
});
