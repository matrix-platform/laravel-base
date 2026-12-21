<?php //>

namespace Tests\Feature\Http\Controllers\Admin;

use Illuminate\Foundation\Application;
use Illuminate\Http\JsonResponse;
use Illuminate\Testing\TestResponse;
use MatrixPlatform\Models\Unit;
use MatrixPlatform\Models\User;
use MatrixPlatform\Support\MenuLocks;
use MatrixPlatform\Support\UnitLocks;
use Tests\Factories\UserFactory;
use Tests\FeatureTestCase;
use Tests\Stubs\TestFrozenMenuFields;
use Tests\Stubs\TestLeafMenuFields;
use Tests\Stubs\TestLockedMenuFields;
use Tests\Stubs\TestLockingMenuTypeResolver;
use Tests\Stubs\TestSocialFields;
use Tests\Stubs\TestSyncedMenuFields;

class UnitLockTest extends FeatureTestCase {

    private string $token;

    /**
     * @param Application $app
     */
    protected function defineEnvironment($app): void {
        parent::defineEnvironment($app);

        $app['config']->set('matrix.units', true);
    }

    protected function setUp(): void {
        parent::setUp();

        $this->useVariants([
            'unit-data' => [
                'driver' => TestLockingMenuTypeResolver::class,
                'frozen' => TestFrozenMenuFields::class,
                'leaf' => TestLeafMenuFields::class,
                'locked' => TestLockedMenuFields::class,
                'social' => TestSocialFields::class,
                'synced' => TestSyncedMenuFields::class
            ]
        ]);

        $this->token = UserFactory::new()->createOne(['id' => User::ROOT])->createToken();
    }

    /**
     * @param array<string, mixed>|null $data
     */
    private function node(?int $parentId, string $title, ?array $data = null): Unit {
        return UnitLocks::release(function () use ($parentId, $title, $data): Unit {
            $unit = new Unit();

            $unit->parent_id = $parentId;
            $unit->title__tw = $title;
            $unit->title__en = $title;
            $unit->data = $data;
            $unit->ranking = 100;

            $unit->save();

            return $unit;
        });
    }

    /**
     * @param array<string, mixed> $input
     * @return TestResponse<JsonResponse>
     */
    private function send(string $uri, array $input = []): TestResponse {
        return $this->withToken($this->token)->postJson($uri, $input);
    }

    public function test_inserting_under_a_leaf_unit_is_refused(): void {
        $store = $this->node(null, 'store', ['kind' => 'leaf']);

        $this->send("admin/unit/{$store->id}/children/insert", [
            'title__tw' => 'child',
            'title__en' => 'child',
            'data__platform' => 'facebook',
            'data__url' => 'https://facebook.com/example',
            'enable_time' => null,
            'disable_time' => null
        ])->assertJson(['success' => false, 'error' => 'unit-depth-exceeded']);

        $this->assertSame(0, Unit::query()->where('parent_id', $store->id)->count());
    }

    public function test_deleting_a_locked_unit_is_refused(): void {
        $company = $this->node(null, 'company', ['kind' => 'locked']);

        $this->send('admin/unit/delete', ['id' => [$company->id]])->assertJson(['success' => false, 'error' => 'unit-locked']);

        $this->assertNotNull(Unit::query()->find($company->id));
    }

    public function test_updating_a_synced_unit_is_refused_and_its_form_is_read_only(): void {
        $store = $this->node(null, 'store', ['kind' => 'synced', 'source' => 7]);

        $this->assertNotContains('update', array_column($this->send("admin/unit/{$store->id}")->json('data.actions'), 'type'));

        $this->send("admin/unit/{$store->id}/update", [
            'title__tw' => 'renamed',
            'title__en' => 'renamed',
            'data__kind' => 'synced',
            'data__source' => 7,
            'enable_time' => null,
            'disable_time' => null
        ])->assertJson(['success' => false, 'error' => 'unit-locked']);

        $this->assertSame('store', $store->refresh()->title__en);
    }

    public function test_the_listing_hides_the_delete_button_and_children_count_of_locked_units(): void {
        $this->node(null, 'region');
        $this->node(null, 'store', ['kind' => 'synced', 'source' => 7]);

        $rows = $this->send('admin/unit')->json('data.rows');

        $this->assertSame(['region', 'store'], array_column($rows, 'title'));
        $this->assertSame([0, null], array_map(fn (array $row): mixed => array_get_value($row, 'children_count'), $rows));
        $this->assertContains('delete', $rows[0]['actions']);
        $this->assertNotContains('delete', $rows[1]['actions']);
    }

    public function test_writes_inside_a_unit_release_bypass_the_locks_but_a_menu_release_does_not(): void {
        $store = $this->node(null, 'store', ['kind' => 'synced', 'source' => 7]);

        $this->refuses('unit-locked', fn () => MenuLocks::release(fn () => $store->delete()));

        UnitLocks::release(fn () => $store->delete());

        $this->assertNull(Unit::query()->find($store->id));
    }

    public function test_a_frozen_unit_is_read_only_and_kept_but_still_takes_subunits(): void {
        $company = $this->node(null, 'company', ['kind' => 'frozen']);

        $this->assertNotContains('update', array_column($this->send("admin/unit/{$company->id}")->json('data.actions'), 'type'));

        $this->send("admin/unit/{$company->id}/update", [
            'title__tw' => 'renamed',
            'title__en' => 'renamed',
            'data__kind' => 'frozen',
            'enable_time' => null,
            'disable_time' => null
        ])->assertJson(['success' => false, 'error' => 'unit-locked']);

        $this->send('admin/unit/delete', ['id' => [$company->id]])->assertJson(['success' => false, 'error' => 'unit-locked']);

        $this->send("admin/unit/{$company->id}/children/insert", [
            'title__tw' => 'region',
            'title__en' => 'region',
            'data__platform' => 'facebook',
            'data__url' => 'https://facebook.com/example',
            'enable_time' => null,
            'disable_time' => null
        ])->assertJsonPath('success', true);

        $this->assertSame('company', $company->refresh()->title__en);
        $this->assertSame(1, Unit::query()->where('parent_id', $company->id)->count());
    }

}
