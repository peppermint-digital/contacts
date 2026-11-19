<?php

namespace Peppermint\Contacts\Halter;

use Peppermint\Contacts\Models\Contact;
use Peppermint\Contacts\Models\ContactRelation;

/**
 * Die Form, in der ein Kontakt den Halter des Stamms verlässt.
 *
 * Gehoben aus AI Brain (`App\Support\ContactPayload`, Stand 7a93930b) am
 * 19.11.2026 (#10098), Zeile fuer Zeile und ohne inhaltliche Aenderung. Bis
 * dahin war AI Brain der einzige Halter; seit der Stamm in den Manager zieht,
 * muss jeder Halter dieselbe Form liefern — und zwei Fassungen derselben
 * Form laufen ab dem ersten Fix auseinander. Der Brain-Text darunter gilt
 * unveraendert, „das Brain" heisst jetzt „der Halter".
 *
 * Sie ist kein Darstellungsgeschmack, sondern die Gegenseite eines Vertrags:
 * `Peppermint\Contacts\Stores\BrainContactStore` spiegelt genau diese Felder
 * in die lokalen Tabellen der Produkte. Wer hier einen Schlüssel umbenennt,
 * lässt ihn dort still verschwinden — die Spalte bleibt leer, und niemand
 * bekommt einen Fehler.
 *
 * Deshalb an EINER Stelle und nicht in jedem Werkzeug noch einmal.
 *
 * Vollständig, ohne Kürzung: Ein Get-Werkzeug, das Felder wegläßt, zwingt den
 * Aufrufer zu einer zweiten Runde — und beim Spiegeln würde das Weggelassene
 * als „zentral nicht vorhanden" gedeutet und lokal gelöscht.
 */
final class KontaktNutzlast
{
    /**
     * @return array<string, mixed>
     */
    public static function toArray(Contact $contact): array
    {
        $contact->loadMissing(['emails', 'phones', 'addresses']);

        return [
            'id' => $contact->id,
            'uid' => $contact->uid,
            'kind' => $contact->kind?->value,
            'version' => $contact->version,

            'formatted_name' => $contact->formatted_name,
            'given_name' => $contact->given_name,
            'family_name' => $contact->family_name,
            'organization' => $contact->organization,
            'title' => $contact->title,
            'url' => $contact->url,
            'birthday' => $contact->birthday?->format('Y-m-d'),
            'note' => $contact->note,

            'emails' => $contact->emails
                ->map(fn ($e): array => [
                    'value' => $e->value,
                    'type' => $e->type,
                    'is_primary' => (bool) $e->is_primary,
                ])->values()->all(),

            'phones' => $contact->phones
                ->map(fn ($p): array => [
                    'value' => $p->value,
                    'type' => $p->type,
                    'is_primary' => (bool) $p->is_primary,
                ])->values()->all(),

            'addresses' => $contact->addresses
                ->map(fn ($a): array => [
                    'type' => $a->type,
                    'label' => $a->label,
                    'street' => $a->street,
                    'zip' => $a->zip,
                    'city' => $a->city,
                    'country' => $a->country,
                    'is_default' => (bool) $a->is_default,
                ])->values()->all(),

            // Die Verbindungen sind Anzeige, nicht Spiegelware: Der Speicher
            // laesst `relations` beim Spiegeln bewusst liegen, weil sie auf
            // einen zweiten Kontakt zeigen, den es lokal nicht geben muss.
            // Fuer einen Agenten, der fragt „wer ist dort Ansprechpartner?",
            // sind sie trotzdem die eigentliche Antwort.
            'relations' => [
                // `is_primary` MUSS mit: Der Spiegel liest es von hier, und
                // ohne den Wert wuesste kein Produkt mehr, wer eine
                // Organisation auf Belegen vertritt.
                'works_for' => $contact->relations()
                    ->where('type', ContactRelation::WorksFor)
                    ->with('related')
                    ->get()
                    ->filter(fn ($b): bool => $b->related !== null)
                    ->map(fn ($b): array => [
                        'id' => $b->related->id,
                        'name' => $b->related->formatted_name,
                        'is_primary' => (bool) $b->is_primary,
                    ])
                    ->values()
                    ->all(),
                'contact_persons' => $contact->contactPersons()
                    ->map(fn (Contact $p): array => ['id' => $p->id, 'name' => $p->formatted_name])
                    ->all(),
            ],
        ];
    }

    /**
     * Die schmale Form für Trefferlisten.
     *
     * Bewusst nicht dieselbe: Eine Suche über 200 Kontakte, die jeden
     * vollständig ausliefert, ist für den Aufrufer teurer als ein zweiter
     * Aufruf für den einen, den er wirklich wollte.
     *
     * @return array<string, mixed>
     */
    public static function toSummary(Contact $contact): array
    {
        $contact->loadMissing(['emails']);

        return [
            'id' => $contact->id,
            'uid' => $contact->uid,
            'kind' => $contact->kind?->value,
            'formatted_name' => $contact->formatted_name,
            'organization' => $contact->organization,
            // Dieselbe Form wie in der Vollfassung — auch wenn hier nur die
            // Adressen gebraucht werden. Bis zum 17.09.2026 stand `emails` in
            // der Kurzfassung fuer eine Liste von Adressen und in der
            // Vollfassung fuer eine Liste von Zeilen: derselbe Schluessel mit
            // zwei Bedeutungen, je nach Werkzeug. Wer die Antwort verarbeitet,
            // muesste raten, welches Werkzeug sie erzeugt hat — und der
            // Spiegel des Kontakte-Pakets ist genau daran zerbrochen.
            'emails' => $contact->emails->map(fn ($mail): array => [
                'value' => $mail->value,
                'type' => $mail->type,
                'is_primary' => (bool) $mail->is_primary,
            ])->all(),

            // Die Richtung Mensch → Firma gehoert in die Kurzfassung.
            //
            // Ergaenzt am 24.09.2026 (#6248): Ohne lokalen Spiegel ist diese
            // Suche fuer ein Produkt der einzige Weg zum Kontakt. Ein
            // gefundener Ansprechpartner ohne seine Organisation ist dann ein
            // Treffer ohne Anschluss — die Kundensuche nach dem
            // Ansprechpartner faende nichts.
            //
            // Nur die Richtung `works_for`, und nur Nummer und Name: Die
            // Gegenrichtung („wer arbeitet hier?") waere bei einer
            // Trefferliste ueber 200 Kontakte genau die Datenmenge, die die
            // Kurzfassung vermeiden soll.
            'relations' => [
                'works_for' => $contact->organizations()
                    ->map(fn (Contact $org): array => ['id' => $org->id, 'name' => $org->formatted_name])
                    ->all(),
            ],
        ];
    }
}
