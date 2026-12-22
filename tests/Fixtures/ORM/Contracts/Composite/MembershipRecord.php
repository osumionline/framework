<?php

declare(strict_types=1);

namespace Osumi\OsumiFramework\Tests\Fixtures\ORM\Contracts\Composite;

use Osumi\OsumiFramework\ORM\OCreatedAt;
use Osumi\OsumiFramework\ORM\OField;
use Osumi\OsumiFramework\ORM\OModel;
use Osumi\OsumiFramework\ORM\OPK;
use Osumi\OsumiFramework\ORM\OUpdatedAt;

/**
 * Contract fixture with a composite primary key and explicit plural table.
 */
final class MembershipRecord extends OModel {
    #[OPK(type: OField::NUMBER, incr: true)]
    public ?int $tenant_id = null;

    #[OPK(type: OField::TEXT, incr: false, max: 40)]
    public ?string $code = null;

    #[OField(type: OField::TEXT, nullable: false, max: 64)]
    public ?string $label = null;

    #[OCreatedAt]
    public ?string $created_at = null;

    #[OUpdatedAt]
    public ?string $updated_at = null;

    /**
     * Resolve the effective plural table name.
     *
     * @return string Physical table name.
     */
    protected static function getTableName(): string {
        return 'orm_contract_memberships';
    }
}
