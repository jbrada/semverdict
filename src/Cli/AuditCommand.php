<?php

declare(strict_types=1);

namespace Jbrada\Semverdict\Cli;

use Jbrada\Semverdict\Archive\ArchiveCache;
use Jbrada\Semverdict\Audit\AuditOptions;
use Jbrada\Semverdict\Audit\Auditor;
use Jbrada\Semverdict\Report\ConsoleReporter;
use Jbrada\Semverdict\Report\JsonReporter;
use Jbrada\Semverdict\Repository\Release;
use Jbrada\Semverdict\Repository\RepositoryClient;
use Jbrada\Semverdict\Repository\RepositoryException;
use Jbrada\Semverdict\Support\Http;
use Jbrada\Semverdict\Support\PackageName;
use Jbrada\Semverdict\Support\Text;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\ConsoleOutputInterface;
use Symfony\Component\Console\Output\OutputInterface;

#[AsCommand(
    name: 'audit',
    description: 'Audit whether a composer package\'s release history followed semantic versioning',
)]
class AuditCommand extends Command
{
    public const EXIT_COMPLIANT = 0;
    public const EXIT_VIOLATIONS = 1;
    public const EXIT_FATAL = 2;

    protected function configure(): void
    {
        $this
            ->addArgument('package', InputArgument::REQUIRED, 'Composer package name (vendor/package)')
            ->addOption('json', null, InputOption::VALUE_NONE, 'Output machine-readable JSON on stdout')
            ->addOption('strict', null, InputOption::VALUE_NONE, 'Count 0.x under-bumps as violations')
            ->addOption('include-prereleases', null, InputOption::VALUE_NONE, 'Include alpha/beta/RC releases')
            ->addOption('limit', null, InputOption::VALUE_REQUIRED, 'Audit only the N most recent version pairs')
            ->addOption('repo', null, InputOption::VALUE_REQUIRED, 'Composer repository base URL', 'https://repo.packagist.org')
            ->addOption('auth', null, InputOption::VALUE_REQUIRED, 'Basic auth for --repo as user:pass')
            ->addOption('cache-dir', null, InputOption::VALUE_REQUIRED, 'Directory for downloaded releases', getcwd() . '/.semverdict-cache')
            ->addOption('report-types', null, InputOption::VALUE_REQUIRED, 'Comma-separated magento-semver report types (default: all)')
            ->addOption('policy', null, InputOption::VALUE_REQUIRED, EngineOptions::POLICY_DESCRIPTION, EngineOptions::DEFAULT_POLICY);
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $packageInput = $input->getArgument('package');
        $package = strtolower(is_string($packageInput) ? $packageInput : '');
        if (!PackageName::isValid($package)) {
            $output->writeln('<error>Invalid package name: ' . Text::forConsole($package) . '</error>');

            return self::EXIT_FATAL;
        }

        $stderr = $output instanceof ConsoleOutputInterface ? $output->getErrorOutput() : $output;
        $auth = self::stringOption($input, 'auth');
        $limit = self::stringOption($input, 'limit');
        try {
            $reportTypes = EngineOptions::parseReportTypes(self::stringOption($input, 'report-types'));
            $policy = EngineOptions::validatePolicy(self::stringOption($input, 'policy') ?? EngineOptions::DEFAULT_POLICY);
        } catch (\InvalidArgumentException $e) {
            $output->writeln("<error>{$e->getMessage()}</error>");

            return self::EXIT_FATAL;
        }

        $repo = self::stringOption($input, 'repo') ?? 'https://repo.packagist.org';
        $auditor = new Auditor(
            new RepositoryClient($repo, $auth),
            new ArchiveCache(
                self::stringOption($input, 'cache-dir') ?? getcwd() . '/.semverdict-cache',
                static fn (string $url): ?string => Http::sameOrigin($repo, $url) ? $auth : null,
            ),
            EngineOptions::engine($policy),
        );

        $options = new AuditOptions(
            strict: (bool) $input->getOption('strict'),
            includePrereleases: (bool) $input->getOption('include-prereleases'),
            limit: $limit !== null ? max(1, (int) $limit) : null,
            reportTypes: $reportTypes,
        );

        $progress = function (int $current, int $total, Release $from, Release $to) use ($stderr): void {
            $stderr->writeln("[{$current}/{$total}] " . Text::forConsole("{$from->version} → {$to->version}"), OutputInterface::VERBOSITY_NORMAL);
        };

        try {
            $report = $auditor->audit($package, $options, $progress);
        } catch (RepositoryException $e) {
            $stderr->writeln('<error>' . Text::forConsole($e->getMessage()) . '</error>');

            return self::EXIT_FATAL;
        }

        if ($input->getOption('json')) {
            (new JsonReporter())->report($report, $output);
        } else {
            (new ConsoleReporter())->report($report, $output);
        }

        if ($report->hasFailures()) {
            $stderr->writeln('<comment>Warning: some pairs failed to analyze; the verdict is partial.</comment>');
        }

        return $report->followsSemver() ? self::EXIT_COMPLIANT : self::EXIT_VIOLATIONS;
    }

    private static function stringOption(InputInterface $input, string $name): ?string
    {
        $value = $input->getOption($name);

        return is_string($value) ? $value : null;
    }
}
