<?php

declare(strict_types=1);

namespace Tests\Support;

use Opis\JsonSchema\Validator;

/**
 * The repository's contracts/ directory, loaded for validation with opis/json-schema.
 */
final class Contracts
{
    public const BASE = 'https://contracts.cloudops.internal/v1/';

    private static ?Validator $validator = null;

    public static function dir(): string
    {
        return dirname(__DIR__, 3).'/contracts';
    }

    public static function validator(): Validator
    {
        if (self::$validator === null) {
            $validator = new Validator;
            $validator->setMaxErrors(5);
            foreach (glob(self::dir().'/schemas/*.schema.json') ?: [] as $file) {
                $validator->resolver()->registerFile(self::BASE.basename($file), $file);
            }
            self::$validator = $validator;
        }

        return self::$validator;
    }

    public static function valid(mixed $data, string $definition): bool
    {
        $object = json_decode((string) json_encode($data));

        return self::validator()->validate($object, $definition)->isValid();
    }

    public static function request(mixed $data): bool
    {
        return self::valid($data, self::BASE.'envelope.schema.json#/$defs/request');
    }

    public static function params(string $operation, mixed $data): bool
    {
        return self::valid($data, self::BASE.'operations.schema.json#/$defs/'.$operation.'.params');
    }

    /**
     * @return list<array{name: string, status: string}>
     */
    public static function operations(): array
    {
        /** @var array{operations: list<array{name: string, status: string}>} $catalogue */
        $catalogue = json_decode((string) file_get_contents(self::dir().'/catalogue.json'), true);

        return $catalogue['operations'];
    }
}
