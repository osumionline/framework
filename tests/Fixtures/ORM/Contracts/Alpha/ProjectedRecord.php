<?php

declare(strict_types=1);

namespace Osumi\OsumiFramework\Tests\Fixtures\ORM\Contracts\Alpha;

use Osumi\OsumiFramework\ORM\OCreatedAt;
use Osumi\OsumiFramework\ORM\OModel;
use Osumi\OsumiFramework\ORM\OPK;
use Osumi\OsumiFramework\ORM\OUpdatedAt;

/**
 * ORM contract fixture representing a subset of a physical table.
 */
final class ProjectedRecord extends OModel {
    #[OPK]
    public ?int $id = null;

    #[OCreatedAt]
    public ?string $created_at = null;

    #[OUpdatedAt]
    public ?string $updated_at = null;

    /**
     * Resolve the physical table shared with the complete record model.
     *
     * @return string Physical table name.
     */
    protected static function getTableName(): string {
        return 'orm_contract_records';
    }
}
