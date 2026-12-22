<?php

namespace App\Tests\Config;

use PHPUnit\Framework\TestCase;
use Symfony\Component\Yaml\Yaml;

/**
 * Les leçons de Junior-Nv3, écrites dans la configuration : un changement de ces valeurs casse un test, pas un email en production.
 */
class MessengerConfigTest extends TestCase
{
    /**
     * @return array<string, mixed>
     */
    private function config(string $name): array
    {
        $config = Yaml::parseFile(\dirname(__DIR__, 2).'/config/packages/'.$name.'.yaml');
        $this->assertIsArray($config);

        return $config;
    }

    public function testTheQueueIsLimitedNotTheMailerTransport(): void
    {
        $messenger = $this->config('messenger')['messenger'];
        $this->assertSame('outgoing_email', $messenger['transports']['async']['rate_limiter']);
        $this->assertArrayNotHasKey('rate_limiter', $this->config('mailer')['mailer']);
        $this->assertSame('lock.factory', $this->config('rate_limiter')['rate_limiter']['outgoing_email']['lock_factory']);
    }

    public function testTheFailedQueueIsNotSignedAndHasItsOwnRetryStrategy(): void
    {
        $messenger = $this->config('messenger')['messenger'];
        $this->assertSame('failed', $messenger['failure_transport']);
        $failed = $messenger['transports']['failed'];
        $this->assertArrayNotHasKey('sign', $failed);
        $this->assertArrayNotHasKey('sign', $messenger['transports']['async']);
        $this->assertSame(1000000, $failed['retry_strategy']['max_retries']);
        $this->assertNotEquals($messenger['transports']['async']['retry_strategy'], $failed['retry_strategy']);
    }

    public function testTheMessageIsRoutedToTheQueue(): void
    {
        $this->assertSame('async', $this->config('messenger')['messenger']['routing']['App\Message\TicketChanged']);
    }

    public function testTheEmailDoesNotGoThroughTheQueueAgain(): void
    {
        $this->assertFalse($this->config('mailer')['mailer']['message_bus']);
    }

    public function testLinksAreBuiltFromAnEnvironmentVariable(): void
    {
        $this->assertSame('%env(DEFAULT_URI)%', $this->config('routing')['router']['default_uri']);
    }
}
