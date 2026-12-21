<?php //>

namespace Tests\Feature\Support;

use MatrixPlatform\Models\Group;
use MatrixPlatform\Models\GroupUnit;
use MatrixPlatform\Models\Unit;
use MatrixPlatform\Models\User;
use MatrixPlatform\Models\UserUnit;
use MatrixPlatform\Support\AdminPermission;
use MatrixPlatform\Support\Menus;
use Tests\Factories\GroupFactory;
use Tests\Factories\UserFactory;
use Tests\FeatureTestCase;

class UnitPermissionTest extends FeatureTestCase {

    /**
     * @param list<int> $groupIds
     * @param array<string, array<string, bool>> $permissions
     */
    private function assign(User $user, Unit $unit, array $groupIds, array $permissions = []): void {
        $assignment = new UserUnit();

        $assignment->user_id = $user->id;
        $assignment->unit_id = $unit->id;
        $assignment->group_ids = $groupIds;
        $assignment->permissions = $permissions;

        $assignment->save();
    }

    /**
     * @param array<string, array<string, bool>> $permissions
     */
    private function grant(Group $group, Unit $unit, array $permissions): void {
        $row = new GroupUnit();

        $row->group_id = $group->id;
        $row->unit_id = $unit->id;
        $row->permissions = $permissions;

        $row->save();
    }

    private function permission(User $user, ?Unit $unit): AdminPermission {
        return new AdminPermission($user, app(Menus::class), $unit?->id);
    }

    private function unit(?Unit $parent, string $title): Unit {
        $unit = new Unit();

        $unit->parent_id = $parent?->id;
        $unit->title__tw = $title;
        $unit->title__en = $title;
        $unit->ranking = 100;

        $unit->save();

        return $unit;
    }

    public function test_a_unit_adds_the_groups_assigned_on_its_lineage_and_their_permissions_granted_there(): void {
        $company = $this->unit(null, 'company');
        $north = $this->unit($company, 'north');
        $taipei = $this->unit($north, 'taipei');
        $taichung = $this->unit($company, 'taichung');

        $buyer = GroupFactory::new()->createOne(['permissions' => ['purchase' => ['query' => true]]]);
        $manager = GroupFactory::new()->createOne(['permissions' => ['store' => ['query' => true]]]);

        $this->grant($manager, $north, ['price' => ['update' => true]]);

        $user = UserFactory::new()->createOne(['id' => 2001]);

        $this->assign($user, $company, [$buyer->id]);
        $this->assign($user, $taipei, [$manager->id]);

        $atTaipei = $this->permission($user, $taipei);

        $this->assertTrue($atTaipei->permits('purchase', 'query'));
        $this->assertTrue($atTaipei->permits('store', 'query'));
        $this->assertTrue($atTaipei->permits('price', 'update'));

        $atTaichung = $this->permission($user, $taichung);

        $this->assertTrue($atTaichung->permits('purchase', 'query'));
        $this->assertFalse($atTaichung->permits('store', 'query'));
        $this->assertFalse($atTaichung->permits('price', 'update'));
    }

    public function test_the_groups_and_permissions_outside_any_unit_apply_in_every_unit(): void {
        $company = $this->unit(null, 'company');
        $store = $this->unit($company, 'store');
        $auditor = GroupFactory::new()->createOne(['permissions' => ['audit' => ['query' => true]]]);
        $user = UserFactory::new()->createOne(['id' => 2001, 'group_ids' => [$auditor->id], 'permissions' => ['report' => ['query' => true]]]);

        $this->assign($user, $store, [], ['refund' => ['insert' => true]]);

        $atStore = $this->permission($user, $store);

        $this->assertTrue($atStore->permits('audit', 'query'));
        $this->assertTrue($atStore->permits('report', 'query'));
        $this->assertTrue($atStore->permits('refund', 'insert'));

        $atCompany = $this->permission($user, $company);

        $this->assertTrue($atCompany->permits('audit', 'query'));
        $this->assertTrue($atCompany->permits('report', 'query'));
        $this->assertFalse($atCompany->permits('refund', 'insert'));
    }

    public function test_without_a_unit_only_the_groups_and_permissions_outside_any_unit_count(): void {
        $company = $this->unit(null, 'company');
        $global = GroupFactory::new()->createOne(['permissions' => ['report' => ['query' => true]]]);
        $local = GroupFactory::new()->createOne(['permissions' => ['store' => ['query' => true]]]);
        $user = UserFactory::new()->createOne(['id' => 2001, 'group_ids' => [$global->id]]);

        $this->grant($global, $company, ['price' => ['update' => true]]);
        $this->assign($user, $company, [$local->id], ['refund' => ['insert' => true]]);

        $permission = $this->permission($user, null);

        $this->assertTrue($permission->permits('report', 'query'));
        $this->assertFalse($permission->permits('store', 'query'));
        $this->assertFalse($permission->permits('price', 'update'));
        $this->assertFalse($permission->permits('refund', 'insert'));
    }

}
