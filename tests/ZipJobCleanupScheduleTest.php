<?php

declare(strict_types=1);

namespace BitApps\FM\Tests;

use BitApps\FM\Providers\FileManager\Zip\ZipJobCleanup;
use BitApps\FM\Providers\FileManager\Zip\ZipJobCleanupSchedule;
use BitApps\FM\Providers\FileManager\Zip\ZipJobId;
use BitApps\FM\Providers\FileManager\Zip\ZipJobRecord;
use BitApps\FM\Providers\FileManager\Zip\ZipJobStore;
use Mockery;
use WP_Mock;
use WP_Mock\Functions;

/**
 * When cleanup runs: the daily cron event, the start-time throttle, deactivate and uninstall (single site and network).
 *
 * @internal
 *
 * @coversNothing
 */
final class ZipJobCleanupScheduleTest extends ZipJobTestCase
{
    private const SITE_IDS = [1, 2];

    private int $storeCalls = 0;

    protected function setUp(): void
    {
        parent::setUp();
        WP_Mock::setUp();
    }

    protected function tearDown(): void
    {
        $this->addToAssertionCount(Mockery::getContainer()->mockery_getExpectationCount());
        WP_Mock::tearDown();
        parent::tearDown();
    }

    public function testRegisterHooksTheCronActionAndSchedulesItOnce(): void
    {
        $schedule = $this->schedule();
        WP_Mock::expectActionAdded(ZipJobCleanupSchedule::CRON_HOOK, [$schedule, 'run']);
        WP_Mock::userFunction('wp_next_scheduled', ['args' => [ZipJobCleanupSchedule::CRON_HOOK], 'times' => 1, 'return' => false]);
        WP_Mock::userFunction('wp_schedule_event', [
            'args'  => [Functions::type('int'), ZipJobCleanupSchedule::RECURRENCE, ZipJobCleanupSchedule::CRON_HOOK],
            'times' => 1,
        ]);

        $schedule->register();
    }

    public function testAnExistingCronEventIsNotScheduledAgain(): void
    {
        WP_Mock::userFunction('wp_next_scheduled', ['times' => 1, 'return' => 1700000000]);
        WP_Mock::userFunction('wp_schedule_event', ['times' => 0]);

        $this->schedule()->schedule();
    }

    public function testRunIfDueCleansAndSetsTheThrottle(): void
    {
        $this->saveOldRecord();
        WP_Mock::userFunction('get_transient', ['args' => [ZipJobCleanupSchedule::LAST_RUN_KEY], 'return' => false]);
        WP_Mock::userFunction('set_transient', [
            'args'  => [ZipJobCleanupSchedule::LAST_RUN_KEY, Functions::type('int'), ZipJobCleanupSchedule::THROTTLE_SECONDS],
            'times' => 1,
        ]);

        $this->schedule()->runIfDue();

        $this->assertSame([], $this->records->all());
    }

    public function testRunIfDueSkipsWhenTheLastRunIsRecent(): void
    {
        $this->saveOldRecord();
        WP_Mock::userFunction('get_transient', ['return' => time()]);
        WP_Mock::userFunction('set_transient', ['times' => 0]);

        $this->schedule()->runIfDue();

        $this->assertCount(1, $this->records->all());
        $this->assertSame(0, $this->storeCalls);
    }

    public function testDeactivateDeletesAllJobsAndClearsTheScheduleOfTheCurrentSite(): void
    {
        $this->startJob();
        $this->expectSitePurges(1);

        $this->schedule()->deactivate(false);

        $this->assertSame([], $this->records->all());
        $this->assertDirectoryDoesNotExist($this->jobsDir);
        $this->assertSame(1, $this->storeCalls);
    }

    public function testNetworkDeactivateCleansEverySite(): void
    {
        $this->startJob();
        $this->expectNetwork();
        $this->expectSitePurges(\count(self::SITE_IDS));

        $this->schedule()->deactivate(true);

        $this->assertSame([], $this->records->all());
        $this->assertSame(\count(self::SITE_IDS), $this->storeCalls);
    }

    public function testNetworkDeactivateOnASingleSiteInstallCleansTheSite(): void
    {
        WP_Mock::userFunction('is_multisite', ['return' => false]);
        $this->expectSitePurges(1);

        $this->schedule()->deactivate(true);

        $this->assertSame(1, $this->storeCalls);
    }

    public function testUninstallDeletesRecordsAndTheJobsFolder(): void
    {
        $this->startJob(self::USER_A);
        $this->startJob(self::USER_B);
        WP_Mock::userFunction('is_multisite', ['return' => false]);
        $this->expectSitePurges(1);

        $this->schedule()->uninstall();

        $this->assertSame([], $this->records->all());
        $this->assertDirectoryDoesNotExist($this->jobsDir);
    }

    public function testUninstallOnANetworkCleansEverySite(): void
    {
        $this->startJob();
        $this->expectNetwork();
        $this->expectSitePurges(\count(self::SITE_IDS));

        $this->schedule()->uninstall();

        $this->assertSame([], $this->records->all());
        $this->assertDirectoryDoesNotExist($this->jobsDir);
        $this->assertSame(\count(self::SITE_IDS), $this->storeCalls);
    }

    /**
     * Returns a schedule over the test store that counts how often the store is asked for.
     */
    private function schedule(): ZipJobCleanupSchedule
    {
        return new ZipJobCleanupSchedule(function (): ZipJobStore {
            ++$this->storeCalls;

            return $this->store;
        });
    }

    /**
     * Stores a failed job record older than the cleanup age.
     */
    private function saveOldRecord(): void
    {
        $then   = time() - ZipJobCleanup::MAX_AGE_SECONDS - 5;
        $record = ZipJobRecord::create(ZipJobId::generate(), self::USER_A, 'f.zip', $then, $this->root, self::TARGETS);
        $this->store->save($record->withStatus(ZipJobRecord::FAILED, $then));
    }

    /**
     * Expects a multisite network of SITE_IDS, each switched to and restored once.
     */
    private function expectNetwork(): void
    {
        $sites = \count(self::SITE_IDS);
        WP_Mock::userFunction('is_multisite', ['return' => true]);
        WP_Mock::userFunction('get_current_network_id', ['return' => 1]);
        WP_Mock::userFunction('get_sites', [
            'args'   => [['fields' => 'ids', 'number' => 0, 'network_id' => 1]],
            'times'  => 1,
            'return' => self::SITE_IDS,
        ]);
        WP_Mock::userFunction('switch_to_blog', ['times' => $sites]);
        WP_Mock::userFunction('restore_current_blog', ['times' => $sites]);
    }

    /**
     * Expects the cron event and the throttle to be cleared the given number of times.
     */
    private function expectSitePurges(int $times): void
    {
        WP_Mock::userFunction('wp_clear_scheduled_hook', ['args' => [ZipJobCleanupSchedule::CRON_HOOK], 'times' => $times]);
        WP_Mock::userFunction('delete_transient', ['args' => [ZipJobCleanupSchedule::LAST_RUN_KEY], 'times' => $times]);
    }
}
