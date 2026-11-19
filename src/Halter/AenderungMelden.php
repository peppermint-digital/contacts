<?php

namespace Peppermint\Contacts\Halter;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Peppermint\Contacts\ContactsServiceProvider;
use Peppermint\Contacts\Models\Contact;

/**
 * Der Halter meldet jede Aenderung am Kontakt — `contact.changed` (#5815).
 *
 * ## Woher das kommt
 *
 * Bis zum 19.11.2026 meldete AI Brain selbst (`App\Observers\KontaktBeobachter`
 * + `App\Services\Contacts\KontaktEreignis`, Stand 7a93930b): nach jedem
 * Speichern und Loeschen eines Kontakts, nach dem Festschreiben, an jedes
 * Produkt, das `contact.changed` abonniert hat. Die Produkte lesen daraufhin
 * zurueck. Zieht der Stamm in den Manager, gaebe es diese Meldung nicht mehr —
 * und ein Produkt zeigte still den alten Stand (F2, #10098).
 *
 * Name, Inhalt und Bezug sind DIESELBEN wie dort:
 *
 *     type      contact.changed
 *     payload   ['id' => …, 'uid' => …]
 *     entityRef contact:<id>
 *
 * Damit muss kein Abonnent etwas aendern. Der Weg ist ein anderer: Der Halter
 * meldet ueber `AiBrain::emit()` an AI Brain, und AI Brain leitet an die
 * Abonnenten weiter — ohne den Absender selbst.
 *
 * ## Warum nicht als Beobachter an der Paketklasse
 *
 * Eloquent-Ereignisse tragen den Klassennamen des GESPEICHERTEN Modells. Ein
 * Produkt, das `Peppermint\Contacts\Models\Contact` erbt (Paketvertrag,
 * Regel 4), loeste mit seiner Unterklasse kein Ereignis an der Paketklasse
 * aus — die Meldung fehlte genau bei der Maske des Halters. Deshalb wird auf
 * alle Modelle gehoert und nach `instanceof` gefiltert.
 *
 * ## Erst nach dem Festschreiben
 *
 * Wie beim Brain-Beobachter (`ShouldHandleEventsAfterCommit`): Kontakt und
 * Anhaengsel entstehen in EINER Transaktion. Eine Meldung mittendrin liesse
 * das Produkt zurueckfragen, bevor die Aenderung sichtbar ist, und es
 * spiegelte genau den alten Stand. Wird zurueckgenommen, meldet es nichts.
 *
 * ## Ausdruecklich einschalten
 *
 * `contacts.halter.melden` steht auf aus. AI Brain hat das Paket UND die
 * Bruecke installiert und meldet heute mit eigenem Beobachter — ein Paket,
 * das sich selbst einschaltete, meldete dort doppelt.
 */
final class AenderungMelden
{
    public const ART = 'contact.changed';

    /**
     * @param  array<int, mixed>  $daten
     */
    public function __invoke(string $ereignis, array $daten): void
    {
        $modell = $daten[0] ?? null;

        if (! $modell instanceof Contact) {
            return;
        }

        $this->nachDemFestschreiben($modell, fn () => $this->melden($modell));
    }

    public function melden(Contact $kontakt): void
    {
        $bruecke = ContactsServiceProvider::$bruecke;

        if (! class_exists($bruecke)) {
            return;
        }

        try {
            $bruecke::emit(
                self::ART,
                ['id' => $kontakt->getKey(), 'uid' => $kontakt->uid],
                'contact:'.$kontakt->getKey(),
            );
        } catch (\Throwable $e) {
            // Wie die anderen Pakete (notifications/BrainMirror): Das Speichern
            // ist geschehen und bleibt gueltig; nur die Meldung fehlt. Laut ins
            // Protokoll, aber kein Fehler fuer den, der gerade gespeichert hat.
            Log::warning('Kontaktaenderung nicht gemeldet ('.self::ART.').', [
                'id' => $kontakt->getKey(),
                'error' => $e->getMessage(),
            ]);
        }
    }

    private function nachDemFestschreiben(Model $modell, \Closure $tun): void
    {
        // Ohne offene Transaktion fuehrt `afterCommit` sofort aus; mit einer
        // wartet es auf das Festschreiben und verwirft beim Zuruecknehmen.
        DB::connection($modell->getConnectionName())->afterCommit($tun);
    }
}
