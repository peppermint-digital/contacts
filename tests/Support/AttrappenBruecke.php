<?php

namespace Peppermint\Contacts\Tests\Support;

/**
 * Steht im brain-Pfad an der Stelle der Facade `AiBrain` der Bruecke.
 *
 * `call()` wirft, was `$wurf` sagt, oder liefert `$antwort`.
 */
final class AttrappenBruecke
{
    public static ?string $wurf = null;

    /** @var array<string, mixed>|null */
    public static ?array $antwort = null;

    /** @var array<int, array{0: string, 1: array<string, mixed>}> */
    public static array $aufrufe = [];

    /** @param array<string, mixed> $arguments */
    public static function call(string $tool, array $arguments = []): array
    {
        self::$aufrufe[] = [$tool, $arguments];

        if (self::$wurf !== null) {
            throw new \RuntimeException(self::$wurf);
        }

        return self::$antwort ?? [];
    }
}
