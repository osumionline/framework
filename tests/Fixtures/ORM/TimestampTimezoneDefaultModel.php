<?php

declare(strict_types=1);

namespace Osumi\OsumiFramework\Tests\Fixtures\ORM;

use Osumi\OsumiFramework\ORM\OModel;
use Osumi\OsumiFramework\ORM\OPK;
use Osumi\OsumiFramework\ORM\OField;
use Osumi\OsumiFramework\ORM\OCreatedAt;
use Osumi\OsumiFramework\ORM\OUpdatedAt;

/**
 * ORM fixture with a default affected by timezone transitions.
 */
final class TimestampTimezoneDefaultModel extends OModel {
    #[OPK]
    public ?int $id = null;

    #[OField(
        type: OField::DATETIME,
        default: '2026-03-29 02:30:00.123',
        timestamp_precision: 3
    )]
    public ?string $scheduled_at = null;

    #[OCreatedAt]
    public ?string $created_at = null;

    #[OUpdatedAt]
    public ?string $updated_at = null;
}
