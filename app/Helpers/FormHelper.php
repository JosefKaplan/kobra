<?php

declare(strict_types=1);

namespace App\Helpers;

class FormHelper
{
	# LABELS
	public const LABEL_FIRST_NAME = 'Jméno';
	public const LABEL_LAST_NAME = 'Příjmení';
	public const LABEL_USERNAME = 'Uživatelské jméno';
	public const LABEL_EMAIL = 'E-mail';
	public const LABEL_PHONE = 'Telefonní číslo';
	public const LABEL_PASSWORD = 'Heslo';
	public const LABEL_PASSWORD_SECURE = 'Bezpečné heslo';
	public const LABEL_REMEMBER = 'Zůstat trvale přihlášený';
	public const LABEL_SUBMIT_LOGIN = 'Přihlásit se';
	public const LABEL_CODE = 'Ověřovací kód';
	public const LABEL_SUBMIT_CODE = 'Ověřit a přihlásit';
	public const LABEL_SUBMIT_CODES_SAVED = 'Mám je uložené, pokračovat';
	public const LABEL_SUBMIT_REGISTER = 'Zaregistrovat se';

	# REQUIRED
	public const REQUIRED_FIRST_NAME = 'Vyplňte prosím křestní jméno.';
	public const REQUIRED_LAST_NAME = 'Vyplňte prosím příjmení.';
	public const REQUIRED_USERNAME = 'Zadejte prosím své uživatelské jméno.';
	public const REQUIRED_CODE = 'Zadejte prosím ověřovací kód.';
	public const REQUIRED_EMAIL = 'Zadejte e-mailovou adresu.';
	public const REQUIRED_PHONE = 'Potřebujeme znát i váš telefon.';
	public const REQUIRED_PASSWORD = 'Zadejte prosím své heslo.';
	public const REQUIRED_PASSWORD_SECURE = 'Pro registraci musíte zadat bezpečné heslo.';

	# VALIDATION RULES & VALUES
	public const MSG_NAME_MIN_LENGTH = 'Uživatelské jméno musí mít alespoň %d znaky.';
	public const VAL_NAME_MIN_LENGTH = 3;

	public const MSG_LOGIN_PASSWORD_MIN_LENGTH = 'Heslo musí mít alespoň %d znaků.';
	public const VAL_LOGIN_PASSWORD_MIN_LENGTH = 6;

	public const MSG_REG_PASSWORD_MIN_LENGTH = 'Heslo musí mít alespoň %d znaků.';
	public const VAL_REG_PASSWORD_MIN_LENGTH = 8;

	public const MSG_REG_PASSWORD_PATTERN = 'Bezpečné heslo musí obsahovat alespoň jednu číslici.';
	public const VAL_REG_PASSWORD_PATTERN = '.*[0-9].*';

	public const MSG_EMAIL_INVALID = 'Špatný formát emailu.';

	public const MSG_PHONE_PATTERN = 'Zadejte telefonní číslo ve validním formátu (např. +420 123 456 789).';
	public const VAL_PHONE_PATTERN = '^[+]?[0-9\s]+$';

	# ERRORS & PERMISSIONS
	public const ERR_CSRF = 'Platnost formuláře vypršela, odešlete jej prosím znovu.';
	public const ERR_DUPLICATE_USER = 'Uživatel se stejným jménem nebo e-mailem už existuje.';
	public const ERR_REGISTRATION = 'Při registraci došlo k chybě. Omlouváme se.';
	public const ERR_REGISTRATION_FULL = 'Registrace teď nepřijímá další žádosti. Zkuste to prosím později.';
	public const ERR_ACCESS_DENIED = 'Přístup odepřen.';
	public const ERR_USER_NOT_FOUND = 'Uživatel nebyl nalezen.';
	public const MSG_NO_PERMISSION_EDIT = 'Nemáte oprávnění upravovat cizí profily.';
	public const MSG_ONLY_ADMIN_ADD = 'Pouze administrátor může přidávat uživatele.';
	public const MSG_ROOT_ADMIN_LOCKED = 'Hlavního administrátora nejde v administraci měnit: spravuje se v config/local.neon na serveru.';
	public const MSG_NOT_PENDING = 'Tento účet už nečeká na schválení.';

	# LOGIN
	public const ERR_LOGIN_INVALID = 'Nesprávné uživatelské jméno nebo heslo.';
	public const ERR_LOGIN_PENDING = 'Účet čeká na schválení administrátorem.';
	public const ERR_LOGIN_INACTIVE = 'Tento účet není aktivní.';
	public const ERR_ROOT_ADMIN_EMAIL_TAKEN = 'E-mail hlavního administrátora z config/local.neon má jiný účet. Změňte e-mail v configu, nebo ten účet smažte.';
	public const ERR_LOCKED_OUT = 'Příliš mnoho neúspěšných pokusů. Zkuste to znovu za %d minut.';

	public const ERR_LOGIN_EXPIRED = 'Přihlášení vypršelo, zadejte prosím heslo znovu.';
	public const ERR_CODE_INVALID = 'Kód nesedí. Zadejte aktuální kód z aplikace, každý jde použít jen jednou.';
	public const ERR_ROOT_ADMIN_TOTP = 'Hlavní administrátor nemá v config/local.neon platný totpSecret. Vytvoříte ho příkazem bin/console app:totp-secret, pak smažte temp/cache.';
	public const ERR_TOTP_KEY = 'Dvoufázové ověření teď nefunguje kvůli chybě v nastavení webu (totpEncryptionKey). Kontaktujte administrátora.';

	# FLASH MESSAGES
	public const FLASH_USER_UPDATED = 'Údaje byly úspěšně aktualizovány.';
	public const FLASH_USER_CREATED = 'Uživatel byl úspěšně vytvořen.';
	public const FLASH_LOGIN_SUCCESS = 'Úspěšné přihlášení.';
	public const FLASH_LOGOUT_SUCCESS = 'Byli jste úspěšně odhlášeni.';
	public const FLASH_REGISTRATION_SUCCESS = 'Žádost o registraci jsme přijali. Přihlásit se půjde, až ji schválí administrátor.';
	public const FLASH_REGISTRATION_APPROVED = 'Registrace byla schválena, uživatel se teď může přihlásit.';
	public const FLASH_REGISTRATION_REJECTED = 'Žádost o registraci byla zamítnuta a smazána.';
	public const FLASH_TWO_FACTOR_RESET = 'Dvoufázové ověření bylo zrušeno. Uživatel si ho nastaví znovu při příštím přihlášení.';
	public const FLASH_USER_DELETED = 'Uživatel byl úspěšně smazán.';

	# ADDITIONAL LABELS
	public const LABEL_ROLE = 'Role';
	public const LABEL_IS_ACTIVE = 'Účet je aktivní';
	public const LABEL_SUBMIT_USER_SAVE = 'Uložit údaje';
	public const LABEL_SUBMIT_APPROVE = 'Schválit';
	public const LABEL_SUBMIT_REJECT = 'Zamítnout a smazat';
	public const REQUIRED_ROLE = 'Vyberte roli, kterou účet dostane.';
}
