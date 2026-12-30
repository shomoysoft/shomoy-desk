<?php

namespace Tests\Feature;

use App\Enums\ActivityType;
use App\Enums\ScheduleStatus;
use App\Filament\Resources\Clients\ClientResource;
use App\Filament\Resources\Leads\LeadResource;
use App\Models\Activity;
use App\Models\Client;
use App\Models\Lead;
use App\Models\User;
use Filament\Livewire\DatabaseNotifications;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Tests\TestCase;

class MeetingReminderTest extends TestCase
{
    use RefreshDatabase;

    private User $assignee;

    protected function setUp(): void
    {
        parent::setUp();

        $this->travelTo('2027-01-10 10:00:00');
        $this->assignee = User::factory()->withPermissions(['leads' => ['view'], 'clients' => ['view']])->create();
    }

    private function meeting(Lead|Client $business, int $minutes = 30): Activity
    {
        return $business->planSchedule(ActivityType::Call, now()->addMinutes($minutes), 'Ask <b>price</b>');
    }

    public function test_the_assigned_person_is_reminded_once_half_an_hour_before(): void
    {
        $this->actingAs($creator = User::factory()->admin()->create());
        $lead = Lead::factory()->create(['assigned_to' => $this->assignee->id]);
        $this->meeting($lead, 31);

        $this->artisan('meetings:remind')->assertSuccessful();
        $this->assertSame(0, $this->assignee->notifications()->count());

        $this->travel(1)->minutes();
        $this->artisan('meetings:remind')->assertSuccessful();
        $this->artisan('meetings:remind')->assertSuccessful();

        $data = $this->assignee->notifications()->sole()->data;
        $this->assertStringContainsString('10:31 AM', $data['title']);
        $this->assertStringContainsString('Ask &lt;b&gt;price', $data['body']);
        $this->assertSame(LeadResource::getUrl('view', ['record' => $lead]), $data['actions'][0]['url']);
        $this->assertSame(0, $creator->notifications()->count());

        $this->actingAs($this->assignee);
        $this->get('/')->assertOk()->assertSeeLivewire(DatabaseNotifications::class);
        Livewire::test(DatabaseNotifications::class)->assertSee('Meeting at 10:31 AM');
    }

    public function test_only_open_meetings_that_still_have_to_start_get_a_reminder(): void
    {
        $lead = Lead::factory()->create(['assigned_to' => $this->assignee->id]);
        $this->meeting($lead, -5);
        $this->meeting($lead, 10)->closeSchedule(ScheduleStatus::Cancelled);

        $this->artisan('meetings:remind')->assertSuccessful();

        $this->assertSame(0, $this->assignee->notifications()->count());
    }

    public function test_a_moved_meeting_gets_a_new_reminder(): void
    {
        $meeting = $this->meeting(Lead::factory()->create(['assigned_to' => $this->assignee->id]));
        $this->artisan('meetings:remind');

        $meeting->reschedule(ActivityType::Call, now()->addDay());
        $this->artisan('meetings:remind');
        $this->assertSame(1, $this->assignee->notifications()->count());

        $this->travel(1)->days();
        $this->artisan('meetings:remind');
        $this->assertSame(2, $this->assignee->notifications()->count());
    }

    public function test_the_creator_is_reminded_when_the_assigned_person_no_longer_works_here(): void
    {
        $this->assignee->update(['is_active' => false]);
        $this->actingAs($creator = User::factory()->admin()->create());
        $client = Client::factory()->create(['assigned_to' => $this->assignee->id]);
        $this->meeting($client);

        $this->artisan('meetings:remind');

        $this->assertSame(ClientResource::getUrl('view', ['record' => $client]), $creator->notifications()->sole()->data['actions'][0]['url']);
        $this->assertSame(0, $this->assignee->notifications()->count());
    }
}
