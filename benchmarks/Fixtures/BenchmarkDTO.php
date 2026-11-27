<?php

declare(strict_types=1);

namespace Osumi\OsumiFramework\Benchmarks\Fixtures;

use Osumi\OsumiFramework\DTO\ODTO;
use Osumi\OsumiFramework\DTO\ODTOField;

/**
 * Fixed DTO fixture for comparing request metadata processing costs.
 */
final class BenchmarkDTO extends ODTO {
    #[ODTOField(required: true)]
    public ?int $id = null;

    #[ODTOField(required: true)]
    public ?string $name = null;

    #[ODTOField]
    public ?bool $active = null;

    #[ODTOField]
    public ?float $price = null;

    #[ODTOField(requiredIf: 'active')]
    public ?string $note = null;

    #[ODTOField(header: 'X-Request-ID')]
    public ?string $request_id = null;
}
