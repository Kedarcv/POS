<?php

declare(strict_types=1);

namespace Tests\Libraries;

use App\Libraries\Print_shop;
use App\Libraries\Print_workload;
use App\Models\Notification;
use CodeIgniter\Test\CIUnitTestCase;
use CodeIgniter\Test\DatabaseTestTrait;
use CodeIgniter\Test\FeatureTestTrait;
use Config\OSPOS;
use DomainException;
use Tests\Controllers\SignsInTrait;

require_once __DIR__ . '/../Controllers/SignsInTrait.php';

/**
 * Who is free, who gets the next job, and the alert that person sees.
 *
 * @internal
 */
final class PrintWorkloadTest extends CIUnitTestCase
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
    private int $office;

    protected function setUp(): void
    {
        parent::setUp();
        helper(['locale']);
        config(OSPOS::class)->update_settings();
        $this->beginIsolation();
        $db = db_connect();
        $db->table('print_jobs')->update(['status' => 'cancelled'], '1 = 1');
        $this->shop   = new Print_shop();
        $this->tendai = $this->insertEmployee(['first_name' => 'Tendai', 'username' => 'load1', 'email' => 'a@test.com'], ['home', 'printjobs']);
        $this->rudo   = $this->insertEmployee(['first_name' => 'Rudo', 'username' => 'load2', 'email' => 'b@test.com'], ['home', 'printjobs']);
        $this->office = $this->insertEmployee(['first_name' => 'Office', 'username' => 'load3', 'email' => 'c@test.com'], ['home', 'printjobs', 'sales', 'reports_employees', 'reports']);
    }

    protected function tearDown(): void
    {
        $this->endIsolation();
        parent::tearDown();
    }

    public function testTheNextJobGoesToWhoeverHasTheLeastWork(): void
    {
        $this->assertSame($this->rudo, $this->suggested()['id'], 'Both are free, so by name');

        $hard = $this->job($this->rudo, 9);
        $this->assertSame([$this->tendai, Print_workload::FREE], [$this->suggested()['id'], $this->suggested()['state']]);

        // Two easy jobs weigh less than one hard one.
        $this->job($this->tendai, 2);
        $this->job($this->tendai, 2);
        $this->assertSame([$this->tendai, 2, 4, Print_workload::WAITING], [$this->suggested()['id'], $this->suggested()['jobs'], $this->suggested()['load'], $this->suggested()['state']]);

        $this->shop->changeStatus($hard, 'printing', $this->rudo);
        $rudo = $this->person($this->rudo);
        $this->assertSame([Print_workload::BUSY, $hard], [$rudo['state'], (int) $rudo['current'][0]->id]);

        // Finished work is off their hands, but counts when both are free.
        $this->shop->changeStatus($hard, 'ready', $this->rudo);
        $this->assertSame([$this->rudo, Print_workload::FREE, 9], [$this->suggested()['id'], $this->suggested()['state'], $this->suggested()['done_today']]);
    }

    public function testPeopleOnLeaveAndManagersAreNotSuggested(): void
    {
        db_connect()->table('employee_leave')->insert(['person_id' => $this->rudo, 'leave_type' => 'sick', 'start_date' => date('Y-m-d'), 'end_date' => date('Y-m-d'), 'status' => 'approved']);
        $this->job($this->tendai, 10);
        $this->assertSame($this->tendai, $this->suggested()['id']);
        $this->assertSame(Print_workload::LEAVE, $this->person($this->rudo)['state']);
        $this->assertSame(Print_workload::FREE, $this->person($this->office)['state']);
    }

    public function testOnlyThePersonChosenIsAlertedUntilTheyAnswer(): void
    {
        $id    = $this->job($this->tendai, 4);
        $alert = model(Notification::class)->getUnanswered($this->tendai);
        $this->assertSame([$id, 1], [(int) $alert->job_id, (int) $alert->can_accept]);
        $this->assertStringNotContainsString('difficulty', $alert->message);
        $this->assertSame(0, model(Notification::class)->getUnreadCount($this->rudo));

        // Given to somebody else: the first alert goes away and they are told.
        $this->shop->assign($id, $this->rudo, $this->office);
        $this->assertNull(model(Notification::class)->getUnanswered($this->tendai));
        $this->assertSame(1, model(Notification::class)->getUnreadCount($this->tendai));
        $this->assertNotNull(model(Notification::class)->getUnanswered($this->rudo));

        // Saving the same person again does not ring twice.
        $before = model(Notification::class)->getLatestId($this->rudo);
        $this->shop->assign($id, $this->rudo, $this->office);
        $this->assertSame($before, model(Notification::class)->getLatestId($this->rudo));

        $this->assertRefused(fn () => $this->shop->accept($id, $this->tendai));
        $this->shop->accept($id, $this->rudo);
        $this->assertNull(model(Notification::class)->getUnanswered($this->rudo));
    }

    public function testFinishedJobsStopAlerting(): void
    {
        $id = $this->job($this->tendai, null);
        $this->shop->changeStatus($id, 'cancelled', $this->office, 'Customer changed their mind');
        $this->assertNull(model(Notification::class)->getUnanswered($this->tendai));
    }

    public function testJobsOnlyGoToPeopleWhoCanSeeThem(): void
    {
        $cashier = $this->insertEmployee(['username' => 'load4', 'email' => 'd@test.com'], ['home', 'sales']);
        $this->assertRefused(fn () => $this->job($cashier, 3));
        $id = $this->job(null, 3);
        $this->assertRefused(fn () => $this->shop->assign($id, $cashier, $this->office));
        $this->assertNotContains($cashier, array_column((new Print_workload())->people(), 'id'));
    }

    public function testTheOfficeSeesWhoIsFreeAndOperatorsDoNot(): void
    {
        $id = $this->job(null, 3);
        $this->signIn($this->office);
        $page = $this->get('printjobs');
        $page->assertSee('Who is available');
        $page->assertSee('suggested');
        $this->get("printjobs/view/{$id}")->assertSee('suggested');
        $this->get("printjobs/edit/{$id}")->assertSee('suggested');
        $this->get('printjobs/new')->assertSee('suggested');

        $this->signIn($this->tendai);
        $page = $this->get('printjobs');
        $page->assertOK();
        $page->assertDontSee('Who is available');
        $page->assertSee('Accept job');
    }

    public function testTheBrowserIsToldAboutTheJob(): void
    {
        $id = $this->job($this->tendai, 3);
        $this->signIn($this->tendai);
        $answer = json_decode($this->get('notifications/unread_count')->getJSON(), true);
        $answer = is_string($answer) ? json_decode($answer, true) : $answer;
        $this->assertSame($id, (int) $answer['assigned']['job_id']);
    }

    private function suggested(): array
    {
        return array_values(array_filter((new Print_workload())->people(), static fn (array $person): bool => $person['suggested']))[0];
    }

    private function person(int $id): array
    {
        return array_values(array_filter((new Print_workload())->people(), static fn (array $person): bool => $person['id'] === $id))[0];
    }

    private function job(?int $worker, ?int $difficulty): int
    {
        $input = ['job_type' => 'flyer', 'quantity' => 10, 'assigned_to' => $worker];

        return (int) $this->shop->create($difficulty === null ? $input : $input + ['difficulty' => $difficulty], $this->office)->id;
    }

    private function assertRefused(callable $change): void
    {
        try {
            $change();
        } catch (DomainException) {
            $this->addToAssertionCount(1);

            return;
        }
        $this->fail('This should have been refused.');
    }
}
