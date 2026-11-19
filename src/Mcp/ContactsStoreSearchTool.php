<?php

namespace Peppermint\Contacts\Mcp;

use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Mcp\Server\Tools\Annotations\IsReadOnly;
use Peppermint\Contacts\Halter\Vorgaenge;

#[IsReadOnly]
class ContactsStoreSearchTool extends KontaktVorgangTool
{
    protected string $name = 'contacts-store-search-tool';

    protected string $description = <<<'MARKDOWN'
        Durchsucht den Kundenstamm nach Name, Organisation, Anschrift und E-Mail-Adresse.

        Liefert die KURZFORM je Treffer (Nummer, Kennung, Art, Name, Organisation,
        Adressen). Für den vollständigen Kontakt mit Anschriften und Telefonnummern
        danach `contacts-store-get-tool` mit der Nummer aufrufen — eine Suche über 200
        Kontakte, die jeden vollständig ausliefert, ist teurer als ein zweiter gezielter Aufruf.

        Vor dem Anlegen eines Kontakts IMMER zuerst hier suchen. Dubletten entstehen
        genau dadurch, dass jemand anlegt, bevor er sucht.
    MARKDOWN;

    protected function vorgang(): string
    {
        return 'search';
    }

    protected function ausfuehren(Vorgaenge $vorgaenge, array $argumente): array
    {
        return $vorgaenge->suche($argumente);
    }

    public function schema(JsonSchema $schema): array
    {
        return [
            'query' => $schema->string()
                ->description('Suchbegriff — Name, Organisation oder Teil einer E-Mail-Adresse.')
                ->required(),
            'limit' => $schema->integer()
                ->description('Höchstzahl der Treffer (1–200, Vorgabe 25).'),
        ];
    }
}
