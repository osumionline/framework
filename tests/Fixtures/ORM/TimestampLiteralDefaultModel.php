<?php

declare(strict_types=1);

namespace Osumi\OsumiFramework\Tests\Fixtures\ORM;

use Osumi\OsumiFramework\ORM\OCreatedAt;
use Osumi\OsumiFramework\ORM\OField;
use Osumi\OsumiFramework\ORM\OModel;
use Osumi\OsumiFramework\ORM\OPK;
use Osumi\OsumiFramework\ORM\OUpdatedAt;

/**
 * ORM fixture with literal DATETIME defaults.
 */
final class TimestampLiteralDefaultModel extends OModel {
    #[OPK]
    public ?int $id = null;

    #[OField(
        type: OField::DATETIME,
        default: '2026-12-23 10:34:12.1',
        timestamp_precision: 3
    )]
    public ?string $scheduled_at = null;

    #[OField(
        type: OField::DATETIME,
        default: '2026-12-23 10:34:12.000000'
    )]
    public ?string $legacy_at = null;

    #[OCreatedAt]
    public ?string $created_at =
    '2026-12-23 10:34:12.000000';

    #[OUpdatedAt]
    public ?string $updated_at = null;

    /**
     * Apply literal model defaults for testing.
     *
     * @return void
     */
    public function applyDefaultsForTest(): void {
        $this->applyDefaults();
    }
}
