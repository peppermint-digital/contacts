<?php

namespace Peppermint\Contacts\Tests\Support;

use Laravel\Mcp\Request;
use Peppermint\Contacts\Contracts\ContactStore;
use Peppermint\Contacts\Contracts\KontaktVermittlung;
use Peppermint\Contacts\Mcp\Werkzeuge;
use Peppermint\Contacts\Stores\LocalContactStore;

/**
 * Ein Halter im selben Prozess — Konsument und Halter teilen sich die
 * Testdatenbank, aber nicht ihre Einstellung.
 *
 * Fuer die Dauer eines Vorgangs ist dieses System der HALTER (`store=local`,
 * lokaler Speicher gebunden), danach wieder der Konsument (`store=remote`).
 * Der Vorgang laeuft durch das echte MCP-Werkzeug aus
 * {@see Werkzeuge::HALTER} — gesucht ueber die Faehigkeit, wie der Komm-Layer
 * es tut, nicht ueber eine Abkuerzung.
 *
 * Die Antwort wird so zurueckgegeben, wie der Gateway sie liefert: der Text
 * des Werkzeugs als JSON entschluesselt unter `data`, ein Werkzeugfehler als
 * `ok: false`.
 */
class HalterImProzess implements KontaktVermittlung
{
    /** @var array<int, array{0: string, 1: array<string, mixed>, 2: string}> */
    public array $aufrufe = [];

    /** Faehigkeit => Werkzeugname, wie AI Brains capability_map es abbildet. */
    public const KARTE = [
        'contacts.store.get' => 'contacts-store-get-tool',
        'contacts.store.list' => 'contacts-store-list-tool',
        'contacts.store.search' => 'contacts-store-search-tool',
        'contacts.store.upsert' => 'contacts-store-upsert-tool',
        'contacts.store.merge' => 'contacts-store-merge-tool',
        'contacts.store.unlink' => 'contacts-store-unlink-tool',
    ];

    public function vorgang(string $faehigkeit, array $argumente, string $halter): array
    {
        $this->aufrufe[] = [$faehigkeit, $argumente, $halter];

        $werkzeug = collect(Werkzeuge::HALTER)
            ->map(fn (string $klasse) => app($klasse))
            ->first(fn ($w): bool => $w->name() === (self::KARTE[$faehigkeit] ?? null));

        if ($werkzeug === null) {
            return ['ok' => false, 'error' => 'not_offered', 'message' => "Niemand bietet {$faehigkeit} an"];
        }

        $konsument = app(ContactStore::class);
        $store = config('contacts.store');

        config(['contacts.store' => 'local']);
        app()->instance(ContactStore::class, new LocalContactStore);

        try {
            $antwort = app()->call([$werkzeug, 'handle'], ['request' => new Request($argumente)]);
        } finally {
            config(['contacts.store' => $store]);
            app()->instance(ContactStore::class, $konsument);
        }

        $text = (string) $antwort->content();

        if ($antwort->isError()) {
            return ['ok' => false, 'error' => 'tool_failed', 'message' => $text];
        }

        return ['ok' => true, 'data' => json_decode($text, true)];
    }
}
