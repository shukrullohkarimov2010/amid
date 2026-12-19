<?php

declare(strict_types=1);

namespace Tests\Unit\Services\Alerts;

use App\Services\Alerts\MailDelivery;
use Tests\TestCase;

/**
 * Письмо, которое «ушло» через драйвер журнала, до ящика не дошло: считать его отправленным нельзя.
 */
final class MailDeliveryTest extends TestCase
{
    public function test_drivers_that_do_not_deliver_are_recognised(): void
    {
        foreach (['log', 'array'] as $driver) {
            config(['mail.default' => $driver]);
            $this->assertFalse(MailDelivery::works(), 'Драйвер «'.$driver.'» письма в ящик не доставляет.');
        }

        config(['mail.mailers.silent' => ['transport' => 'null'], 'mail.default' => 'silent']);
        $this->assertFalse(MailDelivery::works(), 'Решает транспорт почтового канала, а не его имя.');
    }

    public function test_real_transports_deliver(): void
    {
        foreach (['smtp', 'ses', 'postmark', 'resend'] as $driver) {
            config(['mail.mailers.'.$driver => ['transport' => $driver], 'mail.default' => $driver]);
            $this->assertTrue(MailDelivery::works(), $driver);
        }

        config(['mail.mailers.chain' => ['transport' => 'failover', 'mailers' => ['smtp', 'log']], 'mail.default' => 'chain']);
        $this->assertTrue(MailDelivery::works(), 'Запасная цепочка с настоящим транспортом доставляет.');
    }
}
