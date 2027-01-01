<?php

declare(strict_types=1);

namespace Jbrada\Semverdict\Tests\Unit;

use Jbrada\Semverdict\Audit\AuditOptions;
use Jbrada\Semverdict\Audit\AuditReport;
use Jbrada\Semverdict\Audit\BumpLevel;
use Jbrada\Semverdict\Audit\PairResult;
use Jbrada\Semverdict\Audit\Verdict;
use Jbrada\Semverdict\Report\ConsoleReporter;
use Jbrada\Semverdict\Report\JsonReporter;
use Jbrada\Semverdict\Support\PackageName;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Console\Output\BufferedOutput;

/**
 * Versions, paths and change descriptions come from the audited package, so
 * they must reach the report as text — never as markup or terminal control.
 */
class UntrustedOutputTest extends TestCase
{
    public function testJsonKeepsMarkupAndSurvivesInvalidUtf8(): void
    {
        $output = new BufferedOutput();
        (new JsonReporter())->report($this->report('<info>x</info>', "caf\xC3"), $output);

        $data = json_decode($output->fetch(), true, flags: JSON_THROW_ON_ERROR);
        self::assertIsArray($data);
        self::assertIsArray($data['pairs']);
        self::assertIsArray($data['pairs'][0]);
        self::assertSame("caf\u{FFFD}", $data['pairs'][0]['error']);
        self::assertIsArray($data['pairs'][0]['changes']);
        self::assertIsArray($data['pairs'][0]['changes'][0]);
        self::assertSame('<info>x</info>', $data['pairs'][0]['changes'][0]['reason']);
    }

    public function testConsoleNeutralizesMarkupAndEscapeSequences(): void
    {
        $output = new BufferedOutput();
        (new ConsoleReporter())->report($this->report("<info>x</info>\e]0;owned\x07", "\e[2Jcleared"), $output);

        $text = $output->fetch();
        self::assertStringNotContainsString("\e", $text);
        self::assertStringNotContainsString("\x07", $text);
        self::assertStringContainsString('<info>x</info>', $text);
        self::assertStringContainsString('?[2Jcleared', $text);
    }

    public function testPackageNameRejectsTrailingNewline(): void
    {
        self::assertTrue(PackageName::isValid('acme/demo'));
        self::assertFalse(PackageName::isValid("acme/demo\n"));
    }

    private function report(string $reason, string $error): AuditReport
    {
        $change = [
            'context' => 'class', 'level' => 'major', 'location' => '/a.php',
            'target' => 'A', 'reason' => $reason, 'code' => 'V001',
        ];
        $pair = new PairResult('1.0.0', '1.0.1', BumpLevel::Patch, BumpLevel::Major, Verdict::Violation, [$change], $error);

        return new AuditReport('acme/demo', 'test', new AuditOptions(), [$pair], []);
    }
}
