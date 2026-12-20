<?php //>

namespace MatrixPlatform\Http\Controllers\Admin;

use Closure;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\Request;
use MatrixPlatform\Attributes\Action;
use MatrixPlatform\Models\Builders\BaseBuilder;
use MatrixPlatform\Models\PasskeyCredential;
use MatrixPlatform\Models\User;
use MatrixPlatform\Models\UserLogType;
use MatrixPlatform\Services\Admin\Crud\CopyService;
use MatrixPlatform\Services\Admin\Crud\CrudService;
use MatrixPlatform\Services\Admin\Crud\DeleteService;
use MatrixPlatform\Services\Admin\Crud\ExportService;
use MatrixPlatform\Services\Admin\Crud\GetService;
use MatrixPlatform\Services\Admin\Crud\InsertService;
use MatrixPlatform\Services\Admin\Crud\ListService;
use MatrixPlatform\Services\Admin\Crud\Operation;
use MatrixPlatform\Services\Admin\Crud\UpdateService;
use MatrixPlatform\Services\Admin\MfaService;
use MatrixPlatform\Services\Admin\Passkey\PasskeyService;
use MatrixPlatform\Services\Admin\PasswordService;
use MatrixPlatform\Support\AdminLevel;
use MatrixPlatform\Support\PermissionTree;

class UserController extends CrudController {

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

    public function historyVisible(int $id): bool {
        return $id >= $this->minimumManageableId();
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
            $user = User::query()->whereKey($result['id'])->firstOrFail();

            app(PasswordService::class)->revoke($user);
            app(PasskeyService::class)->revokeAll($user);

            $user->writeLog(UserLogType::ChangePassword);
        }

        return $result;
    }

    /**
     * @return array<string, Closure>
     */
    protected function filters(): array {
        return ['group_ids' => function (Builder $query, array $filter): void {
            $ids = BaseBuilder::keys(array_get_value($filter, 'value'));

            if ($ids === null) {
                error('invalid-filter-value');
            }

            if ($ids === []) {
                $query->whereRaw('1 = 0');

                return;
            }

            $column = $query->getModel()->qualifyColumn('group_ids');

            foreach ($ids as $id) {
                $query->orWhereJsonContains($column, $id);
            }
        }];
    }

    protected function onCopy(CopyService $service): CopyService {
        return $this->visible(parent::onCopy($service));
    }

    protected function onDelete(DeleteService $service): DeleteService {
        return $this->visible(parent::onDelete($service))
            ->guard($this->guardNotSelf(...))
            ->cascade(['logs']);
    }

    protected function onExport(ExportService $service): ExportService {
        return $this->visible(parent::onExport($service));
    }

    protected function onGet(GetService $service): GetService {
        return $this->visible(parent::onGet($service));
    }

    protected function onInsert(InsertService $service): InsertService {
        return parent::onInsert($service)
            ->guard(app(PermissionTree::class)->filter())
            ->guard($this->guardGroups(...));
    }

    protected function onList(ListService $service): ListService {
        return $this->visible(parent::onList($service))
            ->scope(fn (Builder $query) => $query->addSelect(['passkeys_count' => PasskeyCredential::query()->selectRaw('count(*)')->whereColumn('user_id', $query->getModel()->getQualifiedKeyName())]))
            ->rowActions([
                'edit',
                'delete',
                new Operation('disable-mfa', fn (User $model): bool => $model->hasMfaEnabled() && !$this->isSelf($model)),
                new Operation('revoke-passkeys', fn (User $model): bool => (int) $model->getAttribute('passkeys_count') > 0 && !$this->isSelf($model))
            ]);
    }

    protected function onUpdate(UpdateService $service): UpdateService {
        return $this->visible(parent::onUpdate($service))
            ->guard(app(PermissionTree::class)->filter())
            ->guard($this->guardGroups(...));
    }

    private function guardGroups(User $model): void {
        $ids = BaseBuilder::keys($model->getAttribute('group_ids'));

        if ($ids === null || !$model->assignGroups($ids)) {
            invalid('group_ids', 'in');
        }
    }

    private function guardNotSelf(Model $model): void {
        if ($this->isSelf($model)) {
            error('permission-denied', 403);
        }
    }

    private function isSelf(Model $model): bool {
        return $model->getKey() === actor()->requireUser()->id;
    }

    private function manageableUser(Request $request): User {
        $minimum = $this->minimumManageableId();
        $query = User::query();

        if ($minimum > User::ROOT) {
            $query->where('id', '>=', $minimum);
        }

        $model = $query->findOrFail($this->identifier($request));

        $this->guardNotSelf($model);

        return $model;
    }

    private function minimumManageableId(): int {
        return AdminLevel::of(actor()->requireUser()->id)->minimumManageableId();
    }

    /**
     * @template TService of CrudService
     * @param TService $service
     * @return TService
     */
    private function visible(CrudService $service): CrudService {
        $minimum = $this->minimumManageableId();

        return $service->when($minimum > User::ROOT, fn (Builder $query) => $query->where($query->getModel()->getQualifiedKeyName(), '>=', $minimum));
    }

}
