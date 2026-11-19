<?php

namespace Peppermint\Contacts\Mcp;

/**
 * Was der Halter des Kundenstamms in seinem MCP-Server registriert.
 *
 *     protected array $tools = [
 *         ...\Peppermint\Contacts\Mcp\Werkzeuge::HALTER,
 *     ];
 *
 * Mehr muss das Produkt nicht tun. Die Werkzeugnamen sind fest gesetzt und
 * nicht aus dem Klassennamen abgeleitet: Ueber sie findet AI Brain die
 * Faehigkeiten (`contacts.store.*`, Discovery stuendlich) — eine umbenannte
 * Klasse liesse sonst den Halter still aus dem Register fallen.
 *
 * ## Warum NICHT `search-contacts-tool`
 *
 * Der Name ist im Faehigkeiten-Register schon vergeben: `contacts.search` zeigt
 * auf die ALTE, CRM-eigene Kontaktsuche (#5400). Ein Halter mit demselben
 * Werkzeugnamen stuende neben dem CRM, und je nach Reihenfolge antwortete das
 * CRM mit seiner Altliste — genau die Falle, vor der `contacts.brain_tools`
 * in der Konfiguration warnt.
 *
 * Nur verwenden, wenn laravel/mcp installiert ist — das Paket verlangt es
 * nicht (suggest).
 */
final class Werkzeuge
{
    public const HALTER = [
        ContactsStoreGetTool::class,
        ContactsStoreListTool::class,
        ContactsStoreSearchTool::class,
        ContactsStoreUpsertTool::class,
        ContactsStoreMergeTool::class,
        ContactsStoreUnlinkTool::class,
    ];
}
