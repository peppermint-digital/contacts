<?php

namespace Peppermint\Contacts\Tests\Support;

/**
 * Steht im brain-Pfad an der Stelle der Facade `AiBrain` der Bruecke.
 *
 * `call()` wirft, was `$wurf` sagt, oder liefert `$antwort`. `emit()` schreibt
 * mit, was gemeldet wurde.
 */
final class AttrappenBruecke
{
    public static ?string $wurf = null;

    /** @var array<string, mixed>|null */
    public static ?array $antwort = null;

    /** @var array<int, array{0: string, 1: array<string, mixed>}> */
    public static array $aufrufe = [];

    /** @var array<int, array{0: string, 1: array<string, mixed>, 2: string|null}> */
    public static array $gemeldet = [];

    public static ?string $meldeWurf = null;

    /** @param array<string, mixed> $payload */
    public static function emit(string $type, array $payload, ?string $entityRef = null, ?string $correlationId = null): bool
    {
        if (self::$meldeWurf !== null) {
            throw new \RuntimeException(self::$meldeWurf);
        }

        self::$gemeldet[] = [$type, $payload, $entityRef];

        return true;
    }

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
