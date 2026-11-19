<?php

namespace Peppermint\Contacts\Mcp;

use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Mcp\Server\Tools\Annotations\IsDestructive;
use Peppermint\Contacts\Halter\Vorgaenge;

/**
 * Als zerstoerend gekennzeichnet, obwohl nichts verlorengeht: Eine Zeile
 * verschwindet. Im Brain hing das am Recht `delete-data`; hier sagt es die
 * MCP-Kennzeichnung, und was daraus folgt, entscheidet der Server des Halters.
 */
#[IsDestructive]
class ContactsStoreMergeTool extends KontaktVorgangTool
{
    protected string $name = 'contacts-store-merge-tool';

    protected string $description = <<<'MARKDOWN'
        Führt zwei Kontakte zusammen, die derselbe Mensch (oder dieselbe Firma) sind.

        `into` bleibt, `from` löst sich auf. Die Richtung ist wichtig: Wähle als `into`
        den Kontakt, an dem mehr hängt.

        Was passiert:
        - Gefüllte Felder von `into` bleiben unangetastet, nur Lücken werden gefüllt.
        - Notizen werden aneinandergehängt, nicht ersetzt.
        - E-Mails, Telefone und Anschriften wandern mit; Dubletten werden nicht geerbt.
        - Verbindungen wandern in beide Richtungen mit.
        - Die alte Nummer löst weiter auf — ein Auftrag, der auf `from` zeigt, findet
          danach `into`.

        **Absage bei doppelten Produkt-Profilen:** Tragen beide Seiten z.B. eine
        Kundennummer, wird NICHTS geändert und die Tabelle genannt. Welche gilt, kann
        nur ein Mensch entscheiden — automatisch zu wählen hieße, die andere wegzuwerfen.
    MARKDOWN;

    protected function vorgang(): string
    {
        return 'merge';
    }

    protected function ausfuehren(Vorgaenge $vorgaenge, array $argumente): array
    {
        return $vorgaenge->zusammenfuehren($argumente);
    }

    public function schema(JsonSchema $schema): array
    {
        return [
            'into' => $schema->integer()
                ->description('Der Kontakt, der BLEIBT. Wähle den, an dem mehr hängt.')
                ->required(),
            'from' => $schema->integer()
                ->description('Der Kontakt, der sich AUFLÖST. Seine Nummer löst danach auf `into` auf.')
                ->required(),
        ];
    }
}
