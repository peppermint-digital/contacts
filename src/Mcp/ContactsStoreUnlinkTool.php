<?php

namespace Peppermint\Contacts\Mcp;

use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Mcp\Server\Tools\Annotations\IsDestructive;
use Peppermint\Contacts\Halter\Vorgaenge;

/**
 * Als zerstoerend gekennzeichnet, obwohl kein Kontakt verschwindet: Eine
 * Verbindung geht verloren (im Brain: Recht `delete-data`).
 */
#[IsDestructive]
class ContactsStoreUnlinkTool extends KontaktVorgangTool
{
    protected string $name = 'contacts-store-unlink-tool';

    protected string $description = <<<'MARKDOWN'
        Beendet die Zugehörigkeit einer Person zu einer Organisation.

        Der Kontakt bleibt im Kundenstamm — es endet nur die Verbindung. Wer
        wirklich eine Dublette loswerden will, nimmt `contacts-store-merge-tool`.
    MARKDOWN;

    protected function vorgang(): string
    {
        return 'unlink';
    }

    protected function ausfuehren(Vorgaenge $vorgaenge, array $argumente): array
    {
        return $vorgaenge->loesen($argumente);
    }

    public function schema(JsonSchema $schema): array
    {
        return [
            'contact_id' => $schema->integer()
                ->description('Die Person, deren Zugehörigkeit endet.')
                ->required(),
            'organisation_id' => $schema->integer()
                ->description('Die Organisation, zu der die Verbindung endet.')
                ->required(),
        ];
    }
}
