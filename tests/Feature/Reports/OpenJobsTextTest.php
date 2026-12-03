<?php

namespace Tests\Feature\Reports;

use App\Models\Automation;
use App\Models\AutomationEvent;
use App\Models\Franchise;
use App\Models\SocialConnection;
use App\Models\WhatsAppMessage;
use App\Models\WhatsAppNumber;
use App\Models\WorkizJob;
use App\Support\Automations\ActionRunner;
use App\Support\Reports\Texts\DailyTexts;
use App\Support\Reports\Texts\OpenJobs;
use App\Support\Social\SocialProvider;
use App\Support\Social\WhatsAppPeriodReports;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Tests\Concerns\BuildsTenants;
use Tests\TestCase;

/**
 * Merav, 2026-12-02: "i need you to generate those lists every 3 hours between 7am to 8pm", and
 * "you need to update the list by yourself from workiz". Her Workiz "Open Jobs" view, read live at
 * each run, a message per Workiz account, each technician with "#job - Client" a line.
 */
class OpenJobsTextTest extends TestCase
{
    use BuildsTenants;
    use RefreshDatabase;

    private array $t;

    private Franchise $sister;

    protected function setUp(): void
    {
        parent::setUp();
        config(['services.meta.whatsapp_token' => 'a-token-for-the-fake']);
        $this->t = $this->provisionTenant('A1-Group');
        $f = $this->t['franchise'];
        $this->inTenant($this->t['org'], function () use ($f) {
            $this->sister = Franchise::query()->create(['organization_id' => $this->t['org']->id, 'company_id' => $f->company_id, 'name' => 'Sister',
                'timezone' => 'America/New_York', 'currency' => 'USD', 'is_active' => true]);
            $web = new SocialConnection;
            $web->forceFill(['organization_id' => $this->t['org']->id, 'scope_type' => SocialConnection::SCOPE_COMPANY, 'scope_id' => $this->t['company']->id,
                'provider' => SocialProvider::WorkizWeb->value, 'remote_id' => $this->t['company']->id, 'display_name' => 'Workiz web login']);
            $web->connect(['cookies' => ['sendajob_sessid' => 's'], 'user_id' => '1', 'account_id' => '2',
                'accounts' => ['main' => $f->id, '701' => $f->id, '702' => $this->sister->id]]);
            $web->forceFill(['status' => 'connected'])->save();
            // EzBizi's copy names each job's crew (Workiz's view sends ids).
            foreach ([['500001', $f->id, [['id' => 1, 'Name' => 'Ada Tech']]], ['500002', $f->id, [['id' => 1, 'Name' => 'Ada Tech']]],
                ['500003', $f->id, [['id' => 1, 'Name' => 'Ada Tech'], ['id' => 2, 'Name' => 'Bo Tech']]], ['500004', $f->id, []],
                ['600001', $this->sister->id, [['id' => 3, 'Name' => 'Eve Tech']]]] as [$serial, $branch, $team]) {
                WorkizJob::query()->create(['franchise_id' => $branch, 'remote_id' => 'R'.$serial, 'serial_id' => $serial, 'status' => 'Pending',
                    'payload' => ['FirstName' => 'Old', 'LastName' => 'Name', 'JobTotalPrice' => 250, 'JobAmountDue' => 0, 'Team' => $team, 'Tags' => []], 'synced_at' => now()]);
            }
            DB::table('workiz_team_members')->insert(['id' => (string) Str::uuid(), 'organization_id' => $this->t['org']->id, 'franchise_id' => $f->id,
                'remote_id' => '9', 'name' => 'New Tech', 'payload' => '{}', 'synced_at' => now(), 'created_at' => now(), 'updated_at' => now()]);
        });
    }

    /** Workiz's view as the page reads it: a page of 3, then a page of 2. */
    private function fakeWorkiz(?int $status = null): void
    {
        $row = fn (string $serial, string $account, string $name, string $techs, string $first) => ['jobSerial' => $serial, 'accountId' => $account,
            'subAccount' => $name, 'techIds' => $techs, 'firstName' => $first, 'lastName' => 'Lee', 'clientCompanyName' => ''];
        Http::fake(function (Request $request) use ($row, $status) {
            if (str_contains($request->url(), 'custom-job-view/get-view')) {
                if ($status !== null) {
                    return Http::response('', $status);
                }
                parse_str((string) parse_url($request->url(), PHP_URL_QUERY), $q);
                // Merav's second list asks by status: Submitted (dated), then Pending (tagged or not).
                $asked = $request['query']['status']['is any of'][0] ?? null;
                $dated = fn (string $serial, ?string $date, string $tags = '[]') => ['jobDate' => $date, 'tags' => $tags, 'status' => $asked] + $row($serial, '701', 'A1 Chimney - NJ', '[1]', 'Fay');
                if ($asked !== null) {
                    return Http::response(['total' => $asked === 'Submitted' ? 4 : 2, 'data' => $asked === 'Submitted'
                        ? [$dated('500103', '2026-12-03T14:00:00.000Z'), $dated('500102', '2026-12-02T23:00:00.000Z'), $dated('500101', '2026-12-01T15:00:00.000Z'), $dated('500104', null)]
                        : [$dated('500201', '2026-11-20T15:00:00.000Z'), $dated('500202', '2026-11-20T15:00:00.000Z', '["ON MONDAY"]')]]);
                }

                // As Workiz: pages from 1, and page 0 is page 1 again.
                return Http::response(['total' => 6, 'data' => (int) $q['page'] <= 1
                    ? [$row('500002', '701', 'A1 Chimney - NJ', '[1]', 'Cy'), $row('500001', '701', 'A1 Chimney - NJ', '[1]', 'Ann'), $row('500003', '701', 'A1 Chimney - NJ', '[1,2]', 'Bea')]
                    : [$row('500009', '701', 'A1 Chimney - NJ', '[9]', 'Dan'), $row('600001', '702', 'A1 Chimney - OH', '[3]', 'Eve'), $row('500010', '701', 'A1 Chimney - NJ', '[4]', 'Sub')]]);
            }
            // The account switcher: the login's master is Nationwide (not listed), NJ and OH are sub-accounts; Workiz will not switch into 703.
            if (str_ends_with($request->url(), '/ajaxc/franchise/')) {
                $sub = fn (string $fid, string $name) => ['fid' => $fid, 'invite_status' => '1', 'status' => '1', 'account_status' => 'active', 'account_custom_name' => $name];

                return Http::response(['flag' => true, 'data' => [$sub('701', 'A1 Chimney - NJ'), $sub('702', 'A1 Chimney - OH'), $sub('703', 'A1 Chimney - NY')]]);
            }
            // Settings › Team: Ada and Bo are users; 4 is a Subcontractor (is_login "0", Workiz's user type).
            if (str_ends_with($request->url(), '/ajaxc/team/')) {
                return Http::response(['flag' => true, 'data' => [['id' => '1', 'is_login' => '1'], ['id' => '2', 'is_login' => '1'], ['id' => '4', 'is_login' => '0']]]);
            }
            if (str_ends_with($request->url(), '/ajaxc/account/getInfo/')) {
                return Http::response(['flag' => true, 'data' => ['account_name' => 'A1 Chimney - Nationwide']]);
            }
            if (str_ends_with($request->url(), '/ajaxc/franchise/franchiseLogin/')) {
                return Http::response(['flag' => ! in_array($request['acid'], ['700', '703'], true)]);
            }
            // Workiz › Messages: one client waiting, one answered, a team chat, a STOP.
            if (str_contains($request->url(), '/ajaxc/messaging/headers/')) {
                $talk = fn (string $name, string $text, string $way, string $menu = 'Client') => ['name' => $name, 'phone' => '2015550100', 'message_plain' => $text,
                    'last_message_direction' => $way, 'menu_type' => $menu, 'is_archived' => 0, 'timestamp' => '2026-12-02 09:15:00'];

                return Http::response(['flag' => true, 'has_more' => false, 'data' => [$talk('Gil Ray', 'Can you call me about Job #500101?', 'incoming'),
                    $talk('Ted Ash', 'Thanks!', 'outgoing'), $talk('Crew', 'On my way', 'incoming', 'Tech'), $talk('Sam Oak', 'STOP', 'incoming'),
                    $talk('Di Fox', 'The cardholder disputed this charge with their bank, and the bank decided to return the payment to them.', 'incoming'),
                    $talk('Al Bay', "We regret to inform you that the following dispute was not resolved in your business's favor: Client: Al Bay", 'incoming')]]);
            }
            if (str_contains($request->url(), 'app.workiz.com')) {
                return Http::response(['flag' => true]);
            }

            return str_ends_with($request->url(), '/media') ? Http::response(['id' => 'MEDIA-1']) : Http::response(['messages' => [['id' => 'wamid.'.Str::random(10)]]]);
        });
    }

    public function test_read_live_a_message_per_account_each_technician_and_its_jobs(): void
    {
        $this->fakeWorkiz();
        $this->inTenant($this->t['org'], function () {
            $day = CarbonImmutable::parse('2026-12-02 13:00:00', 'America/New_York');
            $messages = app(DailyTexts::class)->messages('open_jobs', 'A1-Group', $this->t['org'], $day);

            $this->assertSame(['A1 Chimney - NJ', 'A1 Chimney - OH'], array_column($messages, 2));
            $this->assertSame("\u{2757} A1 Chimney - NJ · Open jobs · Wed, Dec 2, 1:00 PM", $messages[0][0]);
            $lines = explode("\n", $messages[0][1]);
            $this->assertSame("ATTENTION \u{2757}\u{FE0F}", $lines[0]);
            // Merav's header, 12-03 13:54Z.
            $this->assertSame(["ATTENTION \u{2757}\u{FE0F}", '', 'The system shows that the following Jobs are still open. Please close them or post an update today.',
                '(if you already sent the closings, please ignore.)', '', 'Area managers, please make sure all jobs are closed or updated by the end of the day.', ''], array_slice($lines, 0, 7));
            // Workiz's names, read now; the crew from EzBizi's copy, or by Workiz id for a job the copy has not got yet.
            // #500010 is a subcontractor's only (Merav 12-03): not on the list.
            $this->assertSame(['A1 Chimney - NJ', 'As of 1:00 PM', '',
                'Ada Tech', '#500001 - Ann Lee', '#500002 - Cy Lee', '',
                'Ada Tech, Bo Tech', '#500003 - Bea Lee', '',
                'New Tech', '#500009 - Dan Lee'], array_slice($lines, 7));
            // Both pages were read, from the main account.
            Http::assertSent(fn (Request $r) => str_contains($r->url(), 'page=2&') && $r->hasHeader('React', 'true')
                && $r['settings'] === ['jobByUUID' => false, 'showSubAccounts' => true] && $r['query'] === OpenJobs::QUERY);

            // A rule scoped to one branch sends that branch's account only.
            $scoped = app(DailyTexts::class)->messages('open_jobs', 'A1-Group', $this->t['org'], $day, [$this->sister->id]);
            $this->assertSame(['A1 Chimney - OH'], array_column($scoped, 2));
        });
    }

    public function test_when_workiz_cannot_be_read_the_copy_stands_in_and_says_so(): void
    {
        $this->fakeWorkiz(500);
        $this->inTenant($this->t['org'], function () {
            WorkizJob::query()->create(['franchise_id' => $this->t['franchise']->id, 'remote_id' => 'RX', 'serial_id' => '500008', 'status' => 'Pending',
                'payload' => ['FirstName' => 'Paid', 'LastName' => 'Up', 'JobTotalPrice' => 250, 'JobAmountDue' => 0, 'Tags' => ['PAID IN FULL']], 'synced_at' => now()]);
            $text = app(DailyTexts::class)->messages('open_jobs', 'A1-Group', $this->t['org'], CarbonImmutable::parse('2026-12-02 13:00:00', 'America/New_York'))[0][1];

            $this->assertStringContainsString("\u{26A0}\u{FE0F} Workiz could not be read just now (Workiz answered 500). This list is EzBizi's copy of Workiz, last updated ", $text);
            $this->assertStringContainsString('#500001 - Old Name', $text);
            $this->assertStringNotContainsString('#500008', $text, 'tagged PAID IN FULL');
        });
    }

    public function test_a_rule_sends_each_account_and_again_at_the_next_run(): void
    {
        $this->fakeWorkiz();
        DB::table('whatsapp_numbers')->insert(['id' => (string) Str::uuid(), 'organization_id' => $this->t['org']->id,
            'phone_number_id' => '1309270845610102', 'waba_id' => '1090541950244647', 'display_number' => '+19545162455',
            'created_at' => now(), 'updated_at' => now()]);
        $this->inTenant($this->t['org'], function () {
            $this->t['admin']->forceFill(['phone' => '+13055550123'])->save();
            $step = ['type' => 'report.text', 'kind' => 'open_jobs', 'user_ids' => [$this->t['admin']->id]];
            $event = new AutomationEvent(['event_key' => 'automation.schedule_reached', 'payload' => []]);
            $rule = Automation::create(['name' => 'Open jobs', 'trigger_key' => 'automation.schedule_reached', 'is_active' => false, 'created_by' => $this->t['admin']->id]);

            Carbon::setTestNow('2026-12-02 12:00:00');
            $first = app(ActionRunner::class)->run($step, $event, null, automation: $rule);
            $this->assertSame('Handed 2 messages to WhatsApp, 2 in all.', $first['detail']);
            // No 24-hour window: Meta's open_jobs_update, the account bold, the list on one line, its "Send list" button.
            $this->assertSame(['open_jobs_update', 'open_jobs_update'], WhatsAppMessage::query()->pluck('template_name')->all());
            Http::assertSent(fn (Request $r) => ($r['template']['name'] ?? null) === 'open_jobs_update'
                && $r['template']['components'][0]['parameters'][0]['text'] === '*A1 Chimney - NJ*'
                && $r['template']['components'][0]['parameters'][1]['text'] === 'As of 7:00 AM: Ada Tech: #500001 - Ann Lee, #500002 - Cy Lee • Ada Tech, Bo Tech: #500003 - Bea Lee • New Tech: #500009 - Dan Lee'
                && $r['template']['components'][1] === ['type' => 'button', 'sub_type' => 'quick_reply', 'index' => '0',
                    'parameters' => [['type' => 'payload', 'payload' => 'open_jobs:'.$this->t['org']->id]]]);
            app(ActionRunner::class)->run($step, $event, null, automation: $rule);
            $this->assertSame(2, WhatsAppMessage::query()->count(), 'a re-run of the same run sends nothing twice');
            Carbon::setTestNow('2026-12-02 15:00:00');
            app(ActionRunner::class)->run($step, $event, null, automation: $rule);
            $this->assertSame(4, WhatsAppMessage::query()->count(), 'the next run sends again');
            Carbon::setTestNow();
        });
    }

    /** Meta, 2026-12-02: her "Send list" tap (or the words typed) on the Reports number answers with the lists as text. */
    public function test_send_list_on_the_reports_number_answers_with_the_lists(): void
    {
        $this->fakeWorkiz();
        $reports = (string) Str::uuid();
        DB::table('whatsapp_numbers')->insert([
            ['id' => $reports, 'organization_id' => $this->t['org']->id, 'phone_number_id' => '1366054836581646', 'waba_id' => '2086442795335686',
                'display_number' => '+19545550100', 'purpose' => 'reports', 'created_at' => now(), 'updated_at' => now()],
            ['id' => (string) Str::uuid(), 'organization_id' => $this->t['org']->id, 'phone_number_id' => '1309270845610102', 'waba_id' => '1090541950244647',
                'display_number' => '+19545550101', 'purpose' => null, 'created_at' => now(), 'updated_at' => now()],
        ]);
        $this->inTenant($this->t['org'], function () use ($reports) {
            $this->t['admin']->forceFill(['phone' => '+13055550123'])->save();
            $periodReports = app(WhatsAppPeriodReports::class);
            $other = WhatsAppNumber::query()->where('purpose', null)->first();

            $this->assertFalse($periodReports->reply($other, '13055550123', 'Send list'), 'another number is not the Reports one');
            $this->assertFalse($periodReports->reply(WhatsAppNumber::query()->find($reports), '13055550199', 'Send list'), 'a stranger gets nothing');
            $this->assertSame(0, WhatsAppMessage::query()->count());

            $this->assertTrue($periodReports->reply(WhatsAppNumber::query()->find($reports), '13055550123', 'send list.'));
            $this->assertSame(2, WhatsAppMessage::query()->where('counterparty', '13055550123')->count(), 'each account has its list');
        });
    }

    public function test_the_one_line_list_ends_with_how_many_more_past_the_limit(): void
    {
        $rows = collect(range(1, 40))->map(fn (int $i) => ['crew' => 'Ada Tech', 'serial' => (string) (500000 + $i), 'client' => 'Ann Lee']);
        $line = DailyTexts::oneLine($rows, 'As of 1:00 PM: ', 200);

        $this->assertLessThanOrEqual(200, mb_strlen($line));
        $this->assertStringStartsWith('As of 1:00 PM: Ada Tech: #500001 - Ann Lee, #500002 - Ann Lee', $line);
        $this->assertMatchesRegularExpression('/, #500008 - Ann Lee … \+32 more$/u', $line);
        $this->assertStringNotContainsString("\n", DailyTexts::oneLine($rows));
    }

    /**
     * Merav, 2026-12-02, for each branch's area managers: "the jobs in submitted with the dates - all time
     * by today include" to move to In Progress, and "all of the pending jobs need to be with tags".
     */
    public function test_jobs_to_update_lists_submitted_up_to_today_and_untagged_pending(): void
    {
        $this->fakeWorkiz();
        $this->inTenant($this->t['org'], function () {
            $messages = app(DailyTexts::class)->messages('jobs_to_update', 'A1-Group', $this->t['org'], CarbonImmutable::parse('2026-12-02 13:00:00', 'America/New_York'));
            // Submitted asked up to today in Workiz too, so the list is today's, not 1,142 jobs.
            Http::assertSent(fn (Request $r) => ($r['query']['jobDate'] ?? null) === ['before' => '2026-12-03']);

            // The sister branch is not in the view Workiz sent: EzBizi's copy, saying so, never silently nothing.
            $this->assertCount(2, $messages);
            $this->assertSame('A1 Chimney - NJ', $messages[0][2]);
            $this->assertStringContainsString("\u{26A0}\u{FE0F} EzBizi's Workiz login does not reach this account, so this list is EzBizi's copy of Workiz, last updated ", $messages[1][1]);
            $this->assertStringContainsString('#600001 - Old Name', $messages[1][1]);
            $this->assertSame(['A1 Chimney - NJ', null], $messages[0][3], 'text, not the open-jobs template');
            $this->assertSame(['A1 Chimney - NJ', 'As of 1:00 PM', '',
                "\u{1F4CB} *1. Submitted jobs up to today (2)*", 'Move them to In Progress and assign a tech ASAP.',
                '#500101 - Fay Lee - Dec 1', '#500102 - Fay Lee - Dec 2', '',
                "\u{1F3F7}\u{FE0F} *2. Pending jobs with no tag (1)*", 'Add a tag immediately.',
                '#500201 - Fay Lee', '',
                "\u{1F4AC} *3. Client messages with no reply (1)*", 'Answer them now.',
                '#500101 - Gil Ray: "Can you call me about Job #500101?"'], explode("\n", $messages[0][1]));
        });
    }

    /** 12-03 7 AM: every branch said "Workiz's messages could not be read": EzBizi switched into the master (Nationwide), which Workiz refuses, and that one refusal blanked all nine. */
    public function test_client_messages_read_the_master_as_main_and_one_refused_account_leaves_the_others(): void
    {
        $this->fakeWorkiz();
        $this->inTenant($this->t['org'], function () {
            $job = fn (string $acid, string $name) => ['acid' => $acid, 'account' => $name, 'franchise_id' => null, 'serial' => '1', 'status' => 'Pending'];
            $read = (new \ReflectionMethod(OpenJobs::class, 'unanswered'))->invoke(null, [
                $job('700', 'A1 Chimney - Nationwide'), $job('701', 'A1 Chimney - NJ'), $job('702', 'A1 Chimney - OH'), $job('703', 'A1 Chimney - NY')]);

            $this->assertSame(['A1 Chimney - Nationwide', 'A1 Chimney - NJ', 'A1 Chimney - OH'], array_column($read['rows'], 'account'));
            $this->assertSame('A1 Chimney - NY: Workiz would not switch to this account, so it was not read', $read['refused']);
            Http::assertNotSent(fn (Request $r) => str_ends_with($r->url(), '/franchiseLogin/') && $r['acid'] === '700');
            Http::assertSent(fn (Request $r) => str_ends_with($r->url(), '/franchiseLogin/') && $r['acid'] === '702');
        });
    }

    /** 12-03 7 AM: prod's cache unserializes no objects, so the branch rules after the first got a broken `at`. */
    public function test_the_branch_rules_after_the_first_reuse_the_read_through_a_cache_that_keeps_no_objects(): void
    {
        config(['cache.stores.array.serialize' => true, 'cache.serializable_classes' => false]);
        Cache::forgetDriver('array');
        $this->fakeWorkiz();
        $this->inTenant($this->t['org'], function () {
            $at = CarbonImmutable::parse('2026-12-02 13:00:00', 'America/New_York');
            $first = app(DailyTexts::class)->messages('jobs_to_update', 'A1-Group', $this->t['org'], $at);
            $this->assertEquals($first, app(DailyTexts::class)->messages('jobs_to_update', 'A1-Group', $this->t['org'], $at));
        });
    }

    /** Merav 12-02: the area managers and dispatchers she named have no Reports; a list (no money) reaches them, a report does not. */
    public function test_a_list_goes_to_staff_without_reports_who_reach_the_branch(): void
    {
        $this->fakeWorkiz();
        DB::table('whatsapp_numbers')->insert(['id' => (string) Str::uuid(), 'organization_id' => $this->t['org']->id,
            'phone_number_id' => '1309270845610102', 'waba_id' => '1090541950244647', 'display_number' => '+19545162455',
            'created_at' => now(), 'updated_at' => now()]);
        $manager = $this->userWithRole($this->t, 'Area Manager', ['jobs.view']);
        $this->inTenant($this->t['org'], function () use ($manager) {
            $manager->forceFill(['phone' => '+13055550124'])->save();
            $this->assertFalse(ActionRunner::mayReceiveReportText($manager, null, null), 'no Reports');
            $event = new AutomationEvent(['event_key' => 'automation.schedule_reached', 'payload' => []]);
            $rule = Automation::create(['name' => 'Jobs to update', 'trigger_key' => 'automation.schedule_reached', 'is_active' => false, 'created_by' => $this->t['admin']->id]);

            $sent = app(ActionRunner::class)->run(['type' => 'report.text', 'kind' => 'jobs_to_update', 'user_ids' => [$manager->id]], $event, null, automation: $rule);
            $this->assertTrue($sent['ok'], $sent['detail']);
            $this->assertSame(2, WhatsAppMessage::query()->where('counterparty', '13055550124')->count());

            $report = app(ActionRunner::class)->run(['type' => 'report.text', 'kind' => 'weekly_reviews', 'user_ids' => [$manager->id]], $event, null, automation: $rule);
            $this->assertTrue($report['skipped'] ?? false, $report['detail']);
            $this->assertSame(2, WhatsAppMessage::query()->where('counterparty', '13055550124')->count(), 'a report still needs Reports');
        });
    }
}
