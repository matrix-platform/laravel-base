<?php //>

namespace Tests\Feature\Http\Controllers\Admin;

use Illuminate\Foundation\Application;
use Illuminate\Http\JsonResponse;
use Illuminate\Testing\TestResponse;
use MatrixPlatform\Models\GroupUnit;
use MatrixPlatform\Models\Unit;
use MatrixPlatform\Models\User;
use MatrixPlatform\Models\UserUnit;
use Tests\Factories\GroupFactory;
use Tests\Factories\UserFactory;
use Tests\FeatureTestCase;

class UnitControllerTest extends FeatureTestCase {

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

        $this->token = UserFactory::new()->createOne(['id' => User::ROOT])->createToken();
    }

    private function node(?int $parentId, string $title, int $ranking): Unit {
        $unit = new Unit();

        $unit->parent_id = $parentId;
        $unit->title__tw = $title;
        $unit->title__en = $title;
        $unit->ranking = $ranking;

        $unit->save();

        return $unit;
    }

    /**
     * @param array<string, mixed> $input
     * @return TestResponse<JsonResponse>
     */
    private function send(string $uri, array $input = []): TestResponse {
        return $this->withToken($this->token)->postJson($uri, $input);
    }

    public function test_the_unit_list_shows_the_root_units_and_counts_their_children(): void {
        $company = $this->node(null, 'company', 100);

        $this->node($company->id, 'store', 100);
        $this->node(null, 'other-company', 200);

        $rows = $this->send('admin/unit')->json('data.rows');

        $this->assertSame(['company', 'other-company'], array_column($rows, 'title'));
        $this->assertSame([1, 0], array_column($rows, 'children_count'));
    }

    public function test_the_children_route_drills_into_the_subunits_at_any_depth(): void {
        $company = $this->node(null, 'company', 100);
        $region = $this->node($company->id, 'region', 100);

        $this->node($region->id, 'store', 100);

        $this->assertSame(['region'], array_column($this->send("admin/unit/{$company->id}/children")->json('data.rows'), 'title'));
        $this->assertSame(['store'], array_column($this->send("admin/unit/{$region->id}/children")->json('data.rows'), 'title'));
    }

    public function test_inserting_on_the_children_route_attaches_the_unit_to_that_parent(): void {
        $company = $this->node(null, 'company', 100);

        $this->send("admin/unit/{$company->id}/children/insert", [
            'title__tw' => '台北店',
            'title__en' => 'Taipei',
            'enable_time' => null,
            'disable_time' => null
        ])->assertJsonPath('success', true);

        $this->assertSame($company->id, Unit::query()->where('title__en', 'Taipei')->sole()->parent_id);
    }

    public function test_a_unit_with_subunits_cannot_be_deleted(): void {
        $company = $this->node(null, 'company', 100);

        $this->node($company->id, 'store', 100);

        $this->send('admin/unit/delete', ['id' => $company->id])->assertJsonPath('error', 'data-in-use');

        $this->assertNotNull(Unit::query()->find($company->id));
    }

    public function test_deleting_a_unit_removes_the_group_permissions_granted_there(): void {
        $store = $this->node(null, 'store', 100);

        GroupUnit::forceCreate(['group_id' => GroupFactory::new()->createOne()->id, 'unit_id' => $store->id]);

        $this->send('admin/unit/delete', ['id' => $store->id])->assertJsonPath('success', true);

        $this->assertNull(Unit::query()->find($store->id));
        $this->assertFalse(GroupUnit::query()->where('unit_id', $store->id)->exists());
    }

    public function test_a_unit_with_assigned_accounts_cannot_be_deleted(): void {
        $store = $this->node(null, 'store', 100);

        UserUnit::forceCreate(['user_id' => UserFactory::new()->createOne(['id' => 2001])->id, 'unit_id' => $store->id]);

        $this->send('admin/unit/delete', ['id' => $store->id])->assertJsonPath('error', 'data-in-use');

        $this->assertNotNull(Unit::query()->find($store->id));
    }

    public function test_the_unit_menu_sits_under_authority(): void {
        $nodes = $this->send('admin/auth/profile')->json('data.nodes');

        $this->assertSame('authority', $nodes['unit']['parent']);
    }

}
