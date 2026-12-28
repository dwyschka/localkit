<?php

namespace Tests\Feature;

use App\Models\Device;
use App\MQTT\GenericReply;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class YumshareDualRepliesTest extends TestCase
{
    use RefreshDatabase;

    /** The feeder repeats a report until it gets the reply, and the broker only passes on listed topics. */
    public function test_the_broker_passes_on_every_reply(): void
    {
        config(['app.enable.homeassistant' => false]);

        $definition = Device::create([
            'serial_number' => 'D4SH0001', 'device_type' => 'd4sh', 'secret' => 'secret',
            'mqtt_subdomain' => 'localkit', 'firmware' => '895', 'mac' => 'aa:bb:cc:dd:ee:ff',
            'bt_mac' => 'aa:bb:cc:dd:ee:f0', 'ap_mac' => 'aa:bb:cc:dd:ee:f1', 'chip_id' => 'chip',
            'timezone' => 1, 'locale' => 'Europe/Zurich',
        ])->definition();

        $listed = $definition->subscribedTopics();

        foreach (array_keys($definition->stateTopics()) as $topic) {
            $this->assertContains(GenericReply::reply($topic, (object) ['id' => '1'])->getTopic(), $listed);
        }

        $this->assertContains('/sys/localkit/d_d4sh_D4SH0001/thing/event/feed_over/post_reply', $listed);
        // Sent to the broker as a JSON list, so no gaps and no duplicates.
        $this->assertTrue(array_is_list($listed));
        $this->assertSame(array_unique($listed), $listed);
    }
}
