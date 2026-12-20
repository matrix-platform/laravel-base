<?php //>

namespace Tests\Unit\Support;

use MatrixPlatform\Columns\ColumnType;
use MatrixPlatform\Columns\Declarations\Definition;
use MatrixPlatform\Exceptions\ServiceException;
use MatrixPlatform\Models\User;
use MatrixPlatform\Support\Metadata;
use MatrixPlatform\Support\MetadataRegistry;
use PHPUnit\Framework\TestCase;
use Tests\Stubs\StubDeclaration;
use Tests\Stubs\Widget;

class MetadataRegistryTest extends TestCase {

    public function test_an_undeclared_model_has_no_metadata_or_definitions(): void {
        $registry = new MetadataRegistry();

        $this->assertNull($registry->of(Widget::class));
        $this->assertNull($registry->definitions(Widget::class));
    }

    public function test_an_unknown_class_has_no_metadata(): void {
        $this->assertNull((new MetadataRegistry())->of('App\\Models\\Nonexistent'));
    }

    public function test_an_attribute_on_the_model_is_resolved_without_registration(): void {
        $registry = new MetadataRegistry();
        $definitions = $registry->definitions(User::class);

        $this->assertSame('username', $registry->of(User::class)?->title);
        $this->assertNotNull($definitions);
        $this->assertSame(ColumnType::Boolean, $definitions['disabled']->type);
    }

    public function test_a_registration_overrides_the_attribute(): void {
        $registry = new MetadataRegistry();

        $registry->register(User::class, new StubDeclaration(new Metadata('user', 'label')));

        $this->assertSame('label', $registry->of(User::class)?->title);
    }

    public function test_a_registered_declaration_carries_its_metadata(): void {
        $registry = new MetadataRegistry();

        $registry->register(Widget::class, new StubDeclaration(new Metadata('gizmos', 'label', 'parent')));

        $metadata = $registry->of(Widget::class);

        $this->assertNotNull($metadata);
        $this->assertSame('gizmos', $metadata->alias);
        $this->assertSame('parent', $metadata->parent);
        $this->assertSame('label', $metadata->title);
    }

    public function test_a_registered_declaration_carries_its_definitions(): void {
        $registry = new MetadataRegistry();

        $registry->register(Widget::class, new StubDeclaration(new Metadata('widget'), [
            'ranking' => Definition::integer()
        ]));

        $definitions = $registry->definitions(Widget::class);

        $this->assertNotNull($definitions);
        $this->assertSame(ColumnType::Integer, $definitions['ranking']->type);
    }

    public function test_requiring_returns_the_metadata_and_definitions_of_a_declared_model(): void {
        $registry = new MetadataRegistry();

        $this->assertSame('username', $registry->requireMetadata(User::class)->title);
        $this->assertSame(ColumnType::Boolean, $registry->requireDefinitions(User::class)['disabled']->type);
    }

    public function test_requiring_the_metadata_of_an_undeclared_model_is_refused(): void {
        $this->expectException(ServiceException::class);
        $this->expectExceptionMessage('undeclared-model');

        (new MetadataRegistry())->requireMetadata(Widget::class);
    }

    public function test_requiring_the_definitions_of_an_undeclared_model_is_refused(): void {
        $this->expectException(ServiceException::class);
        $this->expectExceptionMessage('undeclared-model');

        (new MetadataRegistry())->requireDefinitions(Widget::class);
    }

}
