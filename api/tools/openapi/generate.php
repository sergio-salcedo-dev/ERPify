<?php

declare(strict_types=1);

/*
 * Writes the OpenAPI document of the API on stdout, from a `debug:router --format=json` dump on stdin.
 * Invoked by `dump.sh` beside it, which is where the reasons live.
 */

use Erpify\Tests\Support\OpenApi\ContractDerivationFailed;
use Erpify\Tests\Support\OpenApi\OpenApiGenerator;
use Erpify\Tests\Support\OpenApi\RouterDump;
use Erpify\Tests\Support\OpenApi\UntypedOperations;

require dirname(__DIR__, 2) . '/vendor/autoload.php';

try {
    $document = (new OpenApiGenerator())->generate(
        RouterDump::actions((string) stream_get_contents(\STDIN)),
        UntypedOperations::fromFile(dirname(__DIR__, 2) . '/.openapi-untyped-operations'),
    );
} catch (ContractDerivationFailed $contractDerivationFailed) {
    fwrite(\STDERR, $contractDerivationFailed->getMessage() . "\n");

    exit(1);
}

$flags = \JSON_PRETTY_PRINT | \JSON_UNESCAPED_SLASHES | \JSON_UNESCAPED_UNICODE | \JSON_THROW_ON_ERROR;

echo json_encode($document, $flags), "\n";
