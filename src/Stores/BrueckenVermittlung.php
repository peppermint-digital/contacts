<?php

namespace Peppermint\Contacts\Stores;

use Peppermint\Contacts\Contracts\KontaktVermittlung;

/**
 * Der Weg eines PRODUKTS zum Halter: `AiBrain::gateway()` der Bruecke.
 *
 * Der Gateway nennt den Vorgang und — hier ausdruecklich — das Zielsystem.
 * Ausdruecklich, weil es um Stammdaten geht: Boete ein zweites System
 * dieselbe Faehigkeit an, entschiede sonst die Reihenfolge im Register, wer
 * antwortet, und es gaebe zwei Wahrheiten, ohne dass es jemand merkt.
 *
 * Die handelnde Person setzt die Bruecke selbst (`actingUserHeaders()` ohne
 * Behauptung = die angemeldete Person) — genau wie bei jedem anderen
 * schreibenden Gateway-Aufruf der Produkte.
 */
final class BrueckenVermittlung implements KontaktVermittlung
{
    public const BRIDGE = 'Peppermint\\AiBrainBridge\\Facades\\AiBrain';

    public static function verfuegbar(): bool
    {
        // Die Klasse allein genuegt nicht: Aeltere Bruecken kennen
        // `gateway()` noch nicht (vgl. das Portal in AI Brains Konfiguration).
        return class_exists(self::BRIDGE)
            && class_exists('Peppermint\\AiBrainBridge\\AiBrainManager')
            && method_exists('Peppermint\\AiBrainBridge\\AiBrainManager', 'gateway');
    }

    public function vorgang(string $faehigkeit, array $argumente, string $halter): array
    {
        $bridge = self::BRIDGE;

        return $bridge::gateway($faehigkeit, $argumente, $halter);
    }
}
