<?php

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Peppermint\Contacts\Contacts\Kind;
use Peppermint\Contacts\Contracts\ContactStore;
use Peppermint\Contacts\Contracts\KontaktVermittlung;
use Peppermint\Contacts\Exceptions\BrainRejected;
use Peppermint\Contacts\Exceptions\DirectWriteToMirror;
use Peppermint\Contacts\Exceptions\StaleContact;
use Peppermint\Contacts\Exceptions\StoreUnavailable;
use Peppermint\Contacts\Models\Contact;
use Peppermint\Contacts\Stores\BrainContactStore;
use Peppermint\Contacts\Stores\BrueckenVermittlung;
use Peppermint\Contacts\Stores\RemoteContactStore;
use Peppermint\Contacts\Tests\Support\HalterImProzess;

/**
 * `store=remote` — der Stamm liegt bei einem einstellbaren Produkt (#10098).
 *
 * Zwei Sorten Test: mit einer Vermittlung, die nur aufschreibt und vorgegebene
 * Antworten liefert (was geht hinaus, wie wird eine Antwort gelesen), und mit
 * {@see HalterImProzess}, die den Vorgang durch die echten Halter-Werkzeuge
 * schickt (kommt heraus, was hineinging).
 */
function vermittlung(array $antworten = []): KontaktVermittlung
{
    return new class($antworten) implements KontaktVermittlung
    {
        /** @var array<int, array{0: string, 1: array<string, mixed>, 2: string}> */
        public array $aufrufe = [];

        public function __construct(private array $antworten) {}

        public function vorgang(string $faehigkeit, array $argumente, string $halter): array
        {
            $this->aufrufe[] = [$faehigkeit, $argumente, $halter];

            $antwort = $this->antworten[$faehigkeit] ?? ['ok' => false, 'error' => 'not_offered'];

            return is_callable($antwort) ? $antwort($argumente) : $antwort;
        }
    };
}

function remoteMit(KontaktVermittlung $vermittlung, ?string $halter = 'peppermint-manager'): ContactStore
{
    config(['contacts.store' => 'remote', 'contacts.remote.product' => $halter]);
    app()->instance(KontaktVermittlung::class, $vermittlung);
    app()->forgetInstance(ContactStore::class);

    return app(ContactStore::class);
}

$kontakt = fn (int $id = 7, array $mehr = []): array => [
    'id' => $id, 'uid' => "urn:test:{$id}", 'kind' => 'org', 'version' => 3,
    'formatted_name' => 'Beispiel GmbH',
    'emails' => [['value' => 'info@beispiel.test', 'type' => 'work', 'is_primary' => true]],
    'phones' => [], 'addresses' => [],
    'relations' => ['works_for' => [], 'contact_persons' => []],
    ...$mehr,
];

it('baut bei store=remote den entfernten Speicher — mit dem Riegel des zentralen', function (): void {
    $store = remoteMit(vermittlung());

    expect($store)->toBeInstanceOf(RemoteContactStore::class)
        ->and($store)->toBeInstanceOf(BrainContactStore::class);
});

it('fragt den eingestellten Halter unter der Faehigkeit contacts.store.get', function () use ($kontakt): void {
    $v = vermittlung(['contacts.store.get' => ['ok' => true, 'data' => ['ok' => true, 'data' => $kontakt()]]]);

    $gefunden = remoteMit($v)->find(7);

    expect($gefunden->formatted_name)->toBe('Beispiel GmbH')
        ->and($gefunden->emails->first()->value)->toBe('info@beispiel.test')
        ->and($v->aufrufe)->toBe([['contacts.store.get', ['id' => 7], 'peppermint-manager']]);
});

it('nimmt fuer jeden Vorgang die eigene Faehigkeit — nie contacts.search', function () use ($kontakt): void {
    $v = vermittlung([
        'contacts.store.get' => ['ok' => true, 'data' => ['ok' => true, 'data' => $kontakt()]],
        'contacts.store.search' => ['ok' => true, 'data' => ['ok' => true, 'data' => [$kontakt()]]],
        'contacts.store.list' => ['ok' => true, 'data' => ['ok' => true, 'data' => [$kontakt()]]],
        'contacts.store.upsert' => ['ok' => true, 'data' => ['ok' => true, 'data' => $kontakt()]],
        'contacts.store.merge' => ['ok' => true, 'data' => ['ok' => true, 'data' => $kontakt()]],
        'contacts.store.unlink' => ['ok' => true, 'data' => ['ok' => true, 'unlinked' => 1]],
    ]);

    $store = remoteMit($v);
    $store->findByEmail('info@beispiel.test', Kind::Org);
    $store->search('Beispiel');
    $store->findMany([7]);
    $store->upsert(['formatted_name' => 'Neu']);
    $store->merge(7, 8);
    $store->unlinkFrom(1, 7);

    expect(array_column($v->aufrufe, 0))->toBe([
        'contacts.store.get', 'contacts.store.search', 'contacts.store.list',
        'contacts.store.upsert', 'contacts.store.merge', 'contacts.store.unlink',
    ])
        ->and(array_unique(array_column($v->aufrufe, 2)))->toBe(['peppermint-manager'])
        ->and($v->aufrufe[0][1])->toBe(['email' => 'info@beispiel.test', 'kind' => 'org']);
});

it('sagt ab und nennt Halter und Grund, wenn der Komm-Layer nicht durchkommt', function (): void {
    $v = vermittlung(['contacts.store.get' => ['ok' => false, 'error' => 'unreachable', 'message' => 'Ziel antwortet nicht']]);

    expect(fn () => remoteMit($v)->find(7))->toThrow(
        StoreUnavailable::class,
        'peppermint-manager hat die Anfrage nicht beantwortet (unreachable: Ziel antwortet nicht)',
    );
});

it('nennt beim Schreiben die Folge vorn und den Halter dahinter', function (): void {
    $v = vermittlung(['contacts.store.upsert' => ['ok' => false, 'error' => 'not_allowed']]);

    config(['contacts.remote.label' => 'der Manager']);

    expect(fn () => remoteMit($v)->upsert(['formatted_name' => 'X']))->toThrow(
        StoreUnavailable::class,
        'die Aenderung ist NICHT uebernommen, bitte spaeter noch einmal versuchen. der Manager hat die Anfrage nicht beantwortet (not_allowed)',
    );
});

it('liest ok streng — ein "true" als Zeichenkette ist keine Antwort', function () use ($kontakt): void {
    $v = vermittlung(['contacts.store.get' => ['ok' => 'true', 'data' => ['ok' => true, 'data' => $kontakt()]]]);

    expect(fn () => remoteMit($v)->find(7))->toThrow(StoreUnavailable::class);
});

it('haelt eine Erfolgsmeldung ohne Nutzlast nicht fuer „gibt es nicht"', function (): void {
    $v = vermittlung(['contacts.store.get' => ['ok' => true, 'data' => null]]);

    // Ohne diese Regel kaeme `null` heraus — „den Kontakt gibt es nicht" —,
    // obwohl der Halter vielleicht einen geliefert und nur unlesbar verpackt hat.
    expect(fn () => remoteMit($v)->find(7))->toThrow(StoreUnavailable::class, 'Antwort ohne lesbare Nutzlast');
});

it('reicht Konflikt und Absage des Halters durch wie beim zentralen Speicher', function () use ($kontakt): void {
    $v = vermittlung([
        'contacts.store.upsert' => fn (array $a) => ['ok' => true, 'data' => isset($a['version'])
            ? ['ok' => false, 'conflict' => true, 'current' => $kontakt(7, ['version' => 9])]
            : ['ok' => false, 'error' => 'Kontakt mit dieser Nummer nicht gefunden.']],
    ]);

    $store = remoteMit($v);

    expect(fn () => $store->upsert(['id' => 7, 'version' => 2, 'formatted_name' => 'X']))->toThrow(StaleContact::class)
        ->and(fn () => $store->upsert(['id' => 999, 'formatted_name' => 'X']))->toThrow(BrainRejected::class, 'nicht gefunden');
});

it('fragt niemanden und sagt warum, wenn der Halter nicht eingestellt ist', function (): void {
    Log::spy();
    $v = vermittlung();

    $store = remoteMit($v, halter: null);

    expect(fn () => $store->find(7))->toThrow(StoreUnavailable::class, 'contacts.remote.product ist nicht gesetzt')
        ->and($v->aufrufe)->toBe([]);

    Log::shouldHaveReceived('warning')->withArgs(fn (string $m): bool => str_contains($m, 'contacts.remote.product'));
});

it('faellt ohne Weg zum Halter NICHT auf lokal zurueck', function (): void {
    // Kein gebundener Weg, keine Bruecke (im Paket nicht installiert).
    config(['contacts.store' => 'remote', 'contacts.remote.product' => 'peppermint-manager']);
    app()->forgetInstance(KontaktVermittlung::class);
    app()->forgetInstance(ContactStore::class);

    expect(BrueckenVermittlung::verfuegbar())->toBeFalse();

    $store = app(ContactStore::class);

    expect($store)->toBeInstanceOf(RemoteContactStore::class)
        ->and(fn () => $store->find(1))->toThrow(StoreUnavailable::class, 'kein Weg zum Halter');
});

it('sperrt direkte Schreibzugriffe auch bei store=remote', function (): void {
    remoteMit(vermittlung());

    expect(fn () => Contact::create(['formatted_name' => 'Am Speicher vorbei']))
        ->toThrow(DirectWriteToMirror::class, 'contacts.store = "remote"');
});

// ---------------------------------------------------------------------
// Durch die echten Halter-Werkzeuge
// ---------------------------------------------------------------------

it('legt beim Halter an, liest zurueck und findet ueber die Suche — Ende zu Ende', function (): void {
    $halter = new HalterImProzess;
    $store = remoteMit($halter);

    $firma = $store->upsert([
        'kind' => 'org',
        'formatted_name' => 'Hafenkontor GmbH',
        'emails' => [['value' => 'info@hafenkontor.test', 'type' => 'work', 'is_primary' => true]],
        'addresses' => [['type' => 'billing', 'street' => 'Am Kai 1', 'zip' => '20457', 'city' => 'Hamburg', 'country' => 'Deutschland', 'is_default' => true]],
    ]);

    $person = $store->upsert([
        'kind' => 'individual',
        'formatted_name' => 'Jana Kaiser',
        'emails' => [['value' => 'info@hafenkontor.test']],
        'works_for' => $firma->id,
        'is_primary_contact' => true,
    ]);

    // Wirklich beim Halter angekommen — in SEINEN Tabellen.
    expect(DB::table('contacts')->count())->toBe(2)
        ->and(DB::table('contact_relations')->where('contact_id', $person->id)->value('is_primary'))->toEqual(1);

    $gelesen = $store->find($firma->id);
    $perAdresse = $store->findByEmail('info@hafenkontor.test', Kind::Individual);
    $treffer = $store->search('Hafenkontor');

    expect($gelesen->addresses->first()->city)->toBe('Hamburg')
        ->and($gelesen->contactPersons()->pluck('formatted_name')->all())->toBe(['Jana Kaiser'])
        ->and($perAdresse->id)->toBe($person->id)
        ->and($treffer->pluck('id')->all())->toContain($firma->id)
        ->and($store->findMany([$firma->id, $person->id, 999])->pluck('id')->sort()->values()->all())->toBe([$firma->id, $person->id]);
});

it('weist beim Halter einen veralteten Stand ab und aendert nichts', function (): void {
    $store = remoteMit(new HalterImProzess);

    $k = $store->upsert(['formatted_name' => 'Erst']);
    $store->upsert(['id' => $k->id, 'version' => $k->version, 'formatted_name' => 'Zweit']);

    expect(fn () => $store->upsert(['id' => $k->id, 'version' => $k->version, 'formatted_name' => 'Ueberschrieben']))
        ->toThrow(StaleContact::class)
        ->and(DB::table('contacts')->where('id', $k->id)->value('formatted_name'))->toBe('Zweit');
});

it('fuehrt beim Halter zusammen, und die alte Nummer loest weiter auf', function (): void {
    $store = remoteMit(new HalterImProzess);

    $bleibt = $store->upsert(['formatted_name' => 'Bleibt']);
    $geht = $store->upsert(['formatted_name' => 'Geht', 'emails' => [['value' => 'geht@x.test']]]);

    $ergebnis = $store->merge($bleibt->id, $geht->id);

    expect($ergebnis->id)->toBe($bleibt->id)
        ->and($store->find($geht->id)->id)->toBe($bleibt->id)
        ->and(DB::table('contact_merges')->where('from_id', $geht->id)->value('into_id'))->toBe($bleibt->id);
});

it('loest beim Halter eine Zugehoerigkeit, der Kontakt bleibt', function (): void {
    $store = remoteMit(new HalterImProzess);

    $firma = $store->upsert(['kind' => 'org', 'formatted_name' => 'Firma']);
    $person = $store->upsert(['formatted_name' => 'Person', 'works_for' => $firma->id]);

    $store->unlinkFrom($person->id, $firma->id);

    expect(DB::table('contact_relations')->count())->toBe(0)
        ->and(DB::table('contacts')->count())->toBe(2);
});
