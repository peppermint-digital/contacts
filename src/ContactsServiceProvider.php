<?php

namespace Peppermint\Contacts;

use Illuminate\Support\Facades\Log;
use Illuminate\Support\ServiceProvider;
use Peppermint\Contacts\Contracts\ContactStore;
use Peppermint\Contacts\Contracts\KontaktVermittlung;
use Peppermint\Contacts\Stores\BrainContactStore;
use Peppermint\Contacts\Stores\BrueckenVermittlung;
use Peppermint\Contacts\Stores\LocalContactStore;
use Peppermint\Contacts\Stores\RemoteContactStore;

class ContactsServiceProvider extends ServiceProvider
{
    /**
     * Diese Klasse gibt es nur, wenn ein brauchbarer zentraler Speicher installiert ist.
     *
     * Eine Eigenschaft statt einer Konstante, damit die Paket-Suite den
     * brain-Pfad mit einer Attrappe durchlaufen kann — die Bruecke selbst ist
     * hier nicht installiert, und ein Weg, den kein Test betritt, hat genau den
     * Fehler getragen, den Bug F1 (#10098) gefunden hat. Im Betrieb setzt
     * niemand diesen Wert.
     *
     * @internal
     */
    public static string $bruecke = 'Peppermint\\AiBrainBridge\\Facades\\AiBrain';

    public function register(): void
    {
        $this->mergeConfigFrom(__DIR__.'/../config/contacts.php', 'contacts');

        $this->app->singleton(ContactStore::class, fn (): ContactStore => $this->store());
    }

    public function boot(): void
    {
        $this->publishes([
            __DIR__.'/../config/contacts.php' => config_path('contacts.php'),
        ], 'contacts-config');

        if ($this->app->runningInConsole()) {
            $this->commands([Console\UebernehmenCommand::class]);
        }

        $this->aenderungenMelden();

        // Die Tabellen entstehen nur im eigenstaendigen Betrieb.
        //
        // Laeuft das Paket mit AI Brain, liegen die Kontakte dort — und nur
        // dort. Ein Produkt haette sonst eine zweite Datenhaltung, die
        // auseinanderlaufen kann, und niemand saehe, welche der beiden gilt.
        //
        // Ein gewachsenes Produkt kann `run_migrations` zusaetzlich
        // abschalten und stattdessen seine vorhandenen Tabellen abbilden.
        if (config('contacts.store') === 'local' && config('contacts.run_migrations', true)) {
            $this->loadMigrationsFrom(__DIR__.'/../database/migrations');
        }
    }


    /**
     * Der Halter meldet `contact.changed` (siehe {@see Halter\AenderungMelden}).
     *
     * Nur wer den Stamm HAELT, meldet. Ein Abnehmer, der es eingeschaltet hat,
     * hat sich vertan — er hat keine eigenen Zeilen, deren Aenderung zu melden
     * waere. Das wird gesagt, nicht still uebergangen.
     */
    private function aenderungenMelden(): void
    {
        if (! config('contacts.halter.melden', false)) {
            return;
        }

        if (config('contacts.store') !== 'local') {
            Log::warning('contacts.halter.melden ist an, aber dieses System haelt den Stamm nicht '
                .'(contacts.store = "'.config('contacts.store').'"). Es meldet nichts.');

            return;
        }

        if (! class_exists(self::$bruecke)) {
            Log::warning('contacts.halter.melden ist an, aber peppermint/ai-brain-bridge fehlt. '
                .'Aenderungen am Kundenstamm werden NICHT gemeldet — die Abnehmer zeigen alte Staende.');

            return;
        }

        $this->app['events']->listen(['eloquent.saved: *', 'eloquent.deleted: *'], Halter\AenderungMelden::class);
    }

    /**
     * Den eingestellten Speicher bauen — oder laut auf den lokalen zurueckfallen.
     *
     * `store: brain` ohne die Bruecke ist eine Fehlkonfiguration, kein
     * Randfall. Stillschweigend zurueckzufallen hiesse: Jemand haelt die
     * Kontakte fuer zentral, waehrend sie lokal liegen — und pflegt ab da
     * die falsche Kopie. Bei Kontakten waere das schlimmer als bei
     * Postfaechern, weil hier geschrieben wird: Jede Aenderung landete in
     * einer Zeile, die sonst niemand sieht.
     */
    private function store(): ContactStore
    {
        if (config('contacts.store', 'brain') === 'remote') {
            return $this->remoteStore();
        }

        if (config('contacts.store', 'brain') !== 'brain') {
            return new LocalContactStore;
        }

        if (! class_exists(self::$bruecke)) {
            Log::warning(
                'contacts.store steht auf "brain", aber peppermint/ai-brain-bridge ist nicht installiert. '
                .'Die Kontakte werden LOKAL gefuehrt — wer sie fuer zentral haelt, pflegt die falsche Kopie.'
            );

            return new LocalContactStore;
        }

        $bridge = self::$bruecke;

        // Was beim letzten Fehlschlag wirklich passiert ist. Der Aufruf gibt
        // nach aussen weiter `null` zurueck — „nicht durchgekommen" ist ein
        // Zustand und keine Ausnahme, die jeder Aufrufer behandeln soll. Aber
        // der GRUND darf nicht mit verschwinden: Ein Ausfall und eine
        // Abweisung sehen von hier aus gleich aus und verlangen voellig
        // verschiedene Untersuchungen (siehe StoreUnavailable).
        $letzterGrund = null;

        return new BrainContactStore(
            function (string $capability, array $arguments) use ($bridge, &$letzterGrund): ?array {
                // Vier einzelne Werkzeuge statt eines Sammelwerkzeugs mit
                // Unterbefehl. Das ist nicht Geschmack: Im Brain haengen
                // Rechte am Werkzeugnamen — die Werkzeugauswahl je Channel
                // und der Riegel vor loeschenden Aufrufen. Ein Sammelwerkzeug
                // waere entweder ganz frei oder ganz gesperrt, und
                // „Kontakte lesen ja, zusammenfuehren nein" liesse sich gar
                // nicht ausdruecken.
                $tool = config("contacts.brain_tools.{$capability}");

                if ($tool === null) {
                    Log::warning("Kontakte: Fuer \"{$capability}\" ist kein Brain-Werkzeug eingetragen.");

                    $letzterGrund = "Fuer \"{$capability}\" ist kein Brain-Werkzeug eingetragen";

                    return null;
                }

                try {
                    $antwort = $bridge::call((string) $tool, $arguments);
                    $letzterGrund = null;

                    return $antwort;
                } catch (\Throwable $e) {
                    // Ein nicht erreichbares Zentralsystem ist keine Ausnahme,
                    // die der Aufrufer behandeln soll — es ist der Fall, fuer
                    // den es den Spiegel gibt. `null` laesst den Speicher auf
                    // den letzten guten Stand zurueckfallen.
                    Log::warning('Kontakte konnten nicht aus AI Brain gelesen werden: '.$e->getMessage());

                    $letzterGrund = $e->getMessage();

                    return null;
                }
            },
            // Eine Closure mit Referenz, KEINE Pfeilfunktion. Hier stand bis zum
            // 19.11.2026 `fn (): ?string => $letzterGrund` — die faengt die
            // Variable beim Erzeugen als Wert ein, also `null`, und jeder
            // gemessene Grund ging auf dem Weg in die Meldung verloren (F1, #10098).
            function () use (&$letzterGrund): ?string {
                return $letzterGrund;
            },
        );
    }

    /**
     * Der Stamm liegt bei einem anderen Produkt (`store: remote`).
     *
     * ## Kein stiller Rueckfall auf lokal — anders als bei `brain`
     *
     * Fehlt bei `brain` die Bruecke, faellt das Paket laut auf lokal zurueck;
     * das ist alter Bestand und bleibt so. Hier nicht: Wer `remote` einstellt,
     * hat ausdruecklich gesagt, dass dieses Produkt den Stamm NICHT haelt. Eine
     * lokale Tabelle waere dann die zweite Wahrheit, gegen die das Paket gebaut
     * ist. Fehlt etwas, antwortet jeder Zugriff mit einer Absage, die den
     * Grund nennt — so sieht es der Mensch vor der Maske, nicht nur das Log.
     */
    private function remoteStore(): ContactStore
    {
        $halter = trim((string) config('contacts.remote.product', ''));
        $gegenstelle = trim((string) config('contacts.remote.label', '')) ?: ($halter !== '' ? $halter : 'Der Halter des Kundenstamms');

        $vermittlung = match (true) {
            $this->app->bound(KontaktVermittlung::class) => $this->app->make(KontaktVermittlung::class),
            BrueckenVermittlung::verfuegbar() => new BrueckenVermittlung,
            default => null,
        };

        $fehlt = match (true) {
            $halter === '' => 'contacts.remote.product ist nicht gesetzt — es ist nicht eingestellt, welches Produkt den Kundenstamm haelt',
            $vermittlung === null => 'kein Weg zum Halter: peppermint/ai-brain-bridge (mit gateway()) fehlt, und es ist keine KontaktVermittlung gebunden',
            default => null,
        };

        if ($fehlt !== null) {
            Log::warning("Kontakte (store=remote): {$fehlt}.");
        }

        $letzterGrund = null;

        return new RemoteContactStore(
            function (string $vorgang, array $arguments) use ($halter, $vermittlung, $fehlt, &$letzterGrund): ?array {
                if ($fehlt !== null) {
                    $letzterGrund = $fehlt;

                    return null;
                }

                $faehigkeit = config("contacts.remote.capabilities.{$vorgang}");

                if (! is_string($faehigkeit) || $faehigkeit === '') {
                    $letzterGrund = "Fuer \"{$vorgang}\" ist keine Faehigkeit eingetragen (contacts.remote.capabilities)";
                    Log::warning("Kontakte: {$letzterGrund}.");

                    return null;
                }

                try {
                    $antwort = $vermittlung->vorgang($faehigkeit, $arguments, $halter);
                } catch (\Throwable $e) {
                    $letzterGrund = $e->getMessage();
                    Log::warning("Kontakte konnten nicht beim Halter {$halter} abgefragt werden: {$letzterGrund}");

                    return null;
                }

                // Streng: nur ein echtes `true` (Bug #1425, dieselbe Regel wie im
                // GatewayClient der Bruecke). Und eine Erfolgsmeldung OHNE
                // Nutzlast ist keine Antwort — sie als „leer" zu lesen hiesse,
                // einen gefundenen Kontakt als „gibt es nicht" auszugeben.
                if (($antwort['ok'] ?? null) !== true || ! is_array($antwort['data'] ?? null)) {
                    $letzterGrund = trim(implode(': ', array_filter([
                        is_string($antwort['error'] ?? null) ? $antwort['error'] : null,
                        is_string($antwort['message'] ?? null) ? $antwort['message'] : null,
                    ]))) ?: ((($antwort['ok'] ?? null) === true) ? 'Antwort ohne lesbare Nutzlast' : 'Absage ohne Grund');

                    Log::warning("Kontakte: {$faehigkeit} bei {$halter} nicht beantwortet: {$letzterGrund}");

                    return null;
                }

                $letzterGrund = null;

                return $antwort['data'];
            },
            // Eine echte Closure mit Referenz, KEINE Pfeilfunktion: `fn () =>`
            // faengt `$letzterGrund` beim Erzeugen als Wert ein — also `null` —,
            // und jeder gemessene Grund ginge auf dem Weg in die Meldung verloren.
            function () use (&$letzterGrund): ?string {
                return $letzterGrund;
            },
            $gegenstelle,
        );
    }
}
