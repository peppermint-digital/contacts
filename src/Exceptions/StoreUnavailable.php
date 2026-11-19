<?php

namespace Peppermint\Contacts\Exceptions;

use RuntimeException;

/**
 * Der zentrale Speicher hat die Anfrage nicht beantwortet.
 *
 * Bewusst ein Wurf und keine stille Rueckgabe. Wer speichert und ein
 * „gespeichert" zurueckbekommt, das nichts gespeichert hat, tippt seine
 * Aenderung nicht noch einmal ein.
 *
 * Seit dem 24.09.2026 gilt das auch beim LESEN: Es gibt keine lokale Kopie
 * mehr, auf die man zurueckfallen koennte, und es soll auch keine geben. Ein
 * alter Stand, den niemand als alt erkennt, ist schlimmer als eine Absage —
 * siehe „Fail-closed verbirgt den eigenen Ausfall".
 *
 * ## Warum der Text seit dem 28.09.2026 vorsichtiger ist
 *
 * Bis dahin stand hier „AI Brain ist gerade nicht erreichbar". Gemessen war
 * aber nur, dass keine verwertbare Antwort kam — das Brain kann genauso gut
 * laufen und die Anfrage ABWEISEN.
 *
 * Genau das ist passiert: Das Kundenportal der Verwaltung lief tagelang auf
 * 500, weil seine Aufrufe ohne handelnde Person beim Brain ankamen und mit
 * HTTP 403 zurueckgewiesen wurden. Die Meldung schickte die Suche zuerst zu
 * Ausfallzeiten und dann zum Mailserver; der wahre Grund stand eine Logzeile
 * hoeher als WARNING und war bei einem `grep ERROR` unsichtbar.
 *
 * Ein Fehlertext darf nur behaupten, was gemessen wurde. Der gemessene Grund
 * wird deshalb jetzt durchgereicht.
 */
class StoreUnavailable extends RuntimeException
{
    /**
     * Beim Schreiben steht die Folge fuer den Menschen VORN.
     *
     * Diese Meldung landet nicht nur im Protokoll, sondern auch in der Maske
     * (z.B. bei den Kundenanschriften). Wer dort liest, muss als Erstes
     * erfahren, dass seine Eingabe weg ist — sonst tippt er sie kein zweites
     * Mal ein. Der technische Grund gehoert dazu, aber dahinter: Er hilft dem,
     * an den die Meldung weitergereicht wird, nicht dem, der sie zuerst sieht.
     */
    public static function forWrite(?string $grund = null, string $gegenstelle = 'AI Brain'): self
    {
        return new self(
            'Der Kontakt konnte nicht gespeichert werden — die Aenderung ist NICHT '
            .'uebernommen, bitte spaeter noch einmal versuchen. '
            .$gegenstelle.' hat die Anfrage nicht beantwortet'.self::grundText($grund).'.'
        );
    }

    /**
     * @param  string  $was  Was gelesen werden sollte, damit das Protokoll
     *                       die Stelle nennt und nicht nur den Ausfall.
     * @param  string|null  $grund  Was tatsaechlich gemessen wurde, z.B.
     *                              „MCP tools/call failed: HTTP 403".
     * @param  string  $gegenstelle  Wer den Stamm haelt. Vorgabe wie bisher.
     */
    public static function forRead(string $was, ?string $grund = null, string $gegenstelle = 'AI Brain'): self
    {
        return new self(
            "Kontakte ({$was}): {$gegenstelle} hat die Anfrage nicht beantwortet"
            .self::grundText($grund).'. '
            .'Es gibt keine lokale Kopie, aus der geantwortet werden koennte — '
            .'das ist so gewollt. Bitte spaeter noch einmal versuchen.'
        );
    }

    /**
     * Der gemessene Grund — und bei einer Abweisung ein Fingerzeig dazu.
     *
     * Der Hinweis auf 403 ist bewusst nur ein Zusatz und keine Fallunter-
     * scheidung: Er aendert nichts am Verhalten und kann daher auch nichts
     * kaputtmachen, wenn ein Dienst den Status einmal anders formuliert. Er
     * spart aber genau die Stunden, die am 28.09.2026 in die falsche
     * Richtung gelaufen sind — denn „abgewiesen" und „ausgefallen" verlangen
     * voellig verschiedene Untersuchungen.
     */
    private static function grundText(?string $grund): string
    {
        if ($grund === null || trim($grund) === '') {
            return '';
        }

        $text = " ({$grund})";

        if (str_contains($grund, '403')) {
            $text .= ' — das ist eine Abweisung, kein Ausfall: Vermutlich kam der Aufruf '
                .'ohne handelnde Person an (pruefe den Acting-User dieses Weges)';
        }

        return $text;
    }
}
