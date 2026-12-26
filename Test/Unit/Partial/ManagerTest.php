<?php

declare(strict_types=1);

namespace KramKit\OrderGrid\Test\Unit\Partial;

use KramKit\OrderGrid\Model\Fulfillment;
use KramKit\OrderGrid\Model\Partial\ChangeCapture;
use KramKit\OrderGrid\Model\Partial\Manager;
use KramKit\OrderGrid\Model\Partial\Storage;
use KramKit\OrderGrid\Model\Partial\Writer;
use Magento\Framework\DB\Adapter\AdapterInterface;
use Magento\Framework\DB\Select;
use Magento\Framework\Exception\LocalizedException;
use Magento\Framework\Lock\LockManagerInterface;
use PHPUnit\Framework\TestCase;

#[\PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations]
class ManagerTest extends TestCase
{
    /** @var Storage */
    private Storage $storage;
    /** @var ChangeCapture */
    private ChangeCapture $capture;
    /** @var Fulfillment */
    private Fulfillment $fulfillment;
    /** @var Writer */
    private Writer $writer;
    /** @var LockManagerInterface */
    private LockManagerInterface $locks;
    /** @var AdapterInterface */
    private AdapterInterface $db;
    /** @var Manager */
    private Manager $manager;

    protected function setUp(): void
    {
        $this->storage = $this->createMock(Storage::class);
        $this->capture = $this->createMock(ChangeCapture::class);
        $this->fulfillment = $this->createMock(Fulfillment::class);
        $this->writer = $this->createMock(Writer::class);
        $this->locks = $this->createMock(LockManagerInterface::class);
        $this->db = $this->createMock(AdapterInterface::class);
        $select = $this->createMock(Select::class);
        $select->method('from')->willReturnSelf();
        $select->method('where')->willReturnSelf();
        $this->db->method('select')->willReturn($select);
        $this->storage->method('connection')->willReturn($this->db);
        $this->storage->method('table')->willReturnCallback(static fn (string $name): string => $name);
        $this->fulfillment->method('remaining')->willReturn('rule');
        $this->manager = new Manager($this->storage, $this->capture, $this->fulfillment, $this->writer, $this->locks);
    }

    public function testBuildResumesSavedCursorWithoutInstallingCapture(): void
    {
        $state = $this->state('building', 100, 300);
        $this->storage->method('state')->willReturn($state);
        $this->storage->method('signature')->with('rule')->willReturn('signature');
        $this->locks->method('lock')->willReturn(true);
        $this->locks->expects(self::once())->method('unlock');
        $this->capture->expects(self::never())->method('install');
        $this->writer->expects(self::once())->method('advance')->with(100, 300)->willReturn(200);
        $this->writer->expects(self::never())->method('upperBound');
        $this->writer->expects(self::never())->method('refresh');
        self::assertSame('live', $this->manager->build(false, 1)['Filter']);
    }

    public function testBusyLockDoesNotStartWork(): void
    {
        $this->locks->expects(self::exactly(2))->method('lock')->willReturn(false);
        $this->locks->expects(self::never())->method('unlock');
        $this->storage->expects(self::never())->method('state');
        $this->manager->tick();
        $this->expectException(LocalizedException::class);
        $this->manager->build();
    }

    public function testCronUsesAtMostFiveBatches(): void
    {
        $this->storage->method('state')->willReturn($this->state('ready'));
        $this->storage->method('signature')->willReturn('signature');
        $this->locks->method('lock')->willReturn(true);
        $this->locks->expects(self::once())->method('unlock');
        $this->writer->expects(self::exactly(5))->method('refresh')->willReturn(1);
        $this->manager->tick();
    }

    public function testDisabledCronDoesNotInitializeOrWrite(): void
    {
        $this->storage->method('state')->willReturn([]);
        $this->storage->expects(self::never())->method('signature');
        $this->capture->expects(self::never())->method('install');
        $this->writer->expects(self::never())->method('advance');
        $this->writer->expects(self::never())->method('refresh');
        $this->locks->method('lock')->willReturn(true);
        $this->locks->expects(self::once())->method('unlock');
        $this->manager->tick();
    }

    public function testStaleFingerprintFallsBackToLiveAndCronDoesNotWrite(): void
    {
        $this->storage->method('state')->willReturn($this->state('ready'));
        $this->storage->method('signature')->willReturn('changed');
        $this->locks->method('lock')->willReturn(true);
        $this->writer->expects(self::never())->method('refresh');
        self::assertSame('live', $this->manager->status()['Filter']);
        $this->manager->tick();
    }

    public function testFailureReleasesLock(): void
    {
        $this->storage->method('state')->willReturn($this->state('ready'));
        $this->storage->method('signature')->willReturn('signature');
        $this->locks->method('lock')->willReturn(true);
        $this->locks->expects(self::once())->method('unlock');
        $this->writer->method('refresh')->willThrowException(new \RuntimeException('write failed'));
        $this->expectExceptionMessage('write failed');
        $this->manager->refresh(1);
    }

    private function state(string $phase, int $last = 0, int $target = 0): array
    {
        return ['phase' => $phase, 'signature' => 'signature', 'last_id' => $last, 'target_id' => $target];
    }
}
