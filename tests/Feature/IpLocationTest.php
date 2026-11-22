<?php

namespace Tests\Feature;

use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class IpLocationTest extends TestCase
{
    private const GEOIP_8888 = [
        'ip'               => '8.8.8.8',
        'country'          => 'United States',
        'country_code'     => 'US',
        'region'           => 'California',
        'city'             => 'Mountain View',
        'isp'              => 'Google',
        'organization'     => 'Google',
        'asn'              => 15169,
        'asn_organization' => 'Google LLC',
        'latitude'         => 37.751,
        'longitude'        => -97.822,
        'timezone'         => 'America/Chicago',
    ];

    private function fakeGeoip(array $payload = self::GEOIP_8888): void
    {
        Http::fake([
            'api.ip.sb/geoip/*' => Http::response($payload, 200),
            'api.ip.sb/ip'      => Http::response('114.114.114.114', 200, ['Content-Type' => 'text/plain']),
        ]);
    }

    public function test_query_specific_ipv4(): void
    {
        $this->fakeGeoip();

        $response = $this->postJson('/ip', ['ip' => '8.8.8.8']);

        $response->assertOk()
            ->assertJson([
                'status' => 'success',
                'self'   => false,
                'query'  => '8.8.8.8',
                'city'   => 'Mountain View',
                'as'     => 'AS15169 Google LLC',
            ]);

        $fields = collect($response->json('fields'))->pluck('value', 'label');

        $this->assertSame('8.8.8.8', $fields['IP 地址']);
        $this->assertSame('IPv4', $fields['IP 版本']);
        $this->assertSame('United States (US)', $fields['国家/地区']);
        $this->assertSame('California', $fields['省/州']);
        $this->assertSame('37.751, -97.822', $fields['经纬度']);

        // 展示字段里不应出现 status 之类的协议字段
        $this->assertArrayNotHasKey('status', $fields->all());
    }

    public function test_query_specific_ipv6(): void
    {
        $this->fakeGeoip([
            'ip'           => '2408:8207:6045:a880::1',
            'country'      => 'China',
            'country_code' => 'CN',
            'city'         => 'Beijing',
            'timezone'     => 'Asia/Shanghai',
        ]);

        $response = $this->postJson('/ip', ['ip' => '[2408:8207:6045:a880::1]']);

        $response->assertOk()->assertJson([
            'status' => 'success',
            'query'  => '2408:8207:6045:a880::1',
        ]);

        $fields = collect($response->json('fields'))->pluck('value', 'label');

        $this->assertSame('IPv6', $fields['IP 版本']);
        $this->assertSame('China (CN)', $fields['国家/地区']);
    }

    public function test_empty_ip_uses_visitor_ip_without_extra_request(): void
    {
        $this->fakeGeoip([
            'ip'           => '114.114.114.114',
            'country'      => 'China',
            'country_code' => 'CN',
            'city'         => 'Nanjing',
        ]);

        $response = $this->withServerVariables(['REMOTE_ADDR' => '114.114.114.114'])
            ->postJson('/ip', ['ip' => '']);

        $response->assertOk()->assertJson([
            'status' => 'success',
            'self'   => true,
            'query'  => '114.114.114.114',
        ]);

        Http::assertNotSent(fn ($request) => str_contains($request->url(), 'api.ip.sb/ip'));
        Http::assertSent(fn ($request) => $request->url() === 'https://api.ip.sb/geoip/114.114.114.114');
    }

    public function test_empty_ip_falls_back_to_server_egress_ip_when_visitor_is_private(): void
    {
        $this->fakeGeoip([
            'ip'           => '114.114.114.114',
            'country'      => 'China',
            'country_code' => 'CN',
            'city'         => 'Nanjing',
        ]);

        $response = $this->withServerVariables(['REMOTE_ADDR' => '127.0.0.1'])
            ->postJson('/ip', ['ip' => '']);

        $response->assertOk()->assertJson([
            'status' => 'success',
            'self'   => true,
            'query'  => '114.114.114.114',
        ]);

        Http::assertSent(fn ($request) => $request->url() === 'https://api.ip.sb/ip');
    }

    public function test_invalid_ip_is_rejected(): void
    {
        Http::fake();

        $response = $this->postJson('/ip', ['ip' => '8.8.8.256']);

        $response->assertOk()->assertJson(['status' => 'fail']);

        $this->assertStringContainsString('IP 格式不正确', $response->json('msg'));

        Http::assertNothingSent();
    }

    public function test_upstream_failure_returns_readable_message(): void
    {
        Http::fake([
            'api.ip.sb/geoip/*' => Http::response(['status' => 'fail'], 429),
        ]);

        $response = $this->postJson('/ip', ['ip' => '8.8.8.8']);

        $response->assertOk()->assertJson(['status' => 'fail']);

        $this->assertStringContainsString('暂时不可用', $response->json('msg'));
    }

    public function test_successful_lookup_is_cached(): void
    {
        $this->fakeGeoip();

        $this->postJson('/ip', ['ip' => '8.8.8.8'])->assertJson(['status' => 'success']);
        $this->postJson('/ip', ['ip' => '8.8.8.8'])->assertJson(['status' => 'success']);

        Http::assertSentCount(1);
    }
}
