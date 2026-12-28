<?php declare(strict_types=1);

namespace App\Modules\Front\Auth;

use App\Core\Security\Authenticator;
use App\Core\Security\Totp;
use App\Core\Security\TwoFactor;
use App\Entity\User;
use App\Helpers\QrCode;
use App\Modules\Front\BasePresenter;
use Nette\Application\UI\Form;
use App\Helpers\FormHelper;
use App\Models\LoginLogManager;
use Nette\Http\SessionSection;
use Nette\Security\AuthenticationException;

class AuthPresenter extends BasePresenter
{
	/** Open registration requests at which the form stops taking new ones, so a bot can't flood the admins' list. */
	private const int MAX_PENDING_REGISTRATIONS = 10;

	/** How long after the password the code may come: enough to install an authenticator app. */
	private const string PENDING_LOGIN_EXPIRATION = '10 minutes';

	#[\Nette\DI\Attributes\Inject]
	public \App\Models\UserManager $userManager;

	#[\Nette\DI\Attributes\Inject]
	public Authenticator $authenticator;

	#[\Nette\DI\Attributes\Inject]
	public TwoFactor $twoFactor;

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
			$user = $this->authenticator->verifyPassword($data->userName, $data->password);
			$this->twoFactor->checkConfiguration($user);
		} catch (AuthenticationException $e) {
			$form->addError($e->getMessage());
			return;
		}

		// session fixation: whoever planted the session ID must not see the QR code
		$this->getSession()->regenerateId();
		$this->getLoginSession()->set('pending', [
			'userId' => $user->getId(),
			'fingerprint' => $this->userManager->getCredentialsFingerprint($user),
			'expiration' => $data->remember ? Authenticator::EXPIRATION_REMEMBER : Authenticator::EXPIRATION_DEFAULT,
			'newSecret' => Totp::generateSecret(),
		], self::PENDING_LOGIN_EXPIRATION);
		$this->redirect('code');
	}

	public function createComponentCodeForm(): Form
	{
		$form = $this->formFactory->createCodeForm();
		$form->onSuccess[] = [$this, 'onCodeFormSuccess'];
		return $form;
	}

	public function onCodeFormSuccess(Form $form, \stdClass $data): void
	{
		// the form is reachable from any action of this presenter, so the login is checked here too
		[$user, $pending] = $this->getPendingLogin() ?? $this->redirectToExpiredLogin();

		try {
			$recoveryCodes = null;
			if ($this->userManager->hasTwoFactor($user)) {
				$this->twoFactor->verify($user->getId(), $pending['fingerprint'], $data->code);
			} else {
				$recoveryCodes = $this->twoFactor->enrol($user->getId(), $pending['fingerprint'], $pending['newSecret'], $data->code);
			}
		} catch (AuthenticationException $e) {
			$form->addError($e->getMessage());
			return;
		}

		$this->getUser()->setExpiration($pending['expiration']);
		$this->getUser()->login($this->authenticator->createIdentity($user));
		$session = $this->getLoginSession();
		$session->set('expiration', $pending['expiration']);
		$session->remove('pending');

		$this->flashMessage(FormHelper::FLASH_LOGIN_SUCCESS, 'success');
		if ($recoveryCodes !== null) {
			$session->set('recoveryCodes', ['userId' => $user->getId(), 'codes' => $recoveryCodes], self::PENDING_LOGIN_EXPIRATION);
			$this->redirect('recoveryCodes');
		}
		$this->redirect(':Admin:User:default');
	}

	public function createComponentRecoveryCodesForm(): Form
	{
		$form = new Form;
		$form->addSubmit('submit', FormHelper::LABEL_SUBMIT_CODES_SAVED);
		$form->onSuccess[] = function (): void {
			$this->getLoginSession()->remove('recoveryCodes');
			$this->redirect(':Admin:User:default');
		};
		return $form;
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

		if ($this->loginLogManager->isLockedOut()) {
			$form->addError(sprintf(FormHelper::ERR_LOCKED_OUT, LoginLogManager::LOCKOUT_MINUTES));
			return;
		}

		if ($this->userManager->isDuplicate($data->userName, $data->email)) {
			// the answer tells which accounts exist, so it counts towards the lockout
			$this->loginLogManager->logAttempt($data->userName, false);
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

	/** The second step; also where a user sets two-factor login up at their first one. */
	public function actionCode(): void
	{
		$this->checkNotAuthenticated();
		[$user, $pending] = $this->getPendingLogin() ?? $this->redirectToExpiredLogin();

		// the database decides, not the session: an account that has a secret never gets a QR code
		$secret = $this->userManager->hasTwoFactor($user) ? null : $pending['newSecret'];
		$this->template->enrolmentSecret = $secret;
		$this->template->enrolmentQr = $secret === null
			? null
			: (new QrCode(Totp::uri($secret, $this->getHttpRequest()->getUrl()->getHost(), $user->getUsername())))->toSvg();
		$this->getHttpResponse()->setHeader('Cache-Control', 'no-store');
	}

	public function actionRecoveryCodes(): void
	{
		$recoveryCodes = $this->getLoginSession()->get('recoveryCodes');
		// the session outlives a logout, so the next person to log in here must not see them
		if ($recoveryCodes === null || !$this->getUser()->isLoggedIn() || $this->getUser()->getId() !== $recoveryCodes['userId']) {
			$this->redirect('login');
		}
		$this->template->recoveryCodes = $recoveryCodes['codes'];
		$this->getHttpResponse()->setHeader('Cache-Control', 'no-store');
	}

	private function getLoginSession(): SessionSection
	{
		return $this->getSession(Authenticator::SESSION_SECTION);
	}

	/**
	 * Whoever gave the right password and still has to give the code. Null when they took too long, or when the account
	 * was blocked or its credentials changed meanwhile.
	 *
	 * @return array{User, array{userId: int, fingerprint: string, expiration: string, newSecret: string}}|null
	 */
	private function getPendingLogin(): ?array
	{
		$pending = $this->getLoginSession()->get('pending');
		$user = $pending === null ? null : $this->userManager->getById($pending['userId']);

		return $user !== null && $this->userManager->canLogIn($user, $pending['fingerprint']) ? [$user, $pending] : null;
	}

	private function redirectToExpiredLogin(): never
	{
		$this->flashMessage(FormHelper::ERR_LOGIN_EXPIRED, 'warning');
		$this->redirect('login');
	}

	public function actionRegister(): void
	{
		$this->checkNotAuthenticated();
	}
}
