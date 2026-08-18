<?php

namespace Tests\Unit;

use App\Services\BotRoomForceAllocator;
use App\Services\BotRoomSetupService;
use Tests\TestCase;

class PublicAssetOriginTest extends TestCase
{
    public function test_object_maps_are_written_from_the_configured_public_origin(): void
    {
        config(['assets.public_origin' => 'https://cdn.example:8443/kriegsspiel_frontend/public/']);

        $service = new BotRoomSetupService(
            new BotRoomForceAllocator(static fn (): float => 0.0),
            static fn (): float => 0.0
        );
        $options = $service->buildOptions('x');

        $this->assertSame(
            'https://cdn.example:8443/kriegsspiel_frontend/public/assets/default_map_objects.png',
            $options['objectMapUrl']
        );
        $this->assertSame(
            'https://cdn.example:8443/kriegsspiel_frontend/public/assets/default_map_objects_meta.json',
            $options['objectMapMetaUrl']
        );
    }

    public function test_a_bad_public_asset_origin_falls_back_to_the_shipped_tree(): void
    {
        config(['assets.public_origin' => 'javascript:alert(1)']);

        $service = new BotRoomSetupService(
            new BotRoomForceAllocator(static fn (): float => 0.0),
            static fn (): float => 0.0
        );
        $options = $service->buildOptions('x');

        $this->assertSame(
            BotRoomSetupService::DEFAULT_PUBLIC_ASSET_ORIGIN . '/assets/default_map_objects.png',
            $options['objectMapUrl']
        );
    }
}
