<?php //>

namespace Tests\Feature\Support;

use MatrixPlatform\Models\Unit;
use MatrixPlatform\Support\UnitTree;
use Tests\FeatureTestCase;

class UnitTreeTest extends FeatureTestCase {

    private function unit(?int $parentId, string $title): Unit {
        return Unit::forceCreate(['parent_id' => $parentId, 'title__tw' => $title, 'title__en' => $title, 'enable_time' => now()->subMinute()]);
    }

    public function test_the_tree_sees_a_unit_added_later_in_the_same_request(): void {
        $root = $this->unit(null, 'root');

        $this->assertSame([$root->id], app(UnitTree::class)->subtree($root->id));

        $child = $this->unit($root->id, 'child');

        $this->assertSame([$root->id, $child->id], app(UnitTree::class)->subtree($root->id));
        $this->assertContains($child->id, app(UnitTree::class)->active());
    }

    public function test_the_tree_follows_a_move_and_a_delete_in_the_same_request(): void {
        $first = $this->unit(null, 'first');
        $second = $this->unit(null, 'second');
        $child = $this->unit($first->id, 'child');

        $this->assertSame([$first->id, $child->id], app(UnitTree::class)->lineage($child->id));

        $child->forceFill(['parent_id' => $second->id])->save();

        $this->assertSame([$second->id, $child->id], app(UnitTree::class)->lineage($child->id));

        $child->delete();

        $this->assertNull(app(UnitTree::class)->unit($child->id));
    }

}
