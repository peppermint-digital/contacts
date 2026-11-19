<?php

namespace Peppermint\Contacts\Uebernahme;

/**
 * Das Ergebnis eines Laufs — alles, was ein Mensch zum Nachpruefen braucht.
 */
final class Bericht
{
    public const PROBE = 'probelauf';

    public const UEBERNOMMEN = 'uebernommen';

    public const BEREITS = 'bereits-uebernommen';

    /**
     * @param  array<string, int>  $zaehler  naechste Nummer je Tabelle, die verlangt war
     * @param  list<string>  $protokoll
     */
    public function __construct(
        public readonly string $ergebnis,
        public readonly Stand $quelle,
        public readonly Stand $zielVorher,
        public readonly Stand $zielNachher,
        public readonly array $zaehler,
        public readonly array $protokoll,
    ) {}
}
