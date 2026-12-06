<?php

declare(strict_types=1);

namespace OCA\FullTextSearch_PgSql\Command;

use InvalidArgumentException;
use OCA\FullTextSearch_PgSql\Service\ConfigService;
use OCA\FullTextSearch_PgSql\Service\SchemaService;
use OCA\FullTextSearch_PgSql\Tools\Synonyms;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;

/**
 * occ fulltextsearch_pgsql:configure                       show settings
 * occ fulltextsearch_pgsql:configure '{"language":"turkish"}'
 * occ fulltextsearch_pgsql:configure --languages           list text search configurations
 * occ fulltextsearch_pgsql:configure --synonyms-file=synonyms.txt
 *                                                          replace the synonyms with a file's
 */
class Configure extends Command {

	public function __construct(
		private ConfigService $configService,
		private SchemaService $schemaService,
	) {
		parent::__construct();
	}

	protected function configure(): void {
		$this->setName('fulltextsearch_pgsql:configure')
			->setDescription('Show or change the PostgreSQL full text search settings')
			->addArgument('json', InputArgument::OPTIONAL, 'Settings to change, as a JSON object')
			->addOption('languages', null, InputOption::VALUE_NONE, 'List the languages this PostgreSQL server supports')
			->addOption('synonyms-file', null, InputOption::VALUE_REQUIRED, 'Replace the synonyms with this file\'s: one group of equivalent terms per line, separated by commas ("-" reads standard input)');
	}

	protected function execute(InputInterface $input, OutputInterface $output): int {
		if ($input->getOption('languages')) {
			$output->writeln(implode("\n", $this->schemaService->getTextSearchConfigs()));
			return self::SUCCESS;
		}

		$json = (string)$input->getArgument('json');
		$settings = [];
		if ($json !== '') {
			$settings = json_decode($json, true);
			if (!is_array($settings)) {
				$output->writeln('<error>Argument must be a JSON object, e.g. {"language":"turkish"}</error>');
				return self::INVALID;
			}
		}
		$synonymsFile = $input->getOption('synonyms-file');
		if (is_string($synonymsFile) && $synonymsFile !== '') {
			$stream = @fopen($synonymsFile === '-' ? 'php://stdin' : $synonymsFile, 'rb');
			if ($stream === false) {
				$output->writeln('<error>Cannot read ' . $synonymsFile . '</error>');
				return self::INVALID;
			}
			try {
				$synonyms = stream_get_contents($stream, Synonyms::MAX_BYTES + 1);
			} finally {
				fclose($stream);
			}
			if ($synonyms === false) {
				$output->writeln('<error>Cannot read ' . $synonymsFile . '</error>');
				return self::INVALID;
			}
			$settings[ConfigService::SYNONYMS] = $synonyms;
		}
		if ($settings !== []) {
			try {
				$languageChanged = $this->configService->setConfig($settings);
			} catch (InvalidArgumentException $e) {
				$output->writeln('<error>' . $e->getMessage() . '</error>');
				return self::INVALID;
			}
			if ($languageChanged) {
				$output->writeln('<comment>Language changed. Rebuild the index so existing documents use it:</comment>');
				$output->writeln('<comment>  occ fulltextsearch:reset && occ fulltextsearch:index</comment>');
			}
		}

		$output->writeln((string)json_encode($this->configService->getConfig(), JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));
		return self::SUCCESS;
	}
}
