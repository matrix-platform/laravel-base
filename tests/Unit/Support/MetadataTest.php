<?php //>

namespace Tests\Unit\Support;

use MatrixPlatform\Support\Metadata;
use PHPUnit\Framework\TestCase;

class MetadataTest extends TestCase {

    public function test_the_schedule_needs_both_the_enable_and_the_disable_column(): void {
        $this->assertSame(['enable_time', 'disable_time'], (new Metadata('widget', enable: 'enable_time', disable: 'disable_time'))->schedule());
        $this->assertNull((new Metadata('widget', enable: 'enable_time'))->schedule());
        $this->assertNull((new Metadata('widget', disable: 'disable_time'))->schedule());
        $this->assertNull((new Metadata('widget'))->schedule());
    }

}
