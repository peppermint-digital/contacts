<?php

namespace Peppermint\Contacts\Uebernahme;

use RuntimeException;

/**
 * Die Uebernahme hat nicht stattgefunden — und sagt, warum.
 *
 * Wird INNERHALB der Transaktion geworfen, ist im Ziel nichts geschehen. Die
 * eine Ausnahme davon nennt die Meldung selbst (der Zaehler nach dem
 * Festschreiben).
 */
class UebernahmeAbgebrochen extends RuntimeException
{
    public static function zielNichtLeer(Stand $ziel): self
    {
        $belegt = collect($ziel->zeilen)
            ->filter(fn (int $n): bool => $n > 0)
            ->map(fn (int $n, string $t): string => "{$t}: {$n}")
            ->implode(', ');

        return new self(
            "Das Ziel ist nicht leer ({$belegt}). Uebernommen wird nur in leere Tabellen — Mischen oder "
            .'Ueberschreiben gibt es nicht. Ist der Bestand dort absichtlich, ist die Uebernahme schon geschehen; '
            .'ist er es nicht, muss ihn ein Mensch bewusst leeren.'
        );
    }

    public static function abweichung(Stand $quelle, Stand $ziel): self
    {
        return new self(
            'Nach dem Kopieren stimmt das Ziel nicht mit der Quelle ueberein — alles zurueckgenommen. '
            .'Abweichungen: '.implode('; ', $quelle->unterschiede($ziel))
        );
    }

    public static function fehler(\Throwable $e): self
    {
        return new self('Beim Kopieren ist ein Fehler aufgetreten — alles zurueckgenommen: '.$e->getMessage(), 0, $e);
    }
}
