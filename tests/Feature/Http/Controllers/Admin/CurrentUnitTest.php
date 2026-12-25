<?php //>

namespace Tests\Feature\Http\Controllers\Admin;

use Illuminate\Foundation\Application;
use Illuminate\Http\JsonResponse;
use Illuminate\Testing\TestResponse;
use MatrixPlatform\Models\Group;
use MatrixPlatform\Models\GroupUnit;
use MatrixPlatform\Models\ManipulationLog;
use MatrixPlatform\Models\Unit;
use MatrixPlatform\Models\User;
use MatrixPlatform\Models\UserUnit;
use MatrixPlatform\Support\CurrentUnit;
use RuntimeException;
use Tests\Factories\GroupFactory;
use Tests\Factories\UserFactory;
use Tests\FeatureTestCase;

class CurrentUnitTest extends FeatureTestCase {

    private Unit $company;

    private Unit $north;

    private Unit $taichung;

    private Unit $taipei;

    /**
     * @param Application $app
     */
    protected function defineEnvironment($app): void {
        parent::defineEnvironment($app);

        $app['config']->set('matrix.units', true);
    }

    protected function setUp(): void {
        parent::setUp();

        $this->company = $this->unit(null, 'company', 100);
        $this->north = $this->unit($this->company, 'north', 100);
        $this->taipei = $this->unit($this->north, 'taipei', 100);
        $this->taichung = $this->unit($this->company, 'taichung', 200);
    }

    private function assign(User $user, Unit $unit, ?Group $group = null): void {
        UserUnit::forceCreate(['user_id' => $user->id, 'unit_id' => $unit->id, 'group_ids' => $group === null ? [] : [$group->id]]);
    }

    /**
     * @return TestResponse<JsonResponse>
     */
    private function send(User $user, string $uri, ?Unit $unit = null): TestResponse {
        $headers = $unit === null ? [] : ['Matrix-Unit' => (string) $unit->id];

        return $this->withToken($user->createToken())->postJson($uri, [], $headers);
    }

    private function unit(?Unit $parent, string $title, int $ranking, bool $active = true): Unit {
        return Unit::forceCreate([
            'parent_id' => $parent?->id,
            'title__tw' => $title,
            'title__en' => $title,
            'ranking' => $ranking,
            'enable_time' => $active ? now()->subDay() : null
        ]);
    }

    private function viewer(): Group {
        return GroupFactory::new()->createOne(['permissions' => []]);
    }

    public function test_a_user_can_select_the_units_assigned_to_them_and_everything_below_in_tree_order(): void {
        $user = UserFactory::new()->createOne(['id' => 2001]);

        $this->unit($this->north, 'closed', 300, false);
        $this->assign($user, $this->north);

        $units = $this->send($user, 'admin/auth/units')->json('data');

        $this->assertSame([[$this->north->id, $this->company->id, 'north'], [$this->taipei->id, $this->north->id, 'taipei']], array_map(fn (array $unit): array => [$unit['id'], $unit['parent_id'], $unit['title']], $units));
    }

    public function test_an_admin_can_select_every_active_unit(): void {
        $admin = UserFactory::new()->createOne(['id' => 2]);

        $ids = array_column($this->send($admin, 'admin/auth/units')->json('data'), 'id');

        $this->assertSame([$this->company->id, $this->north->id, $this->taipei->id, $this->taichung->id], $ids);
    }

    public function test_the_header_selects_the_unit_whose_permissions_apply(): void {
        $user = UserFactory::new()->createOne(['id' => 2001]);
        $group = $this->viewer();

        GroupUnit::forceCreate(['group_id' => $group->id, 'unit_id' => $this->taipei->id, 'permissions' => ['unit' => ['query' => true]]]);

        $this->assign($user, $this->company, $group);

        $this->send($user, 'admin/unit', $this->taipei)->assertJsonPath('success', true);
        $this->send($user, 'admin/unit', $this->taichung)->assertJsonPath('error', 'permission-denied');
        $this->send($user, 'admin/auth/profile', $this->taipei)->assertJsonPath('data.unit', $this->taipei->id);
    }

    public function test_a_unit_outside_the_users_reach_is_denied(): void {
        $user = UserFactory::new()->createOne(['id' => 2001]);

        $this->assign($user, $this->north);

        $this->send($user, 'admin/auth/profile', $this->taichung)->assertJsonPath('error', 'unit-denied');
        $this->send($user, 'admin/unit', $this->taichung)->assertJsonPath('error', 'unit-denied');
    }

    public function test_a_user_with_several_units_must_pick_one_before_using_a_menu(): void {
        $user = UserFactory::new()->createOne(['id' => 2001]);

        $this->assign($user, $this->north);

        $this->send($user, 'admin/unit')->assertJsonPath('error', 'unit-required');

        $profile = $this->send($user, 'admin/auth/profile')->json('data');

        $this->assertTrue($profile['unit_required']);
        $this->assertNull($profile['unit']);
        $this->assertSame([], $profile['nodes']);
    }

    public function test_a_user_with_a_single_unit_uses_it_without_the_header(): void {
        $user = UserFactory::new()->createOne(['id' => 2001]);

        $this->assign($user, $this->taichung);

        $profile = $this->send($user, 'admin/auth/profile')->json('data');

        $this->assertFalse($profile['unit_required']);
        $this->assertSame($this->taichung->id, $profile['unit']);
    }

    public function test_a_user_without_units_keeps_only_the_permissions_outside_any_unit(): void {
        $group = GroupFactory::new()->createOne(['permissions' => ['unit' => ['query' => true]]]);
        $user = UserFactory::new()->createOne(['id' => 2001, 'group_ids' => [$group->id]]);

        $this->assertSame([], $this->send($user, 'admin/auth/units')->json('data'));
        $this->send($user, 'admin/unit')->assertJsonPath('success', true);
        $this->send($user, 'admin/auth/profile')->assertJsonPath('data.unit', null);
    }

    public function test_the_host_can_set_the_unit_of_work_without_a_back_office_user(): void {
        request()->headers->set('Matrix-Unit', (string) $this->taichung->id);

        $current = app(CurrentUnit::class);

        $inside = $current->within($this->taipei->id, function () use ($current): array {
            $outer = [$current->id(), $current->known(), $current->required()];
            $inner = $current->within($this->north->id, fn (): ?int => $current->id());

            $this->unit(null, 'made within', 900);

            return [...$outer, $inner, $current->id()];
        });

        $this->assertSame([$this->taipei->id, $this->taipei->id, false, $this->north->id, $this->taipei->id], $inside);
        $this->assertNull($current->known());
        $this->assertSame($this->taipei->id, ManipulationLog::query()->orderByDesc('id')->firstOrFail()->unit_id);
    }

    public function test_the_previous_unit_returns_when_the_work_fails(): void {
        $current = app(CurrentUnit::class);
        $work = function (): void {
            throw new RuntimeException('failed');
        };

        $this->assertThrows(fn () => $current->within($this->taipei->id, $work), RuntimeException::class);
        $this->assertNull($current->known());
    }

}
