<?php

declare(strict_types=1);

namespace Osumi\OsumiFramework\Tests\Fixtures\ORM;

use Osumi\OsumiFramework\ORM\OCreatedAt;
use Osumi\OsumiFramework\ORM\OField;
use Osumi\OsumiFramework\ORM\OModel;
use Osumi\OsumiFramework\ORM\OPK;
use Osumi\OsumiFramework\ORM\OUpdatedAt;

final class NarrowIntegerModel extends OModel {
    #[OPK(
        type: OField::SMALLINT
    )]
    public ?int $id = null;

    #[OField(
        type: OField::TINYINT,
        nullable: false,
        default: '-3'
    )]
    public ?int $tiny = null;

    #[OField(
        type: OField::SMALLINT,
        default: '12'
    )]
    public ?int $small = null;

    #[OField(
        type: OField::MEDIUMINT
    )]
    public ?int $medium = null;

    #[OField(type: OField::NUMBER)]
    public ?int $legacy_number = null;

    #[OField(
        type: OField::BOOL,
        nullable: false,
        default: false
    )]
    public ?bool $active = null;

    #[OCreatedAt]
    public ?string $created_at = null;

    #[OUpdatedAt]
    public ?string $updated_at = null;
}
