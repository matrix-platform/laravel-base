<?php //>

namespace MatrixPlatform\Http\Controllers\Admin;

use Closure;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\Request;
use MatrixPlatform\Attributes\Action;
use MatrixPlatform\Http\Controllers\Admin\Concerns\StagesChildren;
use MatrixPlatform\Models\Builders\BaseBuilder;
use MatrixPlatform\Models\Builders\UserBuilder;
use MatrixPlatform\Models\PasskeyCredential;
use MatrixPlatform\Models\User;
use MatrixPlatform\Models\UserLogType;
use MatrixPlatform\Models\UserUnit;
use MatrixPlatform\Services\Admin\Crud\DeleteService;
use MatrixPlatform\Services\Admin\Crud\ImportService;
use MatrixPlatform\Services\Admin\Crud\InsertService;
use MatrixPlatform\Services\Admin\Crud\ListService;
use MatrixPlatform\Services\Admin\Crud\Operation;
use MatrixPlatform\Services\Admin\Crud\UpdateService;
use MatrixPlatform\Services\Admin\EffectivePermissionService;
use MatrixPlatform\Services\Admin\MfaService;
use MatrixPlatform\Services\Admin\Passkey\PasskeyService;
use MatrixPlatform\Services\Admin\PasswordService;
use MatrixPlatform\Support\AdminLevel;
use MatrixPlatform\Support\PermissionTree;
use MatrixPlatform\Support\UnitDelegation;

class UserController extends CrudController {

    use StagesChildren;

    protected string $model = User::class;

    protected array $readonly = ['confirmed_time'];

    protected array $sorting = [
        'username'
    ];

    /**
     * @return array{id: mixed}
     */
    #[Action('{id}/disable-mfa')]
    public function disableMfa(Request $request): array {
        $model = $this->manageableUser($request);

        app(MfaService::class)->disable($model);

        $model->writeLog(UserLogType::MfaDisabled);

        return ['id' => $model->getKey()];
    }

    public function historyVisible(int|string $id): bool {
        return $id >= $this->minimumManageableId();
    }

    /**
     * @return array<string, mixed>
     */
    #[Action('{id}/permissions')]
    public function permissions(Request $request): array {
        /** @var User $model */
        $model = $this->scopedQuery()->findOrFail($this->identifier($request));

        return app(EffectivePermissionService::class)->describe($model, $request->input('unit_id'));
    }

    /**
     * @return array{id: mixed, revoked: int}
     */
    #[Action('{id}/revoke-passkeys')]
    public function revokePasskeys(Request $request): array {
        $model = $this->manageableUser($request);

        $revoked = app(PasskeyService::class)->revokeAll($model);

        return ['id' => $model->getKey(), 'revoked' => $revoked];
    }

    /**
     * @return array<string, mixed>
     */
    public function update(Request $request): array {
        $result = parent::update($request);

        if ($request->filled('password')) {
            app(PasswordService::class)->reset(User::query()->whereKey($result['id'])->firstOrFail());
        }

        return $result;
    }

    /**
     * @return array<string, Closure>
     */
    protected function filters(): array {
        return ['group_ids' => function (UserBuilder $query, array $filter): void {
            $ids = BaseBuilder::keys(array_get_value($filter, 'value'));

            if ($ids === null) {
                error('invalid-filter-value');
            }

            $query->whereInGroups($ids);
        }];
    }

    protected function onDelete(DeleteService $service): DeleteService {
        return parent::onDelete($service)
            ->guard($this->guardNotSelf(...))
            ->guard($this->guardTakeover(...))
            ->cascade(['logs', 'userUnits']);
    }

    protected function onList(ListService $service): ListService {
        return parent::onList($service)
            ->scope(fn (Builder $query) => $query->addSelect(['passkeys_count' => PasskeyCredential::query()->selectRaw('count(*)')->whereColumn('user_id', $query->getModel()->getQualifiedKeyName())]))
            ->rowActions([
                'edit',
                new Operation('delete', fn (User $model): bool => !$this->isSelf($model)),
                new Operation('disable-mfa', fn (User $model): bool => $model->hasMfaEnabled() && !$this->isSelf($model)),
                new Operation('revoke-passkeys', fn (User $model): bool => (int) $model->getAttribute('passkeys_count') > 0 && !$this->isSelf($model)),
                ...config('matrix.units') === true ? [new Operation('permissions', fn (User $model): bool => AdminLevel::of($model->id) === AdminLevel::Regular)] : []
            ]);
    }

    /**
     * @return array<string, string>
     */
    protected function staged(): array {
        return config('matrix.units') === true ? ['units' => 'user/{user_id}/unit'] : [];
    }

    /**
     * @return list<string|array<string, mixed>>
     */
    protected function updates(): array {
        $columns = parent::updates();

        if (!app(UnitDelegation::class)->restricted()) {
            return $columns;
        }

        return array_map(fn (string|array $column): string|array => in_array($column, ['group_ids', 'permissions'], true) ? "!{$column}" : $column, $columns);
    }

    protected function validateStaged(string $key, Model $parent): void {
        $delegation = app(UnitDelegation::class);

        if ($key === 'units' && $delegation->restricted() && !UserUnit::query()->where('user_id', $parent->getKey())->whereIn('unit_id', $delegation->reach())->exists()) {
            invalid('units', 'required');
        }
    }

    protected function visibility(): ?Closure {
        $minimum = $this->minimumManageableId();
        $delegation = app(UnitDelegation::class);
        $reach = $delegation->restricted() ? $delegation->reach() : null;

        if ($minimum <= User::ROOT && $reach === null) {
            return null;
        }

        return function (Builder $query) use ($minimum, $reach): void {
            $key = $query->getModel()->getQualifiedKeyName();

            $query->where($key, '>=', $minimum);

            if ($reach !== null) {
                $query->where($key, '!=', actor()->requireUser()->id)->whereIn($key, UserUnit::query()->select('user_id')->whereIn('unit_id', $reach));
            }
        };
    }

    protected function writing(InsertService|UpdateService|ImportService $service): InsertService|UpdateService|ImportService {
        return parent::writing($service)
            ->guard(app(PermissionTree::class)->filter())
            ->guard(fn (User $model) => $model->guardGroups())
            ->guard($this->guardAssigned(...))
            ->guard($this->guardAccountChange(...));
    }

    private function guardAccountChange(User $model): void {
        if ($model->exists && $model->isDirty()) {
            $this->guardTakeover($model);
        }
    }

    private function guardAssigned(User $model): void {
        if (!$model->exists && app(UnitDelegation::class)->restricted() && !request()->has('units')) {
            invalid('units', 'required');
        }
    }

    private function guardNotSelf(Model $model): void {
        if ($this->isSelf($model)) {
            error('permission-denied', 403);
        }
    }

    private function guardTakeover(User $model): void {
        $delegation = app(UnitDelegation::class);

        if (!$delegation->restricted()) {
            return;
        }

        if (UserUnit::query()->where('user_id', $model->id)->whereNotIn('unit_id', $delegation->reach())->exists() || !$delegation->covers($model)) {
            error('permission-denied', 403);
        }
    }

    private function isSelf(Model $model): bool {
        return $model->getKey() === actor()->requireUser()->id;
    }

    private function manageableUser(Request $request): User {
        /** @var User $model */
        $model = $this->scopedQuery()->findOrFail($this->identifier($request));

        $this->guardNotSelf($model);
        $this->guardTakeover($model);

        return $model;
    }

    private function minimumManageableId(): int {
        return AdminLevel::of(actor()->requireUser()->id)->minimumManageableId();
    }

}
