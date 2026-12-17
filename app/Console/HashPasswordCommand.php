<?php

declare(strict_types=1);

namespace App\Console;

use Nette\Security\Passwords;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Helper\QuestionHelper;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Question\Question;

/** The password is asked for without echo, so it ends up neither on screen nor in the shell history. */
#[AsCommand(name: 'app:hash-password', description: 'Vytvoří hash hesla pro parameters.rootAdmin.passwordHash v config/local.neon')]
final class HashPasswordCommand extends Command
{
	private const int MIN_LENGTH = 12;

	public function __construct(
		private readonly Passwords $passwords,
	) {
		parent::__construct();
	}

	protected function execute(InputInterface $input, OutputInterface $output): int
	{
		$helper = $this->getHelper('question');
		assert($helper instanceof QuestionHelper);
		$ask = fn (string $prompt): string => (string) $helper->ask($input, $output, (new Question($prompt))->setHidden(true)->setHiddenFallback(false));

		$password = $ask('Heslo: ');
		if (mb_strlen($password) < self::MIN_LENGTH) {
			$output->writeln(sprintf('<error>Heslo hlavního administrátora musí mít aspoň %d znaků.</error>', self::MIN_LENGTH));
			return Command::FAILURE;
		}
		if ($ask('Heslo znovu: ') !== $password) {
			$output->writeln('<error>Hesla se neshodují.</error>');
			return Command::FAILURE;
		}

		$output->writeln('');
		$output->writeln("Do config/local.neon pod parameters.rootAdmin (v jednoduchých uvozovkách):\n");
		$output->writeln("\t\tpasswordHash: '" . $this->passwords->hash($password) . "'");
		return Command::SUCCESS;
	}
}
