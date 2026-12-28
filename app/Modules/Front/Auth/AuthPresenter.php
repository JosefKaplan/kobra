<?php declare(strict_types=1);

namespace App\Modules\Front\Auth;

use App\Core\Security\Authenticator;
use App\Modules\Front\BasePresenter;
use Nette\Application\UI\Form;
use App\Helpers\FormHelper;
use App\Models\LoginLogManager;

class AuthPresenter extends BasePresenter
{
	/** Open registration requests at which the form stops taking new ones, so a bot can't flood the admins' list. */
	private const int MAX_PENDING_REGISTRATIONS = 10;

	#[\Nette\DI\Attributes\Inject]
	public \App\Models\UserManager $userManager;

	#[\Nette\DI\Attributes\Inject]
	public LoginLogManager $loginLogManager;

	#[\Nette\DI\Attributes\Inject]
	public \App\Modules\Front\FormFactory\FormFactory $formFactory;

	public function createComponentLoginForm(): Form
	{
		$form = $this->formFactory->createLoginForm();
		$form['submit']->setCaption(FormHelper::LABEL_SUBMIT_LOGIN);
		$form->onSuccess[] = [$this, 'onLoginFormSuccess'];
		return $form;
	}

	public function onLoginFormSuccess(Form $form, \stdClass $data): void
	{
		try {
			$expiration = $data->remember ? Authenticator::EXPIRATION_REMEMBER : Authenticator::EXPIRATION_DEFAULT;
			$this->getUser()->setExpiration($expiration);
			$this->getUser()->login($data->userName, $data->password);
			$this->getSession(Authenticator::SESSION_SECTION)->set('expiration', $expiration);

			$this->flashMessage(FormHelper::FLASH_LOGIN_SUCCESS, 'success');
			$this->redirect(':Admin:User:default');

		} catch (\Nette\Security\AuthenticationException $e) {
			$form->addError($e->getMessage());
		}
	}

	public function createComponentRegisterForm(): Form
	{
		$form = $this->formFactory->createRegisterForm();
		$form['submit']->setCaption(FormHelper::LABEL_SUBMIT_REGISTER);

		$form->onSuccess[] = [$this, 'onRegisterFormSuccess'];

		return $form;
	}

	public function onRegisterFormSuccess(Form $form, \stdClass $data): void
	{
		if ($this->userManager->countPending() >= self::MAX_PENDING_REGISTRATIONS) {
			$form->addError(FormHelper::ERR_REGISTRATION_FULL);
			return;
		}

		$ip = $this->getHttpRequest()->getRemoteAddress() ?? 'unknown';
		if ($this->loginLogManager->isLockedOut($ip)) {
			$form->addError(sprintf(FormHelper::ERR_LOCKED_OUT, LoginLogManager::LOCKOUT_MINUTES));
			return;
		}

		if ($this->userManager->isDuplicate($data->userName, $data->email)) {
			// the answer tells which accounts exist, so it counts towards the lockout
			$this->loginLogManager->logAttempt($data->userName, false, $ip, $this->getHttpRequest()->getHeader('User-Agent') ?? 'unknown');
			$form->addError(FormHelper::ERR_DUPLICATE_USER);
			return;
		}

		try {
			$this->userManager->register(
				$data->userName,
				$data->firstName,
				$data->lastName,
				$data->email,
				$data->phone,
				$data->password
			);
		} catch (\Exception $e) {
			$form->addError(FormHelper::ERR_REGISTRATION);
			return;
		}

		$this->flashMessage(FormHelper::FLASH_REGISTRATION_SUCCESS, 'success');
		$this->redirect('login');
	}

	public function renderDefault(): void
	{
		$this->redirect('login');
	}

	public function actionLogin(): void
	{
		$this->checkNotAuthenticated();
	}

	public function actionRegister(): void
	{
		$this->checkNotAuthenticated();
	}
}
