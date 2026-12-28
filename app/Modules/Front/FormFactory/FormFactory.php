<?php declare(strict_types=1);

namespace App\Modules\Front\FormFactory;

use Nette\Application\UI\Form;
use Nette\Security\User;
use App\Helpers\FormHelper;

class FormFactory
{
    public function createLoginForm(): Form
    {
        $form = new Form;
        $form->addProtection(FormHelper::ERR_CSRF);

        $form->addText('userName', FormHelper::LABEL_USERNAME)
            ->setRequired(FormHelper::REQUIRED_USERNAME);

        $form->addPassword('password', FormHelper::LABEL_PASSWORD_SECURE)
            ->setRequired(FormHelper::REQUIRED_PASSWORD_SECURE);

        $form->addCheckbox('remember', FormHelper::LABEL_REMEMBER);

        $form->addSubmit('submit', FormHelper::LABEL_SUBMIT_USER_SAVE);

        return $form;
    }

    /** Text, not a number: it also takes a recovery code. */
    public function createCodeForm(): Form
    {
        $form = new Form;
        $form->addProtection(FormHelper::ERR_CSRF);

        $form->addText('code', FormHelper::LABEL_CODE)
            ->setRequired(FormHelper::REQUIRED_CODE)
            ->setHtmlAttribute('autocomplete', 'one-time-code');

        $form->addSubmit('submit', FormHelper::LABEL_SUBMIT_CODE);

        return $form;
    }

    public function createRegisterForm(): Form
    {
        $form = new Form;
        $form->addProtection(FormHelper::ERR_CSRF);

        $this->addPersonalFields($form);
        $this->addPasswordField($form);

        $form->addSubmit('submit', FormHelper::LABEL_SUBMIT_USER_SAVE);

        return $form;
    }

    /** @param bool $isNew a new account needs a password; editing one keeps the old password when the field is empty */
    public function createUserForm(User $user, bool $isNew): Form
    {
        $form = new Form;
        $form->addProtection(FormHelper::ERR_CSRF);

        $this->addPersonalFields($form);
        $this->addPasswordField($form, required: $isNew);

        if ($user->isInRole('admin')) {
            $form->addSelect('role', FormHelper::LABEL_ROLE, \App\Entity\User::ROLES);
            $form->addCheckbox('isActive', FormHelper::LABEL_IS_ACTIVE)
                ->setDefaultValue($isNew);
        }

        $form->addSubmit('submit', FormHelper::LABEL_SUBMIT_USER_SAVE);

        return $form;
    }

    private function addPersonalFields(Form $form): void
    {
        $form->addText('firstName', FormHelper::LABEL_FIRST_NAME)
            ->setRequired(FormHelper::REQUIRED_FIRST_NAME);

        $form->addText('lastName', FormHelper::LABEL_LAST_NAME)
            ->setRequired(FormHelper::REQUIRED_LAST_NAME);

        $form->addText('userName', FormHelper::LABEL_USERNAME)
            ->setRequired(FormHelper::REQUIRED_USERNAME)
            ->addRule($form::MIN_LENGTH, FormHelper::MSG_NAME_MIN_LENGTH, FormHelper::VAL_NAME_MIN_LENGTH);

        $form->addText('email', FormHelper::LABEL_EMAIL)
            ->setRequired(FormHelper::REQUIRED_EMAIL)
            ->addRule($form::EMAIL, FormHelper::MSG_EMAIL_INVALID);

        $form->addText('phone', FormHelper::LABEL_PHONE)
            ->setRequired(FormHelper::REQUIRED_PHONE)
            ->addRule($form::PATTERN, FormHelper::MSG_PHONE_PATTERN, FormHelper::VAL_PHONE_PATTERN);
    }

    private function addPasswordField(Form $form, bool $required = true): void
    {
        $password = $form->addPassword('password', FormHelper::LABEL_PASSWORD_SECURE)
            // a browser must not fill in the saved login password here
            ->setHtmlAttribute('autocomplete', 'new-password');
        // the rules apply to a filled-in password only: an empty one on a profile edit means "keep the old one"
        $whenFilled = $required
            ? $password->setRequired(FormHelper::REQUIRED_PASSWORD_SECURE)
            : $password->addCondition($form::Filled);
        $whenFilled
            ->addRule($form::MIN_LENGTH, FormHelper::MSG_REG_PASSWORD_MIN_LENGTH, FormHelper::VAL_REG_PASSWORD_MIN_LENGTH)
            ->addRule($form::PATTERN, FormHelper::MSG_REG_PASSWORD_PATTERN, FormHelper::VAL_REG_PASSWORD_PATTERN);
    }
}