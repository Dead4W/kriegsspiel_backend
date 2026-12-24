<?php

namespace Tests\Unit;

use App\Http\Controllers\ProxyController;
use Illuminate\Http\Request;
use ReflectionClass;
use Tests\TestCase;

class ProxyControllerCacheHeadersTest extends TestCase
{
    public function test_matching_last_modified_is_treated_as_not_modified(): void
    {
        $controller = new ProxyController();
        $request = Request::create('/api/proxy/image', 'GET', [], [], [], [
            'HTTP_IF_MODIFIED_SINCE' => 'Tue, 22 Dec 2026 07:08:29 GMT',
        ]);

        $this->assertTrue($this->invokeIsNotModified($controller, $request, [
            'Last-Modified' => 'Tue, 22 Dec 2026 07:08:29 GMT',
        ]));
    }

    public function test_newer_last_modified_is_treated_as_changed(): void
    {
        $controller = new ProxyController();
        $request = Request::create('/api/proxy/image', 'GET', [], [], [], [
            'HTTP_IF_MODIFIED_SINCE' => 'Tue, 22 Dec 2026 07:08:29 GMT',
        ]);

        $this->assertFalse($this->invokeIsNotModified($controller, $request, [
            'Last-Modified' => 'Wed, 23 Dec 2026 07:08:29 GMT',
        ]));
    }

    public function test_matching_etag_is_treated_as_not_modified(): void
    {
        $controller = new ProxyController();
        $request = Request::create('/api/proxy/image', 'GET', [], [], [], [
            'HTTP_IF_NONE_MATCH' => '"6b2a21ed-126b99d"',
        ]);

        $this->assertTrue($this->invokeIsNotModified($controller, $request, [
            'ETag' => '"6b2a21ed-126b99d"',
        ]));
    }

    /**
     * @param array<string, string> $originHeaders
     */
    private function invokeIsNotModified(
        ProxyController $controller,
        Request $request,
        array $originHeaders
    ): bool {
        $method = (new ReflectionClass($controller))->getMethod('isNotModified');
        $method->setAccessible(true);

        return (bool) $method->invoke($controller, $request, $originHeaders);
    }
}
