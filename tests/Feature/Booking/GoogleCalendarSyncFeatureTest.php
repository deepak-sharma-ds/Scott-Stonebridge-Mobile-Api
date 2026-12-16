<?php

namespace Tests\Feature\Booking;

use App\Jobs\Booking\ProcessGoogleCalendarSyncJob;
use App\Jobs\Booking\SyncSlotsToGoogleSubCalendarJob;
use App\Mail\CalendarCollisionAlertMail;
use App\Models\AvailabilityDate;
use App\Models\Configuration;
use App\Models\GoogleToken;
use App\Models\ScheduledMeeting;
use App\Models\TimeSlot;
use App\Models\User;
use App\Services\BookingService;
use Carbon\Carbon;
use Google_Client;
use Google_Service_Calendar;
use Google_Service_Calendar_Event;
use Google_Service_Calendar_EventDateTime;
use Google_Service_Calendar_EventExtendedProperties;
use Google_Service_Calendar_Events;
use Google_Service_Calendar_Resource_Events;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Foundation\Testing\RefreshDatabaseState;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Schema;
use Mockery;
use Tests\TestCase;

class GoogleCalendarSyncFeatureTest extends TestCase
{
    use RefreshDatabase;

    private User $user;

    private AvailabilityDate $date;

    private TimeSlot $slot1;

    private TimeSlot $slot2;

    private string $tomorrowStr;

    protected function refreshTestDatabase()
    {
        if (! RefreshDatabaseState::$migrated) {
            $this->artisan('migrate:fresh', $this->migrateFreshUsing());
            $this->createConfigurationsTable();
            $this->app[Kernel::class]->setArtisan(null);
            RefreshDatabaseState::$migrated = true;
        } else {
            $this->createConfigurationsTable();
        }

        $this->beginDatabaseTransaction();
    }

    private function createConfigurationsTable(): void
    {
        if (! Schema::hasTable('configurations')) {
            Schema::create('configurations', function (Blueprint $table) {
                $table->id();
                $table->string('name')->unique();
                $table->text('value')->nullable();
                $table->string('title')->nullable();
                $table->text('description')->nullable();
                $table->string('input_type')->nullable();
                $table->boolean('editable')->default(1);
                $table->integer('weight')->nullable();
                $table->text('params')->nullable();
                $table->integer('order')->nullable();
            });
        }
    }

    protected function setUp(): void
    {
        parent::setUp();

        config([
            'app.timezone' => 'Europe/London',
            'booking.timezone' => 'Europe/London',
            'booking.google_channel_token' => null,
            'mail.admin_email' => 'admin@example.com',
        ]);

        $this->user = User::factory()->create();

        $this->tomorrowStr = Carbon::tomorrow('Europe/London')->format('Y-m-d');
        $this->date = AvailabilityDate::create([
            'user_id' => $this->user->id,
            'date' => $this->tomorrowStr,
        ]);

        $this->slot1 = TimeSlot::create([
            'availability_date_id' => $this->date->id,
            'start_time' => '10:00:00',
            'end_time' => '10:30:00',
        ]);

        $this->slot2 = TimeSlot::create([
            'availability_date_id' => $this->date->id,
            'start_time' => '10:30:00',
            'end_time' => '11:00:00',
        ]);

        // Fake GoogleToken record in DB
        GoogleToken::create([
            'id' => 1,
            'access_token' => Crypt::encryptString('fake_access_token'),
            'refresh_token' => Crypt::encryptString('fake_refresh_token'),
            'expires_at' => Carbon::now()->addHour(),
            'token_type' => 'Bearer',
            'scope' => 'https://www.googleapis.com/auth/calendar',
            'created_at_timestamp' => time(),
        ]);

        Configuration::updateOrCreate(
            ['name' => 'GoogleCalendar.slots_calendar_id'],
            ['value' => 'sub_calendar_123']
        );
    }

    protected function tearDown(): void
    {
        Mockery::close();
        parent::tearDown();
    }

    public function test_webhook_handles_sync_handshake_without_dispatching_job(): void
    {
        Queue::fake();

        $response = $this->postJson(route('webhook.google.calendar'), [], [
            'X-Goog-Resource-State' => 'sync',
            'X-Goog-Channel-ID' => 'test-channel-id-123',
            'X-Goog-Resource-ID' => 'test-resource-id-456',
        ]);

        $response->assertOk();
        Queue::assertNothingPushed();
    }

    public function test_webhook_dispatches_sync_job_on_exists_state(): void
    {
        Queue::fake();

        $response = $this->postJson(route('webhook.google.calendar'), [], [
            'X-Goog-Resource-State' => 'exists',
            'X-Goog-Channel-ID' => 'test-channel-id-123',
            'X-Goog-Resource-ID' => 'test-resource-id-456',
        ]);

        $response->assertOk();
        Queue::assertPushed(ProcessGoogleCalendarSyncJob::class, function ($job) {
            return $job->channelId === 'test-channel-id-123';
        });
    }

    public function test_sub_calendar_placeholder_conversion_to_primary_booking(): void
    {
        $mockClient = Mockery::mock(Google_Client::class);
        $mockCalendarService = Mockery::mock(Google_Service_Calendar::class);
        $mockEvents = Mockery::mock(Google_Service_Calendar_Resource_Events::class);
        $mockCalendarService->events = $mockEvents;

        $bookingService = app(BookingService::class);
        $bookingService->setGoogleClient($mockClient);
        $bookingService->setCalendarService($mockCalendarService);
        $this->app->instance(BookingService::class, $bookingService);

        // Build Google event representing converted placeholder on sub_calendar_123
        $convertedEvent = new Google_Service_Calendar_Event;
        $convertedEvent->setId('placeholder_evt_001');
        $convertedEvent->setStatus('confirmed');
        $convertedEvent->setSummary('Appointment with Jane Doe');

        $start = Carbon::parse("{$this->tomorrowStr} 10:00:00", 'Europe/London');
        $end = Carbon::parse("{$this->tomorrowStr} 10:30:00", 'Europe/London');
        $convertedEvent->setStart(new Google_Service_Calendar_EventDateTime([
            'dateTime' => $start->toRfc3339String(),
            'timeZone' => 'Europe/London',
        ]));
        $convertedEvent->setEnd(new Google_Service_Calendar_EventDateTime([
            'dateTime' => $end->toRfc3339String(),
            'timeZone' => 'Europe/London',
        ]));

        $ext = new Google_Service_Calendar_EventExtendedProperties;
        $ext->setPrivate([
            'slot_id' => (string) $this->slot1->id,
            'date_id' => (string) $this->date->id,
            'is_placeholder' => 'true',
            'managed_by' => 'laravel_booking_system',
        ]);
        $convertedEvent->setExtendedProperties($ext);

        // Guest attendee added
        $attendee = new \Google_Service_Calendar_EventAttendee;
        $attendee->setEmail('jane@example.com');
        $attendee->setDisplayName('Jane Doe');
        $convertedEvent->setAttendees([$attendee]);

        $eventsListSub = new Google_Service_Calendar_Events;
        $eventsListSub->setItems([$convertedEvent]);
        $eventsListSub->setNextSyncToken('new_sub_sync_token');

        $eventsListPrimary = new Google_Service_Calendar_Events;
        $eventsListPrimary->setItems([]);
        $eventsListPrimary->setNextSyncToken('new_pri_sync_token');

        // Sub calendar query returns modified placeholder
        $mockEvents->shouldReceive('listEvents')
            ->with('sub_calendar_123', Mockery::any())
            ->andReturn($eventsListSub);

        // Primary calendar query returns empty
        $mockEvents->shouldReceive('listEvents')
            ->with('primary', Mockery::any())
            ->andReturn($eventsListPrimary);

        // Expect insert into primary calendar with Google Meet
        $mockEvents->shouldReceive('insert')
            ->once()
            ->with('primary', Mockery::on(function ($evt) {
                return $evt instanceof Google_Service_Calendar_Event
                    && str_contains($evt->getSummary(), 'Jane Doe');
            }), Mockery::any())
            ->andReturnUsing(function ($cal, $evt) {
                $evt->setId('promoted_pri_evt_123');
                $evt->setHangoutLink('https://meet.google.com/promoted-meet');

                return $evt;
            });

        // Expect deletion of converted placeholder from sub_calendar_123
        $mockEvents->shouldReceive('delete')
            ->once()
            ->with('sub_calendar_123', 'placeholder_evt_001', Mockery::any())
            ->andReturn(null);

        // Execute sync job
        $job = new ProcessGoogleCalendarSyncJob;
        $job->handle($bookingService);

        // Verify ScheduledMeeting created in DB
        $this->assertDatabaseHas('scheduled_meetings', [
            'time_slot_id' => $this->slot1->id,
            'email' => 'jane@example.com',
            'status' => 'confirmed',
            'event_id' => 'promoted_pri_evt_123',
        ]);
    }

    public function test_direct_booking_on_primary_calendar_claims_slot_and_removes_placeholder(): void
    {
        $mockClient = Mockery::mock(Google_Client::class);
        $mockCalendarService = Mockery::mock(Google_Service_Calendar::class);
        $mockEvents = Mockery::mock(Google_Service_Calendar_Resource_Events::class);
        $mockCalendarService->events = $mockEvents;

        $bookingService = app(BookingService::class);
        $bookingService->setGoogleClient($mockClient);
        $bookingService->setCalendarService($mockCalendarService);
        $this->app->instance(BookingService::class, $bookingService);

        // Direct event created on Primary Calendar by Scott
        $directEvent = new Google_Service_Calendar_Event;
        $directEvent->setId('scott_direct_evt_555');
        $directEvent->setStatus('confirmed');
        $directEvent->setSummary('Direct VIP Consultation with Bob');

        $start = Carbon::parse("{$this->tomorrowStr} 10:00:00", 'Europe/London');
        $end = Carbon::parse("{$this->tomorrowStr} 10:30:00", 'Europe/London');
        $directEvent->setStart(new Google_Service_Calendar_EventDateTime([
            'dateTime' => $start->toRfc3339String(),
            'timeZone' => 'Europe/London',
        ]));
        $directEvent->setEnd(new Google_Service_Calendar_EventDateTime([
            'dateTime' => $end->toRfc3339String(),
            'timeZone' => 'Europe/London',
        ]));

        $attendee = new \Google_Service_Calendar_EventAttendee;
        $attendee->setEmail('bob@example.com');
        $attendee->setDisplayName('Bob Smith');
        $directEvent->setAttendees([$attendee]);

        $eventsListPrimary = new Google_Service_Calendar_Events;
        $eventsListPrimary->setItems([$directEvent]);
        $eventsListPrimary->setNextSyncToken('pri_sync_2');

        $eventsListSub = new Google_Service_Calendar_Events;
        $eventsListSub->setItems([]);
        $eventsListSub->setNextSyncToken('sub_sync_2');

        $mockEvents->shouldReceive('listEvents')
            ->with('primary', Mockery::any())
            ->andReturn($eventsListPrimary);

        $mockEvents->shouldReceive('listEvents')
            ->with('sub_calendar_123', Mockery::any())
            ->andReturnUsing(function ($calId, $optParams) use ($eventsListSub) {
                if (isset($optParams['privateExtendedProperty']) && $optParams['privateExtendedProperty'] === 'slot_id='.$this->slot1->id) {
                    $item = new Google_Service_Calendar_Event;
                    $item->setId('sub_placeholder_to_delete');
                    $item->setStatus('confirmed');
                    $list = new Google_Service_Calendar_Events;
                    $list->setItems([$item]);

                    return $list;
                }

                return $eventsListSub;
            });

        // Expect patch on primary event to stamp managed_by
        $mockEvents->shouldReceive('patch')
            ->once()
            ->with('primary', 'scott_direct_evt_555', Mockery::any(), Mockery::any())
            ->andReturn($directEvent);

        $mockEvents->shouldReceive('delete')
            ->once()
            ->with('sub_calendar_123', 'sub_placeholder_to_delete', Mockery::any())
            ->andReturn(null);

        // Execute sync job
        $job = new ProcessGoogleCalendarSyncJob;
        $job->handle($bookingService);

        // Verify ScheduledMeeting created in DB
        $this->assertDatabaseHas('scheduled_meetings', [
            'time_slot_id' => $this->slot1->id,
            'email' => 'bob@example.com',
            'status' => 'confirmed',
            'event_id' => 'scott_direct_evt_555',
        ]);
    }

    public function test_cancellation_in_google_calendar_soft_cancels_and_restores_placeholder(): void
    {
        $mockClient = Mockery::mock(Google_Client::class);
        $mockCalendarService = Mockery::mock(Google_Service_Calendar::class);
        $mockEvents = Mockery::mock(Google_Service_Calendar_Resource_Events::class);
        $mockCalendarService->events = $mockEvents;

        $bookingService = app(BookingService::class);
        $bookingService->setGoogleClient($mockClient);
        $bookingService->setCalendarService($mockCalendarService);
        $this->app->instance(BookingService::class, $bookingService);

        // Create an existing meeting in DB
        $meeting = ScheduledMeeting::create([
            'user_id' => $this->user->id,
            'name' => 'Charlie Customer',
            'email' => 'charlie@example.com',
            'phone' => '+447123456789',
            'datetime' => Carbon::parse("{$this->tomorrowStr} 10:00:00", 'Europe/London'),
            'meeting_link' => 'https://meet.google.com/meet-charlie',
            'event_id' => 'pri_charlie_evt',
            'status' => 'confirmed',
            'availability_date_id' => $this->date->id,
            'time_slot_id' => $this->slot1->id,
        ]);

        // Google returns cancelled status for this event
        $cancelledEvent = new Google_Service_Calendar_Event;
        $cancelledEvent->setId('pri_charlie_evt');
        $cancelledEvent->setStatus('cancelled');

        $eventsListPrimary = new Google_Service_Calendar_Events;
        $eventsListPrimary->setItems([$cancelledEvent]);
        $eventsListPrimary->setNextSyncToken('pri_sync_3');

        $eventsListSub = new Google_Service_Calendar_Events;
        $eventsListSub->setItems([]);
        $eventsListSub->setNextSyncToken('sub_sync_3');

        $mockEvents->shouldReceive('listEvents')
            ->with('primary', Mockery::any())
            ->andReturn($eventsListPrimary);

        $mockEvents->shouldReceive('listEvents')
            ->with('sub_calendar_123', Mockery::any())
            ->andReturnUsing(function () use ($eventsListSub) {
                return $eventsListSub;
            });

        $mockEvents->shouldReceive('insert')
            ->once()
            ->with('sub_calendar_123', Mockery::on(function ($evt) {
                return $evt instanceof Google_Service_Calendar_Event
                    && str_contains($evt->getSummary(), '🟢 Available');
            }))
            ->andReturnUsing(function ($cal, $evt) {
                $evt->setId('restored_placeholder_evt');

                return $evt;
            });

        // Execute sync job
        $job = new ProcessGoogleCalendarSyncJob;
        $job->handle($bookingService);

        // Verify meeting soft-cancelled
        $meeting->refresh();
        $this->assertEquals('cancelled', $meeting->status);
    }

    public function test_reschedule_to_valid_slot_moves_booking_and_updates_placeholders(): void
    {
        $mockClient = Mockery::mock(Google_Client::class);
        $mockCalendarService = Mockery::mock(Google_Service_Calendar::class);
        $mockEvents = Mockery::mock(Google_Service_Calendar_Resource_Events::class);
        $mockCalendarService->events = $mockEvents;

        $bookingService = app(BookingService::class);
        $bookingService->setGoogleClient($mockClient);
        $bookingService->setCalendarService($mockCalendarService);
        $this->app->instance(BookingService::class, $bookingService);

        // Existing meeting in slot 1 (10:00 - 10:30)
        $meeting = ScheduledMeeting::create([
            'user_id' => $this->user->id,
            'name' => 'Dan Customer',
            'email' => 'dan@example.com',
            'phone' => '+447123456789',
            'datetime' => Carbon::parse("{$this->tomorrowStr} 10:00:00", 'Europe/London'),
            'meeting_link' => 'https://meet.google.com/meet-dan',
            'event_id' => 'pri_dan_evt',
            'status' => 'confirmed',
            'availability_date_id' => $this->date->id,
            'time_slot_id' => $this->slot1->id,
        ]);

        // Event moved to slot 2 (10:30 - 11:00)
        $movedEvent = new Google_Service_Calendar_Event;
        $movedEvent->setId('pri_dan_evt');
        $movedEvent->setStatus('confirmed');
        $movedEvent->setSummary('Appointment with Dan');

        $newStart = Carbon::parse("{$this->tomorrowStr} 10:30:00", 'Europe/London');
        $newEnd = Carbon::parse("{$this->tomorrowStr} 11:00:00", 'Europe/London');
        $movedEvent->setStart(new Google_Service_Calendar_EventDateTime([
            'dateTime' => $newStart->toRfc3339String(),
            'timeZone' => 'Europe/London',
        ]));
        $movedEvent->setEnd(new Google_Service_Calendar_EventDateTime([
            'dateTime' => $newEnd->toRfc3339String(),
            'timeZone' => 'Europe/London',
        ]));

        $eventsListPrimary = new Google_Service_Calendar_Events;
        $eventsListPrimary->setItems([$movedEvent]);
        $eventsListPrimary->setNextSyncToken('pri_sync_4');

        $eventsListSub = new Google_Service_Calendar_Events;
        $eventsListSub->setItems([]);
        $eventsListSub->setNextSyncToken('sub_sync_4');

        $mockEvents->shouldReceive('listEvents')
            ->with('primary', Mockery::any())
            ->andReturn($eventsListPrimary);

        $mockEvents->shouldReceive('listEvents')
            ->with('sub_calendar_123', Mockery::any())
            ->andReturnUsing(function ($calId, $optParams) use ($eventsListSub) {
                if (isset($optParams['privateExtendedProperty']) && $optParams['privateExtendedProperty'] === 'slot_id='.$this->slot2->id) {
                    $slot2Item = new Google_Service_Calendar_Event;
                    $slot2Item->setId('slot2_placeholder_id');
                    $slot2Item->setStatus('confirmed');
                    $list2 = new Google_Service_Calendar_Events;
                    $list2->setItems([$slot2Item]);

                    return $list2;
                }

                return $eventsListSub;
            });

        $mockEvents->shouldReceive('insert')
            ->once()
            ->with('sub_calendar_123', Mockery::on(function ($evt) {
                return str_contains($evt->getSummary(), '🟢 Available');
            }))
            ->andReturnUsing(function ($cal, $evt) {
                $evt->setId('restored_slot1');

                return $evt;
            });

        $mockEvents->shouldReceive('delete')
            ->once()
            ->with('sub_calendar_123', 'slot2_placeholder_id', Mockery::any())
            ->andReturn(null);

        // Execute sync job
        $job = new ProcessGoogleCalendarSyncJob;
        $job->handle($bookingService);

        // Verify meeting moved in DB
        $meeting->refresh();
        $this->assertEquals($this->slot2->id, $meeting->time_slot_id);
        $this->assertEquals($newStart->toDateTimeString(), $meeting->datetime->toDateTimeString());
    }

    public function test_collision_strict_revert_snaps_event_back_and_alerts_admin(): void
    {
        Mail::fake();

        $mockClient = Mockery::mock(Google_Client::class);
        $mockCalendarService = Mockery::mock(Google_Service_Calendar::class);
        $mockEvents = Mockery::mock(Google_Service_Calendar_Resource_Events::class);
        $mockCalendarService->events = $mockEvents;

        $bookingService = app(BookingService::class);
        $bookingService->setGoogleClient($mockClient);
        $bookingService->setCalendarService($mockCalendarService);
        $this->app->instance(BookingService::class, $bookingService);

        // Meeting A in slot 1 (10:00 - 10:30)
        $meetingA = ScheduledMeeting::create([
            'user_id' => $this->user->id,
            'name' => 'Meeting A Customer',
            'email' => 'a@example.com',
            'phone' => '+447123456789',
            'datetime' => Carbon::parse("{$this->tomorrowStr} 10:00:00", 'Europe/London'),
            'meeting_link' => 'https://meet.google.com/meet-a',
            'event_id' => 'pri_a_evt',
            'status' => 'confirmed',
            'availability_date_id' => $this->date->id,
            'time_slot_id' => $this->slot1->id,
        ]);

        // Meeting B in slot 2 (10:30 - 11:00)
        $meetingB = ScheduledMeeting::create([
            'user_id' => $this->user->id,
            'name' => 'Meeting B Customer',
            'email' => 'b@example.com',
            'phone' => '+447987654321',
            'datetime' => Carbon::parse("{$this->tomorrowStr} 10:30:00", 'Europe/London'),
            'meeting_link' => 'https://meet.google.com/meet-b',
            'event_id' => 'pri_b_evt',
            'status' => 'confirmed',
            'availability_date_id' => $this->date->id,
            'time_slot_id' => $this->slot2->id,
        ]);

        // Scott drags Meeting B onto Slot 1 (10:00:00) which is already taken by Meeting A!
        $collidingEvent = new Google_Service_Calendar_Event;
        $collidingEvent->setId('pri_b_evt');
        $collidingEvent->setStatus('confirmed');
        $collidingEvent->setSummary('Meeting B Customer');

        $collidingStart = Carbon::parse("{$this->tomorrowStr} 10:00:00", 'Europe/London');
        $collidingEnd = Carbon::parse("{$this->tomorrowStr} 10:30:00", 'Europe/London');
        $collidingEvent->setStart(new Google_Service_Calendar_EventDateTime([
            'dateTime' => $collidingStart->toRfc3339String(),
            'timeZone' => 'Europe/London',
        ]));
        $collidingEvent->setEnd(new Google_Service_Calendar_EventDateTime([
            'dateTime' => $collidingEnd->toRfc3339String(),
            'timeZone' => 'Europe/London',
        ]));

        $eventsListPrimary = new Google_Service_Calendar_Events;
        $eventsListPrimary->setItems([$collidingEvent]);
        $eventsListPrimary->setNextSyncToken('pri_sync_5');

        $eventsListSub = new Google_Service_Calendar_Events;
        $eventsListSub->setItems([]);
        $eventsListSub->setNextSyncToken('sub_sync_5');

        $mockEvents->shouldReceive('listEvents')
            ->with('primary', Mockery::any())
            ->andReturn($eventsListPrimary);

        $mockEvents->shouldReceive('listEvents')
            ->with('sub_calendar_123', Mockery::any())
            ->andReturn($eventsListSub);

        // Expect patch on Google Calendar snapping Meeting B back to original slot 2 (10:30:00)
        $mockEvents->shouldReceive('patch')
            ->once()
            ->with('primary', 'pri_b_evt', Mockery::on(function ($evt) {
                return str_contains($evt->getStart()->getDateTime(), '10:30:00');
            }))
            ->andReturn($collidingEvent);

        // Execute sync job
        $job = new ProcessGoogleCalendarSyncJob;
        $job->handle($bookingService);

        // Verify Meeting B stayed on slot 2 in DB
        $meetingB->refresh();
        $this->assertEquals($this->slot2->id, $meetingB->time_slot_id);

        // Verify alert email dispatched
        Mail::assertSent(CalendarCollisionAlertMail::class, function ($mail) use ($meetingB) {
            return $mail->meeting->id === $meetingB->id;
        });
    }

    public function test_echo_prevention_skips_processing_when_meeting_already_synced(): void
    {
        $mockClient = Mockery::mock(Google_Client::class);
        $mockCalendarService = Mockery::mock(Google_Service_Calendar::class);
        $mockEvents = Mockery::mock(Google_Service_Calendar_Resource_Events::class);
        $mockCalendarService->events = $mockEvents;

        $bookingService = app(BookingService::class);
        $bookingService->setGoogleClient($mockClient);
        $bookingService->setCalendarService($mockCalendarService);
        $this->app->instance(BookingService::class, $bookingService);

        $start = Carbon::parse("{$this->tomorrowStr} 10:00:00", 'Europe/London');

        $meeting = ScheduledMeeting::create([
            'user_id' => $this->user->id,
            'name' => 'Echo Customer',
            'email' => 'echo@example.com',
            'phone' => '+447123456789',
            'datetime' => $start,
            'meeting_link' => 'https://meet.google.com/echo',
            'event_id' => 'pri_echo_123',
            'status' => 'confirmed',
            'availability_date_id' => $this->date->id,
            'time_slot_id' => $this->slot1->id,
        ]);

        $echoEvent = new Google_Service_Calendar_Event;
        $echoEvent->setId('pri_echo_123');
        $echoEvent->setStatus('confirmed');
        $echoEvent->setSummary('Meeting with Echo Customer');
        $echoEvent->setStart(new Google_Service_Calendar_EventDateTime([
            'dateTime' => $start->toRfc3339String(),
            'timeZone' => 'Europe/London',
        ]));
        $echoEvent->setEnd(new Google_Service_Calendar_EventDateTime([
            'dateTime' => (clone $start)->addMinutes(30)->toRfc3339String(),
            'timeZone' => 'Europe/London',
        ]));

        $eventsListPrimary = new Google_Service_Calendar_Events;
        $eventsListPrimary->setItems([$echoEvent]);

        $mockEvents->shouldReceive('listEvents')
            ->with('primary', Mockery::any())
            ->andReturn($eventsListPrimary);

        $mockEvents->shouldReceive('listEvents')
            ->with('sub_calendar_123', Mockery::any())
            ->andReturn(new Google_Service_Calendar_Events);

        // Should not patch, delete, or insert anything
        $mockEvents->shouldNotReceive('patch');
        $mockEvents->shouldNotReceive('insert');
        $mockEvents->shouldNotReceive('delete');

        $job = new ProcessGoogleCalendarSyncJob;
        $job->handle($bookingService);

        $meeting->refresh();
        $this->assertEquals('confirmed', $meeting->status);
    }

    public function test_sub_calendar_conversion_with_html_description_extracts_clean_name_and_phone(): void
    {
        $mockClient = Mockery::mock(Google_Client::class);
        $mockCalendarService = Mockery::mock(Google_Service_Calendar::class);
        $mockEvents = Mockery::mock(Google_Service_Calendar_Resource_Events::class);
        $mockCalendarService->events = $mockEvents;

        $bookingService = app(BookingService::class);
        $bookingService->setGoogleClient($mockClient);
        $bookingService->setCalendarService($mockCalendarService);
        $this->app->instance(BookingService::class, $bookingService);

        $convertedEvent = new Google_Service_Calendar_Event;
        $convertedEvent->setId('html_placeholder_001');
        $convertedEvent->setStatus('confirmed');
        $convertedEvent->setSummary('Meeting with Ajay Yadav');
        // Simulated Google Calendar rich-text HTML description
        $convertedEvent->setDescription("<pre><code>Open booking slot<br>Slot ID: {$this->slot1->id}<br>Date ID: {$this->date->id}<br>Name: Ajay Yadav<br>Phone: +919265840386</code></pre>");

        $start = Carbon::parse("{$this->tomorrowStr} 10:00:00", 'Europe/London');
        $end = Carbon::parse("{$this->tomorrowStr} 10:30:00", 'Europe/London');
        $convertedEvent->setStart(new Google_Service_Calendar_EventDateTime([
            'dateTime' => $start->toRfc3339String(),
            'timeZone' => 'Europe/London',
        ]));
        $convertedEvent->setEnd(new Google_Service_Calendar_EventDateTime([
            'dateTime' => $end->toRfc3339String(),
            'timeZone' => 'Europe/London',
        ]));

        $ext = new Google_Service_Calendar_EventExtendedProperties;
        $ext->setPrivate([
            'slot_id' => (string) $this->slot1->id,
            'date_id' => (string) $this->date->id,
            'is_placeholder' => 'true',
            'managed_by' => 'laravel_booking_system',
        ]);
        $convertedEvent->setExtendedProperties($ext);

        $attendee = new \Google_Service_Calendar_EventAttendee;
        $attendee->setEmail('ajay.yadav@dotsquares.com');
        $convertedEvent->setAttendees([$attendee]);

        $eventsListSub = new Google_Service_Calendar_Events;
        $eventsListSub->setItems([$convertedEvent]);
        $eventsListSub->setNextSyncToken('sub_token_html');

        $mockEvents->shouldReceive('listEvents')
            ->with('sub_calendar_123', Mockery::any())
            ->andReturn($eventsListSub);

        $mockEvents->shouldReceive('listEvents')
            ->with('primary', Mockery::any())
            ->andReturn(new Google_Service_Calendar_Events);

        // Insert into primary notifies the guest ('all') so they receive the 🔴 invitation with the Meet link
        $mockEvents->shouldReceive('insert')
            ->once()
            ->with('primary', Mockery::on(function ($evt) {
                return $evt instanceof Google_Service_Calendar_Event
                    && str_contains($evt->getSummary(), 'Ajay Yadav')
                    && str_contains($evt->getDescription(), 'Name: Ajay Yadav')
                    && str_contains($evt->getDescription(), 'Phone: +919265840386');
            }), Mockery::on(function ($params) {
                return isset($params['sendUpdates']) && $params['sendUpdates'] === 'all';
            }))
            ->andReturnUsing(function ($cal, $evt) {
                $evt->setId('promoted_pri_html_123');
                $evt->setHangoutLink('https://meet.google.com/meet-html');

                return $evt;
            });

        $mockEvents->shouldReceive('delete')
            ->once()
            ->with('sub_calendar_123', 'html_placeholder_001', ['sendUpdates' => 'all'])
            ->andReturn(null);

        $job = new ProcessGoogleCalendarSyncJob;
        $job->handle($bookingService);

        // Assert database record has clean name and phone without any HTML tags
        $meeting = ScheduledMeeting::where('time_slot_id', $this->slot1->id)->first();
        $this->assertNotNull($meeting);
        $this->assertEquals('Ajay Yadav', $meeting->name);
        $this->assertEquals('+919265840386', $meeting->phone);
    }

    public function test_scheduled_meeting_model_sanitizes_html_tags_and_cleans_legacy_data(): void
    {
        // 1. Mutator cleans input on save
        $meeting = new ScheduledMeeting;
        $meeting->name = 'Ajay YadavPhone: +919265840386</code></pre>';
        $meeting->phone = '+919265840386</code></pre>';
        $this->assertEquals('Ajay Yadav', $meeting->name);
        $this->assertEquals('+919265840386', $meeting->phone);

        // 2. Accessor cleans raw corrupted database value
        $legacyMeeting = new ScheduledMeeting;
        $legacyMeeting->setRawAttributes([
            'name' => 'Ajay YadavPhone: +919265840386</code></pre>',
            'phone' => '+919265840386</code></pre>',
        ]);
        $this->assertEquals('Ajay Yadav', $legacyMeeting->name);
        $this->assertEquals('+919265840386', $legacyMeeting->phone);
    }

    public function test_placeholder_projection_includes_default_name_and_phone_fields(): void
    {
        $mockClient = Mockery::mock(Google_Client::class);
        $mockCalendarService = Mockery::mock(Google_Service_Calendar::class);
        $mockEvents = Mockery::mock(Google_Service_Calendar_Resource_Events::class);
        $mockCalendarService->events = $mockEvents;

        $bookingService = app(BookingService::class);
        $bookingService->setGoogleClient($mockClient);
        $bookingService->setCalendarService($mockCalendarService);

        $mockEvents->shouldReceive('listEvents')
            ->with('sub_calendar_123', Mockery::any())
            ->andReturn(new Google_Service_Calendar_Events);

        $mockEvents->shouldReceive('insert')
            ->once()
            ->with('sub_calendar_123', Mockery::on(function ($event) {
                return $event instanceof Google_Service_Calendar_Event
                    && str_contains($event->getDescription(), 'Name: ')
                    && str_contains($event->getDescription(), 'Phone: ');
            }))
            ->andReturnUsing(function ($cal, $evt) {
                $evt->setId('new_slot_placeholder');

                return $evt;
            });

        $result = $bookingService->projectSlotPlaceholder($this->slot1, $this->date, 'sub_calendar_123');
        $this->assertEquals('new_slot_placeholder', $result);
    }

    public function test_conversion_automatically_removes_green_dot_and_adds_red_dot_with_red_color(): void
    {
        $mockClient = Mockery::mock(Google_Client::class);
        $mockCalendarService = Mockery::mock(Google_Service_Calendar::class);
        $mockEvents = Mockery::mock(Google_Service_Calendar_Resource_Events::class);
        $mockCalendarService->events = $mockEvents;

        $bookingService = app(BookingService::class);
        $bookingService->setGoogleClient($mockClient);
        $bookingService->setCalendarService($mockCalendarService);
        $this->app->instance(BookingService::class, $bookingService);

        // Scott leaves green dot and doesn't put name in title (only in description)
        $convertedEvent = new Google_Service_Calendar_Event;
        $convertedEvent->setId('green_dot_evt_001');
        $convertedEvent->setStatus('confirmed');
        $convertedEvent->setSummary('🟢 Available (10:00 - 10:30)');
        $convertedEvent->setDescription("Open booking slot\nSlot ID: {$this->slot1->id}\nDate ID: {$this->date->id}\n\nName: Michael Scott\nPhone: 07890123456");

        $start = Carbon::parse("{$this->tomorrowStr} 10:00:00", 'Europe/London');
        $end = Carbon::parse("{$this->tomorrowStr} 10:30:00", 'Europe/London');
        $convertedEvent->setStart(new Google_Service_Calendar_EventDateTime([
            'dateTime' => $start->toRfc3339String(),
            'timeZone' => 'Europe/London',
        ]));
        $convertedEvent->setEnd(new Google_Service_Calendar_EventDateTime([
            'dateTime' => $end->toRfc3339String(),
            'timeZone' => 'Europe/London',
        ]));

        $ext = new Google_Service_Calendar_EventExtendedProperties;
        $ext->setPrivate([
            'slot_id' => (string) $this->slot1->id,
            'date_id' => (string) $this->date->id,
            'is_placeholder' => 'true',
            'managed_by' => 'laravel_booking_system',
        ]);
        $convertedEvent->setExtendedProperties($ext);

        $attendee = new \Google_Service_Calendar_EventAttendee;
        $attendee->setEmail('michael@example.com');
        $convertedEvent->setAttendees([$attendee]);

        $eventsListSub = new Google_Service_Calendar_Events;
        $eventsListSub->setItems([$convertedEvent]);
        $eventsListSub->setNextSyncToken('sub_token_dots');

        $mockEvents->shouldReceive('listEvents')
            ->with('sub_calendar_123', Mockery::any())
            ->andReturn($eventsListSub);

        $mockEvents->shouldReceive('listEvents')
            ->with('primary', Mockery::any())
            ->andReturn(new Google_Service_Calendar_Events);

        // Assert that the promoted event has 🟢 removed, 🔴 added, and colorId = 11 (Tomato Red)
        $mockEvents->shouldReceive('insert')
            ->once()
            ->with('primary', Mockery::on(function ($evt) {
                return $evt instanceof Google_Service_Calendar_Event
                    && ! str_contains($evt->getSummary(), '🟢')
                    && str_starts_with($evt->getSummary(), '🔴')
                    && str_contains($evt->getSummary(), 'Michael Scott')
                    && $evt->getColorId() === '11';
            }), Mockery::any())
            ->andReturnUsing(function ($cal, $evt) {
                $evt->setId('promoted_pri_dots');
                $evt->setHangoutLink('https://meet.google.com/meet-dots');

                return $evt;
            });

        $mockEvents->shouldReceive('delete')
            ->once()
            ->with('sub_calendar_123', 'green_dot_evt_001', Mockery::any())
            ->andReturn(null);

        $job = new ProcessGoogleCalendarSyncJob;
        $job->handle($bookingService);

        $meeting = ScheduledMeeting::where('time_slot_id', $this->slot1->id)->first();
        $this->assertNotNull($meeting);
        $this->assertEquals('Michael Scott', $meeting->name);
        $this->assertEquals('07890123456', $meeting->phone);
    }

    public function test_phone_is_optional_without_country_code_restriction(): void
    {
        $mockClient = Mockery::mock(Google_Client::class);
        $mockCalendarService = Mockery::mock(Google_Service_Calendar::class);
        $mockEvents = Mockery::mock(Google_Service_Calendar_Resource_Events::class);
        $mockCalendarService->events = $mockEvents;

        $bookingService = app(BookingService::class);
        $bookingService->setGoogleClient($mockClient);
        $bookingService->setCalendarService($mockCalendarService);
        $this->app->instance(BookingService::class, $bookingService);

        // Scott enters Name in description but NO phone
        $convertedEvent = new Google_Service_Calendar_Event;
        $convertedEvent->setId('no_phone_evt');
        $convertedEvent->setStatus('confirmed');
        $convertedEvent->setSummary('Consultation');
        $convertedEvent->setDescription("Open booking slot\nSlot ID: {$this->slot2->id}\nDate ID: {$this->date->id}\n\nName: Pam Beesly\nPhone: ");

        $start = Carbon::parse("{$this->tomorrowStr} 10:30:00", 'Europe/London');
        $end = Carbon::parse("{$this->tomorrowStr} 11:00:00", 'Europe/London');
        $convertedEvent->setStart(new Google_Service_Calendar_EventDateTime([
            'dateTime' => $start->toRfc3339String(),
            'timeZone' => 'Europe/London',
        ]));
        $convertedEvent->setEnd(new Google_Service_Calendar_EventDateTime([
            'dateTime' => $end->toRfc3339String(),
            'timeZone' => 'Europe/London',
        ]));

        $ext = new Google_Service_Calendar_EventExtendedProperties;
        $ext->setPrivate([
            'slot_id' => (string) $this->slot2->id,
            'date_id' => (string) $this->date->id,
            'is_placeholder' => 'true',
            'managed_by' => 'laravel_booking_system',
        ]);
        $convertedEvent->setExtendedProperties($ext);

        $attendee = new \Google_Service_Calendar_EventAttendee;
        $attendee->setEmail('pam@example.com');
        $convertedEvent->setAttendees([$attendee]);

        $eventsListSub = new Google_Service_Calendar_Events;
        $eventsListSub->setItems([$convertedEvent]);
        $eventsListSub->setNextSyncToken('sub_token_no_phone');

        $mockEvents->shouldReceive('listEvents')
            ->with('sub_calendar_123', Mockery::any())
            ->andReturn($eventsListSub);

        $mockEvents->shouldReceive('listEvents')
            ->with('primary', Mockery::any())
            ->andReturn(new Google_Service_Calendar_Events);

        $mockEvents->shouldReceive('insert')
            ->once()
            ->with('primary', Mockery::on(function ($evt) {
                return $evt instanceof Google_Service_Calendar_Event
                    && str_contains($evt->getSummary(), 'Pam Beesly')
                    && ! str_contains($evt->getDescription(), 'Phone: +447000000000');
            }), Mockery::any())
            ->andReturnUsing(function ($cal, $evt) {
                $evt->setId('promoted_no_phone');
                $evt->setHangoutLink('https://meet.google.com/meet-pam');

                return $evt;
            });

        $mockEvents->shouldReceive('delete')
            ->once()
            ->with('sub_calendar_123', 'no_phone_evt', Mockery::any())
            ->andReturn(null);

        $job = new ProcessGoogleCalendarSyncJob;
        $job->handle($bookingService);

        $meeting = ScheduledMeeting::where('time_slot_id', $this->slot2->id)->first();
        $this->assertNotNull($meeting);
        $this->assertEquals('Pam Beesly', $meeting->name);
        $this->assertNull($meeting->phone); // Empty phone stored as null via accessor
    }

    public function test_delete_google_calendar_event_replaces_booking_confirmed_with_cancelled_before_deleting(): void
    {
        $mockClient = Mockery::mock(Google_Client::class);
        $mockCalendar = Mockery::mock(Google_Service_Calendar::class);
        $mockEvents = Mockery::mock(Google_Service_Calendar_Resource_Events::class);
        $mockCalendar->events = $mockEvents;

        $bookingService = new BookingService;
        $bookingService->setGoogleClient($mockClient);
        $bookingService->setCalendarService($mockCalendar);

        $existingEvent = new Google_Service_Calendar_Event;
        $existingEvent->setId('evt_cancel_999');
        $existingEvent->setDescription("Booking confirmed.\nName: Ajay Yadav\nPhone: +919265840386");

        $mockEvents->shouldReceive('get')
            ->once()
            ->with('primary', 'evt_cancel_999')
            ->andReturn($existingEvent);

        $patchedDescription = null;
        $mockEvents->shouldReceive('patch')
            ->once()
            ->with('primary', 'evt_cancel_999', Mockery::on(function ($evt) use (&$patchedDescription) {
                $patchedDescription = $evt->getDescription();

                return $evt instanceof Google_Service_Calendar_Event
                    && str_contains($evt->getDescription(), 'Booking cancelled.')
                    && ! str_contains($evt->getDescription(), 'Booking confirmed.');
            }), ['sendUpdates' => 'none'])
            ->andReturn($existingEvent);

        $mockEvents->shouldReceive('delete')
            ->once()
            ->with('primary', 'evt_cancel_999', ['sendUpdates' => 'all'])
            ->andReturn(null);

        $result = $bookingService->deleteGoogleCalendarEvent('evt_cancel_999', 'primary');

        $this->assertTrue($result);
        $this->assertStringContainsString('Booking cancelled.', $patchedDescription);
        $this->assertStringNotContainsString('Booking confirmed.', $patchedDescription);
    }

    private function rateLimitException(): \Google\Service\Exception
    {
        return new \Google\Service\Exception(
            '{"error":{"errors":[{"reason":"rateLimitExceeded"}],"code":403,"message":"Rate Limit Exceeded"}}',
            403,
            null,
            [['reason' => 'rateLimitExceeded']]
        );
    }

    private function bindMockedCalendar(): Google_Service_Calendar_Resource_Events
    {
        $mockCalendarService = Mockery::mock(Google_Service_Calendar::class);
        $mockEvents = Mockery::mock(Google_Service_Calendar_Resource_Events::class);
        $mockCalendarService->events = $mockEvents;

        $bookingService = app(BookingService::class);
        $bookingService->setGoogleClient(Mockery::mock(Google_Client::class));
        $bookingService->setCalendarService($mockCalendarService);
        $this->app->instance(BookingService::class, $bookingService);

        return $mockEvents;
    }

    public function test_sync_job_follows_next_page_tokens_and_saves_sync_token_from_last_page(): void
    {
        $mockEvents = $this->bindMockedCalendar();

        $pageOne = new Google_Service_Calendar_Events;
        $pageOne->setItems([]);
        $pageOne->setNextPageToken('page_2');

        $pageTwo = new Google_Service_Calendar_Events;
        $pageTwo->setItems([]);
        $pageTwo->setNextSyncToken('final_sync_token');

        $mockEvents->shouldReceive('listEvents')
            ->once()
            ->with('sub_calendar_123', Mockery::on(fn ($p) => ! isset($p['pageToken'])))
            ->andReturn($pageOne);
        $mockEvents->shouldReceive('listEvents')
            ->once()
            ->with('sub_calendar_123', Mockery::on(fn ($p) => ($p['pageToken'] ?? null) === 'page_2'))
            ->andReturn($pageTwo);

        (new ProcessGoogleCalendarSyncJob(targetCalendarId: 'sub_calendar_123'))->handle(app(BookingService::class));

        $this->assertSame(
            'final_sync_token',
            Configuration::where('name', 'GoogleCalendar.slots_sync_token')->value('value')
        );
    }

    private function mockDeletedPlaceholderSync(TimeSlot $slot): Google_Service_Calendar_Resource_Events
    {
        $mockEvents = $this->bindMockedCalendar();

        $cancelled = new Google_Service_Calendar_Event;
        $cancelled->setId('deleted_placeholder_1');
        $cancelled->setStatus('cancelled');

        $syncPage = new Google_Service_Calendar_Events;
        $syncPage->setItems([$cancelled]);
        $syncPage->setNextSyncToken('after_delete');

        $mockEvents->shouldReceive('listEvents')
            ->with('sub_calendar_123', Mockery::on(fn ($p) => ! isset($p['privateExtendedProperty'])))
            ->andReturn($syncPage);
        $mockEvents->shouldReceive('listEvents')
            ->with('sub_calendar_123', Mockery::on(fn ($p) => isset($p['privateExtendedProperty'])))
            ->andReturn(new Google_Service_Calendar_Events);

        $deleted = new Google_Service_Calendar_Event;
        $deleted->setId('deleted_placeholder_1');
        $deleted->setStatus('cancelled');
        $deleted->setExtendedProperties(new Google_Service_Calendar_EventExtendedProperties([
            'private' => ['slot_id' => (string) $slot->id, 'is_placeholder' => 'true'],
        ]));
        $mockEvents->shouldReceive('get')
            ->with('sub_calendar_123', 'deleted_placeholder_1')
            ->andReturn($deleted);

        return $mockEvents;
    }

    public function test_deleting_open_placeholder_in_google_restores_it(): void
    {
        $mockEvents = $this->mockDeletedPlaceholderSync($this->slot1);
        $mockEvents->shouldReceive('insert')->once()->andReturn(new Google_Service_Calendar_Event(['id' => 'restored_1']));

        (new ProcessGoogleCalendarSyncJob(targetCalendarId: 'sub_calendar_123'))->handle(app(BookingService::class));
    }

    public function test_deleting_multi_slot_meeting_in_google_cancels_it_and_releases_blocked_slots(): void
    {
        $meeting = ScheduledMeeting::create([
            'user_id' => $this->user->id,
            'name' => 'Long Customer',
            'email' => 'long@example.com',
            'phone' => '',
            'datetime' => Carbon::parse("{$this->tomorrowStr} 10:00:00", 'Europe/London'),
            'meeting_link' => 'pending',
            'event_id' => 'evt_multi',
            'status' => 'confirmed',
            'availability_date_id' => $this->date->id,
            'time_slot_id' => $this->slot1->id,
        ]);
        $block = ScheduledMeeting::create([
            'user_id' => $this->user->id,
            'name' => 'Long Customer (Extended Block)',
            'email' => 'long@example.com',
            'phone' => '',
            'datetime' => Carbon::parse("{$this->tomorrowStr} 10:30:00", 'Europe/London'),
            'meeting_link' => 'pending',
            'event_id' => 'evt_multi_block_'.$this->slot2->id,
            'status' => 'blocked_by_calendar',
            'availability_date_id' => $this->date->id,
            'time_slot_id' => $this->slot2->id,
        ]);

        $mockEvents = $this->bindMockedCalendar();

        $cancelled = new Google_Service_Calendar_Event;
        $cancelled->setId('evt_multi');
        $cancelled->setStatus('cancelled');
        $page = new Google_Service_Calendar_Events;
        $page->setItems([$cancelled]);
        $page->setNextSyncToken('after_cancel');

        $mockEvents->shouldReceive('listEvents')
            ->with('primary', Mockery::any())
            ->andReturn($page);
        $mockEvents->shouldReceive('listEvents')
            ->with('sub_calendar_123', Mockery::any())
            ->andReturn(new Google_Service_Calendar_Events);
        $mockEvents->shouldReceive('insert')->twice()->andReturn(new Google_Service_Calendar_Event(['id' => 'restored']));

        (new ProcessGoogleCalendarSyncJob(targetCalendarId: 'primary'))->handle(app(BookingService::class));

        $this->assertSame('cancelled', $meeting->fresh()->status);
        $this->assertSame('cancelled', $block->fresh()->status);
    }

    public function test_deleted_placeholder_of_booked_slot_is_not_restored(): void
    {
        ScheduledMeeting::create([
            'user_id' => $this->user->id,
            'name' => 'Booked Customer',
            'email' => 'booked@example.com',
            'phone' => '',
            'datetime' => Carbon::parse("{$this->tomorrowStr} 10:00:00", 'Europe/London'),
            'meeting_link' => 'pending',
            'event_id' => 'evt_booked',
            'status' => 'confirmed',
            'availability_date_id' => $this->date->id,
            'time_slot_id' => $this->slot1->id,
        ]);

        $mockEvents = $this->mockDeletedPlaceholderSync($this->slot1);
        $mockEvents->shouldReceive('insert')->never();

        (new ProcessGoogleCalendarSyncJob(targetCalendarId: 'sub_calendar_123'))->handle(app(BookingService::class));
    }

    public function test_is_rate_limit_error_detects_quota_errors_only(): void
    {
        $this->assertTrue(BookingService::isRateLimitError($this->rateLimitException()));
        $this->assertTrue(BookingService::isRateLimitError(new \Exception('Too many requests', 429)));
        $this->assertFalse(BookingService::isRateLimitError(new \Exception('Forbidden: not owner', 403)));
        $this->assertFalse(BookingService::isRateLimitError(new \Exception('Server error', 500)));
    }

    public function test_sync_job_rethrows_rate_limit_so_queue_retries(): void
    {
        $mockEvents = $this->bindMockedCalendar();
        $mockEvents->shouldReceive('listEvents')->andThrow($this->rateLimitException());

        $this->expectException(\Google\Service\Exception::class);

        (new ProcessGoogleCalendarSyncJob(targetCalendarId: 'primary'))->handle(app(BookingService::class));
    }

    public function test_sync_job_swallows_non_rate_limit_list_errors(): void
    {
        $mockEvents = $this->bindMockedCalendar();
        $mockEvents->shouldReceive('listEvents')
            ->andThrow(new \Google\Service\Exception('Backend error', 500));

        (new ProcessGoogleCalendarSyncJob(targetCalendarId: 'primary'))->handle(app(BookingService::class));

        $this->assertDatabaseCount('scheduled_meetings', 0);
    }

    public function test_project_placeholder_rethrows_rate_limit_only_when_requested(): void
    {
        $mockEvents = $this->bindMockedCalendar();
        $mockEvents->shouldReceive('listEvents')->andReturn(new Google_Service_Calendar_Events);
        $mockEvents->shouldReceive('insert')->andThrow($this->rateLimitException());

        $bookingService = app(BookingService::class);

        $this->assertNull($bookingService->projectSlotPlaceholder($this->slot1, $this->date, 'sub_calendar_123'));

        $this->expectException(\Google\Service\Exception::class);
        $bookingService->projectSlotPlaceholder($this->slot1, $this->date, 'sub_calendar_123', true);
    }

    public function test_multi_day_projection_range_is_split_into_one_job_per_date(): void
    {
        Queue::fake();

        $dayTwo = Carbon::parse($this->tomorrowStr)->addDay()->toDateString();
        $dayThree = Carbon::parse($this->tomorrowStr)->addDays(2)->toDateString();
        AvailabilityDate::create(['user_id' => $this->user->id, 'date' => $dayTwo]);
        AvailabilityDate::create(['user_id' => $this->user->id, 'date' => $dayThree]);

        (new SyncSlotsToGoogleSubCalendarJob(startDate: $this->tomorrowStr, endDate: $dayThree))
            ->handle(app(BookingService::class));

        Queue::assertPushed(SyncSlotsToGoogleSubCalendarJob::class, 3);
        foreach ([$this->tomorrowStr, $dayTwo, $dayThree] as $day) {
            Queue::assertPushed(
                SyncSlotsToGoogleSubCalendarJob::class,
                fn ($job) => $job->startDate === $day && $job->endDate === $day
            );
        }
    }

    public function test_single_day_projection_runs_inline_without_splitting(): void
    {
        Queue::fake();

        $mockEvents = $this->bindMockedCalendar();
        $mockEvents->shouldReceive('listEvents')->andReturn(new Google_Service_Calendar_Events);
        $mockEvents->shouldReceive('insert')->twice()->andReturn(new Google_Service_Calendar_Event(['id' => 'p']));

        (new SyncSlotsToGoogleSubCalendarJob(startDate: $this->tomorrowStr, endDate: $this->tomorrowStr))
            ->handle(app(BookingService::class));

        Queue::assertNothingPushed();
    }

    public function test_slot_projection_job_releases_back_to_queue_when_rate_limited(): void
    {
        $mockEvents = $this->bindMockedCalendar();
        $mockEvents->shouldReceive('listEvents')->andReturn(new Google_Service_Calendar_Events);
        $mockEvents->shouldReceive('insert')->once()->andThrow($this->rateLimitException());

        $job = new SyncSlotsToGoogleSubCalendarJob(slotIdsToProject: [$this->slot1->id, $this->slot2->id]);
        $job->withFakeQueueInteractions();
        $job->handle(app(BookingService::class));

        $job->assertReleased(30);
    }
}
