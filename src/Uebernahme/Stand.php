<?php

namespace Peppermint\Contacts\Uebernahme;

/**
 * Was in einer Datenbank steht — gezaehlt und gepruefsummt.
 *
 * Zwei Staende sind GLEICH, wenn alles uebereinstimmt: Zeilen je Tabelle,
 * Kontakte je Art, die Kennungs-Pruefsumme und jede Tabellen-Pruefsumme. Eine
 * Teilgleichheit gibt es bewusst nicht — „fast gleich" ist bei einer
 * Uebernahme dasselbe wie „anders".
 */
final class Stand
{
    /**
     * @param  array<string, int>  $zeilen  je Tabellenschluessel
     * @param  array<string, int>  $arten  Kontakte je `kind`
     * @param  string  $kennungen  sha256 ueber `id|uid|version` der Kontakte
     * @param  array<string, string>  $pruefsummen  sha256 ueber jede Zeile, je Tabellenschluessel
     */
    public function __construct(
        public readonly array $zeilen,
        public readonly array $arten,
        public readonly string $kennungen,
        public readonly array $pruefsummen,
    ) {}

    public function leer(): bool
    {
        return array_sum($this->zeilen) === 0;
    }

    public function gleich(self $anderer): bool
    {
        return $this->unterschiede($anderer) === [];
    }

    /**
     * Was abweicht, in Worten — fuer die Meldung, damit niemand raten muss.
     *
     * @return list<string>
     */
    public function unterschiede(self $anderer): array
    {
        $liste = [];

        foreach ($this->zeilen as $tabelle => $anzahl) {
            if (($anderer->zeilen[$tabelle] ?? null) !== $anzahl) {
                $liste[] = "{$tabelle}: {$anzahl} Zeilen gegen ".($anderer->zeilen[$tabelle] ?? '—');
            }
        }

        $arten = array_unique([...array_keys($this->arten), ...array_keys($anderer->arten)]);
        sort($arten);

        foreach ($arten as $art) {
            if (($this->arten[$art] ?? 0) !== ($anderer->arten[$art] ?? 0)) {
                $liste[] = "Art {$art}: ".($this->arten[$art] ?? 0).' gegen '.($anderer->arten[$art] ?? 0);
            }
        }

        if ($this->kennungen !== $anderer->kennungen) {
            $liste[] = 'Pruefsumme id|uid|version weicht ab';
        }

        foreach ($this->pruefsummen as $tabelle => $summe) {
            if (($anderer->pruefsummen[$tabelle] ?? null) !== $summe) {
                $liste[] = "{$tabelle}: Zeileninhalt weicht ab (Pruefsumme)";
            }
        }

        return $liste;
    }
}
