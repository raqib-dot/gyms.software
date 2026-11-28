<?php

namespace Tests\Unit;

use App\Listeners\InlineOutgoingEmailImages;
use App\Services\InlineEmailImageService;
use Illuminate\Mail\Events\MessageSending;
use Illuminate\Support\Facades\Config;
use Mockery;
use Mockery\Adapter\Phpunit\MockeryPHPUnitIntegration;
use Symfony\Component\Mime\Email;
use Tests\TestCase;

class InlineOutgoingEmailImagesListenerTest extends TestCase
{
    use MockeryPHPUnitIntegration;

    public function test_it_skips_embedding_before_cluster_relay_sends(): void
    {
        Config::set('mail.default', 'cluster_relay');

        $service = Mockery::mock(InlineEmailImageService::class);
        $service->shouldNotReceive('embedHostedImages');

        $listener = new InlineOutgoingEmailImages($service);
        $listener->handle(new MessageSending(new Email()));

        $this->assertTrue(true);
    }

    public function test_it_embeds_images_for_non_relay_mailers(): void
    {
        Config::set('mail.default', 'smtp');

        $email = new Email();
        $service = Mockery::mock(InlineEmailImageService::class);
        $service->shouldReceive('embedHostedImages')->once()->with($email);

        $listener = new InlineOutgoingEmailImages($service);
        $listener->handle(new MessageSending($email));

        $this->assertTrue(true);
    }
}
