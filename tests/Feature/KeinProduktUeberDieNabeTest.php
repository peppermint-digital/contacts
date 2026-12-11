<?php

/*
 * Andere PRODUKTE werden nicht mehr ueber AI Brain abgefragt (pm #11321).
 *
 * Bastian, 10.12.2026: „die tools sollen doch aber untereinander jetzt wieder
 * direkt kommunizieren". Was mit der Nabe selbst spricht (`AiBrain::call()`),
 * bleibt — gesperrt sind nur die drei Gateway-Aufrufe der Bruecke. Gelesen wird
 * der ganze Quelltext, auch Kommentare: Ein Verweis auf einen Weg, den es nicht
 * mehr gibt, schickt den naechsten Leser genau dorthin.
 */
it('ruft die Gateway-API der Bruecke nirgends auf', function (): void {
    $gelesen = 0;
    $treffer = [];

    foreach (['src', 'config', 'resources'] as $ordner) {
        $wurzel = dirname(__DIR__, 2).'/'.$ordner;

        if (! is_dir($wurzel)) {
            continue;
        }

        foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($wurzel, FilesystemIterator::SKIP_DOTS)) as $datei) {
            $gelesen++;

            if (preg_match('/\b(gateway|providers|anbieterMitGrund)\(/', (string) file_get_contents($datei->getPathname()))) {
                $treffer[] = substr($datei->getPathname(), strlen(dirname(__DIR__, 2)) + 1);
            }
        }
    }

    // Die Untergrenze: Ein Waechter, der nichts liest, ist immer gruen.
    expect($gelesen)->toBeGreaterThan(10)
        ->and($treffer)->toBe([]);
});
