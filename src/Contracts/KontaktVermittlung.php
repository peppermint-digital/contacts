<?php

namespace Peppermint\Contacts\Contracts;

/**
 * Der Weg zum Halter des Kundenstamms — ein Vorgang, ein Ziel, eine Antwort.
 *
 * ## Warum ein eigener Vertrag statt fest die Bruecke
 *
 * Die Produkte erreichen den Halter ueber den Komm-Layer: Bruecke →
 * AI Brain → Halter. AI Brain selbst kann diesen Weg nicht nehmen — es IST
 * der Komm-Layer und ruft sich nicht ueber die eigene Bruecke an (siehe
 * `BrainWerkzeugquelle` dort: die Bruecke ist im Brain nie eingerichtet). Es
 * bindet deshalb seine eigene Vermittlung (den `ProductGateway`) an diesen
 * Vertrag. Bastians Entscheidung vom 19.11.2026: Agenten in AI Brain schreiben
 * weiter — ueber einen BENANNTEN Weg, und das ist dieser.
 *
 * Ohne Bindung nimmt das Paket die Bruecke
 * ({@see \Peppermint\Contacts\Stores\BrueckenVermittlung}).
 *
 * ## Die handelnde Person
 *
 * Gehoert der Vermittlung, nicht dem Speicher. Schreibende Vorgaenge
 * verlangt der Komm-Layer mit Person (Bug #1172); die Bruecke schickt die
 * angemeldete Person von selbst mit. Wer ohne Person schreiben muss (ein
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
