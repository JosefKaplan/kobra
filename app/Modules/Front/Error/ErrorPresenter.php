<?php

declare(strict_types=1);

namespace App\Modules\Front\Error;

use Nette\Application\Attributes\Requires;
use Nette\Application\BadRequestException;
use Nette\Application\UI\Presenter;

/** Every 4xx answer, the same one for the front and the admin, so that nothing tells a visitor the admin exists. */
#[Requires(methods: '*', forward: true)]
final class ErrorPresenter extends Presenter
{
	public function renderDefault(BadRequestException $exception): void
	{
		$this->template->isNotFound = $exception->getHttpCode() === 404;
	}
}
