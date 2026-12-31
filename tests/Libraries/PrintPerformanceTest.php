<?php

declare(strict_types=1);

namespace Tests\Libraries;

use App\Libraries\Print_performance;
use App\Libraries\Print_shop;
use App\Models\Print_job_event;
use App\Models\Printjob;
use CodeIgniter\Test\CIUnitTestCase;
use CodeIgniter\Test\DatabaseTestTrait;
use CodeIgniter\Test\FeatureTestTrait;
use Config\OSPOS;
use DomainException;
use Tests\Controllers\SignsInTrait;

require_once __DIR__ . '/../Controllers/SignsInTrait.php';

/**
 * Job difficulty and who gets the credit for finished print jobs.
 *
 * @internal
 */
final class PrintPerformanceTest extends CIUnitTestCase
{
    use DatabaseTestTrait;
    use FeatureTestTrait;
    use SignsInTrait;

    protected $migrate     = true;
    protected $migrateOnce = true;
    protected $refresh     = false;
    protected $namespace;
    private Print_shop $shop;
    private int $tendai;
    private int $rudo;

    protected function setUp(): void
    {
        parent::setUp();
        helper(['locale']);
        config(OSPOS::class)->update_settings();
        $this->beginIsolation();
        $this->shop   = new Print_shop();
        $this->tendai = $this->insertEmployee(['first_name' => 'Tendai', 'username' => 'perf1', 'email' => 'a@test.com'], ['home', 'printjobs']);
        $this->rudo   = $this->insertEmployee(['first_name' => 'Rudo', 'username' => 'perf2', 'email' => 'b@test.com'], ['home', 'printjobs']);
    }

    protected function tearDown(): void
    {
        $this->endIsolation();
        parent::tearDown();
    }

    public function testHardJobsCountForMoreThanEasyOnes(): void
    {
        $this->finished($this->tendai, 9);
        $this->finished($this->rudo, 2);
        $this->finished($this->rudo, 3);
        $this->finished($this->rudo, null);
        $this->shop->accept($this->job(), $this->rudo, 5);

        [$first, $second] = $this->workersToday();
        $this->assertSame([$this->tendai, 9, 1], [$first['id'], $first['points'], count($first['finished'])]);
        $this->assertSame([$this->rudo, 5, 3, 2, 1], [$second['id'], $second['points'], count($second['finished']), $second['scored'], count($second['open'])]);
        $this->assertSame(2.5, $second['average_difficulty']);
        $this->assertEqualsWithDelta(9 / 14 * 100, $first['share'], 0.01);
    }

    public function testCollectionDoesNotMoveTheDayAJobWasFinished(): void
    {
        $id = $this->finished($this->tendai, 4);
        model(Printjob::class)->update($id, ['completed_at' => '2031-01-01 09:00:00']);
        $this->shop->changeStatus($id, 'collected', $this->rudo);
        $this->assertSame('2031-01-01 09:00:00', model(Printjob::class)->find($id)->completed_at);

        // Reopened and finished again: the later time counts.
        $this->shop->changeStatus($id, 'printing', $this->tendai);
        $this->shop->changeStatus($id, 'ready', $this->tendai);
        $this->assertStringStartsWith(date('Y-m-d'), model(Printjob::class)->find($id)->completed_at);
    }

    public function testScoresStayBetweenOneAndTenAndAreLogged(): void
    {
        $id = $this->job();

        foreach ([0, 11, -1] as $score) {
            $this->assertRefused(fn () => $this->shop->accept($id, $this->tendai, $score));
        }
        $this->assertNull(model(Printjob::class)->find($id)->accepted_at);

        $this->shop->accept($id, $this->tendai, 4);
        $this->shop->setDifficulty($id, 7, $this->rudo);
        $notes = array_column(model(Print_job_event::class)->where(['print_job_id' => $id, 'event' => 'difficulty'])->orderBy('id')->findAll(), 'note');
        $this->assertSame(['4 out of 10', '4 → 7 out of 10'], $notes);
        $this->assertSame($this->rudo, (int) model(Printjob::class)->find($id)->difficulty_by);
    }

    public function testAWorkerCannotRaiseTheScoreOfAFinishedJob(): void
    {
        $id = $this->finished($this->tendai, 3);
        $this->assertRefused(fn () => $this->shop->setDifficulty($id, 10, $this->tendai));
        $this->shop->setDifficulty($id, 5, 1, true);
        $this->assertSame(5, (int) model(Printjob::class)->find($id)->difficulty);

        $unscored = $this->finished($this->tendai, null);
        $this->shop->setDifficulty($unscored, 6, $this->tendai);
        $this->assertSame(6, (int) model(Printjob::class)->find($unscored)->difficulty);
    }

    public function testOnlyManagersSeeTheNumbers(): void
    {
        $this->finished($this->tendai, 9);
        $this->finished($this->rudo, 2);
        $till = $this->insertEmployee(['username' => 'perf3', 'email' => 'c@test.com'], ['home', 'printjobs', 'sales']);

        foreach ([$this->rudo, $till] as $person) {
            $this->signIn($person);
            $this->get('/printjobs/performance')->assertRedirect();
        }

        $this->signIn(1);
        $body = $this->get('/printjobs/performance')->getBody();
        $this->assertStringContainsString('Tendai', $body);
        $this->assertStringContainsString('Rudo', $body);
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function workersToday(): array
    {
        return array_values(array_filter(
            (new Print_performance())->workers(date('Y-m-d'), date('Y-m-d')),
            fn (array $worker): bool => in_array($worker['id'], [$this->tendai, $this->rudo], true),
        ));
    }

    private function job(): int
    {
        return (int) $this->shop->create(['job_type' => 'banner'], 1)->id;
    }

    private function finished(int $worker, ?int $difficulty): int
    {
        $id = $this->job();
        $this->shop->accept($id, $worker, $difficulty);
        $this->shop->changeStatus($id, 'ready', $worker);

        return $id;
    }

    private function assertRefused(callable $action): void
    {
        try {
            $action();
        } catch (DomainException) {
            $this->addToAssertionCount(1);

            return;
        }
        $this->fail('This should have been refused.');
    }
}
