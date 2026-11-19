<?php

namespace Peppermint\Contacts\Mcp;

use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Mcp\Server\Tools\Annotations\IsReadOnly;
use Peppermint\Contacts\Halter\Vorgaenge;

#[IsReadOnly]
class ContactsStoreListTool extends KontaktVorgangTool
{
    protected string $name = 'contacts-store-list-tool';

    protected string $description = <<<'MARKDOWN'
        Holt MEHRERE Kontakte aus dem Kundenstamm in einem Aufruf — über `ids`.

        Gedacht für Listen: Wer 40 Kunden anzeigen will, fragt einmal statt vierzigmal.

        Liefert je Kontakt dasselbe wie `contacts-store-get-tool`: Art, Namen, ALLE
        E-Mail-Adressen, ALLE Telefonnummern, ALLE Anschriften mit Typ.

        **Was nicht gefunden wird, FEHLT in der Antwort.** Die Liste ist also höchstens
        so lang wie `ids`. Schliesse aus einer kürzeren Antwort NICHT, dass eine Nummer
        ungültig ist — ein zusammengeführter Kontakt kommt unter seiner NEUEN Nummer
        zurück, kann also unter einer anderen Nummer in der Antwort stehen.

        Höchstens 500 Nummern je Aufruf. Werden mehr geschickt, antwortet das Werkzeug
        mit einem Fehler statt stillschweigend abzuschneiden.
    MARKDOWN;

    protected function vorgang(): string
    {
        return 'list';
    }

    protected function ausfuehren(Vorgaenge $vorgaenge, array $argumente): array
    {
        return $vorgaenge->liste($argumente);
    }

    public function schema(JsonSchema $schema): array
    {
        return [
            'ids' => $schema->array()
                ->description('Die Nummern der gesuchten Kontakte. Höchstens 500. Was es nicht gibt, fehlt in der Antwort.')
                ->required(),
        ];
    }
}
