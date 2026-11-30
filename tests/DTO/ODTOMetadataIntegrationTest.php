<?php

declare(strict_types=1);

namespace Osumi\OsumiFramework\Tests\DTO;

use Osumi\OsumiFramework\Core\OMiddleware;
use Osumi\OsumiFramework\DTO\ODTO;
use Osumi\OsumiFramework\DTO\ODTOField;
use Osumi\OsumiFramework\Web\ORequest;
use PHPUnit\Framework\TestCase;

final class MetadataIntegrationTypedDTO extends ODTO {
    public string $ignored = 'unchanged';

    #[ODTOField(required: true)]
    public ?int $id = null;

    #[ODTOField]
    public ?float $price = null;

    #[ODTOField]
    public ?bool $active = null;

    #[ODTOField]
    public ?string $title = null;

    #[ODTOField]
    public ?array $tags = null;
}

final class MetadataIntegrationConditionalDTO extends ODTO {
    #[ODTOField(required: true)]
    public ?string $name = null;

    #[ODTOField]
    public ?bool $trigger = null;

    #[ODTOField(requiredIf: 'trigger')]
    public ?string $dependent = null;
}

final class MetadataIntegrationCombinedRequiredDTO extends ODTO {
    #[ODTOField]
    public ?int $id = null;

    #[ODTOField(required: true, requiredIf: 'id')]
    public ?string $value = null;
}

class MetadataIntegrationParentDTO extends ODTO {
    #[ODTOField]
    public ?string $parentField = null;
}

final class MetadataIntegrationChildDTO extends MetadataIntegrationParentDTO {
    #[ODTOField(requiredIf: 'parentField')]
    public ?string $childField = null;
}

final class MetadataIntegrationSourcesDTO extends ODTO {
    #[ODTOField(required: true, header: 'X-Session')]
    public ?string $session = null;

    #[ODTOField(required: true, middleware: 'MetadataAuth', middlewareProperty: 'userId')]
    public ?int $userId = null;
}

final class MetadataAuthMiddleware {
    /**
     * Publish an integer identifier as a string for normalization.
     *
     * @param string $phase Middleware execution phase.
     * @param array<string, mixed> $data Middleware input.
     *
     * @return array{context: array{userId: string}} Published context.
     */
    public static function handle(string $phase, array $data): array {
        return ['context' => ['userId' => '42']];
    }
}

final class ODTOMetadataIntegrationTest extends TestCase {
    /**
     * Reset middleware state before testing DTO sources.
     *
     * @return void
     */
    protected function setUp(): void {
        parent::setUp();
        OMiddleware::setGlobal([]);
        OMiddleware::reset();
    }

    /**
     * Leave middleware state unmodified for subsequent tests.
     *
     * @return void
     */
    protected function tearDown(): void {
        OMiddleware::setGlobal([]);
        OMiddleware::reset();
        parent::tearDown();
    }

    /**
     * Construct a request without depending on HTTP globals.
     *
     * @param array<string, mixed> $params Request parameters.
     * @param array<string, string> $headers Request headers.
     *
     * @return ORequest Request fixture.
     */
    private static function request(array $params = [], array $headers = []): ORequest {
        return new ORequest([
            'method' => 'POST',
            'headers' => $headers,
            'params' => $params
        ]);
    }

    /**
     * Hydrate all supported request field types without changing unannotated fields.
     *
     * @return void
     */
    public function testHydratesScalarAndArrayFields(): void {
        $dto = new MetadataIntegrationTypedDTO(self::request([
            'id' => '42',
            'price' => '12.75',
            'active' => 'false',
            'title' => 'Sample',
            'tags' => ['one', 'two'],
            'ignored' => 'should not overwrite'
        ]));

        self::assertTrue($dto->isValid());
        self::assertSame(42, $dto->id);
        self::assertSame(12.75, $dto->price);
        self::assertFalse($dto->active);
        self::assertSame('Sample', $dto->title);
        self::assertSame(['one', 'two'], $dto->tags);
        self::assertSame('unchanged', $dto->ignored);
    }

    /**
     * Preserve the order of required and requiredIf errors after all fields load.
     *
     * @return void
     */
    public function testConditionalValidationRunsAfterValueLoading(): void {
        $dto = new MetadataIntegrationConditionalDTO(self::request(['trigger' => false]));

        self::assertFalse($dto->isValid());
        self::assertSame([
            "The property 'name' is required.",
            "The property 'dependent' is required when 'trigger' has a value."
        ], $dto->getValidationErrors());
    }

    /**
     * Prefer the required error when both required conditions apply.
     *
     * @return void
     */
    public function testRequiredTakesPrecedenceOverRequiredIf(): void {
        $dto = new MetadataIntegrationCombinedRequiredDTO(self::request(['id' => '25']));

        self::assertSame(
            ["The property 'value' is required."],
            $dto->getValidationErrors()
        );
    }

    /**
     * Resolve inherited fields and conditional references across the hierarchy.
     *
     * @return void
     */
    public function testInheritedFieldCanActivateChildValidation(): void {
        $dto = new MetadataIntegrationChildDTO(self::request(['parentField' => 'present']));

        self::assertSame('present', $dto->parentField);
        self::assertSame(
            ["The property 'childField' is required when 'parentField' has a value."],
            $dto->getValidationErrors()
        );
    }

    /**
     * Ensure missing explicit sources do not fall back to request parameters.
     *
     * @return void
     */
    public function testMissingExplicitSourcesNeverFallBackToClientInput(): void {
        $dto = new MetadataIntegrationSourcesDTO(self::request([
            'session' => 'client-token',
            'userId' => '999'
        ]));

        self::assertNull($dto->session);
        self::assertNull($dto->userId);
        self::assertSame([
            "The property 'session' is required.",
            "The property 'userId' is required."
        ], $dto->getValidationErrors());
    }

    /**
     * Read HTTP headers and middleware context from the current request.
     *
     * @return void
     */
    public function testExplicitSourcesAreNormalizedWithoutRetainingPreviousValues(): void {
        OMiddleware::setRoute(['before' => [MetadataAuthMiddleware::class]]);
        OMiddleware::runPhase(OMiddleware::PHASE_BEFORE, []);

        $first = new MetadataIntegrationSourcesDTO(self::request(
            ['session' => 'ignored', 'userId' => '999'],
            ['x-session' => 'server-token']
        ));

        self::assertTrue($first->isValid());
        self::assertSame('server-token', $first->session);
        self::assertSame(42, $first->userId);

        OMiddleware::reset();
        $second = new MetadataIntegrationSourcesDTO(self::request());
        self::assertFalse($second->isValid());
        self::assertNull($second->session);
        self::assertNull($second->userId);
    }
}
