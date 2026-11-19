<?php

namespace Peppermint\Contacts\Halter;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Peppermint\Contacts\Contacts\Kind;
use Peppermint\Contacts\Exceptions\IncompleteContact;
use Peppermint\Contacts\Exceptions\ProfileConflict;
use Peppermint\Contacts\Merging\ContactMerger;
use Peppermint\Contacts\Models\Contact;
use Peppermint\Contacts\Models\ContactAddress;
use Peppermint\Contacts\Models\ContactEmail;
use Peppermint\Contacts\Models\ContactPhone;
use Peppermint\Contacts\Models\ContactRelation;
use Peppermint\Contacts\Stores\LocalContactStore;

/**
 * Die sechs Vorgaenge, die ein HALTER des Kundenstamms anbietet.
 *
 * ## Woher das kommt
 *
 * Bis zum 19.11.2026 hielt AI Brain den Stamm, und diese Logik stand dort in
 * sechs MCP-Werkzeugen (`App\Mcp\Tools\{Get,List,Search,Upsert,Merge,Unlink}
 * Contact*Tool`, Stand 7a93930b). Jetzt zieht der Stamm in den Manager (#10097).
 * Haette der Manager die Werkzeuge nachgebaut, gaebe es zwei Umsetzungen
 * desselben Vertrags — und die Produkte merkten erst am Verhalten, welche
 * gerade antwortet. Deshalb liegt sie hier, und der Halter registriert nur
 * noch (siehe {@see \Peppermint\Contacts\Mcp\Werkzeuge}).
 *
 * Gehoben Zeile fuer Zeile. Was bewusst ANDERS ist, steht an der Stelle selbst
 * mit „Abweichung" markiert.
 *
 * ## Warum Array rein, Array raus
 *
 * Kein MCP, kein HTTP, kein Request-Objekt: Das ist die Uebertragungsform aus
 * {@see \Peppermint\Contacts\Contracts\ContactStore}, und genau die erwartet
 * der Speicher auf der anderen Seite. Wer den Transport wechselt, wechselt
 * nicht die Regeln.
 *
 * ## Nur aus den eigenen Tabellen
 *
 * Abweichung: Die Brain-Werkzeuge fragten `app(ContactStore::class)`, das dort
 * der lokale Speicher war. Hier wird ausdruecklich lokal gelesen — und ein
 * System, das den Stamm gar nicht haelt (`store` nicht `local`), sagt ab. Es
 * wuerde sonst eine Anfrage, die es selbst beantworten soll, an den naechsten
 * Halter weiterreichen; im schlimmsten Fall an sich selbst.
 */
class Vorgaenge
{
    /** Mehr als das wird nicht auf einmal beantwortet (aus ListContactsTool). */
    public const HOECHSTZAHL = 500;

    /**
     * get — einen Kontakt ueber `id`, `uid` oder `email` (+ optional `kind`).
     *
     * @param  array<string, mixed>  $args
     * @return array<string, mixed>
     */
    public function holen(array $args): array
    {
        if (($absage = $this->haeltDenStamm()) !== null) {
            return $absage;
        }

        $store = new LocalContactStore;

        $id = $args['id'] ?? null;
        $uid = $args['uid'] ?? null;
        $email = $args['email'] ?? null;

        if (blank($id) && blank($uid) && blank($email)) {
            return ['ok' => false, 'error' => 'Bitte genau eines angeben: id, uid oder email.'];
        }

        // Die Art einschraenken, wenn sie mitgegeben wurde.
        //
        // Bei kleinen Betrieben ist die Firmenadresse zugleich die der
        // Ansprechpartnerin — `info@firma.de` haengt dann an BEIDEN
        // Kontakten. Wer eine Person sucht und die Organisation bekommt,
        // verknuepft einen Menschen mit einer Firma, und es faellt niemandem
        // auf, weil beides ein Kontakt ist.
        $kind = filled($args['kind'] ?? null)
            ? Kind::tryFrom((string) $args['kind'])
            : null;

        $contact = match (true) {
            filled($id) => $store->find($id),
            filled($uid) => $store->findByUid($uid),
            default => $store->findByEmail($email, $kind),
        };

        // `data: null` und kein Fehler: Es gibt ihn nicht, das ist eine
        // Antwort. Ein Fehler hier liesse die Gegenseite einen Ausfall melden,
        // wo in Wahrheit nur niemand gefunden wurde.
        return [
            'ok' => true,
            'data' => $contact === null ? null : KontaktNutzlast::toArray($contact),
        ];
    }

    /**
     * list — viele Kontakte ueber `ids`, hoechstens 500.
     *
     * @param  array<string, mixed>  $args
     * @return array<string, mixed>
     */
    public function liste(array $args): array
    {
        if (($absage = $this->haeltDenStamm()) !== null) {
            return $absage;
        }

        $ids = $args['ids'] ?? null;

        if (! is_array($ids) || $ids === []) {
            return ['ok' => false, 'error' => 'Bitte `ids` als nicht-leere Liste von Kontaktnummern angeben.'];
        }

        // Abweisen statt abschneiden.
        //
        // Eine stillschweigend gekuerzte Antwort ist die gefaehrlichere
        // Variante: Der Aufrufer haelt sie fuer vollstaendig, und in einer
        // Liste fehlen dann einfach Zeilen, ohne dass es jemandem auffaellt.
        if (count($ids) > self::HOECHSTZAHL) {
            return [
                'ok' => false,
                'error' => sprintf(
                    'Zu viele Nummern: %d angefragt, höchstens %d je Aufruf. Teile die Anfrage auf.',
                    count($ids),
                    self::HOECHSTZAHL,
                ),
            ];
        }

        $kontakte = (new LocalContactStore)->findMany(array_values($ids));

        return [
            'ok' => true,
            'data' => $kontakte->map(fn ($kontakt): array => KontaktNutzlast::toArray($kontakt))->values()->all(),
        ];
    }

    /**
     * search — Kurzform je Treffer, `limit` 1–200, Vorgabe 25.
     *
     * @param  array<string, mixed>  $args
     * @return array<string, mixed>
     */
    public function suche(array $args): array
    {
        if (($absage = $this->haeltDenStamm()) !== null) {
            return $absage;
        }

        $query = trim((string) ($args['query'] ?? ''));

        if ($query === '') {
            return ['ok' => false, 'error' => 'Bitte `query` angeben.'];
        }

        $limit = (int) ($args['limit'] ?? 25);
        $limit = max(1, min($limit, 200));

        $treffer = (new LocalContactStore)->search($query, $limit);

        return [
            'ok' => true,
            'count' => $treffer->count(),
            'data' => $treffer->map(fn ($c): array => KontaktNutzlast::toSummary($c))->values()->all(),
        ];
    }

    /**
     * upsert — anlegen oder aendern, mit Versionsabgleich.
     *
     * Vier Produkte schreiben auf dieselbe Zeile. Ohne Pruefung gewinnt der
     * Letzte, und was der Erste eingetragen hat, ist weg, ohne dass es jemand
     * merkt. Genau diese Art Verlust soll das Adressbuch beenden.
     *
     * @param  array<string, mixed>  $args
     * @return array<string, mixed>
     */
    public function schreiben(array $args): array
    {
        if (($absage = $this->haeltDenStamm()) !== null) {
            return $absage;
        }

        // Abweichung: in EINER Transaktion. Im Brain-Werkzeug standen Speichern,
        // Beziehung und die drei Listen nacheinander ohne Klammer — scheiterte
        // die Anschrift, war der Name schon geaendert und die Mailliste schon
        // ersetzt, und der Aufrufer bekam einen Fehler fuer einen halb
        // geschriebenen Kontakt. Die Absagen (veraltet, unvollstaendig)
        // entstehen weiter VOR jedem Schreiben bzw. nehmen alles zurueck.
        return DB::connection((new Contact)->getConnectionName())
            ->transaction(fn (): array => $this->schreibenOhneKlammer($args));
    }

    /**
     * @param  array<string, mixed>  $args
     * @return array<string, mixed>
     */
    private function schreibenOhneKlammer(array $args): array
    {
        $id = $args['id'] ?? null;
        $uid = $args['uid'] ?? null;

        $contact = match (true) {
            filled($id) => Contact::query()->find($id),
            filled($uid) => Contact::query()->where('uid', $uid)->first(),
            default => null,
        };

        // Nur eine unbekannte `id` ist ein Fehler — eine unbekannte `uid` nicht.
        //
        // Der Unterschied ist der Zweck der beiden: `id` ist die Nummer DIESES
        // Adressbuchs; wer sie nennt, meint eine Zeile, die es geben muss.
        // `uid` ist die FREMDE Kennung, unter der ein Produkt seinen Datensatz
        // kennt („urn:verwaltung:customer:13"). Sie beim ersten Mal
        // abzulehnen, nimmt einem Umzug genau die Eigenschaft, für die es sie
        // gibt: dass er wiederholbar ist und beim zweiten Lauf dieselbe Zeile
        // trifft statt einer neuen.
        if (filled($id) && $contact === null) {
            return ['ok' => false, 'error' => 'Kontakt mit dieser Nummer nicht gefunden.'];
        }

        // Der Versionsstempel. Nur beim Aendern, und nur wenn der Aufrufer
        // einen mitschickt: Wer ihn weglaesst, sagt „ich habe keinen Stand
        // gesehen" — dann ist Anlegen gemeint, nicht Ueberschreiben.
        if ($contact !== null && ($args['version'] ?? null) !== null) {
            $gesehen = (int) $args['version'];

            if ($gesehen !== (int) $contact->version) {
                return [
                    'ok' => false,
                    'conflict' => true,
                    'current' => KontaktNutzlast::toArray($contact),
                    'error' => "Der Kontakt wurde zwischenzeitlich geändert (dein Stand: {$gesehen}, ".
                        "aktuell: {$contact->version}). Es wurde NICHTS geändert.",
                ];
            }
        }

        $neu = $contact === null;
        $contact ??= new Contact(['uid' => $uid ?: 'urn:uuid:'.Str::uuid()]);

        foreach (['kind', 'formatted_name', 'given_name', 'family_name', 'organization', 'title', 'url', 'birthday', 'note'] as $feld) {
            if (($args[$feld] ?? null) !== null) {
                $contact->{$feld} = $args[$feld];
            }
        }

        // Beim Anlegen ohne Namen muss die Adresse vorgemerkt werden, sonst
        // scheitert die Pflichtpruefung an einem Kontakt, den es erst nach
        // dem Speichern geben kann.
        if ($neu) {
            foreach ((array) ($args['emails'] ?? []) as $email) {
                if (filled($email['value'] ?? null)) {
                    $contact->withEmail($email['value'], $email['type'] ?? null, (bool) ($email['is_primary'] ?? false));
                }
            }
        }

        try {
            // Den Stand NICHT hier hochzaehlen: Das macht das Modell, auf
            // jedem Schreibweg. Zwei Stellen fuer dieselbe Regel laufen
            // auseinander, sobald eine davon jemand anfasst.
            $contact->save();
        } catch (IncompleteContact $e) {
            return ['ok' => false, 'error' => $e->getMessage()];
        }

        // Die Beziehung zur Organisation reist im selben Aufruf mit. Beim
        // Ueberfuehren eines gewachsenen Bestands entsteht eine Person immer
        // zusammen mit ihrer Firma — zwei getrennte Aufrufe hiessen, dass der
        // zweite auch ausbleiben kann.
        $arbeitetFuer = $args['works_for'] ?? null;

        if ($arbeitetFuer !== null && (int) $arbeitetFuer !== (int) $contact->getKey()) {
            $beziehung = ContactRelation::query()->firstOrCreate([
                'contact_id' => $contact->getKey(),
                'related_contact_id' => $arbeitetFuer,
                'type' => ContactRelation::WorksFor,
            ]);

            if ($args['is_primary_contact'] ?? false) {
                // Genau einer je Organisation. Zwei „Hauptansprechpartner"
                // nebeneinander hiessen, dass ein Beleg den zieht, der
                // zufaellig zuerst kommt.
                ContactRelation::query()
                    ->where('related_contact_id', $arbeitetFuer)
                    ->where('type', ContactRelation::WorksFor)
                    ->whereKeyNot($beziehung->getKey())
                    ->update(['is_primary' => false]);

                $beziehung->update(['is_primary' => true]);
            }
        }

        $this->replaceList($contact, 'emails', $args['emails'] ?? null, ContactEmail::class);
        $this->replaceList($contact, 'phones', $args['phones'] ?? null, ContactPhone::class);
        $this->replaceList($contact, 'addresses', $args['addresses'] ?? null, ContactAddress::class);

        return [
            'ok' => true,
            'created' => $neu,
            'data' => KontaktNutzlast::toArray($contact->refresh()),
        ];
    }

    /**
     * merge — `into` bleibt, `from` loest sich auf.
     *
     * @param  array<string, mixed>  $args
     * @return array<string, mixed>
     */
    public function zusammenfuehren(array $args): array
    {
        if (($absage = $this->haeltDenStamm()) !== null) {
            return $absage;
        }

        $into = Contact::query()->find($args['into'] ?? null);
        $from = Contact::query()->find($args['from'] ?? null);

        if ($into === null || $from === null) {
            return ['ok' => false, 'error' => 'Mindestens einer der beiden Kontakte wurde nicht gefunden.'];
        }

        if ($into->is($from)) {
            return ['ok' => false, 'error' => '`into` und `from` sind derselbe Kontakt.'];
        }

        try {
            $ergebnis = (new ContactMerger)->merge($into, $from);
        } catch (ProfileConflict $e) {
            return [
                'ok' => false,
                'conflict' => true,
                'tables' => $e->tables,
                'error' => $e->getMessage(),
            ];
        }

        return [
            'ok' => true,
            'merged_from' => (int) $args['from'],
            'data' => KontaktNutzlast::toArray($ergebnis),
        ];
    }

    /**
     * unlink — die Zugehoerigkeit einer Person zu einer Organisation beenden.
     *
     * Bewusst kein „Kontakt loeschen": Ein Mensch kann bei mehreren
     * Organisationen haengen, und wer ihn beim einen entfernt, naehme ihn
     * womoeglich einem anderen Produkt weg.
     *
     * @param  array<string, mixed>  $args
     * @return array<string, mixed>
     */
    public function loesen(array $args): array
    {
        if (($absage = $this->haeltDenStamm()) !== null) {
            return $absage;
        }

        $gelöst = ContactRelation::query()
            ->where('contact_id', $args['contact_id'] ?? null)
            ->where('related_contact_id', $args['organisation_id'] ?? null)
            ->where('type', ContactRelation::WorksFor)
            ->delete();

        return ['ok' => true, 'unlinked' => $gelöst];
    }

    // -----------------------------------------------------------------

    /**
     * Haelt DIESES System den Stamm? Wenn nicht: eine Absage, kein Weiterreichen.
     *
     * @return array<string, mixed>|null
     */
    private function haeltDenStamm(): ?array
    {
        if (config('contacts.store') === 'local') {
            return null;
        }

        return [
            'ok' => false,
            'error' => 'Dieses System haelt den Kundenstamm nicht (contacts.store = "'.config('contacts.store').'"). '
                .'Es beantwortet die Kontakt-Vorgaenge deshalb nicht — sonst reichte es sie an den naechsten Halter weiter.',
        ];
    }

    /**
     * Eine Liste ersetzen — aber nur, wenn sie ueberhaupt geschickt wurde.
     *
     * `null` heisst „nicht angefasst", `[]` heisst „geleert". Wer das
     * gleichsetzt, loescht bei jeder Namenskorrektur die Anschriften mit.
     *
     * @param  array<int, array<string, mixed>>|null  $zeilen
     * @param  class-string  $modell
     */
    private function replaceList(Contact $contact, string $beziehung, ?array $zeilen, string $modell): void
    {
        if ($zeilen === null) {
            return;
        }

        $contact->{$beziehung}()->delete();

        foreach ($zeilen as $zeile) {
            if (blank($zeile['value'] ?? null) && $beziehung !== 'addresses') {
                continue;
            }

            $contact->{$beziehung}()->create($zeile);
        }
    }
}
