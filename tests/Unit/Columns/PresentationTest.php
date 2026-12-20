<?php //>

namespace Tests\Unit\Columns;

use MatrixPlatform\Columns\Presentation;
use PHPUnit\Framework\TestCase;

class PresentationTest extends TestCase {

    public function test_only_hidden_and_password_are_concealed(): void {
        $concealed = array_values(array_filter(Presentation::cases(), fn (Presentation $presentation): bool => Presentation::concealed($presentation)));

        $this->assertSame([Presentation::Hidden, Presentation::Password], $concealed);
        $this->assertFalse(Presentation::concealed(null));
        $this->assertFalse(Presentation::concealed('custom'));
    }

    public function test_composite_concealed_and_custom_presentations_are_not_listable(): void {
        $unlisted = array_values(array_filter(Presentation::cases(), fn (Presentation $presentation): bool => !Presentation::listable($presentation)));

        $this->assertSame([Presentation::Composite, Presentation::Hidden, Presentation::Password], $unlisted);
        $this->assertTrue(Presentation::listable(null));
        $this->assertFalse(Presentation::listable('custom'));
    }

}
