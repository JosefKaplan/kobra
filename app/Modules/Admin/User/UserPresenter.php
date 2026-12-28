<?php declare(strict_types=1);

namespace App\Modules\Admin\User;

use App\Core\Security\Authenticator;
use App\Entity\User;
use App\Models\UserManager;
use App\Modules\Admin\BasePresenter;
use Contributte\Datagrid\Column\Action\Confirmation\StringConfirmation;
use Contributte\Datagrid\Datagrid;
use App\Helpers\FormHelper;
use App\Modules\Front\FormFactory\FormFactory;
use Contributte\Datagrid\Exception\DatagridException;
use Nette\Application\UI\Form;
use Nette\Http\IResponse;
use Nette\Utils\Html;

class UserPresenter extends BasePresenter
{
	#[\Nette\DI\Attributes\Inject]
	public UserManager $userManager;

	#[\Nette\DI\Attributes\Inject]
	public FormFactory $formFactory;

	#[\Nette\DI\Attributes\Inject]
	public Authenticator $authenticator;

	/** Set by actionApprove(): the registration request being decided. */
	private ?User $candidate = null;

	/** The users list is for admins; a plain user gets their own profile. */
	public function actionDefault(): void
	{
		if (!$this->getUser()->isInRole('admin')) {
			$this->redirect('edit', $this->getUser()->getId());
		}
	}

	public function renderDefault(): void
	{
		$this->template->pendingUsers = $this->userManager->findPending();
	}

    /**
     * @throws DatagridException
     */
    public function createComponentUsersGrid(string $name): Datagrid
	{
		// a grid signal (sorting, paging) also works from the edit page, where a plain user may be: it would list everyone
		if (!$this->getUser()->isInRole('admin')) {
			$this->error(FormHelper::ERR_ACCESS_DENIED, IResponse::S403_Forbidden);
		}

		$grid = new Datagrid($this, $name);

		$grid->setPrimaryKey('id');
		$grid->setDataSource($this->userManager->findAll());

		$grid->addColumnNumber('id', 'ID')
			->setSortable();

		$grid->addColumnText('username', FormHelper::LABEL_USERNAME)
			->setSortable()
			->setFilterText();

		$grid->addColumnText('firstName', FormHelper::LABEL_FIRST_NAME)
			->setSortable()
			->setFilterText();

		$grid->addColumnText('lastName', FormHelper::LABEL_LAST_NAME)
			->setSortable()
			->setFilterText();

		$grid->addColumnText('email', FormHelper::LABEL_EMAIL)
			->setSortable()
			->setFilterText();

		$grid->addColumnText('phone', FormHelper::LABEL_PHONE);

		$grid->addColumnText('role', 'Role')
			->setRenderer(fn (User $item): string => User::ROLES[$item->getRole()] ?? $item->getRole())
			->setSortable()
			->setFilterSelect(['' => 'Vše'] + User::ROLES);

		$grid->addColumnText('isActive', 'Stav')
			->setRenderer(fn (User $item): Html => match (true) {
				$this->userManager->isRootAdmin($item) => Html::el('span')->class('badge bg-primary')->setText('Hlavní admin'),
				!$item->isApproved() => Html::el('span')->class('badge bg-warning text-dark')->setText('Čeká na schválení'),
				$item->isActive() => Html::el('span')->class('badge bg-success')->setText('Aktivní'),
				default => Html::el('span')->class('badge bg-danger')->setText('Neaktivní'),
			})
			->setSortable();

		$grid->addColumnText('twoFactor', '2FA')
			->setRenderer(fn (User $item): Html => $this->userManager->hasTwoFactor($item)
				? Html::el('span')->class('badge bg-success')->setText('Zapnuté')
				: Html::el('span')->class('badge bg-secondary')->setText('Nenastavené'));

		// the root admin is managed in the config only
		$grid->addAction('edit', 'Upravit', 'edit')
			->setIcon('pencil')
			->setClass('btn btn-xs btn-outline-primary')
			->setRenderCondition(fn (User $item): bool => !$this->userManager->isRootAdmin($item));

		$grid->addAction('resetTwoFactor', 'Resetovat 2FA', 'resetTwoFactor!')
			->setIcon('key')
			->setClass('btn btn-xs btn-outline-secondary ajax')
			->setConfirmation(new StringConfirmation('Zrušit dvoufázové ověření? Kdo se pak první přihlásí heslem, nastaví si nové, takže si nejdřív ověřte, že o to žádá opravdu ten uživatel.'))
			->setRenderCondition(fn (User $item): bool => $this->canResetTwoFactor($item));

		$grid->addAction('delete', 'Smazat', 'delete!')
			->setIcon('trash')
			->setClass('btn btn-xs btn-outline-danger ajax')
			->setConfirmation(new StringConfirmation('Opravdu smazat tohoto uživatele natrvalo? Nelze vrátit.'))
			->setRenderCondition(fn (User $item): bool => !$this->userManager->isRootAdmin($item) && $item->getId() !== $this->getUser()->getId());

		$grid->addToolbarButton('add', 'Nový uživatel')
			->setIcon('plus')
			->setClass('btn btn-primary');

		$grid->setPagination(true);

		return $grid;
	}

	/** Not one's own: a stolen session could otherwise swap the second factor for its own. */
	private function canResetTwoFactor(User $target): bool
	{
		return $this->getUser()->isInRole('admin')
			&& $target->getId() !== $this->getUser()->getId()
			&& !$this->userManager->isRootAdmin($target)
			&& $this->userManager->hasTwoFactor($target);
	}

	public function handleResetTwoFactor(int $id): void
	{
		$target = $this->userManager->getById($id);
		if ($target === null || !$this->canResetTwoFactor($target)) {
			$this->error(FormHelper::ERR_ACCESS_DENIED);
		}

		$this->userManager->resetTwoFactor($target);
		$this->flashMessage(FormHelper::FLASH_TWO_FACTOR_RESET, 'success');

		if ($this->isAjax()) {
			$this->redrawControl('flashes');
			$this['usersGrid']->reload();
		} else {
			$this->redirect('this');
		}
	}

	public function handleDelete(int $id): void
	{
		$target = $this->userManager->getById($id);
		if (!$this->getUser()->isInRole('admin') || $this->getUser()->getId() === $id || ($target !== null && $this->userManager->isRootAdmin($target))) {
			$this->error(FormHelper::ERR_ACCESS_DENIED);
		}

		$this->userManager->delete($id);
		$this->flashMessage(FormHelper::FLASH_USER_DELETED, 'success');

		if ($this->isAjax()) {
			$this->redrawControl('flashes');
			$this['usersGrid']->reload();
		} else {
			$this->redirect('this');
		}
	}

	public function actionEdit(int $id): void
	{
		if (!$this->getUser()->isInRole('admin') && $this->getUser()->getId() !== $id) {
			$this->flashMessage(FormHelper::MSG_NO_PERMISSION_EDIT, 'danger');
			$this->redirect('default');
		}

		$userEntity = $this->userManager->getById($id);
		if (!$userEntity) {
			$this->error(FormHelper::ERR_USER_NOT_FOUND);
		}
		if ($this->userManager->isRootAdmin($userEntity)) {
			$this->flashMessage(FormHelper::MSG_ROOT_ADMIN_LOCKED, 'warning');
			$this->redirect('default');
		}

		$this['userForm']->setDefaults([
			'firstName' => $userEntity->getFirstName(),
			'lastName' => $userEntity->getLastName(),
			'userName' => $userEntity->getUsername(),
			'email' => $userEntity->getEmail(),
			'phone' => $userEntity->getPhone(),
			'role' => $userEntity->getRole(),
			'isActive' => $userEntity->isActive(),
		]);
	}

	public function actionAdd(): void
	{
		if (!$this->getUser()->isInRole('admin')) {
			$this->flashMessage(FormHelper::MSG_ONLY_ADMIN_ADD, 'danger');
			$this->redirect('default');
		}
	}

	protected function createComponentUserForm(): Form
	{
		$form = $this->formFactory->createUserForm($this->getUser(), isNew: $this->getAction() === 'add');
		$form->onSuccess[] = [$this, 'userFormSucceeded'];
		return $form;
	}

	public function userFormSucceeded(Form $form, \stdClass $data): void
	{
		$id = (int) $this->getParameter('id');

		if ($this->userManager->isTakenByRootAdmin($data->userName, $data->email)) {
			$this->flashMessage(FormHelper::ERR_DUPLICATE_USER, 'danger');
			$this->redirect('this');
		}

		try {
			$user = $this->getUser();
			if ($id) {
				// EDIT
				$target = $this->userManager->getById($id);
				if ((!$user->isInRole('admin') && $user->getId() !== $id) || $target === null || $this->userManager->isRootAdmin($target)) {
					$this->error(FormHelper::ERR_ACCESS_DENIED);
				}

				$updateData = [
					'username' => $data->userName,
					'first_name' => $data->firstName,
					'last_name' => $data->lastName,
					'email' => $data->email,
					'phone' => $data->phone,
				];

				if (isset($data->role)) {
					$updateData['role'] = $data->role;
				}
				if (isset($data->isActive)) {
					$updateData['is_active'] = $data->isActive;
				}

				if ($data->password) {
					$updateData['password'] = $data->password;
				}

				$this->userManager->update($id, $updateData);
				if ($data->password && $user->getId() === $id) {
					// a new password ends every session opened with the old one; this one goes on, with the expiration chosen at login
					$user->setExpiration($this->getSession(Authenticator::SESSION_SECTION)->get('expiration') ?? Authenticator::EXPIRATION_DEFAULT);
					$user->login($this->authenticator->createIdentity($target));
				}
				$this->flashMessage(FormHelper::FLASH_USER_UPDATED, 'success');
			} else {
				// ADD
				if (!$user->isInRole('admin')) {
					$this->error(FormHelper::ERR_ACCESS_DENIED);
				}

				$this->userManager->create(
					$data->userName,
					$data->firstName,
					$data->lastName,
					$data->email,
					$data->phone,
					$data->password,
					$data->role,
					$data->isActive,
					$this->getUserEntity(),
				);
				$this->flashMessage(FormHelper::FLASH_USER_CREATED, 'success');
			}

		} catch (\Doctrine\DBAL\Exception\UniqueConstraintViolationException $e) {
			$this->flashMessage(FormHelper::ERR_DUPLICATE_USER, 'danger');
			$this->redirect('this');
		} catch (\Exception $e) {
			$this->flashMessage(FormHelper::ERR_REGISTRATION, 'danger');
			$this->redirect('this');
		}

		$this->redirect('default');
	}

	/** A registration request, decided by an admin: approve it with a role, or reject (delete) it. */
	public function actionApprove(int $id): void
	{
		if (!$this->getUser()->isInRole('admin')) {
			$this->flashMessage(FormHelper::ERR_ACCESS_DENIED, 'danger');
			$this->redirect('default');
		}

		$this->candidate = $this->userManager->getById($id) ?? $this->error(FormHelper::ERR_USER_NOT_FOUND);
		if ($this->candidate->isApproved()) {
			$this->flashMessage(FormHelper::MSG_NOT_PENDING, 'info');
			$this->redirect('default');
		}
		$this->template->candidate = $this->candidate;
	}

	protected function createComponentApproveForm(): Form
	{
		$form = new Form;
		// no preselected role: the admin has to choose one
		$form->addSelect('role', FormHelper::LABEL_ROLE, User::ROLES)
			->setPrompt('— vyberte —')
			->setRequired(FormHelper::REQUIRED_ROLE);
		$form->addSubmit('submit', FormHelper::LABEL_SUBMIT_APPROVE);
		$form->onSuccess[] = [$this, 'approveFormSucceeded'];
		return $form;
	}

	public function approveFormSucceeded(Form $form, \stdClass $data): void
	{
		// the form is reachable from any action of this presenter; only actionApprove() sets a checked candidate
		$candidate = $this->candidate ?? $this->error(FormHelper::ERR_ACCESS_DENIED);
		$this->userManager->approve($candidate, $data->role, $this->getUserEntity());
		$this->flashMessage(FormHelper::FLASH_REGISTRATION_APPROVED, 'success');
		$this->redirect('default');
	}

	/** The signal is reachable from any action of this presenter; only actionApprove() sets a checked candidate. */
	public function handleReject(): void
	{
		$candidate = $this->candidate ?? $this->error(FormHelper::ERR_ACCESS_DENIED);
		$this->userManager->delete($candidate->getId());
		$this->flashMessage(FormHelper::FLASH_REGISTRATION_REJECTED, 'success');
		$this->redirect('default');
	}
}
