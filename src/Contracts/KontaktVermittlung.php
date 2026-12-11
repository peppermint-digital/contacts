<?php

namespace Peppermint\Contacts\Contracts;

/**
 * Der Weg zum Halter des Kundenstamms — ein Vorgang, ein Ziel, eine Antwort.
 *
 * ## Warum ein Vertrag und kein fester Weg
 *
 * Wer den Stamm nicht haelt, bindet hier seinen Weg zum Halter. AI Brain
 * bindet seine eigene Vermittlung (den `ProductGateway`); ein Produkt bindet
 * einen direkten Weg — ueber AI Brain laeuft zwischen Produkten seit dem
 * 11.12.2026 nichts mehr (pm #11321). Bastians Entscheidung vom 19.11.2026: Agenten in AI Brain schreiben
 * weiter — ueber einen BENANNTEN Weg, und das ist dieser.
 *
 * Ohne Bindung sagt jeder Zugriff ab und nennt den Grund.
 *
 * ## Die handelnde Person
 *
 * Gehoert der Vermittlung, nicht dem Speicher. Schreibende Vorgaenge
 * verlangt der Komm-Layer mit Person (Bug #1172). Wer ohne Person schreiben muss (ein
 * Agent, ein Lauf), braucht eine Freigabe in AI Brain — die baut das Paket
 * nicht nach und weicht sie nicht auf.
 */
interface KontaktVermittlung
{
    /**
     * @param  string  $faehigkeit  z.B. `contacts.store.get`
     * @param  array<string, mixed>  $argumente
     * @param  string  $halter  Produkt-Slug des Halters, z.B. `peppermint-manager`
     * @return array{ok: bool, data?: array<mixed>|null, error?: string|null, message?: string|null}
     *
     * `ok` wird streng gelesen: nur ein echtes `true` gilt. `data` ist die
     * Antwort des Werkzeugs beim Halter, unveraendert.
     */
    public function vorgang(string $faehigkeit, array $argumente, string $halter): array;
}
