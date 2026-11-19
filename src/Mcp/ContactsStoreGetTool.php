<?php

namespace Peppermint\Contacts\Mcp;

use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Mcp\Server\Tools\Annotations\IsReadOnly;
use Peppermint\Contacts\Halter\Vorgaenge;

#[IsReadOnly]
class ContactsStoreGetTool extends KontaktVorgangTool
{
    protected string $name = 'contacts-store-get-tool';

    protected string $description = <<<'MARKDOWN'
        Holt EINEN Kontakt aus dem Kundenstamm — über `id`, `uid` oder `email`.
        Genau eines davon angeben.

        Liefert den vollständigen Kontakt: Art (Person oder Organisation), Namen, ALLE
        E-Mail-Adressen, ALLE Telefonnummern, ALLE Anschriften mit Typ, dazu die
        Verbindungen (Ansprechpartner bzw. Organisation).

        `email` beantwortet "wer steckt hinter dieser Absenderadresse?".

        Wurde der Kontakt inzwischen mit einem anderen zusammengeführt, liefert `id` den
        Kontakt, in dem er aufgegangen ist — ein alter Verweis zeigt also nicht ins Leere.
    MARKDOWN;

    protected function vorgang(): string
    {
        return 'get';
    }

    protected function ausfuehren(Vorgaenge $vorgaenge, array $argumente): array
    {
        return $vorgaenge->holen($argumente);
    }

    public function schema(JsonSchema $schema): array
    {
        return [
            'id' => $schema->integer()
                ->description('Nummer des Kontakts. Zusammengeführte Nummern lösen weiter auf.'),
            'uid' => $schema->string()
                ->description('Zentrale Kennung (vCard UID).'),
            'email' => $schema->string()
                ->description('E-Mail-Adresse — beantwortet "wer steckt hinter dieser Adresse?".'),
            'kind' => $schema->string()
                ->description('Nur diese Art suchen: `individual` oder `org`. Wichtig bei `email`, weil kleine Betriebe dieselbe Adresse an Firma UND Ansprechpartner führen.'),
        ];
    }
}
