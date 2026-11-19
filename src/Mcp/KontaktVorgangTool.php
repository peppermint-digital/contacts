<?php

namespace Peppermint\Contacts\Mcp;

use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Log;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\Server\Tool;
use Peppermint\Contacts\Halter\Vorgaenge;

/**
 * Gemeinsamer Rumpf der sechs Halter-Werkzeuge.
 *
 * Duenn mit Absicht: Die Regeln stehen in {@see Vorgaenge}, hier steht nur
 * der Weg von MCP dorthin. Ein Werkzeug, das selbst entscheidet, waere die
 * zweite Umsetzung, die das Heben aus AI Brain gerade beseitigt hat.
 *
 * ## Rechte
 *
 * Das Paket entscheidet keine Rechte (Paketvertrag, Regel 8). Steht in
 * `contacts.halter.gate` ein Name, fragt es genau diese Faehigkeit ab und
 * reicht den Vorgang mit (`get`, `upsert`, …) — was sie bedeutet, legt das
 * Produkt fest. Ohne Eintrag gilt, was der MCP-Server des Produkts ohnehin
 * prueft (Anmeldung, handelnde Person).
 */
abstract class KontaktVorgangTool extends Tool
{
    /** Der Vorgang im Uebertragungsformat — `get`, `list`, `search`, `upsert`, `merge`, `unlink`. */
    abstract protected function vorgang(): string;

    /**
     * @param  array<string, mixed>  $argumente
     * @return array<string, mixed>
     */
    abstract protected function ausfuehren(Vorgaenge $vorgaenge, array $argumente): array;

    public function handle(Request $request, Vorgaenge $vorgaenge): Response
    {
        $gate = config('contacts.halter.gate');

        if (is_string($gate) && $gate !== '' && ! Gate::allows($gate, [$this->vorgang()])) {
            return Response::json([
                'ok' => false,
                'error' => "Keine Berechtigung fuer den Kontakt-Vorgang \"{$this->vorgang()}\".",
            ]);
        }

        try {
            return Response::json($this->ausfuehren($vorgaenge, $request->all()));
        } catch (\Throwable $e) {
            // Wie bisher im Brain (BaseTool): ein Fehler wird eine Fehlerantwort,
            // keine Ausnahme im Server. Die Gegenseite meldet ihn dann mit Grund
            // als „nicht beantwortet" — und im Protokoll steht, woran es lag.
            Log::error('Kontakt-Vorgang fehlgeschlagen', [
                'vorgang' => $this->vorgang(),
                'message' => $e->getMessage(),
                'file' => $e->getFile().':'.$e->getLine(),
            ]);

            return Response::error("Tool fehlgeschlagen: {$e->getMessage()}");
        }
    }
}
