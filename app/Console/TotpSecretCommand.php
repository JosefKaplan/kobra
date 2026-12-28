<?php

declare(strict_types=1);

namespace App\Console;

use App\Core\Security\RootAdmin;
use App\Core\Security\Totp;
use App\Helpers\QrCode;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Helper\QuestionHelper;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Question\Question;

/** The code from the phone is checked before the secret goes to the config, where a mistake would lock the root admin out. */
#[AsCommand(name: 'app:totp-secret', description: 'Vytvoří klíč dvoufázového ověření pro parameters.rootAdmin.totpSecret v config/local.neon')]
final class TotpSecretCommand extends Command
{
	private const int MAX_ATTEMPTS = 5;

	public function __construct(
		private readonly RootAdmin $rootAdmin,
	) {
		parent::__construct();
	}

	protected function configure(): void
	{
		$this->addArgument('web', InputArgument::OPTIONAL, 'Název, pod kterým účet uvidíš v aplikaci, třeba doména webu', 'localhost');
	}

	protected function execute(InputInterface $input, OutputInterface $output): int
	{
		$helper = $this->getHelper('question');
		assert($helper instanceof QuestionHelper);

		$secret = Totp::generateSecret();
		$uri = Totp::uri($secret, (string) $input->getArgument('web'), $this->rootAdmin->username ?: 'admin');
		$output->writeln("\nNaskenuj v aplikaci na ověřovací kódy (Google Authenticator, Aegis, 1Password…):\n");
		$output->write((new QrCode($uri))->toTerminal(), options: OutputInterface::OUTPUT_RAW);
		$output->writeln("\nNebo klíč opiš ručně: " . implode(' ', str_split($secret, 4)) . "\n");

		for ($attempt = 0; $attempt < self::MAX_ATTEMPTS; $attempt++) {
			$code = (string) $helper->ask($input, $output, new Question('Kód z aplikace: '));
			if (Totp::matchStep($secret, (string) preg_replace('~\s~', '', $code)) !== null) {
				$output->writeln("\nKód sedí. Do config/local.neon pod parameters.rootAdmin:\n");
				$output->writeln("\t\ttotpSecret: '$secret'");
				return Command::SUCCESS;
			}
			$output->writeln('<error>Kód nesedí. Zkontroluj, že má telefon i počítač správný čas.</error>');
		}

		return Command::FAILURE;
	}
}
