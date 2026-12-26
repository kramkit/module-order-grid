<?php

declare(strict_types=1);

namespace KramKit\OrderGrid\Test\Unit\Partial;

use KramKit\OrderGrid\Console\PartialIndexCommand;
use KramKit\OrderGrid\Cron\RefreshPartial;
use KramKit\OrderGrid\Model\Partial\Manager;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Console\Tester\CommandTester;

class CommandTest extends TestCase
{
    public function testDefaultStatusDisplaysSummary(): void
    {
        $manager = $this->createMock(Manager::class);
        $manager->expects(self::once())->method('status')->willReturn(['state' => 'disabled', 'rows' => 0]);
        $tester = new CommandTester(new PartialIndexCommand($manager));

        self::assertSame(0, $tester->execute([]));
        self::assertStringContainsString("state: disabled\n", $tester->getDisplay());
        self::assertStringContainsString("rows: 0\n", $tester->getDisplay());
    }

    public function testBuildAndRebuildPassTheLimitAndRestartFlag(): void
    {
        $manager = $this->createMock(Manager::class);
        $manager->expects(self::exactly(2))->method('build')
            ->willReturnCallback(static function (bool $restart, ?int $batches): array {
                self::assertSame($restart ? 100000 : null, $batches);
                return ['state' => 'building'];
            });
        $tester = new CommandTester(new PartialIndexCommand($manager));
        self::assertSame(0, $tester->execute(['action' => 'build']));
        self::assertSame(0, $tester->execute(['action' => 'rebuild', '--batches' => '100000']));
    }

    public function testRefreshAndDisableDispatchToManager(): void
    {
        $manager = $this->createMock(Manager::class);
        $manager->expects(self::once())->method('refresh')->with(1)->willReturn(['state' => 'ready']);
        $manager->expects(self::once())->method('disable')->willReturn(['state' => 'disabled']);
        $tester = new CommandTester(new PartialIndexCommand($manager));
        self::assertSame(0, $tester->execute(['action' => 'refresh', '--batches' => '1']));
        self::assertSame(0, $tester->execute(['action' => 'disable']));
    }

    public function testInvalidInputsDoNotCallManager(): void
    {
        $manager = $this->createMock(Manager::class);
        $manager->expects(self::never())->method('build');
        $manager->expects(self::never())->method('status');
        $tester = new CommandTester(new PartialIndexCommand($manager));
        foreach (['0', '100001', '-1', '1.5', 'abc'] as $value) {
            self::assertSame(2, $tester->execute(['action' => 'build', '--batches' => $value]));
        }
        self::assertSame(2, $tester->execute(['action' => 'status', '--batches' => '1']));
        self::assertSame(2, $tester->execute(['action' => 'unknown']));
    }

    public function testFailureReturnsNonzeroAndCronCallsTick(): void
    {
        $manager = $this->createMock(Manager::class);
        $manager->method('status')->willThrowException(new \RuntimeException('Cannot read index'));
        $manager->expects(self::once())->method('tick');
        $tester = new CommandTester(new PartialIndexCommand($manager));
        self::assertSame(1, $tester->execute([]));
        self::assertStringContainsString('Cannot read index', $tester->getDisplay());
        (new RefreshPartial($manager))->execute();
    }
}
