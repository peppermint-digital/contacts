<?php

namespace Peppermint\Contacts\Console;

use Illuminate\Console\Command;
use Peppermint\Contacts\Uebernahme\Bericht;
use Peppermint\Contacts\Uebernahme\Uebernahme;
use Peppermint\Contacts\Uebernahme\UebernahmeAbgebrochen;

/**
 * Einen Kontaktbestand von einer anderen Datenbank uebernehmen.
 *
 *     php artisan contacts:uebernehmen --von=brain              # Probelauf
 *     php artisan contacts:uebernehmen --von=brain --ausfuehren # echt
 *
 * Ohne `--ausfuehren` ist es IMMER ein Probelauf. Die Vorgabe ist die
 * harmlose Richtung: Wer den Schalter vergisst, hat nichts kaputt gemacht.
 */
class UebernehmenCommand extends Command
{
    protected $signature = 'contacts:uebernehmen
        {--von= : Name der Datenbankverbindung, aus der uebernommen wird (aus config/database.php)}
        {--ausfuehren : Wirklich schreiben. Ohne diesen Schalter: Probelauf, der alles zuruecknimmt}
        {--dry-run : Ausdruecklich nur ein Probelauf (das ist ohnehin die Vorgabe)}';

    protected $description = 'Kontakte (alle sechs Kerntabellen) verlustfrei aus einer anderen Datenbank in den lokalen Speicher uebernehmen';

    public function handle(): int
    {
        $von = (string) $this->option('von');

        if ($von === '') {
            $this->error('Bitte die Quellverbindung angeben: --von=<verbindung>');

            return self::FAILURE;
        }

        if ($this->option('ausfuehren') && $this->option('dry-run')) {
            $this->error('--ausfuehren und --dry-run widersprechen sich. Bitte eines davon.');

            return self::FAILURE;
        }

        $schreiben = (bool) $this->option('ausfuehren');

        try {
            $bericht = (new Uebernahme($von))->ausfuehren($schreiben);
        } catch (UebernahmeAbgebrochen $e) {
            $this->error($e->getMessage());

            return self::FAILURE;
        } catch (\InvalidArgumentException $e) {
            // Eine unbekannte Verbindung meldet Laravel so.
            $this->error($e->getMessage());

            return self::FAILURE;
        }

        $this->ausgeben($bericht);

        return self::SUCCESS;
    }

    private function ausgeben(Bericht $bericht): void
    {
        $this->line(match ($bericht->ergebnis) {
            Bericht::PROBE => '<comment>PROBELAUF</comment> — nichts geschrieben.',
            Bericht::UEBERNOMMEN => '<info>UEBERNOMMEN</info> — und gegengeprueft.',
            Bericht::BEREITS => '<info>BEREITS UEBERNOMMEN</info> — das Ziel traegt genau diesen Bestand, nichts geschrieben.',
        });

        $this->table(
            ['Tabelle', 'Quelle', 'Ziel vorher', 'Ziel nachher', 'Pruefsumme'],
            collect($bericht->quelle->zeilen)->map(fn (int $n, string $t): array => [
                $t,
                $n,
                $bericht->zielVorher->zeilen[$t] ?? '—',
                $bericht->zielNachher->zeilen[$t] ?? '—',
                ($bericht->zielNachher->pruefsummen[$t] ?? null) === $bericht->quelle->pruefsummen[$t] ? 'gleich' : 'ABWEICHEND',
            ])->values()->all(),
        );

        foreach ($bericht->quelle->arten as $art => $n) {
            $this->line("  Art {$art}: Quelle {$n}, Ziel ".($bericht->zielNachher->arten[$art] ?? 0));
        }

        $this->line('  Pruefsumme id|uid|version: '.substr($bericht->quelle->kennungen, 0, 16)
            .($bericht->quelle->kennungen === $bericht->zielNachher->kennungen ? ' (gleich)' : ' (ABWEICHEND)'));

        foreach ($bericht->protokoll as $zeile) {
            $this->line('  '.$zeile);
        }
    }
}
