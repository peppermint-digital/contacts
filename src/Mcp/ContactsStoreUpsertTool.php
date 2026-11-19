<?php

namespace Peppermint\Contacts\Mcp;

use Illuminate\Contracts\JsonSchema\JsonSchema;
use Peppermint\Contacts\Halter\Vorgaenge;

class ContactsStoreUpsertTool extends KontaktVorgangTool
{
    protected string $name = 'contacts-store-upsert-tool';

    protected string $description = <<<'MARKDOWN'
        Legt einen Kontakt im Kundenstamm an oder ändert ihn.

        **Vorher suchen.** `contacts-store-search-tool` zuerst — sonst entstehen Dubletten.

        Bestimmung des Kontakts: `id` oder `uid`. Fehlt beides, entsteht ein neuer.

        **Pflicht:** mindestens eine Kennung — ein Name (`formatted_name` oder
        `organization`) ODER eine E-Mail-Adresse. Beides zu verlangen schlösse echte
        Fälle aus; keines von beidem ist kein Kontakt.

        **Beim Ändern `version` mitschicken** — den Stand, den du gelesen hast. Hat
        jemand anderes inzwischen geändert, bekommst du eine Absage mit dem aktuellen
        Stand, statt dass seine Änderung stillschweigend verschwindet.

        `emails`, `phones` und `addresses` ERSETZEN jeweils die ganze Liste. Wer eine
        Adresse ergänzen will, schickt die bestehenden mit. Wer den Schlüssel wegläßt,
        läßt die Liste unangetastet.
    MARKDOWN;

    protected function vorgang(): string
    {
        return 'upsert';
    }

    protected function ausfuehren(Vorgaenge $vorgaenge, array $argumente): array
    {
        return $vorgaenge->schreiben($argumente);
    }

    public function schema(JsonSchema $schema): array
    {
        return [
            'id' => $schema->integer()->description('Bestehenden Kontakt ändern (Nummer).'),
            'uid' => $schema->string()->description('Bestehenden Kontakt ändern (zentrale Kennung).'),
            'version' => $schema->integer()
                ->description('Der Stand, den du gelesen hast. Beim Ändern mitschicken — sonst kann fremde Arbeit stillschweigend überschrieben werden.'),
            'kind' => $schema->string()->description('`individual` (Person) oder `org` (Firma).'),
            'formatted_name' => $schema->string()->description('Anzeigename. Bei einer Firma der Firmenname.'),
            'given_name' => $schema->string()->description('Vorname.'),
            'family_name' => $schema->string()->description('Nachname.'),
            'organization' => $schema->string()->description('Firma, zu der die Person gehört.'),
            'title' => $schema->string()->description('Funktion, z.B. "Geschäftsführerin".'),
            'url' => $schema->string()->description('Webseite.'),
            'birthday' => $schema->string()->description('Geburtstag, YYYY-MM-DD.'),
            'note' => $schema->string()->description('Bemerkung.'),
            'emails' => $schema->array()->description('ERSETZT die Liste. Je Eintrag: value, type, is_primary.'),
            'phones' => $schema->array()->description('ERSETZT die Liste. Je Eintrag: value, type, is_primary.'),
            'works_for' => $schema->integer()
                ->description('Nummer der Organisation, für die diese Person arbeitet. Die Verbindung wird mit angelegt.'),
            'is_primary_contact' => $schema->boolean()
                ->description('Diese Person vertritt die Organisation — sie erscheint auf Belegen. Es gibt genau eine; die bisherige verliert das Kennzeichen.'),
            'addresses' => $schema->array()
                ->description('ERSETZT die Liste. Je Eintrag: type (billing|shipping|home|work), label, street, zip, city, country, is_default.'),
        ];
    }
}
