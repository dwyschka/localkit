<?php

namespace Tests\Feature;

use App\Filament\Resources\DeviceResource\Pages\EditDevice;
use App\Jobs\SetProperty;
use App\Models\Device;
use App\Models\User;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Bus;
use Livewire\Livewire;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;
use Tests\TestCase;

class SkipFeedingTest extends TestCase
{
    use RefreshDatabase;

    private const EVERY_DAY = '1,2,3,4,5,6,7';

    private Device $device;

    protected function setUp(): void
    {
        parent::setUp();

        config(['app.enable.homeassistant' => false]);
        Bus::fake([SetProperty::class]);
        $this->travelTo(Carbon::parse('2026-12-28 22:00')); // a Monday

        $this->device = Device::create([
            'serial_number' => 'D4SH0001', 'device_type' => 'd4sh', 'secret' => 'secret',
            'mqtt_subdomain' => 'localkit', 'firmware' => '895', 'mac' => 'aa:bb:cc:dd:ee:ff',
            'bt_mac' => 'aa:bb:cc:dd:ee:f0', 'ap_mac' => 'aa:bb:cc:dd:ee:f1', 'chip_id' => 'chip',
            'timezone' => 1, 'locale' => 'Europe/Zurich', 'mqtt_connected' => true,
        ]);
        $this->plan([['re' => self::EVERY_DAY, 'it' => [$this->item(7), $this->item(19), $this->item(23, 30)]]]);
    }

    private function item(int $hour, int $minute = 0): array
    {
        $t = $hour * 3600 + $minute * 60;

        return ['id' => 'n_' . $t, 'a1' => 1, 'a2' => 3, 't' => $t];
    }

    private function plan(array $groups): void
    {
        $this->device->syncSchedule($groups);
        $configuration = $this->device->fresh()->configuration;
        $configuration['schedule'] = ['key' => 'default', 'checksum' => md5(json_encode($groups))];
        $this->device->refresh()->update(['configuration' => $configuration]);
        Bus::fake([SetProperty::class]);
    }

    private function skip(string ...$ids): void
    {
        $device = $this->device->fresh();
        $device->definition()->skipFeedingsToday($device, $ids);
    }

    private function sent(): array
    {
        $device = $this->device->fresh();

        return json_decode($device->definition()->toFeed($device), true);
    }

    /** @return array<string, string> the days each feeding is sent with */
    private function days(): array
    {
        $days = [];
        foreach ($this->sent()['schedule'] as $group) {
            foreach ($group['it'] as $item) {
                $this->assertArrayNotHasKey($item['id'], $days);
                $days[$item['id']] = $group['re'];
            }
        }

        return $days;
    }

    public function test_a_skipped_feeding_leaves_out_only_today(): void
    {
        $this->skip('n_84600');

        Bus::assertDispatchedSync(SetProperty::class, 1);
        $this->assertSame([
            'n_25200' => self::EVERY_DAY, 'n_68400' => self::EVERY_DAY, 'n_84600' => '1,3,4,5,6,7',
        ], $this->days());
        // The next one is tomorrow's: 25.5 hours away, not 1.5.
        $next = collect($this->sent()['latest'])->firstWhere('id', 's_20261229_84600');
        $this->assertSame(91800, $next['t']);
        // The plan itself is as it was.
        $this->assertCount(3, $this->device->fresh()->scheduleGroups()[0]['it']);
    }

    public function test_every_weekday_is_the_right_one(): void
    {
        foreach (range(0, 6) as $offset) {
            $this->travelTo(Carbon::parse('2026-12-27 22:00')->addDays($offset)); // from Sunday on
            $this->skip('n_84600');
            $this->assertSame(
                implode(',', array_diff(range(1, 7), [$offset + 1])),
                $this->days()['n_84600'],
            );
        }
    }

    public function test_the_device_gets_the_same_plan_when_it_asks_for_it(): void
    {
        $this->skip('n_84600');

        $groups = $this->device->fresh()->definition()->toFeedGet()['schedule'];
        $this->assertSame([self::EVERY_DAY, '1,3,4,5,6,7'], array_column($groups, 're'));
    }

    public function test_switching_it_on_again_sends_the_full_plan(): void
    {
        $this->skip('n_84600');
        Bus::fake([SetProperty::class]);

        $this->skip();

        Bus::assertDispatchedSync(SetProperty::class, 1);
        $this->assertSame(array_fill_keys(['n_25200', 'n_68400', 'n_84600'], self::EVERY_DAY), $this->days());
    }

    public function test_one_of_two_skips_can_be_undone(): void
    {
        $this->travelTo(Carbon::parse('2026-12-28 18:00'));
        $this->skip('n_68400', 'n_84600');
        Bus::fake([SetProperty::class]);

        $this->skip('n_68400');

        Bus::assertDispatchedSync(SetProperty::class, 1);
        $this->assertSame([
            'n_25200' => self::EVERY_DAY, 'n_84600' => self::EVERY_DAY, 'n_68400' => '1,3,4,5,6,7',
        ], $this->days());
    }

    public function test_a_feeding_that_is_over_cannot_be_skipped(): void
    {
        $this->skip('n_25200');

        $this->assertSame(self::EVERY_DAY, $this->days()['n_25200']);
    }

    public function test_a_plan_for_single_days(): void
    {
        $this->plan([
            ['re' => '2', 'it' => [$this->item(23)]],                      // Mondays only
            ['re' => '1,7', 'it' => [$this->item(23, 30)]],                // weekend, same feeding time as below
            ['re' => '2,3', 'it' => [$this->item(22, 30), $this->item(23, 45)]],
        ]);

        $this->assertSame(['n_81000', 'n_82800', 'n_85500'], array_keys($this->device->fresh()->definition()->feedingsToday($this->device->fresh())));

        $this->skip('n_82800', 'n_81000', 'n_84600');

        $this->assertSame(['n_84600' => '1,7', 'n_85500' => '2,3', 'n_81000' => '3'], $this->days());
    }

    public function test_after_midnight_the_full_plan_is_sent_once(): void
    {
        $this->skip('n_84600');
        Bus::fake([SetProperty::class]);

        $this->travelTo(Carbon::parse('2026-12-28 23:57'));
        $this->artisan('app:restore-skipped-feedings')->assertSuccessful();
        Bus::assertNotDispatchedSync(SetProperty::class);

        $this->travelTo(Carbon::parse('2026-12-29 00:02'));
        // Complete again even if the device asks before it is sent.
        $this->assertSame(self::EVERY_DAY, $this->days()['n_84600']);
        $this->artisan('app:restore-skipped-feedings')->assertSuccessful();
        $this->artisan('app:restore-skipped-feedings')->assertSuccessful();
        Bus::assertDispatchedSync(SetProperty::class, 1);
        $this->assertArrayNotHasKey('skip', $this->device->fresh()->configuration['schedule']);
    }

    public function test_it_waits_for_a_feeder_that_is_offline(): void
    {
        $this->skip('n_84600');
        $this->device->fresh()->update(['mqtt_connected' => false]);
        Bus::fake([SetProperty::class]);

        $this->travelTo(Carbon::parse('2026-12-29 00:02'));
        $this->artisan('app:restore-skipped-feedings');
        Bus::assertNotDispatchedSync(SetProperty::class);

        $this->device->fresh()->update(['mqtt_connected' => true]);
        $this->travelTo(Carbon::parse('2026-12-30 09:02'));
        $this->artisan('app:restore-skipped-feedings');
        Bus::assertDispatchedSync(SetProperty::class, 1);
    }

    public function test_it_tries_again_when_sending_fails(): void
    {
        $this->skip('n_84600');
        $this->travelTo(Carbon::parse('2026-12-29 00:02'));

        $bus = Bus::getFacadeRoot();
        Bus::shouldReceive('dispatchSync')->once()->andThrow(new RuntimeException('no broker'));
        $this->artisan('app:restore-skipped-feedings')->assertSuccessful();
        $this->assertSame('2026-12-28', $this->device->fresh()->configuration['schedule']['skip']['date']);

        Bus::swap($bus);
        Bus::fake([SetProperty::class]);
        $this->artisan('app:restore-skipped-feedings');
        Bus::assertDispatchedSync(SetProperty::class, 1);
    }

    public function test_the_button_in_the_panel(): void
    {
        $this->actingAs(User::factory()->create());

        Livewire::test(EditDevice::class, ['record' => $this->device->id])
            ->mountAction('Feedings Today')
            ->assertMountedActionModalSee(['07:00', '19:00', '23:30', '1 + 3', '(over)'])
            ->setActionData(['feedings' => ['n_84600' => false]])
            ->callMountedAction()
            ->assertHasNoActionErrors()
            ->assertNotified('Skipped today: 23:30');

        Bus::assertDispatchedSync(SetProperty::class, 1);
        $this->assertSame('1,3,4,5,6,7', $this->days()['n_84600']);
    }

    /** @return array<string, array{string}> */
    public static function singleHopperFeeders(): array
    {
        return ['Fresh Element 3' => ['d3'], 'Fresh Element Solo' => ['d4'], 'YumShare Solo' => ['d4h']];
    }

    #[DataProvider('singleHopperFeeders')]
    public function test_the_other_feeders_can_skip_too(string $type): void
    {
        $this->actingAs(User::factory()->create());
        $this->device = Device::create([
            ...$this->device->only(['secret', 'mqtt_subdomain', 'firmware', 'chip_id', 'timezone', 'locale', 'mqtt_connected']),
            'serial_number' => 'FEEDER0002', 'device_type' => $type, 'mac' => 'aa:bb:cc:dd:ee:01',
            'bt_mac' => 'aa:bb:cc:dd:ee:02', 'ap_mac' => 'aa:bb:cc:dd:ee:03',
        ]);
        $this->plan([['re' => self::EVERY_DAY, 'it' => [
            ['id' => 'n_25200', 'a' => 2, 't' => 25200], ['id' => 'n_84600', 'a' => 5, 't' => 84600],
        ]]]);

        Livewire::test(EditDevice::class, ['record' => $this->device->id])
            ->mountAction('Feedings Today')
            ->assertMountedActionModalSee(['23:30', 'Amount: 5'])
            ->setActionData(['feedings' => ['n_84600' => false]])
            ->callMountedAction()
            ->assertNotified('Skipped today: 23:30');

        Bus::assertDispatchedSync(SetProperty::class, 1);
        $this->assertSame(['n_25200' => self::EVERY_DAY, 'n_84600' => '1,3,4,5,6,7'], $this->days());
        $this->assertSame(['id' => 'n_84600', 'a' => 5, 't' => 84600], $this->sent()['schedule'][1]['it'][0]);

        $this->travelTo(Carbon::parse('2026-12-29 00:02'));
        $this->artisan('app:restore-skipped-feedings');
        Bus::assertDispatchedSync(SetProperty::class, 2);
        $this->assertSame(array_fill_keys(['n_25200', 'n_84600'], self::EVERY_DAY), $this->days());
    }

    public function test_nothing_is_skipped_when_sending_fails(): void
    {
        $this->actingAs(User::factory()->create());
        Bus::shouldReceive('dispatchSync')->once()->andThrow(new RuntimeException('no broker'));

        Livewire::test(EditDevice::class, ['record' => $this->device->id])
            ->callAction('Feedings Today', ['feedings' => ['n_84600' => false]])
            ->assertNotified('The feeder could not be reached. Nothing was changed.');

        $this->assertSame(self::EVERY_DAY, $this->days()['n_84600']);
    }

    public function test_editing_the_plan_keeps_the_skip(): void
    {
        $this->actingAs(User::factory()->create());
        $this->skip('n_84600');

        Livewire::test(EditDevice::class, ['record' => $this->device->id])->call('save')->assertHasNoFormErrors();

        $this->assertSame('1,3,4,5,6,7', $this->days()['n_84600']);
        $this->assertSame([self::EVERY_DAY], array_column($this->device->fresh()->scheduleGroups(), 're'));
    }
}
