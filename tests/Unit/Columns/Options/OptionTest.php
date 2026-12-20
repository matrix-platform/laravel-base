<?php //>

namespace Tests\Unit\Columns\Options;

use MatrixPlatform\Columns\Options\Option;
use PHPUnit\Framework\TestCase;

class OptionTest extends TestCase {

    public function test_flatten_lists_the_selectable_options_depth_first(): void {
        $tree = [
            new Option([
                new Option([], 2, 0, 'Child'),
                new Option([new Option([], 4, 0, 'Grandchild')], 3, 1, 'Group', selectable: false)
            ], 1, 0, 'Parent'),
            new Option([], 5, 1, 'Sibling')
        ];

        $this->assertSame([1, 2, 4, 5], array_map(fn (Option $option): int|string => $option->id, Option::flatten($tree)));
    }

    public function test_flatten_of_no_options_is_empty(): void {
        $this->assertSame([], Option::flatten([]));
    }

}
